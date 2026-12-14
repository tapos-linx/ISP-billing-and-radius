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
        Schema::create('hotspot_vouchers', function (Blueprint $table) {
            $table->uuid('voucher_id')->primary();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->uuid('profile_id');
            $table->string('batch_id');
            $table->string('code');
            $table->string('pin');
            $table->enum('status', ['created', 'used', 'redeemed', 'expired']);
            $table->integer('time_limit_seconds');
            $table->integer('data_limit_bytes');
            $table->integer('rate_limit_down_kbps');
            $table->integer('rate_limit_up_kbps');
            $table->decimal('price_bdt', 12, 2);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('hotspot_vouchers');
    }
};
