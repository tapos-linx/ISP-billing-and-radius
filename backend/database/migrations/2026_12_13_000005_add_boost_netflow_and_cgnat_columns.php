<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23: complete the Phase-2 telemetry schema that the models and
 * services already rely on. Additive and reversible (added columns only).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('time_of_day_profiles')) {
            Schema::table('time_of_day_profiles', function (Blueprint $table): void {
                if (! Schema::hasColumn('time_of_day_profiles', 'name')) {
                    $table->string('name', 64)->nullable();
                }
                if (! Schema::hasColumn('time_of_day_profiles', 'start_time')) {
                    $table->time('start_time')->nullable();
                }
                if (! Schema::hasColumn('time_of_day_profiles', 'end_time')) {
                    $table->time('end_time')->nullable();
                }
                if (! Schema::hasColumn('time_of_day_profiles', 'boost_factor')) {
                    $table->float('boost_factor')->nullable();
                }
                if (! Schema::hasColumn('time_of_day_profiles', 'boost_rate_limit')) {
                    $table->string('boost_rate_limit', 64)->nullable();
                }
                if (! Schema::hasColumn('time_of_day_profiles', 'contention_ratio')) {
                    $table->string('contention_ratio', 16)->nullable();
                }
                if (! Schema::hasColumn('time_of_day_profiles', 'days_of_week')) {
                    $table->string('days_of_week', 32)->nullable();
                }
                if (! Schema::hasColumn('time_of_day_profiles', 'is_active')) {
                    $table->boolean('is_active')->default(true);
                }
            });
        }

        if (Schema::hasTable('netflow_records')) {
            Schema::table('netflow_records', function (Blueprint $table): void {
                if (! Schema::hasColumn('netflow_records', 'captured_at')) {
                    $table->timestamp('captured_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('cgnat_bindings')) {
            Schema::table('cgnat_bindings', function (Blueprint $table): void {
                if (! Schema::hasColumn('cgnat_bindings', 'allocated_at')) {
                    $table->timestamp('allocated_at')->nullable();
                }
                if (! Schema::hasColumn('cgnat_bindings', 'released_at')) {
                    $table->timestamp('released_at')->nullable();
                }
                if (! Schema::hasColumn('cgnat_bindings', 'retained_until')) {
                    $table->timestamp('retained_until')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('time_of_day_profiles')) {
            Schema::table('time_of_day_profiles', function (Blueprint $table): void {
                foreach (['name', 'start_time', 'end_time', 'boost_factor', 'boost_rate_limit', 'contention_ratio', 'days_of_week', 'is_active'] as $column) {
                    if (Schema::hasColumn('time_of_day_profiles', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('netflow_records') && Schema::hasColumn('netflow_records', 'captured_at')) {
            Schema::table('netflow_records', function (Blueprint $table): void {
                $table->dropColumn('captured_at');
            });
        }

        if (Schema::hasTable('cgnat_bindings')) {
            Schema::table('cgnat_bindings', function (Blueprint $table): void {
                foreach (['allocated_at', 'released_at', 'retained_until'] as $column) {
                    if (Schema::hasColumn('cgnat_bindings', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
