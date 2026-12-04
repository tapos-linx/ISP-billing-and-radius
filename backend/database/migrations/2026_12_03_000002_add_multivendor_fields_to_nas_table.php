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

        DB::statement("ALTER TABLE nas ADD COLUMN IF NOT EXISTS vendor varchar(32) NOT NULL DEFAULT 'mikrotik'");
        DB::statement("ALTER TABLE nas ADD COLUMN IF NOT EXISTS transport_protocol varchar(32) NOT NULL DEFAULT 'api'");
        DB::statement('ALTER TABLE nas ADD COLUMN IF NOT EXISTS ssh_port integer NOT NULL DEFAULT 22');
        DB::statement('ALTER TABLE nas ADD COLUMN IF NOT EXISTS netconf_port integer NOT NULL DEFAULT 830');
        DB::statement('ALTER TABLE nas ADD COLUMN IF NOT EXISTS coa_port integer NOT NULL DEFAULT 3799');
        DB::statement('ALTER TABLE nas ADD COLUMN IF NOT EXISTS capabilities jsonb NULL');
    }

    public function down(): void
    {
        if (! Schema::hasTable('nas')) {
            return;
        }

        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS capabilities');
        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS netconf_port');
        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS ssh_port');
        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS transport_protocol');
        DB::statement('ALTER TABLE nas DROP COLUMN IF EXISTS vendor');
    }
};
