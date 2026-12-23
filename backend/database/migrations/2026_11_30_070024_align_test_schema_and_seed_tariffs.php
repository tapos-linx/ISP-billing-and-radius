<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (Schema::hasTable('subscribers') && ! Schema::hasColumn('subscribers', 'auto_pay_enabled')) {
            Schema::table('subscribers', function (Blueprint $table): void {
                $table->boolean('auto_pay_enabled')->default(false);
            });
        }

        if (Schema::hasTable('nas') && ! Schema::hasColumn('nas', 'tenant_id')) {
            Schema::table('nas', function (Blueprint $table): void {
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
            });
        }

        if (! Schema::hasTable('ip_pools')) {
            Schema::create('ip_pools', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('pool_name');
                $table->string('subnet_cidr');
                $table->string('gateway_ip')->nullable();
                $table->string('range_start')->nullable();
                $table->string('range_end')->nullable();
                $table->unsignedInteger('total_ips')->default(0);
                $table->unsignedInteger('allocated_ips')->default(0);
                $table->string('status')->default('active');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('olts')) {
            Schema::create('olts', function (Blueprint $table): void {
                $table->id();
                $table->uuid('olt_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('name');
                $table->string('vendor')->nullable();
                $table->string('ip_address')->nullable();
                $table->string('status')->default('online');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('network_devices')) {
            Schema::create('network_devices', function (Blueprint $table): void {
                $table->id();
                $table->uuid('device_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('name');
                $table->string('device_type')->nullable();
                $table->string('ip_address')->nullable();
                $table->string('status')->default('online');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ip_assignment_history')) {
            Schema::create('ip_assignment_history', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('subscriber_id')->nullable()->index();
                $table->string('framed_ip')->nullable();
                $table->string('delegated_ipv6_prefix')->nullable();
                $table->string('nas_ip')->nullable();
                $table->string('mac_address')->nullable();
                $table->string('session_id')->nullable();
                $table->timestamp('assigned_at')->nullable();
                $table->timestamp('retained_until')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('dial_plan_rates')) {
            Schema::create('dial_plan_rates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('prefix')->nullable();
                $table->decimal('rate_per_minute', 10, 4)->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('onus')) {
            Schema::create('onus', function (Blueprint $table): void {
                $table->id();
                $table->uuid('onu_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('olt_id')->nullable();
                $table->string('subscriber_id')->nullable();
                $table->string('pon_port')->nullable();
                $table->unsignedInteger('onu_index')->nullable();
                $table->unsignedInteger('vlan_id')->nullable();
                $table->string('serial_number')->nullable();
                $table->string('status')->default('online');
                $table->decimal('rx_power_dbm', 6, 2)->nullable();
                $table->decimal('tx_power_dbm', 6, 2)->nullable();
                $table->unsignedInteger('distance_m')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('network_alarms')) {
            Schema::create('network_alarms', function (Blueprint $table): void {
                $table->bigIncrements('alarm_id');
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('device_id')->nullable();
                $table->string('alarm_type');
                $table->string('severity')->default('warning');
                $table->string('status')->default('active');
                $table->timestamp('detected_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('tariffs')) {
            $cols = Schema::getColumnListing('tariffs');
            $pkCol = in_array('tariff_id', $cols, true) ? 'tariff_id' : 'id';
            foreach ([1, 101] as $tariffId) {
                $exists = DB::table('tariffs')->where($pkCol, $tariffId)->exists();
                if (! $exists) {
                    $row = [$pkCol => $tariffId];
                    if (in_array('tenant_id', $cols, true)) {
                        $row['tenant_id'] = 1;
                    }
                    if (in_array('name', $cols, true)) {
                        $row['name'] = "Default Tariff {$tariffId}";
                    }
                    if (in_array('rate_limit', $cols, true)) {
                        $row['rate_limit'] = '20M/20M';
                    }
                    if (in_array('price_bdt', $cols, true)) {
                        $row['price_bdt'] = 1000.00;
                    }
                    if (in_array('validity_days', $cols, true)) {
                        $row['validity_days'] = 30;
                    }
                    if (in_array('price', $cols, true)) {
                        $row['price'] = 1000;
                    }
                    if (in_array('monthly_price', $cols, true)) {
                        $row['monthly_price'] = 1000;
                    }
                    if (in_array('speed_down_mbps', $cols, true)) {
                        $row['speed_down_mbps'] = 20;
                    }
                    if (in_array('speed_up_mbps', $cols, true)) {
                        $row['speed_up_mbps'] = 20;
                    }
                    if (in_array('bandwidth_profile', $cols, true)) {
                        $row['bandwidth_profile'] = '20M/20M';
                    }
                    if (in_array('is_active', $cols, true)) {
                        $row['is_active'] = true;
                    }
                    if (in_array('created_at', $cols, true)) {
                        $row['created_at'] = now();
                    }
                    if (in_array('updated_at', $cols, true)) {
                        $row['updated_at'] = now();
                    }
                    DB::table('tariffs')->insert($row);
                }
            }

            // Advance the tariff_id sequence past the fixed IDs seeded above so
            // the first auto-increment insert (e.g. Tariff::firstOrCreate()->create())
            // does not collide with tariff_id = 1 on a fresh Citus database.
            // Nested inside `if (Schema::hasTable('tariffs'))` above so the table
            // existence check is not repeated (which PHPStan flags as always-true).
            if (DB::connection()->getDriverName() === 'pgsql' && Schema::hasColumn('tariffs', 'tariff_id')) {
                DB::statement("SELECT setval('tariffs_tariff_id_seq', COALESCE((SELECT MAX(tariff_id) FROM tariffs), 1), true)");
            }
        }
    }

    public function down(): void
    {
        foreach (['network_alarms', 'onus', 'dial_plan_rates', 'ip_assignment_history', 'network_devices', 'olts', 'ip_pools'] as $tbl) {
            Schema::dropIfExists($tbl);
        }
    }
};
