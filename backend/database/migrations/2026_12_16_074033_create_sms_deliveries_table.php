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
        if (! Schema::hasTable('sms_deliveries')) {
            Schema::create('sms_deliveries', function (Blueprint $table) {
                $table->string('sms_delivery_id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('subscriber_id')->nullable()->index();
                $table->string('gateway', 32);
                $table->string('phone_number', 20);
                $table->text('message');
                $table->string('status', 32)->default('queued')->index(); // queued, sent, delivered, failed, expired
                $table->string('gateway_message_id')->nullable()->index();
                $table->unsignedInteger('attempts')->default(0);
                $table->unsignedInteger('max_attempts')->default(3);
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('delivered_at')->nullable();
                $table->text('error_message')->nullable();
                $table->string('batch_id')->nullable()->index();
                $table->string('template_id')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'subscriber_id']);
                $table->index(['tenant_id', 'status']);
                $table->index(['gateway', 'gateway_message_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sms_deliveries');
    }
};
