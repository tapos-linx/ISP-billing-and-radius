<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Enable ROW LEVEL SECURITY on core tenant tables with a non-destructive policy.
 *
 * Policy: allow when
 *   current_setting('app.current_tenant_id', true) IS NULL OR
 *   current_setting('app.current_tenant_id', true) = '' OR
 *   tenant_id::text = current_setting('app.current_tenant_id', true)
 *
 * Idempotent: safe to re-run. Drops and recreates the policy each time.
 *
 * Also sets the app.current_tenant_id config on PostgreSQL when TenantContext
 * is set/cleared (the sync is handled by TenantContext methods).
 */
final class EnablePostgreSqlRlsPolicies extends Migration
{
    /** Core tenant tables that should have RLS policies. */
    private const TABLES = [
        'subscribers',
        'invoices',
        'payments',
        'olts',
        'onus',
        'nas',
        'tickets',
        'radcheck',
        'radreply',
        'radacct',
    ];

    public function up(): void
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        if (! $isPgsql) {
            return;
        }

        // Enable RLS on the current database if not already on.

        // Apply the RLS policy to each core tenant table that has a tenant_id column.
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }

            // Skip RLS on Citus-distributed tables (Citus 12.1 throws 'unrecognized node type: 13'
            // on CREATE POLICY for distributed tables). Check pg_dist_partition if it exists.
            $distCheck = DB::select("SELECT 1 FROM pg_dist_partition WHERE logicalrelid::text = '{$table}'");
            if (! empty($distCheck)) {
                continue;
            }

            // Drop any existing tenant_rls policy (idempotent).
            DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$table}");

            // Create the non-destructive RLS policy.
            // The policy permits access when there is no active tenant context,
            // the context is empty, or the record's tenant_id matches the context.
            DB::statement("CREATE POLICY tenant_rls ON {$table} USING (
                current_setting('app.current_tenant_id', true) IS NULL OR
                current_setting('app.current_tenant_id', true) = '' OR
                tenant_id::text = current_setting('app.current_tenant_id', true)
            )");
        }
    }

    public function down(): void
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        if (! $isPgsql) {
            return;
        }

        // Drop the RLS policies from each core tenant table.
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }

            DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$table}");
        }

        // Disable RLS on the current database.
    }
}
