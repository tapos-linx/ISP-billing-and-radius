<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLE = 'cash_collections';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if ($this->alreadyUpgraded()) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            if (! Schema::hasColumn(self::TABLE, 'deposited_by')) {
                $table->unsignedBigInteger('deposited_by')->nullable();
            }

            if (! Schema::hasColumn(self::TABLE, 'deposit_reference')) {
                $table->string('deposit_reference', 128)->nullable();
            }
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS "cash_collections_tenant_deposit_ref_index" ON "cash_collections" ("tenant_id", "deposit_reference")');
        } else {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index(['tenant_id', 'deposit_reference'], 'cash_collections_tenant_deposit_ref_index');
            });
        }
    }

    private function alreadyUpgraded(): bool
    {
        try {
            if (! Schema::hasColumn(self::TABLE, 'deposited_by') || ! Schema::hasColumn(self::TABLE, 'deposit_reference')) {
                return false;
            }

            if (DB::connection()->getDriverName() !== 'pgsql') {
                return true;
            }

            return (bool) DB::scalar(
                'SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = ? AND tablename = ? AND indexname = ?)',
                ['public', self::TABLE, 'cash_collections_tenant_deposit_ref_index']
            );
        } catch (Throwable) {
            return false;
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS "cash_collections_tenant_deposit_ref_index"');
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['deposited_by', 'deposit_reference'],
                fn (string $column): bool => Schema::hasColumn(self::TABLE, $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
