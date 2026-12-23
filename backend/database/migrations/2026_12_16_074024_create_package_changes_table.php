<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P0-8: Package Change History table.
 *
 * Stores the history of subscriber plan/package changes initiated through
 * PackageChangeResource, reusing PlanChangeService for pro-rata calculation
 * and application. Supports immediate, scheduled, cancel and approval flows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('tenant_id')->index();
            $table->unsignedInteger('package_id')->nullable()->index();
            $table->string('subscriber_id')->nullable()->index();
            $table->string('change_type', 32)->index(); // immediate | scheduled | cancel | approve
            $table->unsignedInteger('new_tariff_id')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->decimal('net_adjustment_bdt', 12, 2)->default(0.00);
            $table->string('status', 32)->default('pending'); // pending | completed | cancelled | approved
            $table->text('approval_notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_changes');
    }
};
