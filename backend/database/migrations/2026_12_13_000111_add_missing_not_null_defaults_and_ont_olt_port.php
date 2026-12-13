<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, reversible schema repair for tests blocked by NOT NULL columns the
 * production write-path leaves to the database.
 *
 * Root causes addressed (all columns are NOT NULL today with no DB default):
 *  - SslCommerzWebhookController inserts into `payments` without `payment_id`.
 *  - GenieAcsTr069Service::provisionPppoe() inserts into `ont_devices` without
 *    the primary key `ont_id`.
 *  - NocTelemetryStrip / portal telemetry fixtures read `ont_devices.olt_pon_port`,
 *    a column absent from the shipped create_ont_devices_table migration.
 *
 * Every operation is guarded by hasTable/hasColumn and a CURRENT_DEFAULT probe,
 * so it is idempotent and safe to re-run. `down()` fully reverses the additive
 * change and is only ever executed by an explicit rollback.
 *
 * Prereq (applied separately, in order, so this only touches deltas):
 *  - database/migrations/2026_12_12_210657_create_ont_devices_table.php
 */
return new class extends Migration
{
    private function columnHasDefault(string $table, string $column): bool
    {
        $row = DB::selectOne(
            'SELECT column_default FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
            [$table, $column]
        );

        return $row !== null && $row->column_default !== null;
    }

    public function up(): void
    {
        // ont_devices: default the UUID primary key and add the olt_pon_port column.
        if (Schema::hasTable('ont_devices')) {
            if (Schema::hasColumn('ont_devices', 'ont_id') && ! $this->columnHasDefault('ont_devices', 'ont_id')) {
                DB::statement('ALTER TABLE ont_devices ALTER COLUMN ont_id SET DEFAULT (gen_random_uuid())::uuid');
            }

            if (! Schema::hasColumn('ont_devices', 'olt_pon_port')) {
                Schema::table('ont_devices', function (Blueprint $table): void {
                    $table->string('olt_pon_port', 64)->nullable();
                });
            }
        }

        // payments: default the UUID primary key so raw inserts do not violate NOT NULL.
        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'payment_id') && ! $this->columnHasDefault('payments', 'payment_id')) {
            DB::statement('ALTER TABLE payments ALTER COLUMN payment_id SET DEFAULT (gen_random_uuid())::uuid');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'payment_id') && $this->columnHasDefault('payments', 'payment_id')) {
            DB::statement('ALTER TABLE payments ALTER COLUMN payment_id DROP DEFAULT');
        }

        if (Schema::hasTable('ont_devices')) {
            if (Schema::hasColumn('ont_devices', 'olt_pon_port')) {
                Schema::table('ont_devices', function (Blueprint $table): void {
                    $table->dropColumn('olt_pon_port');
                });
            }

            if (Schema::hasColumn('ont_devices', 'ont_id') && $this->columnHasDefault('ont_devices', 'ont_id')) {
                DB::statement('ALTER TABLE ont_devices ALTER COLUMN ont_id DROP DEFAULT');
            }
        }
    }
};
