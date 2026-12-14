<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, reversible schema repair for the network operations / IPAM stack.
 *
 * Production write-paths touch schema no earlier migration creates:
 *  - OltManagerService::provision() stamps onus.last_seen_at.
 *  - DevicePollingService::pollDevice() inserts into device_metrics
 *    (App\Models\DeviceMetric, non-Citus-distributed).
 *  - IpamService records/releases/reads ip_assignment_history.released_at
 *    for BTRC forensic abuse lookup.
 *
 * Every operation is guarded by hasTable/hasColumn so the migration is
 * idempotent and safe to re-run. `down()` fully reverses the additive change
 * and is only ever executed by an explicit rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('onus') && ! Schema::hasColumn('onus', 'last_seen_at')) {
            Schema::table('onus', function (Blueprint $table): void {
                $table->timestamp('last_seen_at')->nullable();
            });
        }

        if (! Schema::hasTable('device_metrics')) {
            Schema::create('device_metrics', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->uuid('device_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->decimal('icmp_latency_ms', 10, 3)->nullable();
                $table->decimal('packet_loss_percent', 10, 3)->nullable();
                $table->decimal('cpu_utilization_percent', 10, 3)->nullable();
                $table->decimal('ram_utilization_percent', 10, 3)->nullable();
                $table->integer('uptime_seconds')->nullable();
                $table->timestamp('polled_at')->nullable();

                $table->index(['tenant_id', 'device_id']);
                $table->index(['tenant_id', 'polled_at']);
            });
        }

        if (Schema::hasTable('ip_assignment_history') && ! Schema::hasColumn('ip_assignment_history', 'released_at')) {
            Schema::table('ip_assignment_history', function (Blueprint $table): void {
                $table->timestamp('released_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ip_assignment_history') && Schema::hasColumn('ip_assignment_history', 'released_at')) {
            Schema::table('ip_assignment_history', function (Blueprint $table): void {
                $table->dropColumn('released_at');
            });
        }

        Schema::dropIfExists('device_metrics');

        if (Schema::hasTable('onus') && Schema::hasColumn('onus', 'last_seen_at')) {
            Schema::table('onus', function (Blueprint $table): void {
                $table->dropColumn('last_seen_at');
            });
        }
    }
};
