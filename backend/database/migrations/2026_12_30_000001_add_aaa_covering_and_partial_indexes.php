<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WP-08B Step 1: Add missing tenant-scoped covering & partial indexes for
 * RADIUS AAA lookups without resharding or creating duplicate indexes.
 *
 * Skipped (already exists in 2026_11_28_000000_create_subscribers_table.php:42):
 *   - subscribers (tenant_id, status)
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_radcheck_tenant_username ON radcheck (tenant_id, username)');
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_radreply_tenant_username ON radreply (tenant_id, username)');
            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_radacct_tenant_username_active ON radacct (tenant_id, username) WHERE acctstoptime IS NULL');

            return;
        }

        if (Schema::hasTable('radcheck')) {
            Schema::table('radcheck', function (Blueprint $table): void {
                $table->index(['tenant_id', 'username'], 'idx_radcheck_tenant_username');
            });
        }

        if (Schema::hasTable('radreply')) {
            Schema::table('radreply', function (Blueprint $table): void {
                $table->index(['tenant_id', 'username'], 'idx_radreply_tenant_username');
            });
        }

        if (Schema::hasTable('radacct')) {
            Schema::table('radacct', function (Blueprint $table): void {
                $table->index(['tenant_id', 'username'], 'idx_radacct_tenant_username_active');
            });
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_radacct_tenant_username_active');
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_radreply_tenant_username');
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS idx_radcheck_tenant_username');

            return;
        }

        foreach ([
            ['radcheck', 'idx_radcheck_tenant_username'],
            ['radreply', 'idx_radreply_tenant_username'],
            ['radacct', 'idx_radacct_tenant_username_active'],
        ] as [$table, $index]) {
            if (Schema::hasTable($table)) {
                Schema::table($table, function (Blueprint $blueprint) use ($index): void {
                    $blueprint->dropIndex($index);
                });
            }
        }
    }
};
