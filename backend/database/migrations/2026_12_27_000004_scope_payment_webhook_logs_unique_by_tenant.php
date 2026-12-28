<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasTable('payment_webhook_logs')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_webhook_logs DROP CONSTRAINT IF EXISTS payment_webhook_logs_gateway_idempotency_key_unique');
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS payment_webhook_logs_tenant_gateway_idempotency_unique ON payment_webhook_logs (tenant_id, gateway, idempotency_key)');

            return;
        }

        Schema::table('payment_webhook_logs', function (Blueprint $table): void {
            $table->dropUnique('payment_webhook_logs_gateway_idempotency_key_unique');
            $table->unique(['tenant_id', 'gateway', 'idempotency_key'], 'payment_webhook_logs_tenant_gateway_idempotency_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_webhook_logs')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS payment_webhook_logs_tenant_gateway_idempotency_unique');
            DB::statement('ALTER TABLE payment_webhook_logs ADD CONSTRAINT payment_webhook_logs_gateway_idempotency_key_unique UNIQUE (gateway, idempotency_key)');

            return;
        }

        Schema::table('payment_webhook_logs', function (Blueprint $table): void {
            $table->dropUnique('payment_webhook_logs_tenant_gateway_idempotency_unique');
            $table->unique(['gateway', 'idempotency_key'], 'payment_webhook_logs_gateway_idempotency_key_unique');
        });
    }
};
