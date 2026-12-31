<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscribers')) {
            return;
        }

        if (! Schema::hasColumn('subscribers', 'nas_id')) {
            Schema::table('subscribers', function (Blueprint $table): void {
                // Match nas.id (unsigned bigint / bigserial); no cross-distribution FK for Citus 12.1 safety.
                $table->unsignedBigInteger('nas_id')->nullable();
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS idx_subscribers_tenant_nas_status
                 ON public.subscribers (tenant_id, nas_id, status)'
            );
        } else {
            $hasIndex = collect(Schema::getIndexes('subscribers'))
                ->contains(static fn (array $index): bool => ($index['name'] ?? '') === 'idx_subscribers_tenant_nas_status');

            if (! $hasIndex) {
                Schema::table('subscribers', function (Blueprint $table): void {
                    $table->index(['tenant_id', 'nas_id', 'status'], 'idx_subscribers_tenant_nas_status');
                });
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('subscribers')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS public.idx_subscribers_tenant_nas_status');
        } else {
            $hasIndex = collect(Schema::getIndexes('subscribers'))
                ->contains(static fn (array $index): bool => ($index['name'] ?? '') === 'idx_subscribers_tenant_nas_status');

            if ($hasIndex) {
                Schema::table('subscribers', function (Blueprint $table): void {
                    $table->dropIndex('idx_subscribers_tenant_nas_status');
                });
            }
        }

        if (Schema::hasColumn('subscribers', 'nas_id')) {
            Schema::table('subscribers', function (Blueprint $table): void {
                $table->dropColumn('nas_id');
            });
        }
    }
};
