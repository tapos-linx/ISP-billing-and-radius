<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLE = 'payment_gateway_configs';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('tenant_id');
                $table->string('provider', 32);
                $table->boolean('is_active')->default(false);
                $table->boolean('is_sandbox')->default(true);
                // Stored as encrypted JSON text via Eloquent `encrypted:array` cast.
                $table->text('credentials')->nullable();
                // Stored as encrypted text via Eloquent `encrypted` cast.
                $table->text('webhook_secret_encrypted')->nullable();
                $table->timestamps();

                // Citus-safe composite unique & lookup indexes (include tenant_id).
                $table->unique(['tenant_id', 'provider'], 'payment_gateway_configs_tenant_provider_unique');
                $table->index(['tenant_id', 'is_active'], 'payment_gateway_configs_tenant_active_index');
            });
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Citus rejects CREATE POLICY on any table listed in pg_dist_partition.
        if ($this->isCitusTrackedTable(self::TABLE)) {
            return;
        }

        $rls = DB::selectOne(
            "SELECT c.relrowsecurity, c.relforcerowsecurity
             FROM pg_class c
             JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = 'public' AND c.relname = ?",
            [self::TABLE]
        );
        $hasPolicy = DB::selectOne(
            "SELECT 1 FROM pg_policies WHERE schemaname = 'public' AND tablename = ? AND policyname = 'tenant_rls'",
            [self::TABLE]
        ) !== null;

        if ($rls && $rls->relrowsecurity && $rls->relforcerowsecurity && $hasPolicy) {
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
        if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasTable(self::TABLE) && ! $this->isCitusTrackedTable(self::TABLE)) {
            $quoted = '"'.self::TABLE.'"';
            DB::statement("DROP POLICY IF EXISTS tenant_rls ON {$quoted}");
            DB::statement("ALTER TABLE {$quoted} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$quoted} DISABLE ROW LEVEL SECURITY");
        }

        Schema::dropIfExists(self::TABLE);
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
