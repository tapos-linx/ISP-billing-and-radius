<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, reversible schema repair for the Phase 3 network intelligence stack.
 *
 * Shipped models/services (BgpPeer, BgpTelemetry, DnsSinkholeRule,
 * DnsSinkholeHit, OtdrTrace, CapacityForecast) read and write tables/columns
 * no earlier migration creates:
 *  - bgp_peers / bgp_telemetry (peering + telemetry + IXP ratio analysis)
 *  - dns_sinkhole_rules / dns_sinkhole_hits (BTRC regulatory filtering audit)
 *  - otdr_traces.optical_wavelength_nm, .pulse_width_ns, .traced_at
 *  - capacity_forecasts.forecast_id, .forecasted_at
 *
 * Every operation is guarded by hasTable/hasColumn so the migration is
 * idempotent and safe to re-run. `down()` fully reverses the additive change
 * and is only ever executed by an explicit rollback. All four new tables stay
 * local (non-Citus-distributed) to match the distribution map in
 * 2026_12_09_000003_add_citus_extension_and_distributed_tables.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bgp_peers')) {
            Schema::create('bgp_peers', function (Blueprint $table): void {
                $table->uuid('peer_id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('peer_name', 191);
                $table->string('peer_type', 32)->default('ixp');
                $table->integer('remote_asn');
                $table->string('remote_ip', 45);
                $table->string('local_ip', 45);
                $table->string('status', 32)->default('established');
                $table->integer('prefixes_received')->default(0);
                $table->timestamp('created_at')->nullable();

                $table->index(['tenant_id', 'peer_type']);
            });
        }

        if (! Schema::hasTable('bgp_telemetry')) {
            Schema::create('bgp_telemetry', function (Blueprint $table): void {
                $table->bigIncrements('telemetry_id');
                $table->uuid('peer_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->bigInteger('in_bps')->default(0);
                $table->bigInteger('out_bps')->default(0);
                $table->integer('uptime_seconds')->default(3600);
                $table->integer('flaps_count')->default(0);
                $table->timestamp('sampled_at')->nullable();

                $table->index(['tenant_id', 'peer_id']);
            });
        }

        if (! Schema::hasTable('dns_sinkhole_rules')) {
            Schema::create('dns_sinkhole_rules', function (Blueprint $table): void {
                $table->uuid('rule_id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('domain', 255);
                $table->string('category', 64);
                $table->string('sinkhole_ip', 45);
                $table->boolean('is_active')->default(true);
                $table->timestamp('created_at')->nullable();

                $table->index(['tenant_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('dns_sinkhole_hits')) {
            Schema::create('dns_sinkhole_hits', function (Blueprint $table): void {
                $table->bigIncrements('hit_id');
                $table->uuid('rule_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('client_ip', 45);
                $table->string('queried_domain', 255);
                $table->timestamp('blocked_at')->nullable();

                $table->index(['tenant_id', 'blocked_at']);
            });
        }

        if (Schema::hasTable('otdr_traces')) {
            if (! Schema::hasColumn('otdr_traces', 'optical_wavelength_nm')) {
                Schema::table('otdr_traces', function (Blueprint $table): void {
                    $table->integer('optical_wavelength_nm')->nullable();
                });
            }

            if (! Schema::hasColumn('otdr_traces', 'pulse_width_ns')) {
                Schema::table('otdr_traces', function (Blueprint $table): void {
                    $table->integer('pulse_width_ns')->nullable();
                });
            }

            if (! Schema::hasColumn('otdr_traces', 'traced_at')) {
                Schema::table('otdr_traces', function (Blueprint $table): void {
                    $table->timestamp('traced_at')->nullable();
                });
            }
        }

        if (Schema::hasTable('capacity_forecasts')) {
            if (! Schema::hasColumn('capacity_forecasts', 'forecast_id')) {
                Schema::table('capacity_forecasts', function (Blueprint $table): void {
                    $table->uuid('forecast_id')->nullable();
                });
            }

            if (! Schema::hasColumn('capacity_forecasts', 'forecasted_at')) {
                Schema::table('capacity_forecasts', function (Blueprint $table): void {
                    $table->timestamp('forecasted_at')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('capacity_forecasts')) {
            if (Schema::hasColumn('capacity_forecasts', 'forecasted_at')) {
                Schema::table('capacity_forecasts', function (Blueprint $table): void {
                    $table->dropColumn('forecasted_at');
                });
            }

            if (Schema::hasColumn('capacity_forecasts', 'forecast_id')) {
                Schema::table('capacity_forecasts', function (Blueprint $table): void {
                    $table->dropColumn('forecast_id');
                });
            }
        }

        if (Schema::hasTable('otdr_traces')) {
            foreach (['traced_at', 'pulse_width_ns', 'optical_wavelength_nm'] as $column) {
                if (Schema::hasColumn('otdr_traces', $column)) {
                    Schema::table('otdr_traces', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        Schema::dropIfExists('dns_sinkhole_hits');
        Schema::dropIfExists('dns_sinkhole_rules');
        Schema::dropIfExists('bgp_telemetry');
        Schema::dropIfExists('bgp_peers');
    }
};
