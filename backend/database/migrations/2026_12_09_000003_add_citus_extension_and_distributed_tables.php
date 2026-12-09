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
        'radacct' => 'tenant_id',
        'invoices' => 'tenant_id',
        'payments' => 'tenant_id',
    ];

    /** Tables that should be co-located with 'subscribers' for local JOINs. */
    public const COLOCATED_TABLES = ['radcheck', 'radreply'];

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
        'radacct' => ['tenant_id', 'radacctid'],
    ];

    public const COMPOSITE_UNIQUE_TABLES = [
        'subscribers' => ['tenant_id', 'username'],
        'invoices' => ['tenant_id', 'isp_bin_number'],
        'payments' => ['tenant_id', 'trx_id'],
    ];

    public const AUTOINCREMENT_UNIQUE_TABLES = [
        'payments' => 'payment_id',
        'radacct' => 'radacctid',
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

        // Citus 12.1 rejects create_distributed_table() when a single-column
        // PRIMARY KEY / UNIQUE constraint without tenant_id exists. Apply the
        // composite tenant-scoped keys BEFORE distributing any table.
        $this->ensureCompositeConstraints();

        DB::statement('CREATE EXTENSION IF NOT EXISTS citus');

        foreach (self::REFERENCE_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $already = (int) (DB::select("SELECT count(*) AS c FROM pg_dist_partition WHERE logicalrelid = ?::regclass", [$table]))[0]->c ?? 0;
            if ($already === 0) {
                DB::statement("SELECT create_reference_table('{$table}')");
            }
        }

        foreach (self::DISTRIBUTED_TABLES as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $already = (int) (DB::select("SELECT count(*) AS c FROM pg_dist_partition WHERE logicalrelid = ?::regclass", [$table]))[0]->c ?? 0;

            $colocateClause = in_array($table, self::COLOCATED_TABLES)
                ? ", colocate_with := 'subscribers'"
                : '';

            if ($already > 0) {
                // Table is already distributed; normalize shard count if it drifts
                // from the 128-shard target (e.g. radacct was provisioned with 256).
                $current = $this->shardCount($table);
                if ($current > 0 && $current !== self::SHARD_COUNT) {
                    try {
                        DB::statement("SELECT undistribute_table('{$table}')");
                    } catch (\Throwable $e) {
                        // Leave as-is if undistribution is not supported (e.g. FKs).
                        continue;
                    }
                    DB::statement(
                        "SELECT create_distributed_table('{$table}', '{$column}', ".($colocateClause !== '' ? ltrim($colocateClause, ', ') : 'shard_count => '.self::SHARD_COUNT).")"
                    );
                }
                continue;
            }

            DB::statement(
                "SELECT create_distributed_table('{$table}', '{$column}', ".($colocateClause !== '' ? ltrim($colocateClause, ', ') : 'shard_count => '.self::SHARD_COUNT).")"
            );
        }
    }

    public function down(): void
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';
        if (! $isPgsql) {
            return;
        }

        // Undistribute distributed tables in reverse order of up(),
        // skipping tables that are no longer distributed or have FKs.
        $distributed = array_reverse(self::DISTRIBUTED_TABLES);
        foreach ($distributed as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $already = (int) (DB::select("SELECT count(*) AS c FROM pg_dist_partition WHERE logicalrelid = ?::regclass", [$table]))[0]->c ?? 0;
            if ($already > 0) {
                try {
                    DB::statement("SELECT undistribute_table('{$table}', cascade => true)");
                } catch (\Throwable $e) {
                    // Citus 12.1 may reject undistribute on tables with FKs;
                    // leave as-is and document manual rollback procedure.
                    continue;
                }
            }
        }

        // Drop reference tables (reversed).
        foreach (array_reverse(self::REFERENCE_TABLES) as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $already = (int) (DB::select("SELECT count(*) AS c FROM pg_dist_partition WHERE logicalrelid = ?::regclass", [$table]))[0]->c ?? 0;
            if ($already > 0) {
                try {
                    DB::statement("SELECT drop_reference_table('{$table}')");
                } catch (\Throwable $e) {
                    continue;
                }
            }
        }

        // Note: DROP EXTENSION citus is intentionally not attempted here —
        // it requires all distributed objects to be removed first and is
        // typically a manual DBA operation. See rollback runbook CITUS-005.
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
            $name = $table.'_tenant_id_'.$idColumn.'_unique';
            if ($this->indexExists($table, $name)) {
                continue;
            }
            Schema::table($table, function (Blueprint $table) use ($idColumn): void {
                $table->unique(['tenant_id', $idColumn]);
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
        $rows = DB::select("SELECT count(*) AS c FROM pg_dist_shard WHERE logicalrelid = ?::regclass", [$table]);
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
        $rows = DB::select("
            SELECT indexname FROM pg_indexes
            WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?
        ", [$table, $name]);
        return count($rows) > 0;
    }
}

return new AddCitusExtensionAndDistributedTables();
