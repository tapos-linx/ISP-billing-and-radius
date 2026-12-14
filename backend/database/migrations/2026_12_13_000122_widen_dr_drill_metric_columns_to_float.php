<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23 fix-up 3: the DR drill metrics are cast to float in the model
 * (rto_seconds/rpo_seconds), so widen the integer columns to accept decimals.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dr_failover_drills')) {
            DB::statement('ALTER TABLE dr_failover_drills ALTER COLUMN rto_seconds TYPE double precision');
            DB::statement('ALTER TABLE dr_failover_drills ALTER COLUMN rpo_seconds TYPE double precision');
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE dr_failover_drills ALTER COLUMN rto_seconds TYPE integer');
        DB::statement('ALTER TABLE dr_failover_drills ALTER COLUMN rpo_seconds TYPE integer');
    }
};
