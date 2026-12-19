<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Widen olts.snmp_community and olts.auth_secret to TEXT so Laravel's
 * 'encrypted' cast (~216+ char JSON/base64 ciphertext) never truncates
 * on varchar(128)/varchar(255).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('olts')) {
            return;
        }

        if (Schema::hasColumn('olts', 'snmp_community')) {
            DB::statement('ALTER TABLE olts ALTER COLUMN snmp_community TYPE text');
        }

        if (Schema::hasColumn('olts', 'auth_secret')) {
            DB::statement('ALTER TABLE olts ALTER COLUMN auth_secret TYPE text');
        }
    }

    public function down(): void
    {
        // Non-destructive rollback intentionally left as no-op to prevent truncating encrypted credentials.
    }
};
