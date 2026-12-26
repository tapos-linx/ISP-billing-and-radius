<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Jobs\ExpireOverdueSubscribersJob;
use App\Jobs\SendRadiusCoaJob;
use App\Models\LedgerAccount;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Tariff;
use App\Models\Tenant;
use App\Services\Billing\PlanChangeService;
use App\Services\Network\NasCircuitBreaker;
use App\Services\Radius\RadiusCoaDispatcher;
use App\Services\Radius\RadiusCoaService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class IdempotentRadiusCoaDispatchTest extends TestCase
{
    /** @var list<int> */
    private array $createdNasIds = [];

    /** @var list<string> */
    private array $createdSubscriberIds = [];

    /** @var list<int> */
    private array $createdTariffIds = [];

    /** @var list<int> */
    private array $createdTenantIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);
        PostgresTenantGuc::setSuperAdmin(true);

        if ($this->createdSubscriberIds !== []) {
            DB::table('invoices')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('radcheck')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('radreply')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('failed_coa_jobs')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            DB::table('subscribers')->whereIn('subscriber_id', $this->createdSubscriberIds)->delete();
            $this->createdSubscriberIds = [];
        }

        if ($this->createdTariffIds !== []) {
            DB::table('tariffs')->whereIn('tariff_id', $this->createdTariffIds)->delete();
            $this->createdTariffIds = [];
        }

        if ($this->createdNasIds !== []) {
            DB::table('nas')->whereIn('id', $this->createdNasIds)->delete();
            $this->createdNasIds = [];
        }

        if ($this->createdTenantIds !== []) {
            $tenantIdsWithLedger = DB::table('ledger_entries')
                ->whereIn('tenant_id', $this->createdTenantIds)
                ->pluck('tenant_id')
                ->unique()
                ->map(fn ($id): int => (int) $id)
                ->all();

            $deletableTenantIds = array_values(array_diff($this->createdTenantIds, $tenantIdsWithLedger));
            if ($deletableTenantIds !== []) {
                DB::table('ledger_accounts')->whereIn('tenant_id', $deletableTenantIds)->delete();
                DB::table('tenants')->whereIn('id', $deletableTenantIds)->delete();
            }
            $this->createdTenantIds = [];
        }

        Cache::flush();
        parent::tearDown();
    }

    public function test_plan_change_dispatches_idempotent_queued_coa_and_deduplicates_duplicates(): void
    {
        Queue::fake([SendRadiusCoaJob::class]);

        $tenant = $this->createTenant('coa-plan');
        $nas = $this->createNas($tenant->id, '192.0.2.101', 'super-secret-nas-plan');
        $tariffOld = $this->createTariff($tenant->id, '10M-Basic', '10M/10M', '500.00');
        $tariffNew = $this->createTariff($tenant->id, '50M-Pro', '50M/50M', '1500.00');
        $subscriber = $this->createSubscriber($tenant->id, 'plan_change_user', $tariffOld->tariff_id);
        $this->seedRadcheck($tenant->id, $subscriber->subscriber_id, $subscriber->username, 'Cleartext-Password', 'SubPlainPw#123');

        // Ensure RadiusCoaService is NEVER called synchronously during plan change.
        $mockCoa = Mockery::mock(RadiusCoaService::class);
        $mockCoa->shouldNotReceive('changeBandwidthForUser');
        $mockCoa->shouldNotReceive('changeBandwidth');
        $mockCoa->shouldNotReceive('disconnect');
        $mockCoa->shouldNotReceive('disconnectSession');
        $mockCoa->shouldNotReceive('sendCoaOrPod');
        $this->app->instance(RadiusCoaService::class, $mockCoa);

        PostgresTenantGuc::set($tenant->id);
        DB::transaction(function () use ($tenant): void {
            PostgresTenantGuc::set((int) $tenant->id);

            foreach ([
                ['code' => LedgerAccount::CODE_ACCOUNTS_RECEIVABLE, 'name' => 'Accounts Receivable', 'type' => 'asset', 'normal_balance' => 'debit'],
                ['code' => LedgerAccount::CODE_BROADBAND_REVENUE, 'name' => 'Broadband Internet Service Revenue', 'type' => 'revenue', 'normal_balance' => 'credit'],
            ] as $account) {
                LedgerAccount::updateOrInsert(
                    ['tenant_id' => (int) $tenant->id, 'code' => $account['code']],
                    array_merge($account, ['tenant_id' => (int) $tenant->id, 'is_active' => true])
                );
            }
        });
        $tenantCtx = app(TenantContext::class);
        $tenantCtx->setSuperAdmin(false);
        $tenantCtx->setTenantId($tenant->id);

        $planService = app(PlanChangeService::class);
        $first = $planService->applyPlanChange($subscriber, $tariffNew->tariff_id);

        $this->assertTrue($first['success']);
        $this->assertTrue($first['coa_dispatched']);

        // Duplicate trigger for the same subscriber + tariff version within the dedupe window is skipped.
        $dispatcher = app(RadiusCoaDispatcher::class);
        $this->assertFalse($dispatcher->dispatchPlanChange($subscriber->fresh(), '50M/50M', $nas->id, "tariff:{$tariffNew->tariff_id}"));

        Queue::assertPushed(SendRadiusCoaJob::class, 1);
        Queue::assertPushedOn(SendRadiusCoaJob::QUEUE_NAME, SendRadiusCoaJob::class, function (SendRadiusCoaJob $job) use ($tenant, $subscriber, $tariffNew): bool {
            $this->assertInstanceOf(ShouldBeUnique::class, $job);
            $this->assertSame($tenant->id, $job->tenantId);
            $this->assertSame($subscriber->subscriber_id, $job->subscriberId);
            $this->assertSame($subscriber->username, $job->username);
            $this->assertSame(SendRadiusCoaJob::ACTION_COA_RATE_CHANGE, $job->action);
            $this->assertSame('50M/50M', $job->rateLimit);
            $this->assertSame("tariff:{$tariffNew->tariff_id}", $job->version);
            $this->assertSame($job->idempotencyKey, $job->uniqueId());
            $this->assertStringContainsString("t{$tenant->id}:s{$subscriber->subscriber_id}:a".SendRadiusCoaJob::ACTION_COA_RATE_CHANGE, $job->uniqueId());

            return true;
        });

        // Distinct explicit version for the same subscriber/nas SHOULD dispatch.
        $this->assertTrue($dispatcher->dispatchPlanChange($subscriber, '100M/100M', $nas->id, 'tariff:999'));
        $this->assertFalse($dispatcher->dispatchPlanChange($subscriber, '100M/100M', $nas->id, 'tariff:999'));
        Queue::assertPushed(SendRadiusCoaJob::class, 2);
    }

    public function test_expiry_job_dispatches_idempotent_disconnect_jobs_without_synchronous_coa(): void
    {
        Queue::fake([SendRadiusCoaJob::class]);

        $tenant = $this->createTenant('coa-expiry');
        $this->createNas($tenant->id, '192.0.2.102', 'super-secret-nas-expiry');
        $sub = $this->createSubscriber($tenant->id, 'expired_user_1', null, now()->subDays(2));

        $mockCoa = Mockery::mock(RadiusCoaService::class);
        $mockCoa->shouldNotReceive('sendCoAOrPod');
        $mockCoa->shouldNotReceive('disconnect');
        $mockCoa->shouldNotReceive('disconnectSession');

        (new ExpireOverdueSubscribersJob($tenant->id))->handle($mockCoa);

        // Re-running expiry dispatch for the same subscriber in the same window must deduplicate.
        $dispatcher = app(RadiusCoaDispatcher::class);
        $this->assertFalse($dispatcher->dispatchExpiryDisconnect($sub));

        Queue::assertPushed(SendRadiusCoaJob::class, 1);
        Queue::assertPushedOn(SendRadiusCoaJob::QUEUE_NAME, SendRadiusCoaJob::class, function (SendRadiusCoaJob $job) use ($tenant, $sub): bool {
            return $job->tenantId === $tenant->id
                && $job->subscriberId === $sub->subscriber_id
                && $job->username === $sub->username
                && $job->action === SendRadiusCoaJob::ACTION_DISCONNECT;
        });

        PostgresTenantGuc::setSuperAdmin(true);
        $this->assertSame('expired', DB::table('subscribers')->where('subscriber_id', $sub->subscriber_id)->value('status'));
    }

    public function test_retry_backoff_jitter_rate_limit_and_circuit_breaker_storm_guards(): void
    {
        $tenant = $this->createTenant('coa-storm');
        $nas = $this->createNas($tenant->id, '192.0.2.103', 'super-secret-nas-storm');
        $sub = $this->createSubscriber($tenant->id, 'storm_user');

        $job = new SendRadiusCoaJob(
            tenantId: $tenant->id,
            subscriberId: $sub->subscriber_id,
            username: $sub->username,
            action: SendRadiusCoaJob::ACTION_DISCONNECT,
            nasId: $nas->id,
            version: 'storm-v1',
        );

        // 1. Retry limit & exponential backoff with jitter.
        $this->assertSame(4, $job->tries);
        $this->assertSame(SendRadiusCoaJob::QUEUE_NAME, $job->queue);
        $backoff1 = $job->backoff();
        $this->assertCount(4, $backoff1);
        $this->assertGreaterThan(5, $backoff1[0]);
        $this->assertGreaterThan($backoff1[0], $backoff1[1]);
        $this->assertGreaterThan($backoff1[1], $backoff1[2]);
        $this->assertGreaterThan($backoff1[2], $backoff1[3]);

        // 2. Per-NAS rate limit storm guard defers job via release() instead of calling CoA.
        $rateKey = "radius-coa:nas:{$tenant->id}:{$nas->id}";
        RateLimiter::clear($rateKey);
        for ($i = 0; $i < $job->maxPerNasPerWindow; $i++) {
            RateLimiter::hit($rateKey, 60);
        }

        $mockCoa = Mockery::mock(RadiusCoaService::class);
        $mockCoa->shouldNotReceive('disconnectSession');

        $mockQueueJob = Mockery::mock(Job::class);
        $mockQueueJob->shouldReceive('release')->once()->withArgs(fn (int $delay): bool => $delay >= 2);
        $job->setJob($mockQueueJob);

        $circuitBreaker = Mockery::mock(NasCircuitBreaker::class);
        $circuitBreaker->shouldReceive('isOpen')->once()->with($nas->nasname)->andReturn(false);

        $job->handle($mockCoa, $circuitBreaker);

        // 3. Open circuit breaker defers job via release() instead of hammering unreachable NAS.
        RateLimiter::clear($rateKey);
        $cbOpenJob = new SendRadiusCoaJob(
            tenantId: $tenant->id,
            subscriberId: $sub->subscriber_id,
            username: $sub->username,
            action: SendRadiusCoaJob::ACTION_DISCONNECT,
            nasId: $nas->id,
            reason: 'cb_open_test',
            version: 'storm-v2',
        );
        $mockCbQueueJob = Mockery::mock(Job::class);
        $mockCbQueueJob->shouldReceive('release')->once()->withArgs(fn (int $delay): bool => $delay >= 35);
        $cbOpenJob->setJob($mockCbQueueJob);

        $openBreaker = Mockery::mock(NasCircuitBreaker::class);
        $openBreaker->shouldReceive('isOpen')->once()->with($nas->nasname)->andReturn(true);

        $cbOpenJob->handle($mockCoa, $openBreaker);
    }

    public function test_failure_redacts_secrets_and_leaves_subscriber_auth_state_intact(): void
    {
        $tenant = $this->createTenant('coa-fail');
        $nasSecret = 'TOP_SECRET_RADIUS_SHARED_KEY_999';
        $nas = $this->createNas($tenant->id, '192.0.2.104', $nasSecret);
        $sub = $this->createSubscriber($tenant->id, 'fail_safe_user');
        $this->seedRadcheck($tenant->id, $sub->subscriber_id, $sub->username, 'SSHA-Password', '{SSHA}dummyhash');
        $this->seedRadreply($tenant->id, $sub->subscriber_id, $sub->username, 'Mikrotik-Rate-Limit', '20M/20M');

        $capturedErrors = [];
        Log::shouldReceive('error')->andReturnUsing(function (string $message, array $context = []) use (&$capturedErrors): void {
            $capturedErrors[] = ['message' => $message, 'context' => $context];
        });
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $mockCoa = Mockery::mock(RadiusCoaService::class);
        $mockCoa->shouldReceive('changeBandwidth')
            ->once()
            ->andThrow(new RuntimeException("radclient timeout using secret {$nasSecret}"));
        $mockCoa->shouldReceive('recordDeadLetter')
            ->once()
            ->withArgs(function (string $subId, string $username, string $nasIp, string $action, string $reason) use ($sub, $nasSecret): bool {
                $this->assertSame($sub->subscriber_id, $subId);
                $this->assertStringNotContainsString($nasSecret, $reason);

                return true;
            });

        $circuitBreaker = Mockery::mock(NasCircuitBreaker::class);
        $circuitBreaker->shouldReceive('isOpen')->once()->andReturn(false);

        $job = new SendRadiusCoaJob(
            tenantId: $tenant->id,
            subscriberId: $sub->subscriber_id,
            username: $sub->username,
            action: SendRadiusCoaJob::ACTION_COA_RATE_CHANGE,
            nasId: $nas->id,
            rateLimit: '50M/50M',
            version: 'fail-v1',
        );

        try {
            $job->handle($mockCoa, $circuitBreaker);
            $this->fail('Expected RuntimeException to be rethrown for retry.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }

        // Assert secret was redacted from error logs.
        $encodedLogs = json_encode($capturedErrors, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($nasSecret, $encodedLogs);
        $this->assertStringContainsString('[REDACTED]', $encodedLogs);

        // Assert subscriber authentication state remained completely intact.
        PostgresTenantGuc::setSuperAdmin(true);
        $this->assertSame(
            '{SSHA}dummyhash',
            DB::table('radcheck')->where('subscriber_id', $sub->subscriber_id)->where('attribute', 'SSHA-Password')->value('value')
        );
        $this->assertSame(
            '20M/20M',
            DB::table('radreply')->where('subscriber_id', $sub->subscriber_id)->where('attribute', 'Mikrotik-Rate-Limit')->value('value')
        );
    }

    public function test_cross_tenant_subscriber_and_nas_mismatch_is_rejected_and_never_dispatches(): void
    {
        Queue::fake([SendRadiusCoaJob::class]);

        $tenantA = $this->createTenant('coa-tenant-a');
        $tenantB = $this->createTenant('coa-tenant-b');

        $nasB = $this->createNas($tenantB->id, '192.0.2.105', 'nas-b-secret');
        $subA = $this->createSubscriber($tenantA->id, 'tenant_a_sub');

        $dispatcher = app(RadiusCoaDispatcher::class);

        try {
            $dispatcher->dispatchPlanChange($subA, '50M/50M', $nasB->id, 'cross-tenant-v1');
            $this->fail('Expected InvalidArgumentException for cross-tenant NAS mismatch.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        try {
            $dispatcher->dispatchExpiryDisconnect($subA, $nasB->id, 'cross-tenant-v2');
            $this->fail('Expected InvalidArgumentException for cross-tenant NAS mismatch.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        Queue::assertNothingPushed();

        // Also verify job handle() rejects cross-tenant NAS even if queued directly.
        $mockCoa = Mockery::mock(RadiusCoaService::class);
        $mockCoa->shouldNotReceive('disconnectSession');
        $mockCoa->shouldNotReceive('changeBandwidth');
        $mockCoa->shouldNotReceive('disconnect');

        $cb = Mockery::mock(NasCircuitBreaker::class);
        $cb->shouldNotReceive('isOpen');

        $maliciousJob = new SendRadiusCoaJob(
            tenantId: $tenantA->id,
            subscriberId: $subA->subscriber_id,
            username: $subA->username,
            action: SendRadiusCoaJob::ACTION_DISCONNECT,
            nasId: $nasB->id,
            version: 'tampered-v1',
        );

        try {
            $maliciousJob->handle($mockCoa, $cb);
            $this->fail('Expected InvalidArgumentException in job handle() for cross-tenant NAS.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
    }

    private function createTenant(string $slugPrefix): Tenant
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $tenant = Tenant::create([
            'name' => 'ISP '.$slugPrefix,
            'slug' => $slugPrefix.'-'.Str::lower(Str::random(6)),
            'btrc_license_number' => 'BTRC-'.Str::upper(Str::random(6)),
            'status' => 'active',
        ]);

        $this->createdTenantIds[] = (int) $tenant->id;

        return $tenant;
    }

    private function createNas(int $tenantId, string $nasname, string $secret): Nas
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $nas = Nas::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'nasname' => $nasname,
            'shortname' => 'coa-nas-'.Str::lower(Str::random(4)),
            'type' => 'other',
            'ports' => 0,
            'secret' => $secret,
            'coa_port' => 3799,
            'description' => 'Test CoA NAS',
            'vendor' => 'mikrotik',
            'vendor_type' => 'mikrotik',
        ]);

        $this->createdNasIds[] = (int) $nas->id;

        return $nas;
    }

    private function createTariff(int $tenantId, string $name, string $rateLimit, string $priceBdt): Tariff
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $tariff = Tariff::withoutGlobalScopes()->create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'rate_limit' => $rateLimit,
            'price_bdt' => $priceBdt,
            'validity_days' => 30,
        ]);

        $this->createdTariffIds[] = (int) $tariff->tariff_id;

        return $tariff;
    }

    private function createSubscriber(int $tenantId, string $username, ?int $tariffId = null, ?Carbon $expiresAt = null): Subscriber
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $subscriber = Subscriber::withoutGlobalScopes()->create([
            'subscriber_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'tariff_id' => $tariffId,
            'username' => $username.'_'.Str::lower(Str::random(4)),
            'phone_number' => '01700000000',
            'bandwidth_profile' => '10M/10M',
            'status' => 'active',
            'expires_at' => $expiresAt ?? now()->addDays(15),
            'created_at' => now(),
        ]);

        $this->createdSubscriberIds[] = (string) $subscriber->subscriber_id;

        return $subscriber;
    }

    private function seedRadcheck(int $tenantId, string $subscriberId, string $username, string $attribute, string $value): void
    {
        PostgresTenantGuc::setSuperAdmin(true);

        DB::table('radcheck')->insert([
            'tenant_id' => $tenantId,
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'attribute' => $attribute,
            'op' => ':=',
            'value' => $value,
        ]);
    }

    private function seedRadreply(int $tenantId, string $subscriberId, string $username, string $attribute, string $value): void
    {
        PostgresTenantGuc::setSuperAdmin(true);

        DB::table('radreply')->insert([
            'tenant_id' => $tenantId,
            'subscriber_id' => $subscriberId,
            'username' => $username,
            'attribute' => $attribute,
            'op' => ':=',
            'value' => $value,
        ]);
    }
}
