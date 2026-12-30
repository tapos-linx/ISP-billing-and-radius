<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * WP-08C follow-up: Add covering partial indexes for Q4_invoices_unpaid
 * sort/scan elimination and Q3_subscribers_active shard scans without
 * altering distribution keys, TenantScope, or FORCE RLS.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_invoices_tenant_unpaid_due_cover
             ON invoices (tenant_id, due_date ASC)
             INCLUDE (invoice_id, total_bdt)
             WHERE status = 'unpaid'"
        );

        DB::statement(
            "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_subscribers_tenant_active_cover
             ON subscribers (tenant_id, subscriber_id)
             INCLUDE (username, status)
             WHERE status = 'active'"
        );
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_subscribers_tenant_active_cover');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_invoices_tenant_unpaid_due_cover');
    }
};
