<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TABLES = ['dunning_events', 'hotspot_vouchers', 'promotions'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'citus')")) {
            DB::statement("SET LOCAL citus.multi_shard_modify_mode = 'sequential'");
        }

        // Match the 2026_12_27_000001 standard predicate. NULL equality denies
        // unset and empty settings without the IS NOT NULL node rejected by
        // Citus 12.1 policy deparsing, including on Citus-tracked local tables.
        $predicate = <<<'SQL'
            current_setting('app.is_super_admin', true) = 'true'
            OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
            SQL;

        foreach (self::TABLES as $name) {
            $table = 'public."'.$name.'"';

            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$table}");
            DB::statement("CREATE POLICY tenant_rls ON {$table} FOR ALL TO PUBLIC
                USING ({$predicate}) WITH CHECK ({$predicate})");
        }
    }

    public function down(): void
    {
        // Forward only. Rollback must preserve forced tenant isolation.
    }
};
