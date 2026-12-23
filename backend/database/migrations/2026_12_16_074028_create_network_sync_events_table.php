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
        if (! Schema::hasTable('network_sync_events')) {
            Schema::create('network_sync_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('sync_id', 64)->unique();
                $table->string('device_type', 32); // 'olt', 'onu', 'nas', 'cpe'
                $table->string('device_id', 64);
                $table->string('sync_type', 32); // 'provision', 'backup', 'config_push', 'firmware', 'discovery'
                $table->string('status', 32)->default('pending'); // pending, syncing, completed, failed
                $table->integer('attempts')->default(0);
                $table->integer('max_attempts')->default(3);
                $table->json('payload')->nullable();
                $table->json('result')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'status']);
                $table->index(['tenant_id', 'device_type', 'device_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('network_sync_events');
    }
};
