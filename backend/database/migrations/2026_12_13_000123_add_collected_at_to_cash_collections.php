<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23 fix-up 4: cash_collections needs the collected_at column written by
 * CashdeskService::collectCashPayment.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cash_collections') && ! Schema::hasColumn('cash_collections', 'collected_at')) {
            Schema::table('cash_collections', function (Blueprint $table): void {
                $table->timestamp('collected_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('cash_collections', 'collected_at')) {
            Schema::table('cash_collections', function (Blueprint $table): void {
                $table->dropColumn('collected_at');
            });
        }
    }
};
