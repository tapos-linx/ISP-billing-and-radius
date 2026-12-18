<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entries ALTER COLUMN reference_id TYPE VARCHAR(64) USING reference_id::text');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entries ALTER COLUMN reference_id TYPE UUID USING NULLIF(reference_id, \'\')::uuid');
        }
    }
};
