<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const AAA = ['nas', 'radacct', 'radcheck', 'radreply'];

    private const TABLES = ['cgnat_bindings', 'invoices', 'payments', 'subscribers', 'tariffs', ...self::AAA];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // Laravel runs PostgreSQL migrations transactionally. Keep all shard DDL
        // on the same worker connections, including both AAA policies.
        if (DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'citus')")) {
            DB::statement("SET LOCAL citus.multi_shard_modify_mode = 'sequential'");
        }

        // Fresh databases may run migrations before the freeradius_app role is
        // provisioned. Create the NOLOGIN role if permitted so the AAA
        // freeradius_aaa_access policy is created deterministically; ignore
        // insufficient privilege when the migrator role cannot create roles.
        try {
            DB::statement("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'freeradius_app') THEN CREATE ROLE freeradius_app NOLOGIN NOSUPERUSER NOBYPASSRLS; END IF; END \$\$;");
        } catch (Throwable) {
            // Role creation may not be permitted; fall back to tenant_rls only.
        }

        $hasRadius = DB::scalar("SELECT to_regrole('freeradius_app') IS NOT NULL");
        $hasApp = DB::scalar("SELECT to_regrole('isp_app') IS NOT NULL");

        // Match ledger_accounts. NULL equality denies unset and empty settings
        // without the IS NOT NULL node rejected by Citus 12.1 policy deparsing.
        $predicate = <<<'SQL'
            current_setting('app.is_super_admin', true) = 'true'
            OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
            SQL;

        foreach (self::TABLES as $name) {
            $table = 'public."'.$name.'"';
            $aaa = in_array($name, self::AAA, true);
            $target = $aaa && $hasApp ? 'isp_app' : 'PUBLIC';

            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$table}");
            DB::statement("CREATE POLICY tenant_rls ON {$table} FOR ALL TO {$target}
                USING ({$predicate}) WITH CHECK ({$predicate})");

            if ($aaa && $hasRadius) {
                // Table grants still limit the commands available to FreeRADIUS.
                DB::statement("DROP POLICY IF EXISTS freeradius_aaa_access ON {$table}");
                DB::statement("CREATE POLICY freeradius_aaa_access ON {$table}
                    FOR ALL TO freeradius_app USING (true) WITH CHECK (true)");
            }
        }
    }

    public function down(): void
    {
        // Forward only. Rollback must preserve forced tenant isolation.
    }
};
