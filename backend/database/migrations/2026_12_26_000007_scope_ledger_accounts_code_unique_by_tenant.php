<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'ledger_accounts';

    private const GLOBAL_UNIQUE = 'ledger_accounts_code_unique';

    private const TENANT_UNIQUE = 'ledger_accounts_tenant_code_unique';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if ($this->alreadyUpgraded()) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            // ledger_accounts is a Citus reference table made tenant-scoped by
            // 2026_12_16_000001_add_tenant_to_ledger_accounts. Drop the legacy
            // global unique(code) constraint and replace it with composite
            // unique(tenant_id, code) so each tenant owns its own account codes.
            DB::statement(sprintf(
                'ALTER TABLE "%s" DROP CONSTRAINT IF EXISTS "%s"',
                self::TABLE,
                self::GLOBAL_UNIQUE
            ));
            DB::statement(sprintf(
                'DROP INDEX IF EXISTS "%s"',
                self::GLOBAL_UNIQUE
            ));
            DB::statement(sprintf(
                'CREATE UNIQUE INDEX IF NOT EXISTS "%s" ON "%s" ("tenant_id", "code")',
                self::TENANT_UNIQUE,
                self::TABLE
            ));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            try {
                $table->dropUnique(self::GLOBAL_UNIQUE);
            } catch (Throwable) {
                // Already dropped on idempotent re-run.
            }

            try {
                $table->unique(['tenant_id', 'code'], self::TENANT_UNIQUE);
            } catch (Throwable) {
                // Already exists on idempotent re-run.
            }
        });
    }

    private function alreadyUpgraded(): bool
    {
        try {
            if (DB::connection()->getDriverName() !== 'pgsql') {
                return false;
            }

            $hasTenantUnique = (bool) DB::scalar(
                'SELECT EXISTS (SELECT 1 FROM pg_indexes WHERE schemaname = ? AND tablename = ? AND indexname = ?)',
                ['public', self::TABLE, self::TENANT_UNIQUE]
            );

            if (! $hasTenantUnique) {
                return false;
            }

            $hasGlobal = (bool) DB::scalar(
                'SELECT EXISTS (SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ?)',
                ['public', self::GLOBAL_UNIQUE]
            );

            if ($hasGlobal) {
                return false;
            }

            return ! DB::scalar(
                'SELECT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?)',
                ['public.'.self::TABLE, self::GLOBAL_UNIQUE]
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
            DB::statement(sprintf(
                'DROP INDEX IF EXISTS "%s"',
                self::TENANT_UNIQUE
            ));
            DB::statement(sprintf(
                'ALTER TABLE "%s" DROP CONSTRAINT IF EXISTS "%s"',
                self::TABLE,
                self::TENANT_UNIQUE
            ));

            $hasCrossTenantDuplicates = DB::table(self::TABLE)
                ->select('code')
                ->groupBy('code')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if (! $hasCrossTenantDuplicates) {
                DB::statement(sprintf(
                    'CREATE UNIQUE INDEX IF NOT EXISTS "%s" ON "%s" ("code")',
                    self::GLOBAL_UNIQUE,
                    self::TABLE
                ));
            }

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            try {
                $table->dropUnique(self::TENANT_UNIQUE);
            } catch (Throwable) {
                // Already dropped.
            }
        });
    }
};
