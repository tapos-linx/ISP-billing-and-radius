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
        // Change radcheck.subscriber_id from UUID to VARCHAR to match subscribers table
        if (Schema::hasTable('radcheck') && Schema::hasColumn('radcheck', 'subscriber_id')) {
            $col = DB::select("SELECT data_type FROM information_schema.columns WHERE table_name = 'radcheck' AND column_name = 'subscriber_id'");
            if (count($col) > 0 && $col[0]->data_type === 'uuid') {
                // Drop indexes that depend on subscriber_id
                DB::statement('DROP INDEX IF EXISTS radcheck_subscriber_id_index');
                DB::statement('DROP INDEX IF EXISTS radcheck_subscriber_id_username_index');

                // Change column type
                DB::statement('ALTER TABLE radcheck ALTER COLUMN subscriber_id TYPE VARCHAR(255) USING subscriber_id::text');

                // Recreate indexes
                Schema::table('radcheck', function (Blueprint $table): void {
                    $table->index('subscriber_id');
                    $table->index(['subscriber_id', 'username']);
                });
            }
        }

        // Change radreply.subscriber_id from UUID to VARCHAR to match subscribers table
        if (Schema::hasTable('radreply') && Schema::hasColumn('radreply', 'subscriber_id')) {
            $col = DB::select("SELECT data_type FROM information_schema.columns WHERE table_name = 'radreply' AND column_name = 'subscriber_id'");
            if (count($col) > 0 && $col[0]->data_type === 'uuid') {
                // Drop indexes that depend on subscriber_id
                DB::statement('DROP INDEX IF EXISTS radreply_subscriber_id_index');
                DB::statement('DROP INDEX IF EXISTS radreply_subscriber_id_username_index');

                // Change column type
                DB::statement('ALTER TABLE radreply ALTER COLUMN subscriber_id TYPE VARCHAR(255) USING subscriber_id::text');

                // Recreate indexes
                Schema::table('radreply', function (Blueprint $table): void {
                    $table->index('subscriber_id');
                    $table->index(['subscriber_id', 'username']);
                });
            }
        }

        // Change radacct.subscriber_id from UUID to VARCHAR to match subscribers table
        if (Schema::hasTable('radacct') && Schema::hasColumn('radacct', 'subscriber_id')) {
            $col = DB::select("SELECT data_type FROM information_schema.columns WHERE table_name = 'radacct' AND column_name = 'subscriber_id'");
            if (count($col) > 0 && $col[0]->data_type === 'uuid') {
                // Drop indexes that depend on subscriber_id
                DB::statement('DROP INDEX IF EXISTS radacct_subscriber_id_index');
                DB::statement('DROP INDEX IF EXISTS radacct_subscriber_id_acctstarttime_index');

                // Change column type
                DB::statement('ALTER TABLE radacct ALTER COLUMN subscriber_id TYPE VARCHAR(255) USING subscriber_id::text');

                // Recreate indexes
                Schema::table('radacct', function (Blueprint $table): void {
                    $table->index('subscriber_id');
                    $table->index(['subscriber_id', 'acctstarttime']);
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Reverse: change back to UUID (not typically needed)
        foreach (['radcheck', 'radreply', 'radacct'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'subscriber_id')) {
                $col = DB::select("SELECT data_type FROM information_schema.columns WHERE table_name = ? AND column_name = 'subscriber_id'", [$table]);
                if (count($col) > 0 && $col[0]->data_type === 'character varying') {
                    // Drop indexes
                    DB::statement("DROP INDEX IF EXISTS {$table}_subscriber_id_index");
                    if ($table === 'radacct') {
                        DB::statement("DROP INDEX IF EXISTS {$table}_subscriber_id_acctstarttime_index");
                    } else {
                        DB::statement("DROP INDEX IF EXISTS {$table}_subscriber_id_username_index");
                    }

                    // Change column type back to UUID
                    DB::statement("ALTER TABLE {$table} ALTER COLUMN subscriber_id TYPE UUID USING subscriber_id::uuid");

                    // Recreate indexes
                    Schema::table($table, function (Blueprint $table): void {
                        $table->uuid('subscriber_id')->index();
                        if ($table->getTable() === 'radacct') {
                            $table->index(['subscriber_id', 'acctstarttime']);
                        } else {
                            $table->index(['subscriber_id', 'username']);
                        }
                    });
                }
            }
        }
    }
};
