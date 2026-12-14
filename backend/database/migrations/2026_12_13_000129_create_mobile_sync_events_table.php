<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive provisioning of `mobile_sync_events`, the offline event queue that
 * backs the field-ops mobile sync and QR scanning endpoint
 * (/api/v1/field-mobile/sync-offline).
 *
 * The table exists only in the raw schema file
 * stage1/sql/18-p2-network-and-field-intelligence.sql and was never converted
 * into a Laravel migration, so every offline sync insert failed with
 * "relation mobile_sync_events does not exist". App\Models\MobileSyncEvent and
 * MobileFieldOpsService already match this shape exactly.
 *
 * Reversible: the table is dropped in down().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mobile_sync_events')) {
            return;
        }

        Schema::create('mobile_sync_events', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->unsignedInteger('tenant_id')->index();
            $table->uuid('technician_id')->index();
            $table->string('device_uuid', 64);
            $table->string('event_type', 64);
            $table->jsonb('event_data');
            $table->timestamp('synced_at')->useCurrent();
        });

        // Composite index mirroring idx_mobile_sync_tech in the raw schema.
        Schema::table('mobile_sync_events', function (Blueprint $table): void {
            $table->index(['technician_id', 'event_type'], 'idx_mobile_sync_tech');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_sync_events');
    }
};
