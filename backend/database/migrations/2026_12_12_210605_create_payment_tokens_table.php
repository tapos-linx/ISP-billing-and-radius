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
        Schema::create('payment_tokens', function (Blueprint $table) {
            $table->uuid('token_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->string('gateway', 32);
            $table->string('customer_token', 128);
            $table->string('payment_method_token', 128);
            $table->string('card_brand', 32)->nullable();
            $table->string('card_last4', 4)->nullable();
            $table->unsignedInteger('exp_month');
            $table->unsignedInteger('exp_year');
            $table->boolean('is_default')->default(false);
            $table->string('status', 32)->default('active');
            $table->unsignedInteger('retry_count')->default(0);
            $table->timestamp('last_retry_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'subscriber_id']);
            $table->index(['tenant_id', 'gateway']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payment_tokens');
    }
};
