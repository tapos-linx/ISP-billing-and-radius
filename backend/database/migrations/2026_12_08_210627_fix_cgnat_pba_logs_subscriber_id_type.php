<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('cgnat_pba_logs')) {
            return;
        }

        // Change cgnat_pba_logs.subscriber_id from UUID to VARCHAR to match subscribers table
        if (Schema::hasColumn('cgnat_pba_logs', 'subscriber_id')) {
            $col = DB::select("SELECT data_type FROM information_schema.columns WHERE table_name = 'cgnat_pba_logs' AND column_name = 'subscriber_id'");
            if (count($col) > 0 && $col[0]->data_type === 'uuid') {
                // Drop indexes that depend on subscriber_id
                DB::statement('DROP INDEX IF EXISTS cgnat_pba_logs_subscriber_id_index');

                // Change column type
                DB::statement('ALTER TABLE cgnat_pba_logs ALTER COLUMN subscriber_id TYPE VARCHAR(255) USING subscriber_id::text');

                // Recreate indexes
                Schema::table('cgnat_pba_logs', function (Blueprint $table): void {
                    $table->index('subscriber_id');
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('cgnat_pba_logs')) {
            return;
        }

        if (Schema::hasColumn('cgnat_pba_logs', 'subscriber_id')) {
            $col = DB::select("SELECT data_type FROM information_schema.columns WHERE table_name = 'cgnat_pba_logs' AND column_name = 'subscriber_id'");
            if (count($col) > 0 && $col[0]->data_type === 'character varying') {
                DB::statement('DROP INDEX IF EXISTS cgnat_pba_logs_subscriber_id_index');

                DB::statement('ALTER TABLE cgnat_pba_logs ALTER COLUMN subscriber_id TYPE UUID USING subscriber_id::uuid');

                Schema::table('cgnat_pba_logs', function (Blueprint $table): void {
                    $table->uuid('subscriber_id')->index();
                });
            }
        }
    }
};
