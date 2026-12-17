<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_certifications', function (Blueprint $table) {
            $table->uuid('certification_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->unsignedBigInteger('vendor_id')->index();
            $table->string('certification_name', 128);
            $table->string('certification_body', 128);
            $table->string('certification_number', 64)->unique();
            $table->string('scope', 256)->nullable();
            $table->date('issued_date');
            $table->date('expiry_date');
            $table->string('status', 32)->default('valid');
            $table->json('certified_products')->nullable();
            $table->json('certified_regions')->nullable();
            $table->json('document_references')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('vendor_id')->references('id')->on('vendors');
            $table->index(['tenant_id', 'vendor_id', 'status']);
            $table->index(['tenant_id', 'expiry_date', 'status']);
        });

        Schema::create('vendor_compliance_assessments', function (Blueprint $table) {
            $table->uuid('assessment_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->unsignedBigInteger('vendor_id')->index();
            $table->string('assessment_type', 64);
            $table->string('standard', 128);
            $table->decimal('overall_score', 5, 2);
            $table->string('rating', 32);
            $table->json('criteria_scores')->nullable();
            $table->json('findings')->nullable();
            $table->json('recommendations')->nullable();
            $table->date('assessed_date');
            $table->date('next_assessment_due')->nullable();
            $table->string('assessor', 128)->nullable();
            $table->string('status', 32)->default('completed');
            $table->timestamps();

            $table->foreign('vendor_id')->references('id')->on('vendors');
            $table->index(['tenant_id', 'vendor_id', 'assessment_type']);
            $table->index(['tenant_id', 'next_assessment_due']);
        });

        Schema::create('vendor_audit_trails', function (Blueprint $table) {
            $table->uuid('audit_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->unsignedBigInteger('vendor_id')->index();
            $table->string('audit_type', 64);
            $table->string('title', 256);
            $table->text('description')->nullable();
            $table->date('audit_date');
            $table->string('auditor', 128)->nullable();
            $table->string('outcome', 32);
            $table->json('findings')->nullable();
            $table->json('corrective_actions')->nullable();
            $table->date('follow_up_date')->nullable();
            $table->json('attachments')->nullable();
            $table->timestamps();

            $table->foreign('vendor_id')->references('id')->on('vendors');
            $table->index(['tenant_id', 'vendor_id', 'audit_type']);
            $table->index(['tenant_id', 'audit_date']);
        });

        Schema::create('vendor_performance_scorecards', function (Blueprint $table) {
            $table->uuid('scorecard_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->unsignedBigInteger('vendor_id')->index();
            $table->string('period', 16);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('overall_score', 5, 2);
            $table->decimal('delivery_score', 5, 2)->nullable();
            $table->decimal('quality_score', 5, 2)->nullable();
            $table->decimal('support_score', 5, 2)->nullable();
            $table->decimal('cost_score', 5, 2)->nullable();
            $table->decimal('innovation_score', 5, 2)->nullable();
            $table->json('kpi_details')->nullable();
            $table->json('trend_analysis')->nullable();
            $table->string('rating', 32);
            $table->text('executive_summary')->nullable();
            $table->timestamps();

            $table->foreign('vendor_id')->references('id')->on('vendors');
            $table->unique(['tenant_id', 'vendor_id', 'period', 'period_start']);
            $table->index(['tenant_id', 'period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_performance_scorecards');
        Schema::dropIfExists('vendor_audit_trails');
        Schema::dropIfExists('vendor_compliance_assessments');
        Schema::dropIfExists('vendor_certifications');
    }
};
