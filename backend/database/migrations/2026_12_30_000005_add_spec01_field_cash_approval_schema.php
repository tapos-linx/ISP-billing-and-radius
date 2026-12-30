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
        if (! Schema::hasTable('cash_collections')) {
            return;
        }

        Schema::table('cash_collections', function (Blueprint $table): void {
            if (! Schema::hasColumn('cash_collections', 'idempotency_key')) {
                $table->string('idempotency_key', 128)->nullable();
            }
            if (! Schema::hasColumn('cash_collections', 'approved_by')) {
                $table->unsignedBigInteger('approved_by')->nullable();
            }
            if (! Schema::hasColumn('cash_collections', 'approved_at')) {
                $table->timestamp('approved_at')->nullable();
            }
            if (! Schema::hasColumn('cash_collections', 'rejected_by')) {
                $table->unsignedBigInteger('rejected_by')->nullable();
            }
            if (! Schema::hasColumn('cash_collections', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable();
            }
            if (! Schema::hasColumn('cash_collections', 'rejection_reason')) {
                $table->string('rejection_reason', 255)->nullable();
            }
            if (! Schema::hasColumn('cash_collections', 'journal_entry_id')) {
                $table->string('journal_entry_id', 64)->nullable();
            }
            if (! Schema::hasColumn('cash_collections', 'payment_reference')) {
                $table->string('payment_reference', 128)->nullable();
            }
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS uq_cash_collections_tenant_idempotency
                 ON public.cash_collections (tenant_id, idempotency_key)
                 WHERE idempotency_key IS NOT NULL'
            );

            DB::statement('ALTER TABLE public.cash_collections DROP CONSTRAINT IF EXISTS cash_collections_status_check');
            DB::statement(
                "ALTER TABLE public.cash_collections
                 ADD CONSTRAINT cash_collections_status_check
                 CHECK (status IN ('pending', 'verified', 'deposited', 'approved', 'rejected'))"
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('cash_collections')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS public.uq_cash_collections_tenant_idempotency');
            DB::statement('ALTER TABLE public.cash_collections DROP CONSTRAINT IF EXISTS cash_collections_status_check');
            DB::statement(
                "ALTER TABLE public.cash_collections
                 ADD CONSTRAINT cash_collections_status_check
                 CHECK (status IN ('pending', 'verified', 'deposited'))"
            );
        }

        Schema::table('cash_collections', function (Blueprint $table): void {
            foreach ([
                'idempotency_key',
                'approved_by',
                'approved_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'journal_entry_id',
                'payment_reference',
            ] as $col) {
                if (Schema::hasColumn('cash_collections', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
