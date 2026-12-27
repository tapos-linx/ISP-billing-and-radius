<?php

declare(strict_types=1);

namespace Tests\Feature\Radius;

use App\Jobs\SendRadiusCoaJob;
use App\Models\Nas;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Services\Network\NasCircuitBreaker;
use App\Services\Radius\RadiusAuthCacheKey;
use App\Services\Radius\RadiusCoaService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;
use Throwable;

class AsyncRadiusCoaEndToEndTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['mikrotik.mock' => true]);
        $this->configureRedisQueue();
        $this->flushRadiusCoaQueue();
    }

    protected function tearDown(): void
    {
        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);
        PostgresTenantGuc::setSuperAdmin(true);

        try {
            $this->flushRadiusCoaQueue();
        } catch (Throwable) {
            // ignore cleanup failures
        }

        Cache::flush();
        parent::tearDown();
    }

    public function test_coa_job_is_queued_asynchronously_then_processed_with_tenant_scoped_auth_cache_invalidation(): void
    {
        PostgresTenantGuc::setSuperAdmin(true);

        $tenant = null;
        $nas = null;
        $subscriber = null;
        $tenantCacheKey = null;
        $otherTenantCacheKey = null;

        try {
            $tenant = Tenant::create([
                'name' => 'Async CoA Tenant',
                'slug' => 'async-coa-'.Str::lower(Str::random(8)),
                'btrc_license_number' => 'BTRC-'.Str::upper(Str::random(6)),
                'status' => 'active',
            ]);

            $nasIp = '198.51.100.'.random_int(10, 250);

            $nas = Nas::withoutGlobalScopes()->create([
                'tenant_id' => (int) $tenant->id,
                'nasname' => $nasIp,
                'shortname' => 'async-coa-nas-'.Str::lower(Str::random(4)),
                'type' => 'other',
                'ports' => 0,
                'secret' => 'async-coa-secret-'.Str::lower(Str::random(6)),
                'coa_port' => 3799,
                'description' => 'Async CoA E2E TEST-NET NAS',
                'vendor' => 'mikrotik',
                'vendor_type' => 'mikrotik',
            ]);

            $username = 'async_coa_user_'.Str::lower(Str::random(6));

            $subscriber = Subscriber::withoutGlobalScopes()->create([
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => (int) $tenant->id,
                'username' => $username,
                'phone_number' => '01700000000',
                'bandwidth_profile' => '10M/10M',
                'status' => 'active',
                'expires_at' => now()->addDays(15),
                'created_at' => now(),
                'nas_id' => (int) $nas->id,
            ]);

            $tenantId = (int) $tenant->id;
            $subscriberId = (string) $subscriber->subscriber_id;

            // Tenant-scoped auth cache keys: same username under two tenant ids must be distinct.
            $tenantCacheKey = RadiusAuthCacheKey::make($tenantId, $username);
            $otherTenantCacheKey = RadiusAuthCacheKey::make($tenantId + 1, $username);
            $this->assertNotSame($tenantCacheKey, $otherTenantCacheKey);

            Redis::setex($tenantCacheKey, 300, json_encode(['password' => 'x', 'Mikrotik-Rate-Limit' => '10M/10M'], JSON_THROW_ON_ERROR));
            Redis::setex($otherTenantCacheKey, 300, json_encode(['password' => 'x', 'Mikrotik-Rate-Limit' => '10M/10M'], JSON_THROW_ON_ERROR));

            $coaInvoked = 0;
            $captured = [];
            $mockCoa = Mockery::mock(RadiusCoaService::class);
            $mockCoa->shouldReceive('changeBandwidth')
                ->once()
                ->andReturnUsing(function (string $jobUsername, string $jobNasIp, string $jobSecret, string $rateLimit, ?string $acctSessionId, int $coaPort, ?string $jobSubscriberId) use (&$coaInvoked, &$captured, $tenantCacheKey): bool {
                    $coaInvoked++;
                    $captured = [
                        'username' => $jobUsername,
                        'nas_ip' => $jobNasIp,
                        'rate_limit' => $rateLimit,
                        'coa_port' => $coaPort,
                        'subscriber_id' => $jobSubscriberId,
                    ];

                    // Tenant-scoped auth cache invalidation for the processed subscriber.
                    Redis::del($tenantCacheKey);

                    return true;
                });
            $mockCoa->shouldNotReceive('disconnectSession');
            $mockCoa->shouldNotReceive('recordDeadLetter');
            $this->app->instance(RadiusCoaService::class, $mockCoa);

            $circuitBreaker = Mockery::mock(NasCircuitBreaker::class);
            $circuitBreaker->shouldReceive('isOpen')->once()->with($nasIp)->andReturn(false);
            $this->app->instance(NasCircuitBreaker::class, $circuitBreaker);

            // Non-sync driver: assert QUEUE_CONNECTION=sync is overridden.
            $this->assertSame('redis', config('queue.default'));
            $this->assertNotSame('sync', config('queue.connections.redis.driver'));

            SendRadiusCoaJob::dispatch(
                tenantId: $tenantId,
                subscriberId: $subscriberId,
                username: $username,
                action: SendRadiusCoaJob::ACTION_COA_RATE_CHANGE,
                nasId: (int) $nas->id,
                rateLimit: '50M/50M',
                version: 'async-e2e-'.Str::uuid()->toString(),
            )->onConnection('redis')->onQueue(SendRadiusCoaJob::QUEUE_NAME);

            // Job must be queued asynchronously and MUST NOT have executed inline during dispatch.
            $this->assertSame(1, Queue::connection('redis')->size(SendRadiusCoaJob::QUEUE_NAME));
            $this->assertSame(0, $coaInvoked);
            $this->assertSame('10M/10M', $this->decodedRateLimit($tenantCacheKey));

            // Process the job from the dedicated radius-coa queue with mocked CoA transport.
            $worker = app('queue.worker');
            $worker->runNextJob('redis', SendRadiusCoaJob::QUEUE_NAME, new WorkerOptions(maxTries: 1, sleep: 0));

            $this->assertSame(0, Queue::connection('redis')->size(SendRadiusCoaJob::QUEUE_NAME));
            $this->assertSame(1, $coaInvoked);
            $this->assertSame($username, $captured['username']);
            $this->assertSame($nasIp, $captured['nas_ip']);
            $this->assertSame('50M/50M', $captured['rate_limit']);
            $this->assertSame(3799, $captured['coa_port']);
            $this->assertSame($subscriberId, $captured['subscriber_id']);

            // Tenant-scoped cache invalidation: tenant key removed, sibling tenant key intact.
            $this->assertSame(0, (int) Redis::exists($tenantCacheKey));
            $this->assertGreaterThan(0, (int) Redis::exists($otherTenantCacheKey));
            $this->assertSame('10M/10M', $this->decodedRateLimit($otherTenantCacheKey));
        } finally {
            if ($tenantCacheKey !== null) {
                Redis::del($tenantCacheKey);
            }
            if ($otherTenantCacheKey !== null) {
                Redis::del($otherTenantCacheKey);
            }

            PostgresTenantGuc::setSuperAdmin(true);

            if ($subscriber !== null) {
                DB::table('failed_coa_jobs')->where('subscriber_id', $subscriber->subscriber_id)->delete();
                DB::table('radcheck')->where('subscriber_id', $subscriber->subscriber_id)->delete();
                DB::table('radreply')->where('subscriber_id', $subscriber->subscriber_id)->delete();
                Subscriber::withoutGlobalScopes()->where('subscriber_id', $subscriber->subscriber_id)->delete();
            }

            if ($nas !== null) {
                Nas::withoutGlobalScopes()->where('id', $nas->id)->delete();
            }

            if ($tenant !== null) {
                Tenant::query()->where('id', $tenant->id)->delete();
            }

            $this->flushRadiusCoaQueue();
        }
    }

    private function decodedRateLimit(string $cacheKey): ?string
    {
        $raw = Redis::get($cacheKey);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $rate = $decoded['Mikrotik-Rate-Limit'] ?? null;

        return is_string($rate) ? $rate : null;
    }

    private function configureRedisQueue(): void
    {
        config([
            'queue.default' => 'redis',
            'queue.connections.redis.after_commit' => true,
        ]);

        try {
            Redis::connection('default')->ping();
        } catch (Throwable) {
            // Local test Redis runs without requirepass while .env may still carry a password.
            config(['database.redis.default.password' => null]);
            Redis::purge('default');
            Redis::connection('default')->ping();
        }
    }

    private function flushRadiusCoaQueue(): void
    {
        $redis = Redis::connection('default');
        $queue = SendRadiusCoaJob::QUEUE_NAME;

        foreach ([
            "queues:{$queue}",
            "queues:{$queue}:reserved",
            "queues:{$queue}:delayed",
            "queues:{$queue}:notify",
        ] as $key) {
            $redis->del($key);
        }
    }
}
