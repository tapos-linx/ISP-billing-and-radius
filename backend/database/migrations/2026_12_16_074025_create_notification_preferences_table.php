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
        if (! Schema::hasTable('notification_preferences')) {
            Schema::create('notification_preferences', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->nullable()->index();
                $table->string('channel', 32); // 'email', 'sms', 'whatsapp', 'push'
                $table->boolean('enabled')->default(true);
                $table->unsignedInteger('priority')->default(100); // Lower = higher priority
                $table->json('quiet_hours')->nullable(); // {"start": "22:00", "end": "08:00", "timezone": "Asia/Dhaka"}
                $table->json('conditions')->nullable(); // Additional conditions for sending
                $table->timestamps();

                $table->unique(['tenant_id', 'subscriber_id', 'channel']);
                $table->index(['tenant_id', 'channel', 'enabled']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
    }
};
