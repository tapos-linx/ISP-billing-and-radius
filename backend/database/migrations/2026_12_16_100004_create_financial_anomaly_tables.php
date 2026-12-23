<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_anomaly_rules', function (Blueprint $table) {
            $table->uuid('rule_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('name', 128);
            $table->string('category', 64);
            $table->text('description')->nullable();
            $table->json('detection_config');
            $table->decimal('threshold_value', 15, 4);
            $table->string('threshold_operator', 16)->default('>');
            $table->integer('lookback_days')->default(30);
            $table->string('severity', 16)->default('medium');
            $table->boolean('is_active')->default(true);
            $table->json('notification_channels')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active', 'category']);
        });

        Schema::create('financial_anomalies', function (Blueprint $table) {
            $table->uuid('anomaly_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('rule_id')->nullable();
            $table->string('entity_type', 64);
            $table->uuid('entity_id')->index();
            $table->string('anomaly_type', 64);
            $table->decimal('expected_value', 15, 4);
            $table->decimal('actual_value', 15, 4);
            $table->decimal('deviation_pct', 8, 4);
            $table->decimal('financial_impact_bdt', 15, 2)->default(0);
            $table->string('severity', 16)->default('medium');
            $table->string('status', 32)->default('open');
            $table->json('context')->nullable();
            $table->text('investigator_notes')->nullable();
            $table->uuid('assigned_to')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->string('resolution', 64)->nullable();
            $table->dateTime('detected_at');
            $table->timestamps();

            $table->foreign('rule_id')->references('rule_id')->on('financial_anomaly_rules');
            $table->index(['tenant_id', 'entity_type', 'entity_id']);
            $table->index(['tenant_id', 'status', 'severity']);
            $table->index(['tenant_id', 'detected_at']);
        });

        Schema::create('revenue_leakage_trackers', function (Blueprint $table) {
            $table->uuid('tracker_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('leakage_category', 64);
            $table->string('description', 256);
            $table->decimal('estimated_monthly_loss_bdt', 12, 2);
            $table->decimal('confirmed_loss_bdt', 12, 2)->default(0);
            $table->string('status', 32)->default('investigating');
            $table->json('evidence')->nullable();
            $table->json('remediation_plan')->nullable();
            $table->dateTime('detected_at');
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'leakage_category']);
        });

        Schema::create('billing_reconciliation_gaps', function (Blueprint $table) {
            $table->uuid('gap_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('source_system', 64);
            $table->string('target_system', 64);
            $table->string('reconciliation_type', 64);
            $table->decimal('source_total_bdt', 15, 2);
            $table->decimal('target_total_bdt', 15, 2);
            $table->decimal('variance_bdt', 15, 2);
            $table->decimal('variance_pct', 8, 4);
            $table->integer('source_count');
            $table->integer('target_count');
            $table->integer('count_variance');
            $table->string('status', 32)->default('open');
            $table->json('sample_discrepancies')->nullable();
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->dateTime('detected_at');
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'reconciliation_type', 'status']);
            $table->index(['tenant_id', 'period_start', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_reconciliation_gaps');
        Schema::dropIfExists('revenue_leakage_trackers');
        Schema::dropIfExists('financial_anomalies');
        Schema::dropIfExists('financial_anomaly_rules');
    }
};
