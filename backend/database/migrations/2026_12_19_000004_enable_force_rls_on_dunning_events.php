<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLE = 'dunning_events';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'tenant_id')) {
            return;
        }

        // Citus 12.1 rejects CREATE POLICY with `unrecognized node type: 13` on
        // ANY table listed in pg_dist_partition — including `citus_table_type = 'local'`
        // tables auto-promoted via an FK to a reference table (e.g. tenants(id) on
        // isp_test_citus). On truly non-Citus local tables (standard PG / citus_master),
        // this applies fail-closed ENABLE + FORCE ROW LEVEL SECURITY.
        if ($this->isCitusTrackedTable(self::TABLE)) {
            return;
        }

        DB::statement('DROP POLICY IF EXISTS tenant_rls ON '.self::TABLE);
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_rls ON dunning_events
                FOR ALL
                USING (
                    current_setting('app.current_tenant_id', true) IS NOT NULL
                    AND current_setting('app.current_tenant_id', true) <> ''
                    AND tenant_id::text = current_setting('app.current_tenant_id', true)
                )
                WITH CHECK (
                    current_setting('app.current_tenant_id', true) IS NOT NULL
                    AND current_setting('app.current_tenant_id', true) <> ''
                    AND tenant_id::text = current_setting('app.current_tenant_id', true)
                )
        SQL);
        DB::statement('ALTER TABLE '.self::TABLE.' ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE '.self::TABLE.' FORCE ROW LEVEL SECURITY');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if ($this->isCitusTrackedTable(self::TABLE)) {
            return;
        }

        DB::statement('DROP POLICY IF EXISTS tenant_rls ON '.self::TABLE);
        DB::statement('ALTER TABLE '.self::TABLE.' NO FORCE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE '.self::TABLE.' DISABLE ROW LEVEL SECURITY');
    }

    private function isCitusTrackedTable(string $table): bool
    {
        try {
            $row = DB::selectOne(
                'SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );

            return $row !== null;
        } catch (\Throwable) {
            return false;
        }
    }
};
