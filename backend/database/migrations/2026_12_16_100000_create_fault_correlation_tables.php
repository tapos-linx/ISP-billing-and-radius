<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fault_correlations', function (Blueprint $table) {
            $table->uuid('correlation_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('correlation_type', 64);
            $table->json('source_alarm_ids');
            $table->uuid('root_cause_alarm_id')->nullable();
            $table->decimal('confidence_score', 5, 4);
            $table->string('status', 32)->default('open');
            $table->text('ai_analysis')->nullable();
            $table->json('affected_resources')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['tenant_id', 'correlation_type']);
        });

        Schema::create('fault_correlation_rules', function (Blueprint $table) {
            $table->uuid('rule_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('name', 128);
            $table->string('alarm_type_pattern', 128);
            $table->integer('time_window_minutes')->default(15);
            $table->integer('min_occurrences')->default(3);
            $table->string('correlation_type', 64);
            $table->decimal('confidence_threshold', 5, 4)->default(0.7500);
            $table->boolean('is_active')->default(true);
            $table->json('action_template')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fault_correlation_rules');
        Schema::dropIfExists('fault_correlations');
    }
};
