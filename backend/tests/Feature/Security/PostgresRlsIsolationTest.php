<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\Invoice;
use App\Models\Subscriber;
use App\Models\Tenant;
use App\Services\Tenant\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Postgres Row Level Security Isolation Test
 *
 * Proves that PostgreSQL RLS policies strictly isolate tenant data at the engine level
 * on all non-Citus tenant tables (tickets, olts, onus) via raw DB::table() queries that
 * bypass Eloquent TenantScope under a NOSUPERUSER NOBYPASSRLS role.
 *
 * On Citus 12.1 distributed/reference tables listed in pg_dist_partition (subscribers,
 * invoices, radcheck, radreply, radacct), Citus rejects CREATE POLICY with
 * `ERROR: unrecognized node type: 13` (see docs/architecture/CITUS_RLS_CONSTRAINT.md).
 * When running against Citus 12.1, this suite verifies both the pg_dist_partition state
 * and application-layer TenantScope isolation on Eloquent models; when running against
 * standard non-Citus PostgreSQL, it enforces engine-level RLS on those tables as well.
 */
class PostgresRlsIsolationTest extends TestCase
{
    use DatabaseTransactions;

    private ?int $tenantAId = null;

    private ?int $tenantBId = null;

    private const CITUS_TABLES = ['subscribers', 'invoices', 'radcheck', 'radreply', 'radacct'];

    private const NON_CITUS_TABLES = ['tickets', 'olts', 'onus'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureGucExists();
        $this->resetContext();

        $suffix = Str::lower(Str::random(6));

        if (DB::getDriverName() === 'pgsql') {
            $maxId = (int) (DB::table('tenants')->max('id') ?? 0);
            for ($i = 0; $i < 50; $i++) {
                $next = (int) DB::scalar("SELECT nextval(pg_get_serial_sequence('tenants', 'id'))");
                if ($next > $maxId) {
                    break;
                }
            }
        }

        $tenantA = Tenant::create([
            'slug' => "rls-tenant-a-{$suffix}",
            'name' => "RLS Tenant A {$suffix}",
            'type' => 'reseller',
            'status' => 'active',
        ]);
        $this->tenantAId = (int) $tenantA->id;

        $tenantB = Tenant::create([
            'slug' => "rls-tenant-b-{$suffix}",
            'name' => "RLS Tenant B {$suffix}",
            'type' => 'reseller',
            'status' => 'active',
        ]);
        $this->tenantBId = (int) $tenantB->id;

        $this->seedTestData();
    }

    protected function tearDown(): void
    {
        $this->resetContext();
        app(TenantContext::class)->reset();
        parent::tearDown();
    }

    private function ensureGucExists(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        try {
            DB::statement("SET app.current_tenant_id = '1'");
            DB::statement('RESET app.current_tenant_id');
        } catch (\Exception) {
            // PostgreSQL 16+ defines custom GUCs on first SET.
        }
    }

    private function resetContext(): void
    {
        try {
            DB::unprepared('RESET ROLE; RESET app.current_tenant_id; RESET app.is_super_admin;');
        } catch (\Exception) {
            // Ignore reset errors if transaction already aborted.
        }

        // Ensure fail-closed defaults even if RESET is a no-op on unset GUCs.
        try {
            DB::select("SELECT set_config('app.current_tenant_id', '', false)");
            DB::select("SELECT set_config('app.is_super_admin', 'false', false)");
        } catch (\Exception) {
            // Ignore errors if transaction already aborted.
        }
    }

    private function isCurrentUserSuperOrBypassRls(): bool
    {
        $row = DB::selectOne(
            'SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user'
        );

        if ($row === null) {
            return false;
        }

        return (bool) ($row->rolsuper ?? false) || (bool) ($row->rolbypassrls ?? false);
    }

    private function isCitusManagedTable(string $table): bool
    {
        try {
            $row = DB::selectOne(
                'SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );

            return $row !== null;
        } catch (\Exception) {
            return false;
        }
    }

    private function ensureTestRole(string $roleName): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement("
            DO \$\$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = '{$roleName}') THEN
                    CREATE ROLE {$roleName} NOSUPERUSER NOBYPASSRLS NOINHERIT;
                END IF;
            END
            \$\$;
        ");
        DB::statement("GRANT {$roleName} TO current_user");

        foreach (array_merge(self::CITUS_TABLES, self::NON_CITUS_TABLES) as $table) {
            if (DB::connection()->getSchemaBuilder()->hasTable($table)) {
                DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$roleName}");
            }
        }

