<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLE = 'ledger_accounts';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'tenant_id')) {
            return;
        }

        $meta = DB::selectOne(
            'SELECT relrowsecurity, relforcerowsecurity FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?',
            ['public', self::TABLE]
        );
        $policyExists = (bool) DB::scalar(
            'SELECT EXISTS (SELECT 1 FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?)',
            ['public', self::TABLE, 'tenant_rls']
        );

        if ($meta && $meta->relrowsecurity && $meta->relforcerowsecurity && $policyExists) {
            return;
        }

        $table = '"'.self::TABLE.'"';

        // ledger_accounts is a Citus reference table (partmethod = 'n').
        // Citus 12.1.6 supports ENABLE/FORCE RLS and CREATE POLICY on reference
        // tables, but its DDL deparsing rejects `IS NOT NULL` (node type 13) and
        // `NULLIF(...) IS NOT NULL` (node type 17). Comparing tenant_id against
        // NULLIF(current_setting(...), '')::bigint avoids those nodes while
        // remaining strictly fail-closed when the GUC is unset or empty.
        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$table}");
        DB::statement(<<<SQL
            CREATE POLICY tenant_rls ON {$table}
            FOR ALL
            USING (
                current_setting('app.is_super_admin', true) = 'true'
                OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
            )
            WITH CHECK (
                current_setting('app.is_super_admin', true) = 'true'
                OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
            )
        SQL);
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        // Intentional no-op preserving fail-closed RLS on rollback, matching
        // 2026_12_25_000002_harden_postgresql_rls_fail_closed.php.
    }
};
