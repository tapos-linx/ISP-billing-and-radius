<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regional_health_snapshots', function (Blueprint $table) {
            $table->uuid('snapshot_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->unsignedInteger('region_id')->index();
            $table->integer('total_subscribers')->default(0);
            $table->integer('active_subscribers')->default(0);
            $table->integer('offline_subscribers')->default(0);
            $table->decimal('overall_availability_pct', 5, 2)->default(100.00);
            $table->decimal('avg_latency_ms', 8, 2)->default(0);
            $table->decimal('avg_packet_loss_pct', 5, 4)->default(0);
            $table->integer('active_alarms')->default(0);
            $table->integer('critical_alarms')->default(0);
            $table->decimal('bandwidth_utilization_pct', 5, 2)->default(0);
            $table->decimal('mrr_bdt', 15, 2)->default(0);
            $table->integer('new_connections_today')->default(0);
            $table->integer('churn_today')->default(0);
            $table->json('pop_metrics')->nullable();
            $table->json('olt_metrics')->nullable();
            $table->json('radius_metrics')->nullable();
            $table->dateTime('captured_at');
            $table->timestamps();

            $table->index(['tenant_id', 'region_id', 'captured_at']);
            $table->unique(['tenant_id', 'region_id', 'captured_at']);
        });

        Schema::create('regional_alerts', function (Blueprint $table) {
            $table->uuid('alert_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->unsignedInteger('region_id')->index();
            $table->string('alert_type', 64);
            $table->string('severity', 16)->default('medium');
            $table->string('title', 256);
            $table->text('description')->nullable();
            $table->json('affected_resources')->nullable();
            $table->json('threshold_breached')->nullable();
            $table->boolean('acknowledged')->default(false);
            $table->uuid('acknowledged_by')->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->boolean('auto_resolved')->default(false);
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('triggered_at');
            $table->timestamps();

            $table->index(['tenant_id', 'region_id', 'severity']);
            $table->index(['tenant_id', 'acknowledged', 'triggered_at']);
        });

        Schema::create('cross_region_incidents', function (Blueprint $table) {
            $table->uuid('incident_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('incident_type', 64);
            $table->string('title', 256);
            $table->text('description')->nullable();
            $table->json('affected_regions');
            $table->json('affected_pops')->nullable();
            $table->string('severity', 16)->default('high');
            $table->string('status', 32)->default('open');
            $table->uuid('lead_investigator')->nullable();
            $table->json('timeline')->nullable();
            $table->json('root_cause_analysis')->nullable();
            $table->json('remediation_actions')->nullable();
            $table->decimal('estimated_impact_bdt', 15, 2)->default(0);
            $table->dateTime('started_at');
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'severity']);
            $table->index(['tenant_id', 'started_at']);
        });

        Schema::create('regional_capacity_forecasts', function (Blueprint $table) {
            $table->uuid('forecast_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->unsignedInteger('region_id')->index();
            $table->string('resource_type', 64);
            $table->string('resource_id', 128);
            $table->decimal('current_utilization_pct', 5, 2);
            $table->decimal('daily_growth_rate_pct', 8, 4);
            $table->integer('days_to_exhaustion');
            $table->decimal('projected_utilization_30d', 5, 2);
            $table->decimal('projected_utilization_90d', 5, 2);
            $table->string('recommended_action', 256);
            $table->string('priority', 16)->default('normal');
            $table->dateTime('forecasted_at');
            $table->timestamps();

            $table->index(['tenant_id', 'region_id', 'resource_type']);
            $table->index(['tenant_id', 'days_to_exhaustion']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('regional_capacity_forecasts');
        Schema::dropIfExists('cross_region_incidents');
        Schema::dropIfExists('regional_alerts');
        Schema::dropIfExists('regional_health_snapshots');
    }
};
