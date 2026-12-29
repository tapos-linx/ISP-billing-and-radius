<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('import_batches')) {
            Schema::table('import_batches', function (Blueprint $table): void {
                if (! Schema::hasColumn('import_batches', 'preview_payload')) {
                    $table->json('preview_payload')->nullable();
                }
                if (! Schema::hasColumn('import_batches', 'applied_at')) {
                    $table->timestamp('applied_at')->nullable();
                }
                if (! Schema::hasColumn('import_batches', 'rolled_back_at')) {
                    $table->timestamp('rolled_back_at')->nullable();
                }
                if (! Schema::hasColumn('import_batches', 'rollback_reason')) {
                    $table->string('rollback_reason', 255)->nullable();
                }
            });
        }

        if (! Schema::hasTable('import_batch_items')) {
            Schema::create('import_batch_items', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->string('batch_id', 64);
                $table->string('entity_type', 32)->default('subscriber');
                $table->string('entity_id', 64);
                $table->string('username', 64);
                $table->string('action', 16); // created, updated
                $table->json('prior_snapshot')->nullable();
                $table->json('applied_snapshot')->nullable();
                $table->boolean('radius_synced')->default(false);
                $table->string('rollback_status', 24)->default('applied'); // applied, rolled_back
                $table->timestamp('rolled_back_at')->nullable();
                $table->timestamps();

                $table->primary(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'batch_id', 'username'], 'uq_ibi_tenant_batch_username');
                $table->index(['tenant_id', 'batch_id', 'rollback_status'], 'idx_ibi_tenant_batch_status');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasCitus = DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'citus'");
            if ($hasCitus !== null) {
                $alreadyDist = DB::selectOne(
                    "SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid = 'public.import_batch_items'::regclass"
                );
                if ($alreadyDist === null) {
                    DB::statement("SELECT create_distributed_table('public.import_batch_items', 'tenant_id')");
                }
            }

            DB::statement('ALTER TABLE public.import_batch_items ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE public.import_batch_items FORCE ROW LEVEL SECURITY');

            $hasIspApp = DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'isp_app'");
            $roleClause = $hasIspApp !== null ? 'TO isp_app' : 'TO PUBLIC';

            DB::statement('DROP POLICY IF EXISTS tenant_rls ON public.import_batch_items');
            DB::statement(<<<SQL
                CREATE POLICY tenant_rls ON public.import_batch_items
                    AS PERMISSIVE
                    FOR ALL
                    {$roleClause}
                    USING (
                        current_setting('app.is_super_admin', true) = 'true'
                        OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
                    )
                    WITH CHECK (
                        current_setting('app.is_super_admin', true) = 'true'
                        OR tenant_id = NULLIF(current_setting('app.current_tenant_id', true), '')::bigint
                    )
            SQL);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('import_batch_items')) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('DROP POLICY IF EXISTS tenant_rls ON public.import_batch_items');
            }
            Schema::dropIfExists('import_batch_items');
        }

        if (Schema::hasTable('import_batches')) {
            Schema::table('import_batches', function (Blueprint $table): void {
                foreach (['preview_payload', 'applied_at', 'rolled_back_at', 'rollback_reason'] as $col) {
                    if (Schema::hasColumn('import_batches', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
