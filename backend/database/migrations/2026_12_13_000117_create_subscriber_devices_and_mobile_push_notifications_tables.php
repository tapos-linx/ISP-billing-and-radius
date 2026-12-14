<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, reversible schema repair for the Release 2.2 mobile self-care stack.
 *
 * The shipped models (App\Models\SubscriberDevice, App\Models\MobilePushNotification)
 * and MobilePushService / MobileSelfCareController read and write two tables that
 * no earlier migration creates:
 *  - subscriber_devices (device registration, FCM/APNs tokens, biometric key)
 *  - mobile_push_notifications (push dispatch audit trail)
 *
 * Every operation is guarded by hasTable/hasColumn so the migration is
 * idempotent and safe to re-run. `down()` fully reverses the additive change
 * and is only ever executed by an explicit rollback. Both tables stay local
 * (non-Citus-distributed) to match the distribution map in
 * 2026_12_09_000003_add_citus_extension_and_distributed_tables.php, which
 * distributes subscribers, radcheck, radreply and radacct only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscriber_devices')) {
            Schema::create('subscriber_devices', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->uuid('subscriber_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('device_uuid', 128);
                $table->string('platform', 32)->default('android');
                $table->string('fcm_token', 512)->nullable();
                $table->string('apns_token', 512)->nullable();
                $table->string('device_name', 128)->nullable();
                $table->string('app_version', 32)->nullable();
                $table->text('biometric_public_key')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->unique(['subscriber_id', 'device_uuid']);
                $table->index(['tenant_id', 'subscriber_id']);
            });
        }

        if (! Schema::hasTable('mobile_push_notifications')) {
            Schema::create('mobile_push_notifications', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->uuid('subscriber_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('device_uuid', 128);
                $table->string('channel', 32)->index();
                $table->string('title', 255);
                $table->text('body')->nullable();
                $table->json('data_payload')->nullable();
                $table->string('status', 32)->default('queued');
                $table->string('fcm_message_id', 255)->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['tenant_id', 'subscriber_id']);
                $table->index(['tenant_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_push_notifications');
        Schema::dropIfExists('subscriber_devices');
    }
};
