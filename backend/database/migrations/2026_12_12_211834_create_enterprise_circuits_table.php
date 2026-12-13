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
        Schema::create('enterprise_circuits', function (Blueprint $table) {
            $table->uuid('circuit_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('circuit_ref', 64)->unique();
            $table->unsignedInteger('committed_bandwidth_mbps');
            $table->decimal('sla_target_availability_pct', 5, 2);
            $table->decimal('monthly_rate_bdt', 12, 2);
            $table->string('status', 32)->default('active');
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('enterprise_circuits');
    }
};
