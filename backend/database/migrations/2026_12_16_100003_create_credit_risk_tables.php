<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_profiles', function (Blueprint $table) {
            $table->uuid('profile_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->unique()->index();
            $table->decimal('credit_score', 5, 2)->default(500.00);
            $table->string('credit_tier', 32)->default('standard');
            $table->decimal('credit_limit_bdt', 12, 2)->default(0);
            $table->decimal('available_credit_bdt', 12, 2)->default(0);
            $table->integer('payment_history_months')->default(0);
            $table->integer('on_time_payments')->default(0);
            $table->integer('late_payments_30d')->default(0);
            $table->integer('late_payments_60d')->default(0);
            $table->integer('late_payments_90d')->default(0);
            $table->decimal('total_billed_bdt', 12, 2)->default(0);
            $table->decimal('total_paid_bdt', 12, 2)->default(0);
            $table->decimal('total_outstanding_bdt', 12, 2)->default(0);
            $table->dateTime('last_payment_at')->nullable();
            $table->dateTime('last_calculated_at');
            $table->json('risk_factors')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'credit_tier']);
            $table->index(['tenant_id', 'credit_score']);
        });

        Schema::create('credit_risk_alerts', function (Blueprint $table) {
            $table->uuid('alert_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->string('alert_type', 64);
            $table->string('severity', 16)->default('medium');
            $table->text('message');
            $table->json('context')->nullable();
            $table->boolean('acknowledged')->default(false);
            $table->uuid('acknowledged_by')->nullable();
            $table->dateTime('acknowledged_at')->nullable();
            $table->boolean('auto_resolved')->default(false);
            $table->dateTime('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'subscriber_id', 'alert_type']);
            $table->index(['tenant_id', 'acknowledged', 'severity']);
        });

        Schema::create('payment_behavior_patterns', function (Blueprint $table) {
            $table->uuid('pattern_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->string('pattern_type', 64);
            $table->decimal('value', 10, 4);
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->json('details')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'subscriber_id', 'pattern_type', 'period_start']);
        });

        Schema::create('collection_strategies', function (Blueprint $table) {
            $table->uuid('strategy_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('name', 128);
            $table->string('credit_tier', 32);
            $table->integer('days_overdue_min');
            $table->integer('days_overdue_max');
            $table->json('actions');
            $table->boolean('is_active')->default(true);
            $table->integer('priority')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'credit_tier', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_strategies');
        Schema::dropIfExists('payment_behavior_patterns');
        Schema::dropIfExists('credit_risk_alerts');
        Schema::dropIfExists('credit_profiles');
    }
};
