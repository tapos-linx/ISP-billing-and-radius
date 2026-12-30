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
        if (! Schema::hasTable('onu_optical_telemetry')) {
            Schema::create('onu_optical_telemetry', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->unsignedBigInteger('olt_id')->nullable();
                $table->unsignedBigInteger('onu_id')->nullable();
                $table->string('serial_number', 64);
                $table->string('pon_port', 32)->nullable();
                $table->string('vendor', 16);
                $table->decimal('rx_power_dbm', 6, 2)->nullable();
                $table->decimal('tx_power_dbm', 6, 2)->nullable();
                $table->decimal('temperature_c', 5, 2)->nullable();
                $table->string('last_down_cause', 64)->nullable();
                $table->string('status', 24)->default('online');
                $table->timestamp('observed_at');
                $table->timestamps();

                $table->primary(['tenant_id', 'id']);
                $table->index(['tenant_id', 'serial_number', 'observed_at'], 'idx_oot_tenant_serial_obs');
                $table->index(['tenant_id', 'olt_id', 'pon_port'], 'idx_oot_tenant_olt_port');
            });

            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement(
                    "ALTER TABLE public.onu_optical_telemetry
                     ADD CONSTRAINT chk_oot_vendor
                     CHECK (vendor IN ('vsol', 'bdcom', 'cdata', 'huawei', 'zte'))"
                );
            }
        }

        if (! Schema::hasTable('onu_fault_events')) {
            Schema::create('onu_fault_events', function (Blueprint $table): void {
                $table->uuid('id');
                $table->integer('tenant_id');
                $table->unsignedBigInteger('olt_id')->nullable();
                $table->string('onu_serial', 64);
                $table->string('pon_port', 32)->nullable();
                $table->string('vendor', 16);
                $table->string('fault_type', 24);
                $table->decimal('confidence', 4, 2);
                $table->jsonb('evidence');
                $table->timestamp('detected_at');
                $table->string('idempotency_key', 128);
                $table->timestamps();

                $table->primary(['tenant_id', 'id']);
                $table->unique(['tenant_id', 'idempotency_key'], 'uq_ofe_tenant_idempotency');
                $table->index(['tenant_id', 'fault_type', 'detected_at'], 'idx_ofe_tenant_type_det');
            });

            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::statement(
                    "ALTER TABLE public.onu_fault_events
                     ADD CONSTRAINT chk_ofe_vendor
                     CHECK (vendor IN ('vsol', 'bdcom', 'cdata', 'huawei', 'zte'))"
                );
                DB::statement(
                    "ALTER TABLE public.onu_fault_events
                     ADD CONSTRAINT chk_ofe_fault_type
                     CHECK (fault_type IN ('dying_gasp', 'fiber_cut', 'signal_degraded', 'unknown'))"
                );
            }
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            $hasCitus = DB::selectOne("SELECT 1 AS ok FROM pg_extension WHERE extname = 'citus'");
            $hasIspApp = DB::selectOne("SELECT 1 AS ok FROM pg_roles WHERE rolname = 'isp_app'");
            $roleClause = $hasIspApp !== null ? 'TO isp_app' : 'TO PUBLIC';

            foreach (['onu_optical_telemetry', 'onu_fault_events'] as $tbl) {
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
        foreach (['onu_fault_events', 'onu_optical_telemetry'] as $tbl) {
            if (Schema::hasTable($tbl)) {
                if (DB::connection()->getDriverName() === 'pgsql') {
                    DB::statement("DROP POLICY IF EXISTS tenant_rls ON public.{$tbl}");
                }
                Schema::dropIfExists($tbl);
            }
        }
    }
};
