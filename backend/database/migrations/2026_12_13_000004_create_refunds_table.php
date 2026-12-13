<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P0-5: Refunds ledger table.
 *
 * Additive, reversible. Mirrors the uuid primary-key style already used by
 * payments, invoices and credit_notes (see 2026_11_23_000001 and the
 * 2026_12_08_205928 rad/payments uuid alignment migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('refunds')) {
            Schema::create('refunds', function (Blueprint $table): void {
                $table->id();
                $table->string('refund_number', 64)->unique();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('payment_id')->nullable()->index();
                $table->uuid('invoice_id')->index();
                $table->uuid('subscriber_id')->index();
                $table->decimal('amount_bdt', 10, 2);
                $table->string('method', 32);
                $table->string('gateway_refund_id', 128)->nullable();
                $table->text('reason')->nullable();
                $table->string('status', 32)->default('completed');
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
    }
};
