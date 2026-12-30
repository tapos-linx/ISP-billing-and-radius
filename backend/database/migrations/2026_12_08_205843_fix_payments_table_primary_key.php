<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        // 1. Populate payment_id with UUIDs in PHP (multi-node Citus forbids VOLATILE
        // SQL UUID functions inside distributed UPDATE statements).
        if (Schema::hasColumn('payments', 'payment_id')) {
            $hasId = Schema::hasColumn('payments', 'id');
            $hasTenantId = Schema::hasColumn('payments', 'tenant_id');
            $columns = array_values(array_filter([
                $hasTenantId ? 'tenant_id' : null,
                $hasId ? 'id' : null,
            ]));

            if ($columns !== []) {
                $missingRows = DB::table('payments')
                    ->whereNull('payment_id')
                    ->select($columns)
                    ->get();

                foreach ($missingRows as $row) {
                    $updateQuery = DB::table('payments')->whereNull('payment_id');
                    if ($hasTenantId && isset($row->tenant_id)) {
                        $updateQuery->where('tenant_id', $row->tenant_id);
                    }
                    if ($hasId && isset($row->id)) {
                        $updateQuery->where('id', $row->id);
                    }

                    $updateQuery->update(['payment_id' => (string) Str::uuid()]);
                }
            }
        }

        // 2. Make payment_id not nullable without emitting ->change() DROP IDENTITY DDL on Citus.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payments ALTER COLUMN payment_id SET NOT NULL');
        } else {
            Schema::table('payments', function (Blueprint $table): void {
                $table->uuid('payment_id')->nullable(false)->change();
            });
        }

        // 3. Check existing primary key columns (idempotent on already-converted schemas).
        $pkRows = DB::select("
            SELECT tc.constraint_name, kcu.column_name
            FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu
              ON tc.constraint_name = kcu.constraint_name
             AND tc.table_schema = kcu.table_schema
             AND tc.table_name = kcu.table_name
            WHERE tc.table_schema = current_schema()
              AND tc.table_name = 'payments'
              AND tc.constraint_type = 'PRIMARY KEY'
            ORDER BY kcu.ordinal_position
        ");
        $pkColumns = array_map(
            static fn (mixed $name): string => (string) $name,
            array_column($pkRows, 'column_name')
        );
        $hasTargetPk = ($pkColumns === ['tenant_id', 'payment_id']);

        if (! $hasTargetPk && count($pkRows) > 0) {
            DB::statement('ALTER TABLE payments DROP CONSTRAINT '.$pkRows[0]->constraint_name);
        }

        // 4. Drop the id column (no longer needed as primary key)
        if (Schema::hasColumn('payments', 'id')) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->dropColumn('id');
            });
        }

        // 5. Add composite primary key (tenant_id, payment_id) for Citus if not already present.
        if (! $hasTargetPk) {
            Schema::table('payments', function (Blueprint $table): void {
                $table->primary(['tenant_id', 'payment_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        // Restore id column as primary key
        Schema::table('payments', function (Blueprint $table): void {
            $table->dropPrimary();
            $table->id()->first();
        });

        // Make payment_id nullable again without emitting ->change() DROP IDENTITY DDL on Citus.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payments ALTER COLUMN payment_id DROP NOT NULL');
        } else {
            Schema::table('payments', function (Blueprint $table): void {
                $table->uuid('payment_id')->nullable()->change();
            });
        }
    }
};