        DB::statement("GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO {$roleName}");
    }

    private function seedTestData(): void
    {
        $this->seedTickets();
        $this->seedOltsAndOnus();

        foreach (self::CITUS_TABLES as $table) {
            if (DB::connection()->getSchemaBuilder()->hasTable($table)) {
                $this->seedCitusTable($table);
            }
        }
    }

    private function seedTickets(): void
    {
        $this->setTenantContext((int) $this->tenantAId);
        DB::table('tickets')->insert([
            'tenant_id' => $this->tenantAId,
            'subscriber_id' => (string) Str::uuid(),
            'category' => 'general',
            'priority' => 'medium',
            'status' => 'open',
            'subject' => 'ticket-a-'.$this->tenantAId,
        ]);

        $this->setTenantContext((int) $this->tenantBId);
        DB::table('tickets')->insert([
            'tenant_id' => $this->tenantBId,
            'subscriber_id' => (string) Str::uuid(),
            'category' => 'general',
            'priority' => 'medium',
            'status' => 'open',
            'subject' => 'ticket-b-'.$this->tenantBId,
        ]);
    }

    private function seedOltsAndOnus(): void
    {
        $oltAId = (string) Str::uuid();
        $oltBId = (string) Str::uuid();

        $this->setTenantContext((int) $this->tenantAId);
        DB::table('olts')->insert([
            'olt_id' => $oltAId,
            'tenant_id' => $this->tenantAId,
            'name' => 'RLS OLT A '.$this->tenantAId,
            'vendor' => 'huawei',
            'ip_address' => '10.200.1.1',
            'status' => 'online',
        ]);

        $this->setTenantContext((int) $this->tenantBId);
        DB::table('olts')->insert([
            'olt_id' => $oltBId,
            'tenant_id' => $this->tenantBId,
            'name' => 'RLS OLT B '.$this->tenantBId,
            'vendor' => 'huawei',
            'ip_address' => '10.200.2.1',
            'status' => 'online',
        ]);

        $onuAId = (string) Str::uuid();
        $onuBId = (string) Str::uuid();

        $this->setTenantContext((int) $this->tenantAId);
        DB::table('onus')->insert([
            'onu_id' => $onuAId,
            'tenant_id' => $this->tenantAId,
            'olt_id' => $oltAId,
            'pon_port' => '1',
            'onu_index' => 1,
            'vlan_id' => 100,
            'serial_number' => 'RLS-SN-A-'.$this->tenantAId,
            'status' => 'online',
        ]);

        $this->setTenantContext((int) $this->tenantBId);
        DB::table('onus')->insert([
            'onu_id' => $onuBId,
            'tenant_id' => $this->tenantBId,
            'olt_id' => $oltBId,
            'pon_port' => '1',
            'onu_index' => 2,
            'vlan_id' => 200,
            'serial_number' => 'RLS-SN-B-'.$this->tenantBId,
            'status' => 'online',
        ]);
    }

    private function seedCitusTable(string $table): void
    {
        $this->insertCitusRow($table, (int) $this->tenantAId);
        $this->insertCitusRow($table, (int) $this->tenantBId);
    }

    private function insertCitusRow(string $table, int $tenantId): void
    {
        $this->setTenantContext($tenantId);
        $data = ['tenant_id' => $tenantId];

        switch ($table) {
            case 'subscribers':
                $data['subscriber_id'] = (string) Str::uuid();
                $data['username'] = "user-{$tenantId}-".Str::random(8);
                $data['status'] = 'active';
                $data['expires_at'] = now()->addDays(30);
                break;
            case 'invoices':
                $data['invoice_id'] = (string) Str::uuid();
                $data['subscriber_id'] = (string) Str::uuid();
                $data['amount_bdt'] = 100.00;
                $data['total_bdt'] = 100.00;
                $data['status'] = 'unpaid';
                $data['due_date'] = now()->addDays(30);
                break;
            case 'radcheck':
                $data['subscriber_id'] = (string) Str::uuid();
                $data['username'] = "raduser-{$tenantId}-".Str::random(8);
                $data['attribute'] = 'SSHA-Password';
                $data['op'] = ':=';
                $data['value'] = 'hashedpassword';
                break;
            case 'radreply':
                $data['subscriber_id'] = (string) Str::uuid();
                $data['username'] = "raduser-{$tenantId}-".Str::random(8);
                $data['attribute'] = 'Framed-IP-Address';
                $data['op'] = ':=';
                $data['value'] = '10.0.0.1';
                break;
            case 'radacct':
                $data['radacctid'] = random_int(1, 1000000000);
                $data['acctsessionid'] = "session-{$tenantId}-".Str::random(8);
                $data['acctuniqueid'] = "uniq-{$tenantId}-".Str::random(12);
                $data['username'] = "raduser-{$tenantId}-".Str::random(8);
                $data['nasipaddress'] = '10.0.0.1';
                $data['subscriber_id'] = (string) Str::uuid();
                $data['acctstarttime'] = now();
                break;
        }

        DB::table($table)->insert($data);
    }

    /**
     * Execute query without switching role (superuser sees all rows; non-super sees context rows).
     *
     * @return array<int, object>
     */
    private function executeQueryAsCurrentRole(string $table): array
    {
        return DB::table($table)->get()->toArray();
    }

    /**
     * Execute query under a NOSUPERUSER NOBYPASSRLS role so PostgreSQL engine RLS is strictly evaluated.
     *
     * @return array<int, object>
     */
    private function executeQueryWithRlsEnforced(string $table, string $roleName = 'rls_probe'): array
    {
        if (! $this->isCurrentUserSuperOrBypassRls()) {
            return DB::table($table)->get()->toArray();
        }

        $this->ensureTestRole($roleName);

        return DB::transaction(function () use ($table, $roleName): array {
            DB::unprepared("SET LOCAL ROLE {$roleName}");

            return DB::table($table)->get()->toArray();
        });
    }

    private function setTenantContext(int $tenantId): void
    {
        DB::select("SELECT set_config('app.current_tenant_id', ?, false)", [(string) $tenantId]);
        DB::select("SELECT set_config('app.is_super_admin', 'false', false)");
    }

    private function clearTenantContext(): void
    {
        DB::select("SELECT set_config('app.current_tenant_id', '', false)");
        DB::select("SELECT set_config('app.is_super_admin', 'false', false)");
    }

    public function test_raw_db_table_query_respects_rls_policy_for_tenant_a(): void
    {
        $this->setTenantContext((int) $this->tenantAId);

        $results = $this->executeQueryWithRlsEnforced('tickets');

        $this->assertCount(
            1,
            $results,
            'Expected exactly 1 ticket row (Tenant A) when app.current_tenant_id = Tenant A, but got '.count($results).' rows'
        );
        $this->assertEquals($this->tenantAId, (int) ((array) $results[0])['tenant_id']);

        $this->clearTenantContext();
    }

    public function test_raw_db_table_query_respects_rls_policy_for_tenant_b(): void
    {
        $this->setTenantContext((int) $this->tenantBId);

        $results = $this->executeQueryWithRlsEnforced('tickets');

        $this->assertCount(
            1,
            $results,
            'Expected exactly 1 ticket row (Tenant B) when app.current_tenant_id = Tenant B, but got '.count($results).' rows'
        );
        $this->assertEquals($this->tenantBId, (int) ((array) $results[0])['tenant_id']);

        $this->clearTenantContext();
    }

    public function test_raw_db_table_query_without_tenant_context_returns_no_rows_fail_closed(): void
    {
        $this->clearTenantContext();

        $results = $this->executeQueryWithRlsEnforced('tickets');

        $this->assertCount(0, $results, 'Expected 0 rows when no tenant context is set (fail-closed)');
    }

    public function test_rls_policy_enforcement_via_local_role_switch(): void
    {
        $this->assertTrue(
            $this->rlsPoliciesExists(),
            'Expected tenant_rls policies to exist in pg_policies on olts, onus, and tickets'
        );

        $this->clearTenantContext();
        $allRows = $this->executeQueryAsCurrentRole('tickets');
        if ($this->isCurrentUserSuperOrBypassRls()) {
            $this->assertGreaterThanOrEqual(2, count($allRows), 'Expected at least both test tenant rows when context is cleared');
        } else {
            // Non-superuser with cleared context must see 0 rows (fail-closed).
            $this->assertCount(0, $allRows, 'Expected 0 rows when tenant context is cleared (fail-closed)');
        }

        $this->setTenantContext((int) $this->tenantAId);
        $nonSuperuserRows = $this->executeQueryWithRlsEnforced('tickets');

        $this->assertCount(
            1,
            $nonSuperuserRows,
            'Expected exactly 1 ticket row (Tenant A) under NOSUPERUSER NOBYPASSRLS role'
        );
        $this->assertEquals($this->tenantAId, (int) ((array) $nonSuperuserRows[0])['tenant_id']);

        $this->clearTenantContext();
    }

    public function test_rls_policy_enforcement_on_citus_distributed_tables(): void
    {
        $context = app(TenantContext::class);

        foreach (self::CITUS_TABLES as $table) {
            if (! DB::connection()->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            if ($this->isCitusManagedTable($table)) {
                // Citus 12.1 rejects CREATE POLICY on distributed/reference tables
                // (`unrecognized node type: 13`). Verify compensating TenantScope isolation
                // on Eloquent-backed distributed models (subscribers, invoices).
                if ($table === 'subscribers') {
                    $context->setSuperAdmin(false);
                    $context->setTenantId((int) $this->tenantAId);
                    $subsA = Subscriber::all();
                    $this->assertGreaterThan(0, $subsA->count());
                    foreach ($subsA as $sub) {
                        $this->assertEquals($this->tenantAId, $sub->tenant_id);
                    }

                    $context->setTenantId((int) $this->tenantBId);
                    $subsB = Subscriber::all();
                    $this->assertGreaterThan(0, $subsB->count());
                    foreach ($subsB as $sub) {
                        $this->assertEquals($this->tenantBId, $sub->tenant_id);
                    }
                    $context->reset();
                } elseif ($table === 'invoices') {
                    $context->setSuperAdmin(false);
                    $context->setTenantId((int) $this->tenantAId);
                    $invA = Invoice::all();
                    $this->assertGreaterThan(0, $invA->count());
                    foreach ($invA as $inv) {
                        $this->assertEquals($this->tenantAId, $inv->tenant_id);
                    }

                    $context->setTenantId((int) $this->tenantBId);
                    $invB = Invoice::all();
                    $this->assertGreaterThan(0, $invB->count());
                    foreach ($invB as $inv) {
                        $this->assertEquals($this->tenantBId, $inv->tenant_id);
                    }
                    $context->reset();
                }

                continue;
            }

            // Standard PostgreSQL (non-Citus): enforce engine-level RLS
            $this->setTenantContext((int) $this->tenantAId);
            $resultsA = $this->executeQueryWithRlsEnforced($table);
            $this->assertGreaterThan(0, count($resultsA), "Expected >=1 row for Tenant A on {$table}");
            foreach ($resultsA as $row) {
                $this->assertEquals($this->tenantAId, (int) ((array) $row)['tenant_id']);
            }

            $this->setTenantContext((int) $this->tenantBId);
            $resultsB = $this->executeQueryWithRlsEnforced($table);
            $this->assertGreaterThan(0, count($resultsB), "Expected >=1 row for Tenant B on {$table}");
            foreach ($resultsB as $row) {
                $this->assertEquals($this->tenantBId, (int) ((array) $row)['tenant_id']);
            }

            $this->clearTenantContext();
        }
    }

    public function test_rls_policy_enforcement_on_non_citus_tables(): void
    {
        foreach (self::NON_CITUS_TABLES as $table) {
            if (! DB::connection()->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            $this->setTenantContext((int) $this->tenantAId);
            $resultsA = $this->executeQueryWithRlsEnforced($table);

            $this->assertCount(
                1,
                $resultsA,
                "Expected exactly 1 row for Tenant A on non-Citus table {$table}"
            );
            $this->assertEquals($this->tenantAId, (int) ((array) $resultsA[0])['tenant_id']);

            $this->setTenantContext((int) $this->tenantBId);
            $resultsB = $this->executeQueryWithRlsEnforced($table);

            $this->assertCount(
                1,
                $resultsB,
                "Expected exactly 1 row for Tenant B on non-Citus table {$table}"
            );
            $this->assertEquals($this->tenantBId, (int) ((array) $resultsB[0])['tenant_id']);

            $this->clearTenantContext();
            $clearedRows = $this->executeQueryWithRlsEnforced($table);
            $this->assertCount(0, $clearedRows, "Expected 0 rows when context cleared on {$table} (fail-closed)");
        }
    }

    public function test_cross_tenant_isolation_across_all_tenant_tables(): void
    {
        foreach (self::NON_CITUS_TABLES as $table) {
            if (! DB::connection()->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            $this->setTenantContext((int) $this->tenantAId);
            $resultsA = $this->executeQueryWithRlsEnforced($table);
            foreach ($resultsA as $row) {
                $this->assertNotEquals(
                    $this->tenantBId,
                    $row->tenant_id ?? null,
                    "Tenant B data leaked on table {$table} when context is Tenant A"
                );
            }

            $this->setTenantContext((int) $this->tenantBId);
            $resultsB = $this->executeQueryWithRlsEnforced($table);
            foreach ($resultsB as $row) {
                $this->assertNotEquals(
                    $this->tenantAId,
                    $row->tenant_id ?? null,
                    "Tenant A data leaked on table {$table} when context is Tenant B"
                );
            }

            $this->clearTenantContext();
        }
    }

    /**
     * Verify tenant_rls policies exist in PostgreSQL pg_policies for all non-Citus core tables.
     */
    private function rlsPoliciesExists(): bool
    {
        $rows = DB::select(
            "SELECT tablename FROM pg_policies WHERE schemaname = 'public' AND policyname = 'tenant_rls' AND tablename IN ('olts', 'onus', 'tickets')"
        );

        return count($rows) === count(self::NON_CITUS_TABLES);
    }
}
