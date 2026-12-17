<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Non-Citus core tenant tables. Citus 12.1 distributed tables throw
     * 'unrecognized node type: 13' on CREATE POLICY / RLS and must be
     * enforced at the application layer until Citus RLS support is verified.
     *
     * @var array<int, string>
     */
    private const TABLES = [
        'tickets',
        'olts',
        'onus',
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $isDistributed = DB::select(
                'SELECT 1 FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );
            if (! empty($isDistributed)) {
                continue;
            }

            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $isDistributed = DB::select(
                'SELECT 1 FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );
            if (! empty($isDistributed)) {
                continue;
            }

            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }
};
