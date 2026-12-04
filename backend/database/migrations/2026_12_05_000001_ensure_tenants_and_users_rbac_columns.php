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
        if (! Schema::hasTable('tenants')) {
            Schema::create('tenants', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 128);
                $table->string('slug', 64)->unique();
                $table->string('type', 32)->default('reseller');
                $table->string('status', 32)->default('active')->index();
                $table->string('ip_pool_cidr', 64)->nullable();
                $table->integer('bandwidth_quota_mbps')->default(1000);
                $table->string('contact_email', 128)->nullable();
                $table->string('contact_phone', 32)->nullable();
                $table->timestamps();
            });

            if (DB::getDriverName() === 'pgsql') {
                try {
                    $hasCitus = DB::selectOne("SELECT 1 FROM pg_proc WHERE proname = 'create_reference_table'");
                    if ($hasCitus) {
                        DB::statement("SELECT create_reference_table('tenants')");
                    }
                } catch (Throwable) {
                    // Already distributed or single-node Postgres
                }
            }

            DB::table('tenants')->insertOrIgnore([
                'id' => 1,
                'name' => 'Primary Carrier Headquarters',
                'slug' => 'carrier-hq',
                'type' => 'carrier',
                'status' => 'active',
                'ip_pool_cidr' => '100.64.0.0/16',
                'bandwidth_quota_mbps' => 100000,
                'contact_email' => 'noc@carrier.net',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (DB::getDriverName() === 'pgsql') {
                try {
                    DB::statement("SELECT setval(pg_get_serial_sequence('tenants', 'id'), COALESCE((SELECT MAX(id) FROM tenants), 1))");
                } catch (Throwable) {
                    // Safe fallback
                }
            }
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                if (! Schema::hasColumn('users', 'tenant_id')) {
                    $table->unsignedInteger('tenant_id')->default(1)->index();
                }
                if (! Schema::hasColumn('users', 'role')) {
                    $table->string('role', 32)->default('subscriber')->index();
                }
                if (! Schema::hasColumn('users', 'status')) {
                    $table->string('status', 32)->default('active');
                }
                if (! Schema::hasColumn('users', 'api_token')) {
                    $table->string('api_token', 128)->nullable()->index();
                }
            });

            DB::table('users')
                ->where('email', 'admin@sbnetworks.bd')
                ->whereIn('role', ['', 'subscriber'])
                ->update([
                    'tenant_id' => 1,
                    'role' => 'SuperAdmin',
                    'status' => 'active',
                ]);
        }
    }

    public function down(): void
    {
        // Non-destructive additive migration
    }
};
