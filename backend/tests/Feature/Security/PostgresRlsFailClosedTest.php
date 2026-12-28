<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Services\Tenant\PostgresTenantGuc;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PostgresRlsFailClosedTest extends TestCase
{
    use DatabaseTransactions;

    private const ROLE = 'isp_rls_verify_role';

    private const TABLE = 'tickets';

    private ?int $tenantAId = null;

    private ?int $tenantBId = null;

    private int $ticketAId = 0;

    private int $ticketBId = 0;

    private bool $roleCreated = false;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = Str::lower(Str::random(6));

        DB::table('tenants')->insertOrIgnore([
            'id' => 1,
            'name' => "RLS Verify Tenant A {$suffix}",
            'slug' => "rls-verify-a-{$suffix}",
            'type' => 'reseller',
            'status' => 'active',
        ]);

        DB::table('tenants')->insertOrIgnore([
            'id' => 2,
            'name' => "RLS Verify Tenant B {$suffix}",
            'slug' => "rls-verify-b-{$suffix}",
            'type' => 'reseller',
            'status' => 'active',
        ]);

        $this->tenantAId = 1;
        $this->tenantBId = 2;

        $canCreateRole = (bool) (DB::selectOne('SELECT rolcreaterole FROM pg_roles WHERE rolname = current_user')->rolcreaterole ?? false);
        if ($canCreateRole) {
            try {
                DB::statement('CREATE ROLE '.self::ROLE.' NOSUPERUSER NOBYPASSRLS NOINHERIT');
            } catch (\Throwable $e) {
                // Role may already exist.
            }
            DB::statement('GRANT '.self::ROLE.' TO current_user');
            try {
                DB::statement('GRANT SELECT, INSERT, UPDATE, DELETE ON '.self::TABLE.' TO '.self::ROLE);
                DB::statement('GRANT USAGE, SELECT ON SEQUENCE '.self::TABLE.'_id_seq TO '.self::ROLE);
                $this->roleCreated = true;
            } catch (\Throwable $e) {
                $this->roleCreated = false;
            }
        } else {
            $this->roleCreated = false;
        }

        // Seed one row per tenant, setting tenant context for fail-closed RLS.
        PostgresTenantGuc::set((int) $this->tenantAId);
        $this->ticketAId = (int) DB::table(self::TABLE)->insertGetId([
            'tenant_id' => $this->tenantAId,
            'subscriber_id' => (string) Str::uuid(),
            'subject' => "ticket-a-{$this->tenantAId}-{$suffix}",
        ]);

        PostgresTenantGuc::set((int) $this->tenantBId);
        $this->ticketBId = (int) DB::table(self::TABLE)->insertGetId([
            'tenant_id' => $this->tenantBId,
            'subscriber_id' => (string) Str::uuid(),
            'subject' => "ticket-b-{$this->tenantBId}-{$suffix}",
        ]);

        PostgresTenantGuc::clear();
    }

    protected function tearDown(): void
    {
        try {
            $this->leaveProbeRole();
        } catch (\Throwable $e) {
            // ignore
        }
        try {
            DB::statement('RESET ROLE');
        } catch (\Throwable $e) {
            // ignore
        }
        try {
            PostgresTenantGuc::clear();
        } catch (\Throwable $e) {
            // ignore
        }
        if ($this->roleCreated) {
            try {
                DB::statement('DROP ROLE IF EXISTS '.self::ROLE);
            } catch (\Throwable $e) {
                // ignore
            }
        }
        parent::tearDown();
    }

    private function isCitusTracked(string $table): bool
    {
        try {
            $row = DB::selectOne(
                'SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );

            return $row !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function enterProbeRole(): void
    {
        if ($this->roleCreated) {
            DB::statement('SET LOCAL ROLE '.self::ROLE);
        }
    }

    private function leaveProbeRole(): void
    {
        if ($this->roleCreated) {
            DB::statement('SET LOCAL ROLE NONE');
        }
    }

    #[Test]
    public function every_non_citus_tenant_table_has_fail_closed_rls(): void
    {
        $rows = DB::select(<<<'SQL'
            SELECT c.relname AS table_name
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public'
              AND c.relkind = 'r'
              AND EXISTS (
                  SELECT 1 FROM information_schema.columns col
                  WHERE col.table_schema = 'public'
                    AND col.table_name = c.relname
                    AND col.column_name = 'tenant_id'
              )
            ORDER BY c.relname
        SQL);

        foreach ($rows as $row) {
            $table = (string) $row->table_name;

            // `users` is a pre-auth identity table (SuperAdmin rows carry
            // tenant_id IS NULL and login reads occur before tenant context).
            // It is intentionally excluded from fail-closed tenant RLS.
            if ($table === 'users') {
                continue;
            }

            if ($this->isCitusTracked($table)) {
                continue;
            }

            $meta = DB::selectOne(
                'SELECT relrowsecurity, relforcerowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?',
                ['public', $table]
            );

            $this->assertNotNull($meta, "Missing pg_class entry for {$table}");
            $this->assertTrue((bool) $meta->relrowsecurity, "RLS not enabled on {$table}");
            $this->assertTrue((bool) $meta->relforcerowsecurity, "FORCE RLS not set on {$table}");

            $policy = DB::selectOne(
                'SELECT qual, with_check FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?',
                ['public', $table, 'tenant_rls']
            );

            $this->assertNotNull($policy, "Missing tenant_rls policy on {$table}");
            $this->assertNotNull($policy->qual, "Missing USING on {$table}");
            $this->assertNotNull($policy->with_check, "Missing WITH CHECK on {$table}");

            foreach (['qual', 'with_check'] as $column) {
                $sql = (string) $policy->{$column};
                $this->assertStringContainsString('NULLIF', $sql, "Fail-closed NULLIF missing on {$table}.{$column}");
                $this->assertStringNotContainsString('IS NULL OR', $sql, "Fail-open predicate found on {$table}.{$column}");
                $this->assertStringNotContainsString("= '' OR", $sql, "Fail-open predicate found on {$table}.{$column}");
            }
        }
    }

    #[Test]
    public function no_tenant_context_is_fail_closed(): void
    {
        // Cleared context.
        $this->enterProbeRole();
        PostgresTenantGuc::clear();

        $rows = DB::table(self::TABLE)->get();
        $this->assertCount(0, $rows, 'Expected 0 rows when tenant context is cleared');

        $insertFailed = false;
        $insertError = null;
        try {
            DB::transaction(function (): void {
                DB::table(self::TABLE)->insert([
                    'tenant_id' => $this->tenantAId,
                    'subscriber_id' => (string) Str::uuid(),
                    'subject' => 'should-fail',
                ]);
            });
        } catch (\Throwable $e) {
            $insertFailed = true;
            $insertError = $e;
        }
        $this->assertTrue($insertFailed, 'Expected INSERT to fail without tenant context');
        $this->assertStringContainsString('42501', (string) ($insertError instanceof \Throwable ? $insertError->getMessage() : ''));

        // Empty context.
        DB::statement("SET LOCAL app.current_tenant_id = ''");
        $rows = DB::table(self::TABLE)->get();
        $this->assertCount(0, $rows, 'Expected 0 rows when tenant context is empty');

        // Unset context.
        DB::statement('RESET app.current_tenant_id');
        $rows = DB::table(self::TABLE)->get();
        $this->assertCount(0, $rows, 'Expected 0 rows when tenant context is unset');

        $this->leaveProbeRole();
        PostgresTenantGuc::clear();
    }

    #[Test]
    public function correct_tenant_context_allows_own_rows_and_writes(): void
    {
        $this->enterProbeRole();
        PostgresTenantGuc::set((int) $this->tenantAId);

        $rows = DB::table(self::TABLE)
            ->whereIn('id', [$this->ticketAId, $this->ticketBId])
            ->get();
        $this->assertCount(1, $rows, 'Expected only tenant A seeded row to be visible');
        $this->assertSame($this->ticketAId, (int) $rows[0]->id);
        $this->assertSame($this->tenantAId, (int) $rows[0]->tenant_id);

        $newId = null;
        $newId = DB::table(self::TABLE)->insertGetId([
            'tenant_id' => $this->tenantAId,
            'subscriber_id' => (string) Str::uuid(),
            'subject' => 'ticket-a-new',
        ]);
        $this->assertGreaterThan(0, $newId);

        $affected = DB::table(self::TABLE)
            ->where('id', $newId)
            ->update(['subject' => 'ticket-a-updated']);
        $this->assertSame(1, $affected);

        $deleted = DB::table(self::TABLE)
            ->where('id', $newId)
            ->delete();
        $this->assertSame(1, $deleted);

        $this->leaveProbeRole();
        PostgresTenantGuc::clear();
    }

    #[Test]
    public function wrong_tenant_context_blocks_cross_tenant_access(): void
    {
        $this->enterProbeRole();
        PostgresTenantGuc::set((int) $this->tenantAId);

        // Sees 0 rows of the other tenant.
        $otherRows = DB::table(self::TABLE)
            ->where('tenant_id', $this->tenantBId)
            ->get();
        $this->assertCount(0, $otherRows, 'Expected 0 rows of other tenant');

        // Cross-tenant INSERT fails with 42501.
        $insertFailed = false;
        $insertError = null;
        try {
            DB::transaction(function (): void {
                DB::table(self::TABLE)->insert([
                    'tenant_id' => $this->tenantBId,
                    'subscriber_id' => (string) Str::uuid(),
                    'subject' => 'cross-tenant-insert',
                ]);
            });
        } catch (\Throwable $e) {
            $insertFailed = true;
            $insertError = $e;
        }
        $this->assertTrue($insertFailed, 'Expected cross-tenant INSERT to fail');
        $this->assertStringContainsString('42501', (string) ($insertError instanceof \Throwable ? $insertError->getMessage() : ''));

        // Cross-tenant UPDATE affects 0 rows.
        $updated = DB::table(self::TABLE)
            ->where('tenant_id', $this->tenantBId)
            ->update(['subject' => 'cross-tenant-update']);
        $this->assertSame(0, $updated);

        // Cross-tenant DELETE affects 0 rows.
        $deleted = DB::table(self::TABLE)
            ->where('tenant_id', $this->tenantBId)
            ->delete();
        $this->assertSame(0, $deleted);

        $this->leaveProbeRole();
        PostgresTenantGuc::clear();
    }

    #[Test]
    public function sequential_tenant_switching_and_clear_returns_fail_closed(): void
    {
        $this->enterProbeRole();
        PostgresTenantGuc::clear();

        $this->assertCount(
            0,
            DB::table(self::TABLE)->whereIn('id', [$this->ticketAId, $this->ticketBId])->get(),
            'Expected fail-closed before context'
        );

        PostgresTenantGuc::set((int) $this->tenantAId);
        $rowsA = DB::table(self::TABLE)
            ->whereIn('id', [$this->ticketAId, $this->ticketBId])
            ->get();
        $this->assertCount(1, $rowsA);
        $this->assertSame($this->ticketAId, (int) $rowsA[0]->id);
        $this->assertSame($this->tenantAId, (int) $rowsA[0]->tenant_id);

        PostgresTenantGuc::set((int) $this->tenantBId);
        $rowsB = DB::table(self::TABLE)
            ->whereIn('id', [$this->ticketAId, $this->ticketBId])
            ->get();
        $this->assertCount(1, $rowsB);
        $this->assertSame($this->ticketBId, (int) $rowsB[0]->id);
        $this->assertSame($this->tenantBId, (int) $rowsB[0]->tenant_id);

        PostgresTenantGuc::clear();
        $this->assertCount(
            0,
            DB::table(self::TABLE)->whereIn('id', [$this->ticketAId, $this->ticketBId])->get(),
            'Expected fail-closed after clear'
        );

        $this->leaveProbeRole();
        PostgresTenantGuc::clear();
    }

    #[Test]
    public function citus_propagation_check_inside_transaction(): void
    {
        DB::beginTransaction();
        try {
            PostgresTenantGuc::set(1);

            $tenantVal = DB::selectOne("SELECT current_setting('app.current_tenant_id', true) AS val");
            $this->assertSame('1', $tenantVal->val ?? null);

            $hasCitus = DB::selectOne(
                "SELECT 1 AS ok FROM pg_settings WHERE name = 'citus.propagate_set_commands' LIMIT 1"
            ) !== null;

            if ($hasCitus) {
                $propVal = DB::selectOne("SELECT current_setting('citus.propagate_set_commands', true) AS val");
                $this->assertSame('local', $propVal->val ?? null);
            }
        } finally {
            DB::rollBack();
        }
    }

    #[Test]
    public function super_admin_guc_grants_global_read_and_clear_restores_fail_closed(): void
    {
        $this->enterProbeRole();

        // Unset context = fail-closed (0 rows).
        PostgresTenantGuc::clear();
        $rows = DB::table(self::TABLE)->get();
        $this->assertCount(0, $rows, 'Expected 0 rows when tenant context is unset');

        // Super admin = global read (sees all seeded rows).
        PostgresTenantGuc::setSuperAdmin(true);
        $rows = DB::table(self::TABLE)->get();
        $this->assertGreaterThan(0, $rows->count(), 'Expected global read under super admin');

        // clear() = back to fail-closed (0 rows).
        PostgresTenantGuc::clear();
        $rows = DB::table(self::TABLE)->get();
        $this->assertCount(0, $rows, 'Expected 0 rows after clear');

        $this->leaveProbeRole();
        PostgresTenantGuc::clear();
    }
}
