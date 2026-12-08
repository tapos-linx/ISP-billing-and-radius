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
    ];

    public const COMPOSITE_UNIQUE_TABLES = [
        'subscribers' => ['tenant_id', 'username'],
        'invoices' => ['tenant_id', 'isp_bin_number'],
        'payments' => ['tenant_id', 'trx_id'],
    ];

    public const AUTOINCREMENT_UNIQUE_TABLES = [
        'payments' => 'id',
        'radcheck' => 'id',
        'radreply' => 'id',
        'radacct' => 'radacctid',
        'nas' => 'id',
        'tariffs' => 'tariff_id',
    ];

    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        foreach (self::COMPOSITE_PK_TABLES as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $this->ensureTenantIdNotNull($table);

            if ($driver === 'pgsql') {
                $this->dropConstraintIfExists($table, $table.'_pkey', 'primary');
                Schema::table($table, function (Blueprint $table) use ($columns): void {
                    $table->dropPrimary();
                    $table->primary($columns);
                });
            } elseif ($driver === 'sqlite') {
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

    public function down(): void
    {
        // no-op
    }

    protected function ensureTenantIdNotNull(string $table): void
    {
        if (! Schema::hasColumn($table, 'tenant_id')) {
            return;
        }
        if (DB::connection()->getDriverName() === 'sqlite') {
            return;
        }
        Schema::table($table, function (Blueprint $table): void {
            $table->unsignedInteger('tenant_id')->default(1)->change();
        });
    }

    protected function dropConstraintIfExists(string $table, string $name, string $type): void
    {
        $exists = DB::select("
            SELECT 1 FROM information_schema.table_constraints
            WHERE table_schema = current_schema()
              AND table_name = ?
              AND constraint_name = ?
              AND constraint_type = ?
        ", [$table, $name, $type]);
        if (count($exists) > 0) {
            DB::statement('ALTER TABLE '.$table.' DROP CONSTRAINT '.$name);
        }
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

return new CompositeTenantPrimaryKeys();
