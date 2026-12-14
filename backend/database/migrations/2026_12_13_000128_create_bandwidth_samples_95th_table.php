<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive provisioning of `bandwidth_samples_95th`, the periodic sample table
 * consumed by the 95th-percentile burstable billing flow.
 *
 * App\Models\BandwidthSample95th and the enterprise circuit sample endpoints
 * (/api/v1/enterprise/circuits/{circuit}/samples) already write and read this
 * table, but no previous migration created it, so every sample insert failed
 * with "relation bandwidth_samples_95th does not exist".
 *
 * Reversible: the table is dropped in down().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bandwidth_samples_95th')) {
            return;
        }

        Schema::create('bandwidth_samples_95th', function (Blueprint $table): void {
            $table->bigIncrements('sample_id');
            $table->uuid('circuit_id')->index();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->timestamp('sampled_at');
            $table->decimal('in_mbps', 10, 2)->default(0);
            $table->decimal('out_mbps', 10, 2)->default(0);
            $table->decimal('peak_mbps', 10, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bandwidth_samples_95th');
    }
};
