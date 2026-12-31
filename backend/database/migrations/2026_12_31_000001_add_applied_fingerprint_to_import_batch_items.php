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
        if (! Schema::hasTable('import_batch_items')) {
            return;
        }

        if (! Schema::hasColumn('import_batch_items', 'applied_fingerprint')) {
            Schema::table('import_batch_items', function (Blueprint $table): void {
                $table->char('applied_fingerprint', 64)->nullable();
            });
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'CREATE INDEX IF NOT EXISTS idx_ibi_tenant_batch_rb_status
                 ON public.import_batch_items (tenant_id, batch_id, rollback_status)'
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('import_batch_items')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS public.idx_ibi_tenant_batch_rb_status');
        }

        if (Schema::hasColumn('import_batch_items', 'applied_fingerprint')) {
            Schema::table('import_batch_items', function (Blueprint $table): void {
                $table->dropColumn('applied_fingerprint');
            });
        }
    }
};
