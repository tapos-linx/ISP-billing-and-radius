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
        if (! Schema::hasTable('cgnat_session_logs')) {
            Schema::create('cgnat_session_logs', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->string('subscriber_id', 64);
                $table->string('username', 64);
                $table->string('public_ip', 45);
                $table->integer('public_port_start');
                $table->integer('public_port_end');
                $table->string('private_ip', 45);
                $table->unsignedBigInteger('nas_id')->nullable();
                $table->timestamp('session_started_at');
                $table->timestamp('session_ended_at')->nullable();
                $table->text('encrypted_meta')->nullable();
                $table->timestamps();

                $table->primary(['tenant_id', 'id']);
                $table->index(['tenant_id', 'public_ip', 'session_started_at'], 'idx_cgnat_sl_tenant_ip_time');
                $table->index(['tenant_id', 'subscriber_id'], 'idx_cgnat_sl_tenant_sub');
            });

            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE public.cgnat_session_logs ALTER COLUMN public_ip TYPE inet USING public_ip::inet');
                DB::statement('ALTER TABLE public.cgnat_session_logs ALTER COLUMN private_ip TYPE inet USING private_ip::inet');
            }
        }

        if (! Schema::hasTable('compliance_report_audits')) {
            Schema::create('compliance_report_audits', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->string('report_type', 48);
                $table->timestamp('period_start')->nullable();
                $table->timestamp('period_end')->nullable();
                $table->integer('row_count')->default(0);
                $table->char('payload_sha256', 64);
                $table->text('signature_ed25519');
                $table->text('public_key_b64');
                $table->unsignedBigInteger('generated_by')->nullable();
                $table->timestamps();

                $table->primary(['tenant_id', 'id']);
                $table->index(['tenant_id', 'report_type', 'created_at'], 'idx_cra_tenant_type_created');
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasCitus = DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'citus'");
            $hasIspApp = DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'isp_app'");
            $roleClause = $hasIspApp !== null ? 'TO isp_app' : 'TO PUBLIC';

            foreach (['cgnat_session_logs', 'compliance_report_audits'] as $tbl) {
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
        foreach (['compliance_report_audits', 'cgnat_session_logs'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                if (DB::connection()->getDriverName() === 'pgsql') {
                    DB::statement("DROP POLICY IF EXISTS tenant_rls ON public.{$tbl}");
                }
                Schema::dropIfExists($tbl);
            }
        }
    }
};
