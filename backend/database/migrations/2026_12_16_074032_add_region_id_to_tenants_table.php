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
        Schema::table('tenants', function (Blueprint $table): void {
            if (! Schema::hasColumn('tenants', 'region_id')) {
                $table->unsignedInteger('region_id')->nullable()->index()->after('id');
            }
            if (! Schema::hasColumn('tenants', 'region_code')) {
                $table->string('region_code', 32)->nullable()->after('region_id');
            }
            if (! Schema::hasColumn('tenants', 'timezone')) {
                $table->string('timezone', 64)->default('Asia/Dhaka')->after('region_code');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            if (Schema::hasColumn('tenants', 'timezone')) {
                $table->dropColumn('timezone');
            }
            if (Schema::hasColumn('tenants', 'region_code')) {
                $table->dropColumn('region_code');
            }
            if (Schema::hasColumn('tenants', 'region_id')) {
                $table->dropForeign(['region_id']);
                $table->dropIndex(['tenants_region_id_foreign']);
                $table->dropColumn('region_id');
            }
        });
    }
};
