<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P1-10: add the binding_id key column that App\Models\CgnatBinding declares
     * as its primary key. Mirrors the non-destructive payment_id alignment
     * migration (2026_12_01_000002): existing rows keep working because the
     * column is nullable.
     */
    public function up(): void
    {
        if (! Schema::hasTable('cgnat_bindings')) {
            return;
        }

        Schema::table('cgnat_bindings', function (Blueprint $table): void {
            if (! Schema::hasColumn('cgnat_bindings', 'binding_id')) {
                $table->uuid('binding_id')->nullable()->unique();
            }
        });
    }

    /**
     * Reverse the migration.
     */
    public function down(): void
    {
        // Non-destructive column alignment migration
    }
};
