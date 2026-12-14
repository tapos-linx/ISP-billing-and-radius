<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_webhooks', function (Blueprint $table) {
            $table->id('webhook_id');
            $table->uuid('subscriber_id')->index();
            $table->uuid('invoice_id')->index();
            $table->unsignedInteger('tenant_id')->index();
            $table->string('gateway', 32);
            $table->string('trx_id', 128)->unique();
            $table->decimal('amount_bdt', 10, 2);
            $table->boolean('hmac_verified')->default(false);
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhooks');
    }
};
