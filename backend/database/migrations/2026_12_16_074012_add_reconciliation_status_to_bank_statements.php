<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('bank_statements')) {
            if (! Schema::hasColumn('bank_statements', 'reconciliation_status')) {
                Schema::table('bank_statements', function (Blueprint $table): void {
                    $table->string('reconciliation_status', 32)->default('pending')->after('status');
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('bank_statements')) {
            if (Schema::hasColumn('bank_statements', 'reconciliation_status')) {
                Schema::table('bank_statements', function (Blueprint $table): void {
                    $table->dropColumn('reconciliation_status');
                });
            }
        }
    }
};
