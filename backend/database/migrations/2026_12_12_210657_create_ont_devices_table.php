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
        Schema::create('ont_devices', function (Blueprint $table) {
            $table->uuid('ont_id')->primary();
            $table->uuid('subscriber_id')->index();
            $table->string('serial_number', 128);
            $table->decimal('rx_power_dbm', 5, 2)->nullable();
            $table->decimal('tx_power_dbm', 5, 2)->nullable();
            $table->string('tr069_device_id', 128)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['subscriber_id', 'serial_number']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ont_devices');
    }
};
