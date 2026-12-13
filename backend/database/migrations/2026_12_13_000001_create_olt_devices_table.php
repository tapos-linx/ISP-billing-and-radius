<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P0-10: create the olt_devices table expected by App\Models\OltDevice,
     * the OltDevice Filament resource, and its Pages.
     *
     * The pre-existing `olts` table (2026_11_30_070024 test-schema alignment)
     * is a different, smaller shape and is not referenced by any application
     * code; this additive migration aligns the schema with the model contract
     * instead of weakening the model/resource to fit the leftover table.
     */
    public function up(): void
    {
        if (! Schema::hasTable('olt_devices')) {
            Schema::create('olt_devices', function (Blueprint $table): void {
                $table->string('olt_device_id', 64)->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('olt_id', 64)->nullable()->index();
                $table->string('name');
                $table->string('vendor', 32)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('snmp_community', 128)->nullable();
                $table->unsignedInteger('management_port')->nullable();
                $table->string('auth_user', 64)->nullable();
                $table->string('auth_secret', 255)->nullable();
                $table->string('status', 32)->default('active')->index();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        Schema::dropIfExists('olt_devices');
    }
};
