<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, reversible schema repair: DevicePollingService stamps
 * network_devices.last_polled_at after each SNMP poll, a column absent from
 * the shipped create_network_devices_table migration.
 *
 * Guarded by hasTable/hasColumn so it is idempotent and safe to re-run;
 * `down()` reverses the additive column and is only executed explicitly.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('network_devices') && ! Schema::hasColumn('network_devices', 'last_polled_at')) {
            Schema::table('network_devices', function (Blueprint $table): void {
                $table->timestamp('last_polled_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('network_devices') && Schema::hasColumn('network_devices', 'last_polled_at')) {
            Schema::table('network_devices', function (Blueprint $table): void {
                $table->dropColumn('last_polled_at');
            });
        }
    }
};
