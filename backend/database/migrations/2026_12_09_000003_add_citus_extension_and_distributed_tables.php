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
        'subscribers' => 'tenant_id',
        'radcheck' => 'tenant_id',
        'radreply' => 'tenant_id',
        'radacct' => 'tenant_id',
        'invoices' => 'tenant_id',
        'payments' => 'tenant_id',
        'nas' => 'tenant_id',
    ];

    public const REFERENCE_TABLES = ['tenants', 'tariffs'];

    public function up(): void
    {
        $isPgsql = DB::connection()->getDriverName() === 'pgsql';

        if ($isPgsql) {
            DB::statement('CREATE EXTENSION IF NOT EXISTS citus');
        }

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

        foreach (self::REFERENCE_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $already = (int) (DB::select("SELECT count(*) AS c FROM get_distributed_table('{$table}')")[0]->c ?? 0);
            if ($already === 0) {
                DB::statement("SELECT create_reference_table('{$table}')");
            }
        }

        foreach (self::DISTRIBUTED_TABLES as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $already = (int) (DB::select("SELECT count(*) AS c FROM get_distributed_table('{$table}')")[0]->c ?? 0);
            if ($already > 0) {
                continue;
            }

            DB::statement(
                "SELECT create_distributed_table('{$table}', '{$column}', shard_count => ".self::SHARD_COUNT.")"
            );
        }
    }

    public function down(): void
    {
        // no-op
    }
}

return new AddCitusExtensionAndDistributedTables();
