<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Models\Tenant;
use App\Services\Network\RouterConfigBackupMetadataService;
use App\Services\Network\RouterReconciliationService;
use App\Services\Support\UnifiedSupportViewService;
use App\Services\Tenant\PostgresTenantGuc;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

final class Spec03ReconcileAndSupportViewTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA;

    private int $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = (int) Tenant::query()->create([
            'name' => 'SPEC03 Tenant A',
            'slug' => 'spec03-a-'.Str::random(6),
            'domain' => 'spec03-a-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;

        $this->tenantB = (int) Tenant::query()->create([
            'name' => 'SPEC03 Tenant B',
            'slug' => 'spec03-b-'.Str::random(6),
            'domain' => 'spec03-b-'.Str::random(6).'.test',
            'is_active' => true,
        ])->id;
    }

    public function test_reconciliation_detects_all_drifts_and_applies_idempotent_backoff(): void
    {
        $missingUser = 'missing_'.Str::random(6);
        $mismatchUser = 'mismatch_'.Str::random(6);
        $staleUser = 'stale_'.Str::random(6);
        $unauthUser = 'unauth_'.Str::random(6);

        DB::transaction(function () use ($missingUser, $mismatchUser, $staleUser): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                [
                    'subscriber_id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenantA,
                    'username' => $missingUser,
                    'bandwidth_profile' => '20M/20M',
                    'status' => 'active',
                    'created_at' => now(),
                ],
                [
                    'subscriber_id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenantA,
                    'username' => $mismatchUser,
                    'bandwidth_profile' => '50M/50M',
                    'status' => 'active',
                    'created_at' => now(),
                ],
                [
                    'subscriber_id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenantA,
                    'username' => $staleUser,
                    'bandwidth_profile' => '10M/10M',
                    'status' => 'suspended',
                    'created_at' => now(),
                ],
            ]);
        });

        $svc = app(RouterReconciliationService::class);
        $run1 = $svc->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: 10,
            routerUsers: [
                ['username' => $mismatchUser, 'profile' => '20M/20M'],
                ['username' => $unauthUser, 'profile' => '100M/100M'],
            ],
            activeSessions: [
                ['username' => $staleUser, 'session_id' => 'sess-stale-1'],
            ],
        );

        $this->assertSame(4, $run1['total_drifts']);
        $this->assertSame(1, $run1['counts'][RouterReconciliationService::DRIFT_MISSING_ON_ROUTER]);
        $this->assertSame(1, $run1['counts'][RouterReconciliationService::DRIFT_PROFILE_MISMATCH]);
        $this->assertSame(1, $run1['counts'][RouterReconciliationService::DRIFT_UNAUTHORIZED_PPP]);
        $this->assertSame(1, $run1['counts'][RouterReconciliationService::DRIFT_STALE_SESSION]);

        // Re-running is idempotent (same row count, increments attempt_count & bounded backoff).
        $run2 = $svc->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: 10,
            routerUsers: [
                ['username' => $mismatchUser, 'profile' => '20M/20M'],
                ['username' => $unauthUser, 'profile' => '100M/100M'],
            ],
            activeSessions: [
                ['username' => $staleUser, 'session_id' => 'sess-stale-1'],
            ],
        );
        $this->assertSame(4, $run2['total_drifts']);
        $this->assertSame(2, $run2['items'][0]['attempt_count']);
        $this->assertSame('retrying', $run2['items'][0]['status']);

        // Cross-tenant queue listing is empty for tenant B.
        $this->assertSame([], $svc->listQueue($this->tenantB));

        // Failure recording progresses to failed at MAX_ATTEMPTS.
        $qId = $run2['items'][0]['id'];
        $this->assertSame(30, RouterReconciliationService::backoffSeconds(1));
        $this->assertSame(60, RouterReconciliationService::backoffSeconds(2));
        $this->assertSame(3600, RouterReconciliationService::backoffSeconds(20));

        $svc->recordFailure($this->tenantA, $qId, 'timeout 3');
        $svc->recordFailure($this->tenantA, $qId, 'timeout 4');
        $final = $svc->recordFailure($this->tenantA, $qId, 'timeout 5');
        $this->assertSame('failed', $final['status']);
        $this->assertSame(5, $final['attempt_count']);
    }

    public function test_config_backup_metadata_validates_checksum_and_is_idempotent_and_isolated(): void
    {
        $svc = app(RouterConfigBackupMetadataService::class);
        $checksum = hash('sha256', 'synthetic-router-export');

        $first = $svc->record($this->tenantA, 10, $checksum, 4096, 's3://backups/t1/nas10.rsc.enc');
        $this->assertFalse($first['idempotent_replay']);
        $this->assertSame($checksum, $first['checksum_sha256']);
        $this->assertSame(4096, $first['byte_size']);

        $replay = $svc->record($this->tenantA, 10, $checksum, 4096, 's3://backups/t1/nas10.rsc.enc');
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame($first['id'], $replay['id']);

        // Tenant B cannot see tenant A's backup metadata.
        $this->assertSame([], $svc->listBackups($this->tenantB));

        $this->expectException(InvalidArgumentException::class);
        $svc->record($this->tenantA, 10, 'not-a-sha256', 100, 's3://backups/bad.enc');
    }

    public function test_unified_support_view_joins_session_billing_and_drift_and_isolates_tenants(): void
    {
        $username = 'support_u_'.Str::random(6);
        $subId = (string) Str::uuid();

        DB::transaction(function () use ($subId, $username): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $this->tenantA,
                'username' => $username,
                'bandwidth_profile' => '30M/30M',
                'status' => 'expired',
                'created_at' => now(),
            ]);
            DB::table('invoices')->insert([
                'invoice_id' => (string) Str::uuid(),
                'subscriber_id' => $subId,
                'tenant_id' => $this->tenantA,
                'amount_bdt' => '1250.75',
                'subtotal_bdt' => '1250.75',
                'vat_rate_percent' => '0.00',
                'vat_amount_bdt' => '0.00',
                'total_bdt' => '1250.75',
                'paid_amount_bdt' => '250.25',
                'status' => 'partial',
                'due_date' => Carbon::now()->subDays(5),
                'created_at' => Carbon::now()->subDays(10),
            ]);
            DB::table('radacct')->insert([
                'tenant_id' => $this->tenantA,
                'subscriber_id' => $subId,
                'username' => $username,
                'nasipaddress' => '192.0.2.50',
                'acctsessionid' => 'sess-live-1',
                'acctuniqueid' => 'uniq-live-1',
                'acctstarttime' => now()->subMinutes(15),
                'acctinputoctets' => 1024,
                'acctoutputoctets' => 2048,
            ]);
        });

        app(RouterReconciliationService::class)->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: 10,
            routerUsers: [],
            activeSessions: [['username' => $username, 'session_id' => 'sess-live-1']],
        );

        $view = app(UnifiedSupportViewService::class)->getSubscriberView($this->tenantA, $username);
        $this->assertSame($this->tenantA, $view['tenant_id']);
        $this->assertSame($username, $view['subscriber']['username']);
        $this->assertNull($view['onu_optical']);
        $this->assertCount(1, $view['active_sessions']);
        $this->assertSame('sess-live-1', $view['active_sessions'][0]['session_id']);
        $this->assertSame('1000.50', $view['billing']['unpaid_balance_bdt']);
        $this->assertTrue($view['billing']['in_walled_garden']);
        $this->assertCount(1, $view['open_drift_items']);
        $this->assertSame('stale_session', $view['open_drift_items'][0]['drift_type']);

        // Cross-tenant lookup must fail closed.
        $this->expectException(ModelNotFoundException::class);
        app(UnifiedSupportViewService::class)->getSubscriberView($this->tenantB, $username);
    }

    public function test_hardening_numeric_usernames_empty_snapshot_resolution_and_rbac(): void
    {
        // [17.4] Numeric username '10001' must remain a strict string in maps and payloads.
        DB::transaction(function (): void {
            PostgresTenantGuc::set($this->tenantA);
            DB::table('subscribers')->insert([
                'subscriber_id' => (string) Str::uuid(),
                'tenant_id' => $this->tenantA,
                'username' => '10001',
                'bandwidth_profile' => '20M/20M',
                'status' => 'active',
                'created_at' => now(),
            ]);
        });

        $svc = app(RouterReconciliationService::class);
        // [17.1] Empty router_users snapshot [] is valid and detects missing_on_router.
        $emptyRun = $svc->reconcileSnapshot($this->tenantA, 20, []);
        $this->assertSame(1, $emptyRun['total_drifts']);
        $this->assertSame('10001', $emptyRun['items'][0]['username']);
        $this->assertSame(RouterReconciliationService::DRIFT_MISSING_ON_ROUTER, $emptyRun['items'][0]['drift_type']);

        // [17.5] Follow-up clean snapshot resolves the previously open drift row.
        $cleanRun = $svc->reconcileSnapshot($this->tenantA, 20, [
            ['username' => '10001', 'profile' => '20M/20M'],
        ]);
        $this->assertSame(0, $cleanRun['total_drifts']);
        $this->assertSame([], $svc->listQueue($this->tenantA, 'pending'));
        $resolved = $svc->listQueue($this->tenantA, 'resolved');
        $this->assertCount(1, $resolved);
        $this->assertSame('10001', $resolved[0]['username']);

        // [17.7 & 17.8] Verify tightened least-privilege RBAC middleware.
        $routes = collect(app('router')->getRoutes()->getRoutes());
        $backupListRoute = $routes->first(
            static fn ($r): bool => str_ends_with($r->uri(), 'router-backups') && in_array('GET', $r->methods(), true)
        );
        $this->assertNotNull($backupListRoute);
        $this->assertContains('permission:nas.view', $backupListRoute->gatherMiddleware());
        $this->assertNotContains('permission:subscribers.view', $backupListRoute->gatherMiddleware());

        $supportRoute = $routes->first(
            static fn ($r): bool => str_ends_with($r->uri(), 'support/subscribers/{username}')
        );
        $this->assertNotNull($supportRoute);
        $this->assertContains('permission:subscribers.view', $supportRoute->gatherMiddleware());
        $this->assertContains('permission:radius.view_sessions', $supportRoute->gatherMiddleware());
    }
}
