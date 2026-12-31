<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Services\Network\RouterReconciliationService;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Spec06RouterReconciliationNasScopingTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA = 9961;

    private int $tenantB = 9962;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tenants')->insertOrIgnore([
            [
                'id' => $this->tenantA,
                'name' => 'SPEC06 Reconcile Tenant A',
                'slug' => 'spec06-rec-a-9961',
                'type' => 'reseller',
                'status' => 'active',
            ],
            [
                'id' => $this->tenantB,
                'name' => 'SPEC06 Reconcile Tenant B',
                'slug' => 'spec06-rec-b-9962',
                'type' => 'reseller',
                'status' => 'active',
            ],
        ]);
    }

    public function test_multi_nas_isolation_does_not_flag_other_nas_subscribers_as_missing_or_drifted(): void
    {
        $nas1Id = $this->createNas($this->tenantA, 'nas1');
        $nas2Id = $this->createNas($this->tenantA, 'nas2');

        $this->createSubscriber($this->tenantA, 'user_nas1', $nas1Id, 'active', '20M/20M');
        $this->createSubscriber($this->tenantA, 'user_nas2', $nas2Id, 'active', '50M/50M');

        $svc = app(RouterReconciliationService::class);

        // Reconciling NAS 1 with an empty router snapshot flags only user_nas1.
        $nas1Run = $svc->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: $nas1Id,
            routerUsers: [],
        );

        $nas1Usernames = array_column($nas1Run['items'], 'username');
        $this->assertSame(['user_nas1'], $nas1Usernames);
        $this->assertSame(1, $nas1Run['total_drifts']);
        $this->assertSame(1, $nas1Run['counts'][RouterReconciliationService::DRIFT_MISSING_ON_ROUTER]);

        // Reconciling NAS 1 with user_nas1 present produces zero drifts even though user_nas2 is absent.
        $nas1Clean = $svc->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: $nas1Id,
            routerUsers: [
                ['username' => 'user_nas1', 'profile' => '20M/20M'],
            ],
        );
        $this->assertSame(0, $nas1Clean['total_drifts']);

        // Reconciling NAS 2 with an empty router snapshot flags only user_nas2.
        $nas2Run = $svc->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: $nas2Id,
            routerUsers: [],
        );
        $nas2Usernames = array_column($nas2Run['items'], 'username');
        $this->assertSame(['user_nas2'], $nas2Usernames);
        $this->assertSame(1, $nas2Run['total_drifts']);
    }

    public function test_legacy_unassigned_subscribers_follow_include_unassigned_flag(): void
    {
        $nas1Id = $this->createNas($this->tenantA, 'nas1');
        $nas2Id = $this->createNas($this->tenantA, 'nas2');

        $this->createSubscriber($this->tenantA, 'user_nas1', $nas1Id, 'active', '20M/20M');
        $this->createSubscriber($this->tenantA, 'user_nas2', $nas2Id, 'active', '50M/50M');
        $this->createSubscriber($this->tenantA, 'user_legacy', null, 'active', '10M/10M');

        $svc = app(RouterReconciliationService::class);

        // Default (includeUnassigned: true) includes user_nas1 and legacy user_legacy, excludes user_nas2.
        $defaultRun = $svc->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: $nas1Id,
            routerUsers: [],
        );
        $defaultUsernames = array_column($defaultRun['items'], 'username');
        sort($defaultUsernames);
        $this->assertSame(['user_legacy', 'user_nas1'], $defaultUsernames);
        $this->assertSame(2, $defaultRun['total_drifts']);

        // Strict mode (includeUnassigned: false) evaluates ONLY user_nas1.
        $strictRun = $svc->reconcileSnapshot(
            tenantId: $this->tenantA,
            nasId: $nas1Id,
            routerUsers: [],
            includeUnassigned: false,
        );
        $strictUsernames = array_column($strictRun['items'], 'username');
        $this->assertSame(['user_nas1'], $strictUsernames);
        $this->assertSame(1, $strictRun['total_drifts']);
    }

    public function test_cross_tenant_isolation_under_force_rls(): void
    {
        $sharedNasId = $this->createNas($this->tenantA, 'shared_nas');

        $this->createSubscriber($this->tenantA, 'shared_user', $sharedNasId, 'active', '20M/20M');
        $subBShared = $this->createSubscriber($this->tenantB, 'shared_user', $sharedNasId, 'active', '100M/100M');
        $subBOnly = $this->createSubscriber($this->tenantB, 'tenant_b_only', $sharedNasId, 'active', '30M/30M');
        $subBLegacy = $this->createSubscriber($this->tenantB, 'tenant_b_legacy', null, 'active', '15M/15M');

        $svc = app(RouterReconciliationService::class);
        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantA);
        try {
            // Tenant A's shared_user matches 20M/20M; Tenant B's 100M/100M row and extra rows must be invisible.
            $runDefault = $svc->reconcileSnapshot(
                tenantId: $this->tenantA,
                nasId: $sharedNasId,
                routerUsers: [
                    ['username' => 'shared_user', 'profile' => '20M/20M'],
                ],
                includeUnassigned: true,
            );
            $this->assertSame(0, $runDefault['total_drifts']);
            $this->assertSame($this->tenantA, $ctx->getTenantId());

            $runStrict = $svc->reconcileSnapshot(
                tenantId: $this->tenantA,
                nasId: $sharedNasId,
                routerUsers: [
                    ['username' => 'shared_user', 'profile' => '20M/20M'],
                ],
                includeUnassigned: false,
            );
            $this->assertSame(0, $runStrict['total_drifts']);
            $this->assertSame($this->tenantA, $ctx->getTenantId());

            // Tenant B's reconciliation queue stays empty.
            $this->assertSame([], $svc->listQueue($this->tenantB));

            // Fail-closed under PostgreSQL FORCE RLS for direct queries.
            PostgresTenantGuc::set($this->tenantA);
            $this->assertSame(
                0,
                DB::table('subscribers')
                    ->whereIn('subscriber_id', [$subBShared, $subBOnly, $subBLegacy])
                    ->count()
            );
        } finally {
            $ctx->reset();
        }
    }

    private function createNas(int $tenantId, string $label): int
    {
        $id = null;
        DB::transaction(function () use ($tenantId, $label, &$id): void {
            PostgresTenantGuc::set($tenantId);
            $id = (int) DB::table('nas')->insertGetId([
                'nasname' => '10.251.'.random_int(1, 250).'.'.random_int(1, 250),
                'shortname' => substr($label.'_'.Str::random(4), 0, 20),
                'type' => 'mikrotik',
                'ports' => 1812,
                'secret' => 'test-secret-'.Str::random(8),
                'tenant_id' => $tenantId,
            ]);
        });

        return (int) $id;
    }

    private function createSubscriber(
        int $tenantId,
        string $username,
        ?int $nasId,
        string $status,
        string $bandwidthProfile,
    ): string {
        $subId = (string) Str::uuid();
        DB::transaction(function () use ($tenantId, $username, $nasId, $status, $bandwidthProfile, $subId): void {
            PostgresTenantGuc::set($tenantId);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $tenantId,
                'username' => $username,
                'bandwidth_profile' => $bandwidthProfile,
                'status' => $status,
                'nas_id' => $nasId,
                'created_at' => now(),
            ]);
        });

        return $subId;
    }
}
