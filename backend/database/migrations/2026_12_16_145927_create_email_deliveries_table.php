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
        Schema::create('email_deliveries', function (Blueprint $table) {
            $table->string('email_delivery_id')->primary();
            $table->string('subscriber_id')->nullable()->index();
            $table->string('email');
            $table->string('subject');
            $table->text('body');
            $table->string('status', 32)->default('queued')->index();
            $table->string('gateway_message_id')->nullable()->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(3);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->text('error_message')->nullable();
            $table->string('batch_id')->nullable()->index();
            $table->string('template_id')->nullable();
            $table->timestamps();

            $table->index(['subscriber_id', 'status']);
            $table->index(['batch_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_deliveries');
    }
};
