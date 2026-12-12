<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CompositeTenantPrimaryKeys extends Migration
{
    public const COMPOSITE_PK_TABLES = [
        'subscribers' => ['tenant_id', 'subscriber_id'],
        'invoices' => ['tenant_id', 'invoice_id'],
        'radcheck' => ['tenant_id', 'subscriber_id', 'id'],
        'radreply' => ['tenant_id', 'subscriber_id', 'id'],
        'payments' => ['tenant_id', 'payment_id'],
        'radacct' => ['tenant_id', 'subscriber_id', 'radacctid'],
    ];

    public const COMPOSITE_UNIQUE_TABLES = [
        'subscribers' => ['tenant_id', 'username'],
        'invoices' => ['tenant_id', 'isp_bin_number'],
        'payments' => ['tenant_id', 'trx_id'],
    ];

    public const AUTOINCREMENT_UNIQUE_TABLES = [
        'payments' => 'payment_id',
        'radacct' => ['tenant_id', 'subscriber_id', 'radacctid'],
        'nas' => 'id',
        'tariffs' => 'tariff_id',
    ];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->applyCompositeConstraints();
            return;
        }

        if ($driver !== 'pgsql') {
            return;
        }

        // Idempotent short-circuit: if migration 000003 already applied the
        // composite tenant-scoped keys (and distribution), there is nothing to
        // do here. Re-applying ALTERs on already-distributed Citus tables is
        // not permitted, so bail out early once the target state is present.
        if ($this->compositeKeysApplied()) {
            return;
        }

        $this->applyCompositeConstraints();
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            // SQLite: drop composite PKs and unique constraints in reverse order.
            foreach (array_reverse(self::AUTOINCREMENT_UNIQUE_TABLES) as $table => $idColumn) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $columns = is_array($idColumn) ? $idColumn : ['tenant_id', $idColumn];
                $name = $table.'_'.implode('_', $columns).'_unique';
                if ($this->indexExists($table, $name)) {
                    DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT IF EXISTS '.$name);
                }
            }
            foreach (array_reverse(self::COMPOSITE_UNIQUE_TABLES) as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $name = $table.'_'.implode('_', $columns).'_unique';
                if ($this->indexExists($table, $name)) {
                    DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT IF EXISTS '.$name);
                }
            }
            foreach (array_reverse(self::COMPOSITE_PK_TABLES) as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $table) use ($columns): void {
                    $table->dropPrimary();
                });
            }
            return;
        }

        if ($driver !== 'pgsql') {
            return;
        }

        // Only safe to revert on non-distributed tables. Citus 12.1 does not
        // allow ALTER TABLE ... DROP CONSTRAINT / ADD CONSTRAINT on distributed
        // tables; those must be undistributed first (see migration 000003 down()).
        foreach (array_reverse(self::AUTOINCREMENT_UNIQUE_TABLES) as $table => $idColumn) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($this->isTableDistributed($table)) {
                continue;
            }
            $columns = is_array($idColumn) ? $idColumn : ['tenant_id', $idColumn];
            $name = $table.'_'.implode('_', $columns).'_unique';
            if ($this->indexExists($table, $name)) {
                DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT IF EXISTS '.$name);
            }
        }

        foreach (array_reverse(self::COMPOSITE_UNIQUE_TABLES) as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($this->isTableDistributed($table)) {
                continue;
            }
            $name = $table.'_'.implode('_', $columns).'_unique';
            if ($this->indexExists($table, $name)) {
                DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT IF EXISTS '.$name);
            }
        }

        foreach (array_reverse(self::COMPOSITE_PK_TABLES) as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if ($this->isTableDistributed($table)) {
                continue;
            }
            $this->dropPrimaryKeyIfExists($table);
        }
    }

    /**
     * True when the representative tables already carry composite tenant-scoped
     * keys, meaning 000003 already ran this work.
     */
    protected function compositeKeysApplied(): bool
    {
        if (! Schema::hasTable('subscribers') || ! Schema::hasTable('invoices')) {
            return false;
        }
        // If tables are already distributed, consider keys applied (000003 handles new tables).
        if ($this->isTableDistributed('subscribers') || $this->isTableDistributed('invoices')) {
            return true;
        }
        $pk = $this->primaryKeyColumns('subscribers');
        if (! in_array('tenant_id', $pk, true)) {
            return false;
        }
        return $this->indexExists('subscribers', 'subscribers_tenant_id_username_unique');
    }

    protected function applyCompositeConstraints(): void
    {
        foreach (self::COMPOSITE_PK_TABLES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            // Skip ALTER COLUMN SET NOT NULL on already-distributed tables (Citus 12.1 doesn't support it).
            if (! $this->isTableDistributed($table)) {
                $this->ensureTenantIdNotNull($table);
            }

            if ($this->getDriver() === 'pgsql') {
                $this->dropPrimaryKeyIfExists($table);
                Schema::table($table, function (Blueprint $table) use ($columns): void {
                    $table->primary($columns);
                });
            } elseif ($this->getDriver() === 'sqlite') {
                Schema::table($table, function (Blueprint $table) use ($columns): void {
                    $table->dropPrimary();
                    $table->primary($columns);
                });
            }
        }

        foreach (self::COMPOSITE_UNIQUE_TABLES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            // Skip for already-distributed tables (Citus 12.1 doesn't allow adding constraints).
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

        foreach (self::AUTOINCREMENT_UNIQUE_TABLES as $table => $idColumn) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            // Skip for already-distributed tables.
            if ($this->isTableDistributed($table)) {
                continue;
            }
            if (! $this->isTableDistributed($table)) {
                $this->ensureTenantIdNotNull($table);
            }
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

    protected function getDriver(): string
    {
        return DB::connection()->getDriverName();
    }

    protected function ensureTenantIdNotNull(string $table): void
    {
        if (! Schema::hasColumn($table, 'tenant_id')) {
            return;
        }
        if ($this->getDriver() === 'sqlite') {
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

    protected function primaryKeyColumns(string $table): array
    {
        $driver = $this->getDriver();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if ($row->origin === 'pk') {
                    $idxRows = DB::select("PRAGMA index_xinfo('{$row->name}')");
                    return array_map(fn ($r) => $r->name, array_filter($idxRows, fn ($r) => $r->key));
                }
            }
            return [];
        }
        $rows = DB::select(
            "SELECT kcu.column_name FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu ON tc.constraint_name = kcu.constraint_name
            WHERE tc.table_schema = current_schema() AND tc.table_name = ? AND tc.constraint_type = 'PRIMARY KEY'
            ORDER BY kcu.ordinal_position",
            [$table]
        );
        return array_map(fn ($r) => $r->column_name, $rows);
    }

    protected function indexExists(string $table, string $name): bool
    {
        $driver = $this->getDriver();
        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if ($row->name === $name) {
                    return true;
                }
            }
            return false;
        }
        $rows = DB::select(
            "SELECT indexname FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?",
            [$table, $name]
        );
        return count($rows) > 0;
    }

    protected function isTableDistributed(string $table): bool
    {
        $rows = DB::select("SELECT count(*) AS c FROM pg_dist_shard WHERE logicalrelid = ?::regclass", [$table]);
        return (int) ($rows[0]->c ?? 0) > 0;
    }
}

return new CompositeTenantPrimaryKeys();
