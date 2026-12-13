<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Release 2.0 (Epic 1): hotspot voucher lifecycle columns + widened status states.
 *
 * The original create migrations (2026_12_12_000005 / 2026_12_12_193248) omitted the
 * columns the voucher engine actually writes (usage counters, first-login MAC/expiry)
 * and limited status to four legacy states. This additive migration fills the gap
 * without touching the original columns; every statement is guarded and reversible.
 */
return new class extends Migration
{
    /** Original create-migration states first, engine/portal states appended. */
    private const EXTENDED_VOUCHER_STATUSES = [
        'created', 'used', 'redeemed', 'expired',
        'GENERATED', 'PURCHASED', 'ACTIVE', 'DEPLETED', 'active',
    ];

    private const ORIGINAL_VOUCHER_STATUSES = ['created', 'used', 'redeemed', 'expired'];

    public function up(): void
    {
        if (Schema::hasTable('hotspot_profiles') && ! Schema::hasColumn('hotspot_profiles', 'simultaneous_use')) {
            Schema::table('hotspot_profiles', function (Blueprint $table): void {
                $table->integer('simultaneous_use')->nullable()->after('rate_limit_up_kbps');
            });
        }

        if (! Schema::hasTable('hotspot_vouchers')) {
            return;
        }

        if (! Schema::hasColumn('hotspot_vouchers', 'used_time_seconds')) {
            Schema::table('hotspot_vouchers', function (Blueprint $table): void {
                $table->integer('used_time_seconds')->nullable()->default(0)->after('time_limit_seconds');
                $table->bigInteger('used_bytes')->nullable()->default(0)->after('used_time_seconds');
                $table->string('mac_address', 17)->nullable()->after('used_bytes');
                $table->timestamp('first_login_at')->nullable()->after('mac_address');
                $table->timestamp('expires_at')->nullable()->after('first_login_at');
            });
        }

        $this->replaceStatusCheck(self::EXTENDED_VOUCHER_STATUSES);
    }

    public function down(): void
    {
        if (Schema::hasTable('hotspot_vouchers')) {
            $this->replaceStatusCheck(self::ORIGINAL_VOUCHER_STATUSES);

            Schema::table('hotspot_vouchers', function (Blueprint $table): void {
                $table->dropColumn(['used_time_seconds', 'used_bytes', 'mac_address', 'first_login_at', 'expires_at']);
            });
        }

        if (Schema::hasTable('hotspot_profiles') && Schema::hasColumn('hotspot_profiles', 'simultaneous_use')) {
            Schema::table('hotspot_profiles', function (Blueprint $table): void {
                $table->dropColumn('simultaneous_use');
            });
        }
    }

    /**
     * Swap the status CHECK constraint for the given allowed set (pgsql renders
     * $table->enum() as varchar + CHECK, so widening = drop + re-add).
     */
    private function replaceStatusCheck(array $statuses): void
    {
        $constraint = 'hotspot_vouchers_status_check';

        $existing = DB::select(
            "SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = 'hotspot_vouchers'::regclass",
            [$constraint]
        );

        if (empty($existing)) {
            return;
        }

        $quoted = "'".implode("','", $statuses)."'";

        DB::statement("ALTER TABLE hotspot_vouchers DROP CONSTRAINT {$constraint}");
        DB::statement("ALTER TABLE hotspot_vouchers ADD CONSTRAINT {$constraint} CHECK (status::text = ANY (ARRAY[{$quoted}]::text[]))");
    }
};
