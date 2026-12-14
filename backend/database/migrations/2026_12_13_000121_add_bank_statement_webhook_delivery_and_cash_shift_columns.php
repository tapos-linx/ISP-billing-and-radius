<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, reversible schema repair for the FinOps / omnichannel / webhook stack.
 *
 * Production write-paths touch schema no earlier migration creates:
 *  - FinOpsAndBiController bank-statement upload + auto-reconcile write
 *    bank_statements / bank_statement_lines (models: BankStatement,
 *    BankStatementLine).
 *  - Cash-shift workflow writes cash_shifts.opened_at / collected_cash_bdt
 *    (columns absent from the shipped cash_shifts migration).
 *  - Webhook dispatch audit trail writes webhook_deliveries
 *    (model: WebhookDelivery).
 *
 * Every operation is guarded by hasTable/hasColumn so the migration is
 * idempotent and safe to re-run. `down()` fully reverses the additive change
 * and is only ever executed by an explicit rollback. All new tables stay local
 * (non-Citus-distributed), consistent with the distribution map in
 * 2026_12_09_000003_add_citus_extension_and_distributed_tables.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bank_statements')) {
            Schema::create('bank_statements', function (Blueprint $table): void {
                $table->uuid('statement_id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('bank_name', 191);
                $table->string('account_number', 64);
                $table->date('statement_date');
                $table->decimal('total_credits_bdt', 15, 2)->default(0);
                $table->decimal('total_debits_bdt', 15, 2)->default(0);
                $table->string('status', 32)->default('uploaded');
                $table->timestamp('created_at')->nullable();

                $table->index(['tenant_id', 'statement_date']);
            });
        }

        if (! Schema::hasTable('bank_statement_lines')) {
            Schema::create('bank_statement_lines', function (Blueprint $table): void {
                $table->uuid('line_id')->primary();
                $table->uuid('statement_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->date('transaction_date')->nullable();
                $table->string('reference_number', 191)->nullable();
                $table->text('description')->nullable();
                $table->decimal('amount_bdt', 15, 2)->default(0);
                $table->uuid('matched_invoice_id')->nullable();
                $table->string('match_status', 32)->default('unmatched');
                $table->timestamp('created_at')->nullable();

                $table->index(['tenant_id', 'statement_id']);
            });
        }

        if (! Schema::hasTable('webhook_deliveries')) {
            Schema::create('webhook_deliveries', function (Blueprint $table): void {
                $table->uuid('delivery_id')->primary();
                $table->uuid('subscription_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('event_type', 96);
                $table->json('payload')->nullable();
                $table->integer('response_status')->nullable();
                $table->text('response_body')->nullable();
                $table->integer('attempt_count')->default(0);
                $table->string('status', 32)->default('pending');
                $table->timestamp('delivered_at')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['tenant_id', 'created_at']);
            });
        }

        if (Schema::hasTable('cash_shifts')) {
            if (! Schema::hasColumn('cash_shifts', 'opened_at')) {
                Schema::table('cash_shifts', function (Blueprint $table): void {
                    $table->timestamp('opened_at')->nullable();
                });
            }

            if (! Schema::hasColumn('cash_shifts', 'collected_cash_bdt')) {
                Schema::table('cash_shifts', function (Blueprint $table): void {
                    $table->decimal('collected_cash_bdt', 15, 2)->default(0);
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cash_shifts')) {
            if (Schema::hasColumn('cash_shifts', 'collected_cash_bdt')) {
                Schema::table('cash_shifts', function (Blueprint $table): void {
                    $table->dropColumn('collected_cash_bdt');
                });
            }

            if (Schema::hasColumn('cash_shifts', 'opened_at')) {
                Schema::table('cash_shifts', function (Blueprint $table): void {
                    $table->dropColumn('opened_at');
                });
            }
        }

        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};
