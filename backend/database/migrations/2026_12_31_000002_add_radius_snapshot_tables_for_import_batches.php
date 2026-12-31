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
        if (Schema::hasTable('import_batch_items') && ! Schema::hasColumn('import_batch_items', 'snapshot_schema_version')) {
            Schema::table('import_batch_items', function (Blueprint $table): void {
                $table->unsignedSmallInteger('snapshot_schema_version')->default(1);
            });
        }

        if (! Schema::hasTable('import_batch_item_radius_snapshots')) {
            Schema::create('import_batch_item_radius_snapshots', function (Blueprint $table): void {
                // Match import_batch_items.tenant_id (int4) so Citus colocation succeeds.
                $table->integer('tenant_id');
                $table->uuid('item_id');
                $table->string('table_name', 32);
                $table->string('row_key', 191);
                if (DB::connection()->getDriverName() === 'pgsql') {
                    $table->jsonb('payload_json');
                } else {
                    $table->json('payload_json');
                }
                $table->timestamp('created_at')->useCurrent();

                $table->primary(['tenant_id', 'item_id', 'table_name', 'row_key'], 'pk_ibirs_tenant_item_table_key');
                $table->index(['tenant_id', 'item_id'], 'idx_ibirs_tenant_item');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasCitus = DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'citus'");
            if ($hasCitus !== null) {
                $alreadyDist = DB::selectOne(
                    "SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid = 'public.import_batch_item_radius_snapshots'::regclass"
                );
                if ($alreadyDist === null) {
                    $parentDist = Schema::hasTable('import_batch_items')
                        ? DB::selectOne("SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid = 'public.import_batch_items'::regclass")
                        : null;

                    if ($parentDist !== null) {
                        DB::statement(
                            "SELECT create_distributed_table('public.import_batch_item_radius_snapshots', 'tenant_id', colocate_with => 'public.import_batch_items')"
                        );
                    } else {
                        DB::statement(
                            "SELECT create_distributed_table('public.import_batch_item_radius_snapshots', 'tenant_id')"
                        );
                    }
                }
            }

            DB::statement('ALTER TABLE public.import_batch_item_radius_snapshots ENABLE ROW LEVEL SECURITY');
            DB::statement('ALTER TABLE public.import_batch_item_radius_snapshots FORCE ROW LEVEL SECURITY');

            $hasIspApp = DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'isp_app'");
            $roleClause = $hasIspApp !== null ? 'TO isp_app' : 'TO PUBLIC';

            DB::statement('DROP POLICY IF EXISTS tenant_rls ON public.import_batch_item_radius_snapshots');
            DB::statement(<<<SQL
                CREATE POLICY tenant_rls ON public.import_batch_item_radius_snapshots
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
        if (Schema::hasTable('import_batch_item_radius_snapshots')) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('DROP POLICY IF EXISTS tenant_rls ON public.import_batch_item_radius_snapshots');
            }
            Schema::dropIfExists('import_batch_item_radius_snapshots');
        }

        if (Schema::hasTable('import_batch_items') && Schema::hasColumn('import_batch_items', 'snapshot_schema_version')) {
            Schema::table('import_batch_items', function (Blueprint $table): void {
                $table->dropColumn('snapshot_schema_version');
            });
        }
    }
};
