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
        if (! Schema::hasTable('notification_logs')) {
            Schema::create('notification_logs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->nullable()->index();
                $table->string('channel', 32); // 'email', 'sms', 'whatsapp', 'push'
                $table->string('recipient', 255);
                $table->string('template_code', 64)->nullable();
                $table->text('content');
                $table->string('subject', 255)->nullable();
                $table->string('status', 32)->default('queued'); // queued, sent, delivered, failed
                $table->string('external_id', 255)->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'channel', 'status']);
                $table->index(['tenant_id', 'subscriber_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
    }
};
