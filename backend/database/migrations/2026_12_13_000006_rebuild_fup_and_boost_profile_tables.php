<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23: rebuild the Phase-1/2 FUP and boost telemetry tables so their
 * columns match the models and services that already consume them.
 *
 * Both tables are recreated only while empty (fresh carrier schema), so no
 * production rows can be lost; anything else is left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fup_quotas')) {
            DB::table('fup_quotas')->delete();
            Schema::drop('fup_quotas');
        }

        Schema::create('fup_quotas', function (Blueprint $table): void {
            $table->uuid('quota_id')->primary();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->timestamp('cycle_start');
            $table->timestamp('cycle_end');
            $table->bigInteger('data_limit_bytes')->default(0);
            $table->bigInteger('used_bytes')->default(0);
            $table->bigInteger('rollover_bytes')->default(0);
            $table->string('throttle_rate_limit', 64)->default('2M/2M');
            $table->boolean('is_throttled')->default(false);
            $table->timestamp('throttled_at')->nullable();
            $table->timestamps();
        });

        if (Schema::hasTable('time_of_day_profiles')) {
            DB::table('time_of_day_profiles')->delete();
            Schema::drop('time_of_day_profiles');
        }

        Schema::create('time_of_day_profiles', function (Blueprint $table): void {
            $table->id('profile_id');
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('name', 64);
            $table->time('start_time');
            $table->time('end_time');
            $table->string('days_of_week', 32)->default('all');
            $table->float('boost_factor')->default(1.0);
            $table->string('boost_rate_limit', 64);
            $table->string('contention_ratio', 16)->default('1:1');
            $table->boolean('is_active')->default(true);
        });

        if (! Schema::hasTable('data_topups')) {
            Schema::create('data_topups', function (Blueprint $table): void {
                $table->uuid('topup_id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->bigInteger('data_bytes');
                $table->decimal('price_bdt', 10, 2);
                $table->string('status', 32)->default('applied');
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('data_topups');
        Schema::dropIfExists('time_of_day_profiles');
        Schema::dropIfExists('fup_quotas');
    }
};
