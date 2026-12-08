<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('nas')) {
            return;
        }

        Schema::table('nas', function (Blueprint $table) {
            if (! Schema::hasColumn('nas', 'vendor_type')) {
                $table->string('vendor_type', 32)->default('mikrotik');
            }
            if (! Schema::hasColumn('nas', 'firmware_family')) {
                $table->string('firmware_family', 32)->nullable();
            }
            if (! Schema::hasColumn('nas', 'driver_config')) {
                $table->json('driver_config')->nullable();
            }
        });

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

        Schema::table('nas', function (Blueprint $table) {
            if (Schema::hasIndex('nas', 'nas_vendor_type_idx')) {
                $table->dropIndex('nas_vendor_type_idx');
            }
            if (Schema::hasColumn('nas', 'driver_config')) {
                $table->dropColumn('driver_config');
            }
            if (Schema::hasColumn('nas', 'firmware_family')) {
                $table->dropColumn('firmware_family');
            }
            if (Schema::hasColumn('nas', 'vendor_type')) {
                $table->dropColumn('vendor_type');
            }
        });
    }
};
