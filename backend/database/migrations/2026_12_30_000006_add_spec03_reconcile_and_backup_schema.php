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
        if (! Schema::hasTable('router_reconciliation_queue')) {
            Schema::create('router_reconciliation_queue', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->unsignedBigInteger('nas_id');
                $table->string('subscriber_id', 64)->nullable();
                $table->string('username', 64);
                $table->string('drift_type', 32);
                $table->string('status', 24)->default('pending');
                $table->string('expected_value', 255)->nullable();
                $table->string('actual_value', 255)->nullable();
                $table->integer('attempt_count')->default(0);
                $table->timestamp('next_retry_at')->nullable();
                $table->string('last_error', 255)->nullable();
                $table->string('idempotency_key', 128);
                $table->timestamps();

                $table->primary(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_rrq_tenant_idempotency');
                $table->index(['tenant_id', 'status', 'next_retry_at'], 'idx_rrq_tenant_status_retry');
            });
        }

        if (! Schema::hasTable('router_config_backups')) {
            Schema::create('router_config_backups', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->unsignedBigInteger('nas_id');
                $table->char('checksum_sha256', 64);
                $table->unsignedBigInteger('byte_size');
                $table->string('storage_path', 512);
                $table->string('idempotency_key', 128);
                $table->timestamp('captured_at');
                $table->timestamps();

                $table->primary(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_rcb_tenant_idempotency');
                $table->index(['tenant_id', 'nas_id', 'captured_at'], 'idx_rcb_tenant_nas_captured');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasCitus = DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'citus'");
            $hasIspApp = DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'isp_app'");
            $roleClause = $hasIspApp !== null ? 'TO isp_app' : 'TO PUBLIC';

            foreach (['router_reconciliation_queue', 'router_config_backups'] as $tbl) {
                if ($hasCitus !== null) {
                    $alreadyDist = DB::selectOne(
                        'SELECT 1 AS ok FROM pg_dist_partition WHERE logicalrelid = ?::regclass',
                        ["public.{$tbl}"]
                    );
                    if ($alreadyDist === null) {
                        DB::statement("SELECT create_distributed_table('public.{$tbl}', 'tenant_id')");
                    }
                }

                DB::statement("ALTER TABLE public.{$tbl} ENABLE ROW LEVEL SECURITY");
                DB::statement("ALTER TABLE public.{$tbl} FORCE ROW LEVEL SECURITY");
                DB::statement("DROP POLICY IF EXISTS tenant_rls ON public.{$tbl}");
                DB::statement(<<<SQL
                    CREATE POLICY tenant_rls ON public.{$tbl}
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
    }

    public function down(): void
    {
        foreach (['router_config_backups', 'router_reconciliation_queue'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                if (DB::connection()->getDriverName() === 'pgsql') {
                    DB::statement("DROP POLICY IF EXISTS tenant_rls ON public.{$tbl}");
                }
                Schema::dropIfExists($tbl);
            }
        }
    }
};
