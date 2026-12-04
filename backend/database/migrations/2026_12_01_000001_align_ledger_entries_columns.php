<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ledger_entries')) {
            return;
        }

        Schema::table('ledger_entries', function (Blueprint $table): void {
            if (! Schema::hasColumn('ledger_entries', 'journal_entry_id')) {
                $table->uuid('journal_entry_id')->nullable()->index();
            }
            if (! Schema::hasColumn('ledger_entries', 'account_id')) {
                $table->unsignedBigInteger('account_id')->nullable()->index();
            }
            if (! Schema::hasColumn('ledger_entries', 'invoice_id')) {
                $table->uuid('invoice_id')->nullable()->index();
            }
            if (! Schema::hasColumn('ledger_entries', 'payment_id')) {
                $table->uuid('payment_id')->nullable()->index();
            }
            if (! Schema::hasColumn('ledger_entries', 'subscriber_id')) {
                $table->uuid('subscriber_id')->nullable()->index();
            }
            if (! Schema::hasColumn('ledger_entries', 'tenant_id')) {
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
            }
            if (! Schema::hasColumn('ledger_entries', 'debit_bdt')) {
                $table->decimal('debit_bdt', 14, 2)->default(0.00);
            }
            if (! Schema::hasColumn('ledger_entries', 'credit_bdt')) {
                $table->decimal('credit_bdt', 14, 2)->default(0.00);
            }
            if (! Schema::hasColumn('ledger_entries', 'description')) {
                $table->string('description')->default('');
            }
            if (! Schema::hasColumn('ledger_entries', 'posted_at')) {
                $table->timestamp('posted_at')->useCurrent();
            }
            if (! Schema::hasColumn('ledger_entries', 'created_at')) {
                $table->timestamp('created_at')->useCurrent();
            }
        });
    }

    public function down(): void
    {
        // Non-destructive column alignment migration
    }
};
