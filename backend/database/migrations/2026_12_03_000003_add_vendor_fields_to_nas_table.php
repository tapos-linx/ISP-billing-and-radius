<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nas')) {
            return;
        }

        // Citus-safe: Use ALTER TABLE ... ADD COLUMN IF NOT EXISTS
        // vendor_type: mikrotik, cisco, huawei, juniper, accel_ppp, olt_tr069
        DB::statement("ALTER TABLE nas ADD COLUMN IF NOT EXISTS vendor_type varchar(32) NOT NULL DEFAULT 'mikrotik'");

        // firmware_family: routeros7, ios_xe, vrp8, junos23, accel_ppp_1_12, omci_tr069
        DB::statement('ALTER TABLE nas ADD COLUMN IF NOT EXISTS firmware_family varchar(32) NULL');

        // driver_config: JSONB for vendor-specific config (ports, credentials, timeouts, retries)
        DB::statement('ALTER TABLE nas ADD COLUMN IF NOT EXISTS driver_config jsonb NULL');

        // Update existing vendor column to vendor_type if vendor exists
        if (Schema::hasColumn('nas', 'vendor')) {
            DB::statement("UPDATE nas SET vendor_type = vendor WHERE vendor IS NOT NULL AND vendor <> ''");
        }

        // Add index for vendor_type lookups
        if (! Schema::hasIndex('nas', 'nas_vendor_type_idx')) {
            DB::statement('CREATE INDEX IF NOT EXISTS nas_vendor_type_idx ON nas (vendor_type)');
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('nas')) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS nas_vendor_type_idx');
        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS driver_config');
        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS firmware_family');
        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS vendor_type');
    }
};
