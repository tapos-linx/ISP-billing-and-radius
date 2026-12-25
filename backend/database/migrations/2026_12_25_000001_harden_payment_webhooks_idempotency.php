<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0-1: Database-backed MFS payment webhook idempotency.
 *
 * - Adds an explicit webhook processing state column
 *   (received | processing | processed | failed).
 * - Replaces the global unique trx_id constraint with a tenant-scoped
 *   unique (tenant_id, gateway, trx_id) transaction identity.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_webhooks')) {
            return;
        }

        if (! Schema::hasColumn('payment_webhooks', 'state')) {
            Schema::table('payment_webhooks', function (Blueprint $table): void {
                $table->string('state', 16)->notNull()->default('received');
            });
        }

        // Backfill legacy rows that were already processed.
        DB::statement(
            "UPDATE payment_webhooks SET state = 'processed' WHERE processed_at IS NOT NULL AND state = 'received'"
        );

        $checkExists = DB::selectOne(
            "SELECT 1 AS ok FROM pg_constraint WHERE conname = 'payment_webhooks_state_check' LIMIT 1"
        );

        if ($checkExists === null) {
            DB::statement(
                "ALTER TABLE payment_webhooks ADD CONSTRAINT payment_webhooks_state_check CHECK (state IN ('received', 'processing', 'processed', 'failed'))"
            );
        }

        // Drop the legacy global unique trx_id constraint/index, if present.
        DB::statement('ALTER TABLE payment_webhooks DROP CONSTRAINT IF EXISTS payment_webhooks_trx_id_unique');
        DB::statement('DROP INDEX IF EXISTS payment_webhooks_trx_id_unique');

        $uniqueExists = DB::selectOne(
            "SELECT 1 AS ok FROM pg_constraint WHERE conname = 'payment_webhooks_tenant_gateway_trx_unique' LIMIT 1"
        );

        if ($uniqueExists === null) {
            DB::statement(
                'ALTER TABLE payment_webhooks ADD CONSTRAINT payment_webhooks_tenant_gateway_trx_unique UNIQUE (tenant_id, gateway, trx_id)'
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_webhooks')) {
            return;
        }

        DB::statement('ALTER TABLE payment_webhooks DROP CONSTRAINT IF EXISTS payment_webhooks_tenant_gateway_trx_unique');
        DB::statement('ALTER TABLE payment_webhooks DROP CONSTRAINT IF EXISTS payment_webhooks_state_check');

        // Restore the legacy global unique trx_id constraint. This assumes no
        // cross-tenant duplicate trx_id rows exist (rollback precondition).
        $uniqueExists = DB::selectOne(
            "SELECT 1 AS ok FROM pg_constraint WHERE conname = 'payment_webhooks_trx_id_unique' LIMIT 1"
        );

        if ($uniqueExists === null) {
            DB::statement(
                'ALTER TABLE payment_webhooks ADD CONSTRAINT payment_webhooks_trx_id_unique UNIQUE (trx_id)'
            );
        }

        if (Schema::hasColumn('payment_webhooks', 'state')) {
            Schema::table('payment_webhooks', function (Blueprint $table): void {
                $table->dropColumn('state');
            });
        }
    }
};
