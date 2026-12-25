<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($this->nonCitusTenantTables() as $table) {
            // Pre-auth identity table: `users` holds SuperAdmin rows with
            // tenant_id IS NULL and must be readable before login/tenant
            // context exists. It is intentionally excluded from fail-closed RLS.
            if ($table === 'users') {
                continue;
            }
            $quoted = '"'.str_replace('"', '""', $table).'"';

            DB::statement("ALTER TABLE {$quoted} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$quoted} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$quoted}");
            DB::statement("CREATE POLICY tenant_rls ON {$quoted} FOR ALL USING (
                current_setting('app.is_super_admin', true) = 'true' OR (NULLIF(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::bigint = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint)
            ) WITH CHECK (
                current_setting('app.is_super_admin', true) = 'true' OR (NULLIF(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::bigint = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint)
            )");
        }
    }

    public function down(): void
    {
        // Intentionally does not strip RLS – fail-closed is preserved on rollback.
        // Intentional no-op: rollback preserves enforced fail-closed RLS on tenant tables.
        // ensures tenant tables retain RLS after migration rollback.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
    }

    /**
     * @return array<int, string>
     */
    private function nonCitusTenantTables(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT c.table_name
            FROM information_schema.columns c
            JOIN information_schema.tables t
              ON t.table_schema = c.table_schema
             AND t.table_name = c.table_name
            WHERE c.table_schema = 'public'
              AND c.column_name = 'tenant_id'
              AND t.table_type = 'BASE TABLE'
            ORDER BY c.table_name
        SQL);

        $tables = [];

        foreach ($rows as $row) {
            $table = (string) ($row->table_name ?? '');

            if ($table === '' || ! Schema::hasTable($table) || ! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }

            if ($this->isCitusTracked($table)) {
                continue;
            }

            $tables[] = $table;
        }

        return array_values(array_unique($tables));
    }

    private function isCitusTracked(string $table): bool
    {
        try {
            $row = DB::selectOne(
                'SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );

            return $row !== null;
        } catch (Throwable $e) {
            return false;
        }
    }
};
