<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AddCitusExtensionAndDistributedTables extends Migration
{
    public const SHARD_COUNT = 128;

    public const DISTRIBUTED_TABLES = [
        'subscribers' => 'subscriber_id',
        'radcheck' => 'subscriber_id',
        'radreply' => 'subscriber_id',
        'radacct' => 'subscriber_id',
        'invoices' => 'tenant_id',
        'payments' => 'tenant_id',
    ];

    /** Tables that should be co-located with 'subscribers' for local JOINs. */
    public const COLOCATED_TABLES = ['radcheck', 'radreply', 'radacct'];

    public const REFERENCE_TABLES = ['tenants', 'tariffs', 'nas'];

    /**
     * Tables whose primary key must be composite and include tenant_id before
     * distribution (Citus 12.1 requires the distribution column to be part of
     * every PRIMARY KEY / UNIQUE constraint).
     * For tables co-located with subscribers, distribution column is subscriber_id.
     */
    public const COMPOSITE_PK_TABLES = [
        'subscribers' => ['tenant_id', 'subscriber_id'],
        'invoices' => ['tenant_id', 'invoice_id'],
        'radcheck' => ['tenant_id', 'subscriber_id', 'id'],
        'radreply' => ['tenant_id', 'subscriber_id', 'id'],
        'payments' => ['tenant_id', 'payment_id'],
        'radacct' => ['tenant_id', 'subscriber_id', 'radacctid'],
    ];

    public const COMPOSITE_UNIQUE_TABLES = [
        'subscribers' => ['tenant_id', 'subscriber_id', 'username'],
        'invoices' => ['tenant_id', 'isp_bin_number'],
        'payments' => ['tenant_id', 'trx_id'],
    ];

    public const AUTOINCREMENT_UNIQUE_TABLES = [
        'payments' => 'payment_id',
        'radacct' => ['tenant_id', 'subscriber_id', 'radacctid'],
        'tariffs' => 'tariff_id',
    ];

    public function up(): void
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        // Ensure tenant_id exists on radcheck/radreply before any distribution.
        foreach (['radcheck', 'radreply'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'tenant_id')) {
                Schema::table($table, function (Blueprint $table): void {
                    $table->unsignedInteger('tenant_id')->default(1)->index();
                });
            }
        }

        if (! $isPgsql) {
            return;
        }

        // Create Citus extension FIRST so pg_dist_shard etc. exist for
        // isTableDistributed() checks inside ensureCompositeConstraints().
        DB::statement('CREATE EXTENSION IF NOT EXISTS citus');

        // Citus 12.1 rejects create_distributed_table() when a single-column
        // PRIMARY KEY / UNIQUE constraint without tenant_id exists. Apply the
        // composite tenant-scoped keys BEFORE distributing any table.
        $this->ensureCompositeConstraints();

        foreach (self::REFERENCE_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $already = (int) DB::select('SELECT count(*) AS c FROM pg_dist_partition WHERE logicalrelid = ?::regclass', [$table])[0]->c;
            if ($already === 0) {
                DB::statement("SELECT create_reference_table('{$table}')");
            }
        }

        foreach (self::DISTRIBUTED_TABLES as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $already = (int) DB::select('SELECT count(*) AS c FROM pg_dist_partition WHERE logicalrelid = ?::regclass', [$table])[0]->c;

            $isColocated = in_array($table, self::COLOCATED_TABLES);

            // Citus 12.1: co-located tables MUST NOT specify shard_count;
            // they inherit it from the parent table (subscribers).
            $colocateClause = $isColocated
                ? ", colocate_with := 'subscribers'"
                : '';
            $shardCountClause = $isColocated ? '' : ', shard_count := '.self::SHARD_COUNT;

            if ($already > 0) {
                // Table is already distributed; normalize shard count if it drifts
                // from the 128-shard target (e.g. radacct was provisioned with 256).
                // NOTE: Runtime undistribute_table() is removed (P0-5). Shard count
                // drift must be resolved via offline runbook CITUS-006, not in migrations.
                $current = $this->shardCount($table);
                if ($current > 0 && $current !== self::SHARD_COUNT) {
                    // Log warning but do not attempt runtime undistribute/recreate.
                    // Manual intervention required: see runbook CITUS-006.
                }

                continue;
            }

            DB::statement(
                "SELECT create_distributed_table('{$table}', '{$column}'{$colocateClause}{$shardCountClause})"
            );
        }
    }

    public function down(): void
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        if (! $isPgsql) {
            return;
        }

        // NOTE: Runtime undistribute_table() is removed (P0-5).
        // Rollback of distributed tables requires offline runbook CITUS-005.
        // This down() method intentionally performs no destructive Citus operations.
        // Reference tables are also left intact; manual drop_reference_table()
        // is documented in runbook CITUS-005.
    }

    /**
     * Apply composite tenant-scoped PRIMARY KEY / UNIQUE constraints.
     * Idempotent: safe to run before or after distribution setup.
     */
    protected function ensureCompositeConstraints(): void
    {
        // 1. Composite primary keys (tenant_id first) for all distributed tables.
        //    Skip for tables already distributed (Citus 12.1 doesn't allow changing PK on distributed tables).
        foreach (self::COMPOSITE_PK_TABLES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($this->isTableDistributed($table)) {
                continue;
            }
            $this->ensureTenantIdNotNull($table);
            $this->dropPrimaryKeyIfExists($table);
            Schema::table($table, function (Blueprint $table) use ($columns): void {
                $table->primary($columns);
            });
        }

        // 2. Drop UNIQUE constraints that exclude tenant_id on distributed tables
        //    (Citus 12.1 forbids distributing a table carrying such constraints).
        foreach (self::DISTRIBUTED_TABLES as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $this->dropUniqueConstraintsExcludingTenantId($table);
        }

        // 3. Composite unique constraints including tenant_id.
        //    Skip for tables already distributed.
        foreach (self::COMPOSITE_UNIQUE_TABLES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($this->isTableDistributed($table)) {
                continue;
            }
            $name = $table.'_'.implode('_', $columns).'_unique';
            if ($this->indexExists($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $table) use ($columns): void {
                $table->unique($columns);
            });
        }

        // 4. Autoincrement-column unique constraints scoped by tenant_id.
        //    Skip for tables already distributed.
        foreach (self::AUTOINCREMENT_UNIQUE_TABLES as $table => $idColumn) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($this->isTableDistributed($table)) {
                continue;
            }
            $this->ensureTenantIdNotNull($table);
            $columns = is_array($idColumn) ? $idColumn : ['tenant_id', $idColumn];
            $name = $table.'_'.implode('_', $columns).'_unique';
            if ($this->indexExists($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $table) use ($columns): void {
                $table->unique($columns);
            });
        }
    }

    protected function ensureTenantIdNotNull(string $table): void
    {
        if (! Schema::hasColumn($table, 'tenant_id')) {
            return;
        }
        Schema::table($table, function (Blueprint $table): void {
            $table->unsignedInteger('tenant_id')->default(1)->change();
        });
    }

    protected function dropPrimaryKeyIfExists(string $table): void
    {
        $rows = DB::select("
            SELECT constraint_name FROM information_schema.table_constraints
            WHERE table_schema = current_schema()
              AND table_name = ?
              AND constraint_type = 'PRIMARY KEY'
            LIMIT 1
        ", [$table]);
        if (count($rows) > 0) {
            DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT '.$rows[0]->constraint_name);
        }
    }

    protected function dropUniqueConstraintsExcludingTenantId(string $table): void
    {
        $rows = DB::select("
            SELECT c.conname, pg_get_constraintdef(c.oid) AS def
            FROM pg_constraint c
            JOIN pg_namespace n ON n.oid = c.connamespace
            WHERE n.nspname = current_schema()
              AND c.conrelid = ?::regclass
              AND c.contype = 'u'
        ", [$table]);
        foreach ($rows as $row) {
            if (stripos((string) $row->def, 'tenant_id') === false) {
                DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT '.$row->conname);
            }
        }
    }

    protected function shardCount(string $table): int
    {
        $rows = DB::select('SELECT count(*) AS c FROM pg_dist_shard WHERE logicalrelid = ?::regclass', [$table]);

        return (int) ($rows[0]->c ?? 0);
    }

    protected function isTableDistributed(string $table): bool
    {
        return $this->shardCount($table) > 0;
    }

    protected function indexExists(string $table, string $name): bool
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if ($row->name === $name) {
                    return true;
                }
            }

            return false;
        }
        $rows = DB::select('
            SELECT indexname FROM pg_indexes
            WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?
        ', [$table, $name]);

        return count($rows) > 0;
    }
}

return new AddCitusExtensionAndDistributedTables;
