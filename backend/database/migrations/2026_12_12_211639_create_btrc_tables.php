<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('btrc_regulatory_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('report_period', 7)->unique(); // YYYY-MM format
            $table->unsignedInteger('total_active_subscribers')->default(0);
            $table->unsignedInteger('total_expired_subscribers')->default(0);
            $table->unsignedInteger('cgnat_allocated_sessions')->default(0);
            $table->decimal('total_traffic_gb', 12, 2)->default(0);
            $table->string('compliance_status', 32)->default('COMPLIANT');
            $table->string('btrc_tariff_tier', 64)->default('Nationwide ISP Tier-1');
            $table->timestamp('generated_at');
            $table->timestamps();
        });

        Schema::create('btrc_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->string('actor_type', 64);
            $table->string('action', 64);
            $table->ipAddress('framed_ip')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('retained_until')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'subscriber_id']);
            $table->index(['tenant_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('btrc_audit_logs');
        Schema::dropIfExists('btrc_regulatory_reports');
    }
};
