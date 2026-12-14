<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive completion of the pre-existing `olts` table so it matches the
 * App\Models\Olt contract used by the carrier hardware onboarding CLI
 * (carrier:onboard-hardware) and the OLT Telemetry resource screens.
 *
 * The original table (2026_11_30_070024_align_test_schema_and_seed_tariffs)
 * only carried olt_id/tenant_id/name/vendor/ip_address/status. The onboarding
 * command also persists the SNMP management credentials and management port,
 * which have no column to land in.
 *
 * Reversible: the added columns are dropped again in down().
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('olts')) {
            return;
        }

        Schema::table('olts', function (Blueprint $table): void {
            if (! Schema::hasColumn('olts', 'snmp_community')) {
                $table->string('snmp_community', 128)->nullable();
            }
            if (! Schema::hasColumn('olts', 'management_port')) {
                $table->unsignedInteger('management_port')->nullable();
            }
            if (! Schema::hasColumn('olts', 'auth_user')) {
                $table->string('auth_user', 64)->nullable();
            }
            if (! Schema::hasColumn('olts', 'auth_secret')) {
                $table->string('auth_secret', 255)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('olts')) {
            return;
        }

        Schema::table('olts', function (Blueprint $table): void {
            foreach (['snmp_community', 'management_port', 'auth_user', 'auth_secret'] as $column) {
                if (Schema::hasColumn('olts', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
