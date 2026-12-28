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
        if ($this->alreadyUpgraded()) {
            return;
        }

        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->uuid('collection_id')->unique();
                $table->unsignedInteger('tenant_id');
                $table->uuid('shift_id')->nullable();
                $table->unsignedBigInteger('collector_id')->nullable();
                $table->uuid('subscriber_id');
                $table->uuid('invoice_id')->nullable();
                $table->unsignedBigInteger('zone_id')->nullable();
                $table->decimal('amount_bdt', 10, 2);
                $table->string('status', 32)->default('pending');
                $table->string('receipt_number', 64);
                $table->timestamp('collected_at')->nullable();
                $table->unsignedBigInteger('verified_by')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('deposited_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        } else {
            // Make shift_id nullable so field cash collections outside a retail POS shift are supported.
            if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasColumn(self::TABLE, 'shift_id')) {
                DB::statement('ALTER TABLE "cash_collections" ALTER COLUMN "shift_id" DROP NOT NULL');
            }

            Schema::table(self::TABLE, function (Blueprint $table): void {
                if (! Schema::hasColumn(self::TABLE, 'collector_id')) {
                    $table->unsignedBigInteger('collector_id')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'zone_id')) {
                    $table->unsignedBigInteger('zone_id')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'status')) {
                    $table->string('status', 32)->default('pending');
                }

                if (! Schema::hasColumn(self::TABLE, 'collected_at')) {
                    $table->timestamp('collected_at')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'verified_by')) {
                    $table->unsignedBigInteger('verified_by')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'verified_at')) {
                    $table->timestamp('verified_at')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'deposited_at')) {
                    $table->timestamp('deposited_at')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'notes')) {
                    $table->text('notes')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'created_at')) {
                    $table->timestamp('created_at')->nullable();
                }

                if (! Schema::hasColumn(self::TABLE, 'updated_at')) {
                    $table->timestamp('updated_at')->nullable();
                }
            });
        }

        // Replace global unique receipt_number with tenant-scoped unique (tenant_id, receipt_number).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE "cash_collections" DROP CONSTRAINT IF EXISTS "cash_collections_receipt_number_unique"');
            DB::statement('DROP INDEX IF EXISTS "cash_collections_receipt_number_unique"');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "cash_collections_tenant_receipt_unique" ON "cash_collections" ("tenant_id", "receipt_number")');
            DB::statement('CREATE INDEX IF NOT EXISTS "cash_collections_tenant_collector_status_index" ON "cash_collections" ("tenant_id", "collector_id", "status")');
            DB::statement('CREATE INDEX IF NOT EXISTS "cash_collections_tenant_zone_status_index" ON "cash_collections" ("tenant_id", "zone_id", "status")');
            DB::statement('CREATE INDEX IF NOT EXISTS "cash_collections_tenant_collected_at_index" ON "cash_collections" ("tenant_id", "collected_at")');
            DB::statement('ALTER TABLE "cash_collections" DROP CONSTRAINT IF EXISTS "cash_collections_status_check"');
            DB::statement("ALTER TABLE \"cash_collections\" ADD CONSTRAINT \"cash_collections_status_check\" CHECK (status IN ('pending', 'verified', 'deposited'))");
        } else {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unique(['tenant_id', 'receipt_number'], 'cash_collections_tenant_receipt_unique');
                $table->index(['tenant_id', 'collector_id', 'status'], 'cash_collections_tenant_collector_status_index');
                $table->index(['tenant_id', 'zone_id', 'status'], 'cash_collections_tenant_zone_status_index');
                $table->index(['tenant_id', 'collected_at'], 'cash_collections_tenant_collected_at_index');
            });
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Citus rejects CREATE POLICY on any table listed in pg_dist_partition.
        if ($this->isCitusTrackedTable(self::TABLE)) {
            return;
        }

        $quoted = '"'.self::TABLE.'"';
        DB::statement("ALTER TABLE {$quoted} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$quoted} FORCE ROW LEVEL SECURITY");
        DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$quoted}");
        DB::statement("CREATE POLICY tenant_rls ON {$quoted} FOR ALL USING (
            current_setting('app.is_super_admin', true) = 'true' OR (NULLIF(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::bigint = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint)
        ) WITH CHECK (
            current_setting('app.is_super_admin', true) = 'true' OR (NULLIF(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::bigint = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint)
        )");
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE "cash_collections" DROP CONSTRAINT IF EXISTS "cash_collections_status_check"');
            DB::statement('DROP INDEX IF EXISTS "cash_collections_tenant_collected_at_index"');
            DB::statement('DROP INDEX IF EXISTS "cash_collections_tenant_zone_status_index"');
            DB::statement('DROP INDEX IF EXISTS "cash_collections_tenant_collector_status_index"');
            DB::statement('DROP INDEX IF EXISTS "cash_collections_tenant_receipt_unique"');
            DB::statement('ALTER TABLE "cash_collections" ADD CONSTRAINT "cash_collections_receipt_number_unique" UNIQUE ("receipt_number")');
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $columnsToDrop = array_values(array_filter(
                ['collector_id', 'zone_id', 'status', 'verified_by', 'verified_at', 'deposited_at', 'notes'],
                fn (string $column): bool => Schema::hasColumn(self::TABLE, $column)
            ));

            if ($columnsToDrop !== []) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }

    private function alreadyUpgraded(): bool
    {
        try {
            if (DB::connection()->getDriverName() !== 'pgsql' || ! Schema::hasTable(self::TABLE)) {
                return false;
            }

            $shift = DB::selectOne(
                "SELECT is_nullable FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name = 'shift_id'",
                [self::TABLE]
            );

            if ($shift?->is_nullable !== 'YES') {
                return false;
            }

            foreach (['collector_id', 'zone_id', 'status', 'collected_at', 'verified_by', 'verified_at', 'deposited_at', 'notes'] as $column) {
                if (! Schema::hasColumn(self::TABLE, $column)) {
                    return false;
                }
            }

            foreach ([
                'cash_collections_tenant_receipt_unique',
                'cash_collections_tenant_collector_status_index',
                'cash_collections_tenant_zone_status_index',
                'cash_collections_tenant_collected_at_index',
            ] as $index) {
                if (! DB::scalar('SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = ? AND tablename = ? AND indexname = ?)', ['public', self::TABLE, $index])) {
                    return false;
                }
            }

            if (DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_class WHERE relname = 'cash_collections_receipt_number_unique')")) {
                return false;
            }

            if (! DB::scalar("SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'cash_collections_status_check')")) {
                return false;
            }

            if ($this->isCitusTrackedTable(self::TABLE)) {
                return true;
            }

            $meta = DB::selectOne(
                'SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = ?::regclass',
                ['public.'.self::TABLE]
            );

            if (! $meta || ! $meta->relrowsecurity || ! $meta->relforcerowsecurity) {
                return false;
            }

            return (bool) DB::scalar(
                'SELECT EXISTS (SELECT 1 FROM pg_policies WHERE schemaname = ? AND tablename = ? AND policyname = ?)',
                ['public', self::TABLE, 'tenant_rls']
            );
        } catch (Throwable) {
            return false;
        }
    }

    private function isCitusTrackedTable(string $table): bool
    {
        try {
            $row = DB::selectOne(
                'SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid::text = ?',
                [$table]
            );

            return $row !== null;
        } catch (Throwable) {
            return false;
        }
    }
};
