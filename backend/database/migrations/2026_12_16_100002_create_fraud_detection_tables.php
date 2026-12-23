<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fraud_rules', function (Blueprint $table) {
            $table->uuid('rule_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('name', 128);
            $table->string('category', 64);
            $table->text('description')->nullable();
            $table->json('conditions');
            $table->integer('severity')->default(1);
            $table->decimal('risk_score_weight', 5, 4)->default(1.0000);
            $table->boolean('is_active')->default(true);
            $table->boolean('auto_block')->default(false);
            $table->json('actions')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active', 'category']);
        });

        Schema::create('fraud_cases', function (Blueprint $table) {
            $table->uuid('case_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->nullable()->index();
            $table->uuid('rule_id')->nullable();
            $table->string('case_type', 64);
            $table->decimal('risk_score', 5, 4);
            $table->string('status', 32)->default('open');
            $table->json('evidence')->nullable();
            $table->json('triggered_rules')->nullable();
            $table->text('investigator_notes')->nullable();
            $table->string('assigned_to', 128)->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->string('resolution', 64)->nullable();
            $table->decimal('financial_impact_bdt', 12, 2)->default(0);
            $table->timestamps();

            $table->foreign('rule_id')->references('rule_id')->on('fraud_rules');
            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'subscriber_id']);
            $table->index(['tenant_id', 'risk_score']);
        });

        Schema::create('fraud_risk_scores', function (Blueprint $table) {
            $table->uuid('score_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->decimal('overall_score', 5, 4);
            $table->json('component_scores')->nullable();
            $table->json('top_factors')->nullable();
            $table->string('risk_level', 16)->default('low');
            $table->dateTime('calculated_at');
            $table->timestamps();

            $table->index(['tenant_id', 'subscriber_id', 'calculated_at']);
            $table->index(['tenant_id', 'risk_level']);
        });

        Schema::create('velocity_checks', function (Blueprint $table) {
            $table->uuid('check_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->string('check_type', 64);
            $table->integer('count');
            $table->integer('time_window_minutes');
            $table->decimal('threshold', 10, 2);
            $table->boolean('exceeded')->default(false);
            $table->dateTime('window_start');
            $table->dateTime('window_end');
            $table->timestamps();

            $table->index(['tenant_id', 'subscriber_id', 'check_type', 'window_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('velocity_checks');
        Schema::dropIfExists('fraud_risk_scores');
        Schema::dropIfExists('fraud_cases');
        Schema::dropIfExists('fraud_rules');
    }
};
