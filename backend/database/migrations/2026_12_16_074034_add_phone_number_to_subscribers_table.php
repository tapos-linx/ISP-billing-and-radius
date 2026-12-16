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
        if (Schema::hasTable('subscribers') && ! Schema::hasColumn('subscribers', 'phone_number')) {
            Schema::table('subscribers', function (Blueprint $table) {
                $table->string('phone_number', 20)->nullable()->index()->after('username');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('subscribers') && Schema::hasColumn('subscribers', 'phone_number')) {
            Schema::table('subscribers', function (Blueprint $table) {
                $table->dropColumn('phone_number');
            });
        }
    }
};
