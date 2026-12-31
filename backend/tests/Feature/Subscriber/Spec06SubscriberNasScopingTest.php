<?php

declare(strict_types=1);

namespace Tests\Feature\Subscriber;

use App\Models\Subscriber;
use App\Services\Tenant\PostgresTenantGuc;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class Spec06SubscriberNasScopingTest extends TestCase
{
    use DatabaseTransactions;

    private int $tenantA = 9951;

    private int $tenantB = 9952;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('tenants')->insertOrIgnore([
            [
                'id' => $this->tenantA,
                'name' => 'SPEC06 NAS Tenant A',
                'slug' => 'spec06-nas-a-9951',
                'type' => 'reseller',
                'status' => 'active',
            ],
            [
                'id' => $this->tenantB,
                'name' => 'SPEC06 NAS Tenant B',
                'slug' => 'spec06-nas-b-9952',
                'type' => 'reseller',
                'status' => 'active',
            ],
        ]);
    }

    public function test_subscribers_nas_id_column_is_nullable_and_composite_index_exists(): void
    {
        $this->assertTrue(Schema::hasColumn('subscribers', 'nas_id'));

        if (DB::getDriverName() === 'pgsql') {
            $col = DB::selectOne(
                "SELECT data_type, is_nullable
                 FROM information_schema.columns
                 WHERE table_schema = 'public'
                   AND table_name = 'subscribers'
                   AND column_name = 'nas_id'"
            );
            $this->assertNotNull($col);
            $this->assertSame('bigint', (string) $col->data_type);
            $this->assertSame('YES', (string) $col->is_nullable);

            $idx = DB::selectOne(
                "SELECT indexdef
                 FROM pg_indexes
                 WHERE schemaname = 'public'
                   AND tablename = 'subscribers'
                   AND indexname = 'idx_subscribers_tenant_nas_status'"
            );
            $this->assertNotNull($idx);
            $this->assertStringContainsString('(tenant_id, nas_id, status)', (string) $idx->indexdef);
        } else {
            $hasIndex = collect(Schema::getIndexes('subscribers'))
                ->contains(static fn (array $index): bool => ($index['name'] ?? '') === 'idx_subscribers_tenant_nas_status');
            $this->assertTrue($hasIndex);
        }
    }

    public function test_for_nas_scope_filters_strictly_and_supports_include_unassigned(): void
    {
        $nas1Id = $this->createNas($this->tenantA, 'nas1');
        $nas2Id = $this->createNas($this->tenantA, 'nas2');

        $subNas1 = $this->createSubscriber($this->tenantA, $nas1Id, 'active');
        $subNas2 = $this->createSubscriber($this->tenantA, $nas2Id, 'active');
        $subNull = $this->createSubscriber($this->tenantA, null, 'active');

        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantA);
        try {
            PostgresTenantGuc::set($this->tenantA);

            $strictIds = Subscriber::query()
                ->forNas($nas1Id)
                ->pluck('subscriber_id')
                ->all();
            $this->assertContains($subNas1, $strictIds);
            $this->assertNotContains($subNas2, $strictIds);
            $this->assertNotContains($subNull, $strictIds);

            $withUnassignedIds = Subscriber::query()
                ->forNas($nas1Id, includeUnassigned: true)
                ->pluck('subscriber_id')
                ->all();
            $this->assertContains($subNas1, $withUnassignedIds);
            $this->assertContains($subNull, $withUnassignedIds);
            $this->assertNotContains($subNas2, $withUnassignedIds);

            $loaded = Subscriber::query()->where('subscriber_id', $subNas1)->first();
            $this->assertNotNull($loaded);
            $this->assertSame($nas1Id, $loaded->nas_id);
        } finally {
            $ctx->reset();
        }
    }

    public function test_for_nas_scope_enforces_cross_tenant_isolation_under_force_rls(): void
    {
        $sharedNasId = $this->createNas($this->tenantA, 'shared_nas');

        $subA = $this->createSubscriber($this->tenantA, $sharedNasId, 'active');
        $subB = $this->createSubscriber($this->tenantB, $sharedNasId, 'active');
        $subBNull = $this->createSubscriber($this->tenantB, null, 'active');

        $ctx = app(TenantContext::class);
        $ctx->setTenantId($this->tenantA);
        try {
            PostgresTenantGuc::set($this->tenantA);

            $strictIds = Subscriber::query()
                ->forNas($sharedNasId)
                ->pluck('subscriber_id')
                ->all();
            $this->assertContains($subA, $strictIds);
            $this->assertNotContains($subB, $strictIds);

            $withUnassignedIds = Subscriber::query()
                ->forNas($sharedNasId, includeUnassigned: true)
                ->pluck('subscriber_id')
                ->all();
            $this->assertContains($subA, $withUnassignedIds);
            $this->assertNotContains($subB, $withUnassignedIds);
            $this->assertNotContains($subBNull, $withUnassignedIds);

            // Fail-closed under raw query builder as well (PostgreSQL FORCE RLS).
            $this->assertSame(0, DB::table('subscribers')->where('subscriber_id', $subB)->count());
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
                'nasname' => '10.250.'.random_int(1, 250).'.'.random_int(1, 250),
                'shortname' => substr($label.'_'.Str::random(4), 0, 20),
                'type' => 'mikrotik',
                'ports' => 1812,
                'secret' => 'test-secret-'.Str::random(8),
                'tenant_id' => $tenantId,
            ]);
        });

        return (int) $id;
    }

    private function createSubscriber(int $tenantId, ?int $nasId, string $status): string
    {
        $subId = (string) Str::uuid();
        DB::transaction(function () use ($tenantId, $nasId, $status, $subId): void {
            PostgresTenantGuc::set($tenantId);
            DB::table('subscribers')->insert([
                'subscriber_id' => $subId,
                'tenant_id' => $tenantId,
                'username' => 'nas_scope_'.Str::random(8),
                'bandwidth_profile' => '20M/20M',
                'status' => $status,
                'nas_id' => $nasId,
                'created_at' => now(),
            ]);
        });

        return $subId;
    }
}
