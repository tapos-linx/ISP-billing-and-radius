<?php

declare(strict_types=1);

namespace Tests\Feature\Network;

use App\Models\FiberPath;
use App\Models\Olt;
use App\Models\Pop;
use App\Models\Splitter;
use App\Models\Subscriber;
use App\Models\User;
use App\Services\Rbac\RbacService;
use App\Services\Tenant\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class NetworkMappingSchemaAndRlsTest extends TestCase
{
    private const RLS_TABLES = [
        'pops',
        'olts',
        'splitters',
        'fiber_paths',
    ];

    private const RLS_ROLE = 'isp_network_map_rls_verify_role';

    /** @var array<string, list<int|string>> */
    private array $createdIds = [
        'pops' => [],
        'olts' => [],
        'splitters' => [],
        'fiber_paths' => [],
        'subscribers' => [],
    ];

    private function runMigration(): void
    {
        $migration = require database_path('migrations/2026_12_26_000006_create_network_mapping_schema.php');
        $migration->up();
    }

    protected function tearDown(): void
    {
        Auth::logout();

        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
        }

        if ($this->createdIds['subscribers'] !== []) {
            DB::table('subscribers')->whereIn('subscriber_id', $this->createdIds['subscribers'])->delete();
            $this->createdIds['subscribers'] = [];
        }

        foreach (['fiber_paths', 'splitters', 'olts', 'pops'] as $table) {
            if ($this->createdIds[$table] !== []) {
                DB::table($table)->whereIn('id', $this->createdIds[$table])->delete();
                $this->createdIds[$table] = [];
            }
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('app.is_super_admin', 'false', false)");
        }

        $tenantContext->setSuperAdmin(false);

        parent::tearDown();
    }

    public function test_network_mapping_schema_precision_indexes_and_rls_policies(): void
    {
        $this->runMigration();

        $this->assertTrue(Schema::hasColumns('pops', [
            'id', 'pop_id', 'tenant_id', 'code', 'name', 'zone_id', 'address',
            'latitude', 'longitude', 'status', 'notes', 'metadata', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('olts', [
            'id', 'olt_id', 'tenant_id', 'pop_id', 'name', 'vendor', 'ip_address',
            'latitude', 'longitude', 'total_pon_ports', 'status',
        ]));

        $this->assertTrue(Schema::hasColumns('splitters', [
            'id', 'splitter_id', 'tenant_id', 'olt_record_id', 'pon_port', 'distribution_box_id',
            'code', 'name', 'split_ratio', 'total_ports', 'used_ports',
            'latitude', 'longitude', 'status', 'metadata', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('fiber_paths', [
            'id', 'fiber_path_id', 'tenant_id', 'code', 'name', 'path_type',
            'source_type', 'source_id', 'target_type', 'target_id',
            'geometry', 'length_meters', 'fiber_cores', 'status', 'metadata', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('subscribers', [
            'subscriber_id', 'tenant_id', 'olt_record_id', 'splitter_id', 'latitude', 'longitude',
        ]));

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL-specific precision/RLS assertions require pgsql.');
        }

        // Exact decimal(10,7) precision (no imprecise floats)
        foreach (['pops', 'olts', 'splitters', 'subscribers'] as $table) {
            foreach (['latitude', 'longitude'] as $col) {
                $meta = DB::selectOne(
                    'SELECT data_type, numeric_precision, numeric_scale FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND column_name = ?',
                    ['public', $table, $col]
                );
                $this->assertNotNull($meta, "Missing column {$table}.{$col}");
                $this->assertSame('numeric', $meta->data_type, "{$table}.{$col} must be exact numeric");
                $this->assertSame(10, (int) $meta->numeric_precision, "{$table}.{$col} precision must be 10");
                $this->assertSame(7, (int) $meta->numeric_scale, "{$table}.{$col} scale must be 7");
            }
        }

        // Verify Citus-safe tenant_id-scoped indexes
        $expectedIndexes = [
            'pops' => ['pops_tenant_code_unique', 'pops_tenant_pop_id_unique', 'pops_tenant_status_index', 'pops_tenant_zone_index', 'pops_tenant_coords_index'],
            'olts' => ['olts_tenant_pop_id_index', 'olts_tenant_status_index', 'olts_tenant_coords_index'],
            'splitters' => ['splitters_tenant_code_unique', 'splitters_tenant_splitter_id_unique', 'splitters_tenant_olt_pon_index', 'splitters_tenant_box_index', 'splitters_tenant_status_index', 'splitters_tenant_coords_index'],
            'fiber_paths' => ['fiber_paths_tenant_code_unique', 'fiber_paths_tenant_path_id_unique', 'fiber_paths_tenant_type_status_index', 'fiber_paths_tenant_source_index', 'fiber_paths_tenant_target_index'],
            'subscribers' => ['subscribers_tenant_olt_record_id_index', 'subscribers_tenant_splitter_id_index', 'subscribers_tenant_coords_index'],
        ];

        foreach ($expectedIndexes as $table => $indexNames) {
            $rows = DB::select('SELECT indexname FROM pg_indexes WHERE tablename = ?', [$table]);
            $actual = array_map(static fn (object $r): string => (string) $r->indexname, $rows);
            foreach ($indexNames as $name) {
                $this->assertContains($name, $actual, "Missing index {$name} on {$table}");
            }
        }

        // Verify ENABLE + FORCE ROW LEVEL SECURITY and fail-closed tenant_rls policy
        foreach (self::RLS_TABLES as $table) {
            $rls = DB::selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?', [$table]);
            $this->assertNotNull($rls, "Missing pg_class row for {$table}");
            $this->assertTrue((bool) $rls->relrowsecurity, "RLS must be enabled on {$table}");
            $this->assertTrue((bool) $rls->relforcerowsecurity, "FORCE RLS must be enabled on {$table}");

            $policy = DB::selectOne(
                'SELECT policyname, cmd, qual, with_check FROM pg_policies WHERE tablename = ? AND policyname = ?',
                [$table, 'tenant_rls']
            );
            $this->assertNotNull($policy, "Missing tenant_rls policy on {$table}");
            $this->assertSame('ALL', $policy->cmd);
            $this->assertStringContainsString("current_setting('app.current_tenant_id'", (string) $policy->qual);
            $this->assertStringContainsString("current_setting('app.current_tenant_id'", (string) $policy->with_check);
        }
    }

    public function test_topology_relations_coordinate_precision_and_geometry_validation(): void
    {
        $this->runMigration();

        $tenantId = 900511;
        $otherTenantId = 900512;

        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");
        }

        $pop = Pop::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'POP-DHK-'.Str::random(6),
            'name' => 'Dhaka Central POP',
            'latitude' => '23.8103314',
            'longitude' => '90.4125181',
            'status' => 'active',
        ]);
        $this->createdIds['pops'][] = $pop->id;

        $olt = Olt::query()->create([
            'olt_id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'pop_id' => $pop->id,
            'name' => 'OLT-GULSHAN-01',
            'vendor' => 'ZTE',
            'ip_address' => '10.50.0.10',
            'latitude' => '23.7924961',
            'longitude' => '90.4078058',
            'total_pon_ports' => 16,
            'status' => 'online',
        ]);
        $this->createdIds['olts'][] = $olt->id;

        $splitter = Splitter::query()->create([
            'tenant_id' => $tenantId,
            'olt_record_id' => $olt->id,
            'pon_port' => '0/1/3',
            'code' => 'SPL-'.Str::random(6),
            'name' => 'Gulshan-2 Splitter A',
            'split_ratio' => '1:8',
            'total_ports' => 8,
            'used_ports' => 1,
            'latitude' => '23.7941234',
            'longitude' => '90.4145678',
            'status' => 'active',
        ]);
        $this->createdIds['splitters'][] = $splitter->id;

        $subscriberId = (string) Str::uuid();
        $subscriber = Subscriber::query()->create([
            'subscriber_id' => $subscriberId,
            'tenant_id' => $tenantId,
            'username' => 'geo_'.Str::lower(Str::random(8)),
            'mac_address' => 'AA:BB:CC:'.sprintf('%02X:%02X:%02X', random_int(0, 255), random_int(0, 255), random_int(0, 255)),
            'vlan_id' => 100,
            'bandwidth_profile' => '50M',
            'status' => 'active',
            'olt_record_id' => $olt->id,
            'splitter_id' => $splitter->id,
            'latitude' => '23.7949876',
            'longitude' => '90.4154321',
        ]);
        $this->createdIds['subscribers'][] = $subscriberId;

        $path = FiberPath::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'FP-'.Str::random(6),
            'name' => 'POP to OLT Feeder',
            'path_type' => 'feeder',
            'source_type' => 'pop',
            'source_id' => $pop->id,
            'target_type' => 'olt',
            'target_id' => $olt->id,
            'geometry' => [
                'type' => 'LineString',
                'coordinates' => [
                    [90.4125181, 23.8103314],
                    [90.4078058, 23.7924961],
                ],
            ],
            'length_meters' => '2150.75',
            'fiber_cores' => 24,
            'status' => 'active',
        ]);
        $this->createdIds['fiber_paths'][] = $path->id;

        // Reload and assert exact decimal(10,7) string casts (no float loss)
        $popFresh = Pop::query()->findOrFail($pop->id);
        $this->assertSame('23.8103314', $popFresh->latitude);
        $this->assertSame('90.4125181', $popFresh->longitude);

        $subFresh = Subscriber::query()->where('subscriber_id', $subscriberId)->firstOrFail();
        $this->assertSame('23.7949876', $subFresh->latitude);
        $this->assertSame('90.4154321', $subFresh->longitude);

        // Forward topology: pop -> olts -> splitters -> subscribers
        $this->assertSame([$olt->id], $popFresh->olts()->pluck('id')->all());
        $this->assertSame([$splitter->id], $olt->splitters()->pluck('id')->all());
        $this->assertSame([$subscriberId], $splitter->subscribers()->pluck('subscriber_id')->all());

        // Reverse topology: subscriber -> splitter -> olt -> pop
        $this->assertSame($splitter->id, $subFresh->splitter?->id);
        $this->assertSame($olt->id, $subFresh->olt?->id);
        $this->assertSame($olt->id, $subFresh->splitter?->olt?->id);
        $this->assertSame($pop->id, $subFresh->olt?->pop?->id);

        // Fiber path model geometry validation rejects invalid LineString
        $this->expectException(InvalidArgumentException::class);
        FiberPath::query()->create([
            'tenant_id' => $tenantId,
            'code' => 'FP-BAD-'.Str::random(6),
            'name' => 'Bad Path',
            'path_type' => 'drop',
            'source_type' => 'splitter',
            'source_id' => $splitter->id,
            'target_type' => 'subscriber',
            'target_id' => 1,
            'geometry' => [
                'type' => 'Point',
                'coordinates' => [90.4, 23.8],
            ],
            'status' => 'active',
        ]);
    }

    public function test_belongs_to_tenant_blocks_cross_tenant_write_spoofing(): void
    {
        $this->runMigration();

        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(false);
        $tenantContext->setTenantId(900511);

        $user = new User;
        $user->forceFill([
            'id' => 888511,
            'tenant_id' => 900511,
            'role' => RbacService::ROLE_NOC_ENGINEER,
            'name' => 'NOC Actor',
            'email' => 'noc_'.Str::random(6).'@example.test',
        ]);
        Auth::setUser($user);

        $this->expectException(AuthorizationException::class);
        Pop::query()->create([
            'tenant_id' => 900512,
            'code' => 'SPOOF-'.Str::random(6),
            'name' => 'Spoofed POP',
            'status' => 'active',
        ]);
    }

    public function test_postgres_rls_blocks_cross_tenant_read_and_insert_under_non_superuser_role(): void
    {
        $this->runMigration();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL RLS enforcement test requires pgsql.');
        }

        $tenantA = 900521;
        $tenantB = 900522;
        $suffix = Str::lower(Str::random(6));

        $tenantContext = app(TenantContext::class);
        $tenantContext->setSuperAdmin(true);
        $tenantContext->setTenantId(null);

        DB::statement("SELECT set_config('app.is_super_admin', 'true', false)");

        $popA = DB::table('pops')->insertGetId([
            'pop_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'code' => "POP-A-{$suffix}",
            'name' => 'Pop A',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $popB = DB::table('pops')->insertGetId([
            'pop_id' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'code' => "POP-B-{$suffix}",
            'name' => 'Pop B',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdIds['pops'][] = $popA;
        $this->createdIds['pops'][] = $popB;

        $oltA = DB::table('olts')->insertGetId([
            'olt_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'pop_id' => $popA,
            'name' => "OLT-A-{$suffix}",
            'status' => 'online',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $oltB = DB::table('olts')->insertGetId([
            'olt_id' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'pop_id' => $popB,
            'name' => "OLT-B-{$suffix}",
            'status' => 'online',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdIds['olts'][] = $oltA;
        $this->createdIds['olts'][] = $oltB;

        $splA = DB::table('splitters')->insertGetId([
            'splitter_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'olt_record_id' => $oltA,
            'code' => "SPL-A-{$suffix}",
            'name' => 'Splitter A',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $splB = DB::table('splitters')->insertGetId([
            'splitter_id' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'olt_record_id' => $oltB,
            'code' => "SPL-B-{$suffix}",
            'name' => 'Splitter B',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdIds['splitters'][] = $splA;
        $this->createdIds['splitters'][] = $splB;

        $geom = json_encode([
            'type' => 'LineString',
            'coordinates' => [[90.41, 23.81], [90.42, 23.82]],
        ], JSON_THROW_ON_ERROR);

        $fpA = DB::table('fiber_paths')->insertGetId([
            'fiber_path_id' => (string) Str::uuid(),
            'tenant_id' => $tenantA,
            'code' => "FP-A-{$suffix}",
            'name' => 'Fiber A',
            'path_type' => 'feeder',
            'source_type' => 'pop',
            'source_id' => $popA,
            'target_type' => 'olt',
            'target_id' => $oltA,
            'geometry' => $geom,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $fpB = DB::table('fiber_paths')->insertGetId([
            'fiber_path_id' => (string) Str::uuid(),
            'tenant_id' => $tenantB,
            'code' => "FP-B-{$suffix}",
            'name' => 'Fiber B',
            'path_type' => 'feeder',
            'source_type' => 'pop',
            'source_id' => $popB,
            'target_type' => 'olt',
            'target_id' => $oltB,
            'geometry' => $geom,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->createdIds['fiber_paths'][] = $fpA;
        $this->createdIds['fiber_paths'][] = $fpB;

        $currentRole = DB::selectOne('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
        $useProbeRole = (bool) (($currentRole->rolsuper ?? false) || ($currentRole->rolbypassrls ?? false));

        if ($useProbeRole) {
            // Ensure real non-superuser role exists with NOSUPERUSER NOBYPASSRLS NOINHERIT
            $roleExists = DB::selectOne('SELECT 1 AS ok FROM pg_roles WHERE rolname = ?', [self::RLS_ROLE]);
            if ($roleExists === null) {
                DB::statement('CREATE ROLE '.self::RLS_ROLE.' NOLOGIN NOSUPERUSER NOBYPASSRLS NOINHERIT');
            }
            DB::statement('GRANT '.self::RLS_ROLE.' TO current_user');

            foreach (self::RLS_TABLES as $table) {
                DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON TABLE \"{$table}\" TO ".self::RLS_ROLE);
                DB::statement("GRANT USAGE, SELECT ON SEQUENCE \"{$table}_id_seq\" TO ".self::RLS_ROLE);
            }
        }

        $cases = [
            'pops' => [
                'ids' => [$popA, $popB],
                'idA' => $popA,
                'allowed' => ['pop_id' => (string) Str::uuid(), 'tenant_id' => $tenantA, 'code' => "POP-OK-{$suffix}", 'name' => 'OK', 'status' => 'active'],
                'blocked' => ['pop_id' => (string) Str::uuid(), 'tenant_id' => $tenantB, 'code' => "POP-NO-{$suffix}", 'name' => 'NO', 'status' => 'active'],
            ],
            'olts' => [
                'ids' => [$oltA, $oltB],
                'idA' => $oltA,
                'allowed' => ['olt_id' => (string) Str::uuid(), 'tenant_id' => $tenantA, 'pop_id' => $popA, 'name' => "OLT-OK-{$suffix}", 'status' => 'online'],
                'blocked' => ['olt_id' => (string) Str::uuid(), 'tenant_id' => $tenantB, 'pop_id' => $popB, 'name' => "OLT-NO-{$suffix}", 'status' => 'online'],
            ],
            'splitters' => [
                'ids' => [$splA, $splB],
                'idA' => $splA,
                'allowed' => ['splitter_id' => (string) Str::uuid(), 'tenant_id' => $tenantA, 'olt_record_id' => $oltA, 'code' => "SPL-OK-{$suffix}", 'name' => 'OK', 'status' => 'active'],
                'blocked' => ['splitter_id' => (string) Str::uuid(), 'tenant_id' => $tenantB, 'olt_record_id' => $oltB, 'code' => "SPL-NO-{$suffix}", 'name' => 'NO', 'status' => 'active'],
            ],
            'fiber_paths' => [
                'ids' => [$fpA, $fpB],
                'idA' => $fpA,
                'allowed' => ['fiber_path_id' => (string) Str::uuid(), 'tenant_id' => $tenantA, 'code' => "FP-OK-{$suffix}", 'name' => 'OK', 'path_type' => 'drop', 'source_type' => 'splitter', 'source_id' => $splA, 'target_type' => 'box', 'target_id' => 1, 'geometry' => $geom, 'status' => 'active'],
                'blocked' => ['fiber_path_id' => (string) Str::uuid(), 'tenant_id' => $tenantB, 'code' => "FP-NO-{$suffix}", 'name' => 'NO', 'path_type' => 'drop', 'source_type' => 'splitter', 'source_id' => $splB, 'target_type' => 'box', 'target_id' => 1, 'geometry' => $geom, 'status' => 'active'],
            ],
        ];

        DB::beginTransaction();
        try {
            if ($useProbeRole) {
                DB::statement('SET LOCAL ROLE '.self::RLS_ROLE);
            }
            DB::statement("SELECT set_config('app.is_super_admin', 'false', true)");

            foreach ($cases as $table => $case) {
                // 1. Fail-closed when GUC is unset
                DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
                $this->assertSame(
                    [],
                    DB::table($table)->whereIn('id', $case['ids'])->pluck('id')->all(),
                    "Fail-closed RLS must hide all {$table} rows when GUC is unset"
                );

                // 2. Scoped to tenant A: sees only tenant A row
                DB::statement("SELECT set_config('app.current_tenant_id', ?, true)", [(string) $tenantA]);
                $visible = DB::table($table)->whereIn('id', $case['ids'])->pluck('id')->all();
                $this->assertSame([$case['idA']], $visible, "Tenant A must see only Tenant A rows in {$table}");

                // 3. Same-tenant insert succeeds
                DB::table($table)->insert($case['allowed']);

                // 4. Cross-tenant insert rejected
                $crossBlocked = false;
                try {
                    DB::statement("SAVEPOINT sp_cross_{$table}");
                    DB::table($table)->insert($case['blocked']);
                    DB::statement("RELEASE SAVEPOINT sp_cross_{$table}");
                } catch (QueryException $e) {
                    DB::statement("ROLLBACK TO SAVEPOINT sp_cross_{$table}");
                    $crossBlocked = str_contains(strtolower($e->getMessage()), 'row-level security');
                }
                $this->assertTrue($crossBlocked, "Cross-tenant insert must be blocked by RLS on {$table}");

                // 5. Insert with unset GUC rejected
                DB::statement("SELECT set_config('app.current_tenant_id', '', true)");
                $noGucBlocked = false;
                try {
                    DB::statement("SAVEPOINT sp_noguc_{$table}");
                    DB::table($table)->insert($case['allowed']);
                    DB::statement("RELEASE SAVEPOINT sp_noguc_{$table}");
                } catch (QueryException $e) {
                    DB::statement("ROLLBACK TO SAVEPOINT sp_noguc_{$table}");
                    $noGucBlocked = str_contains(strtolower($e->getMessage()), 'row-level security');
                }
                $this->assertTrue($noGucBlocked, "Unset GUC insert must be blocked by fail-closed RLS on {$table}");
            }
        } finally {
            DB::rollBack();
        }
    }
}
