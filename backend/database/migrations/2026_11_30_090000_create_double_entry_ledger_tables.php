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
        if (! Schema::hasTable('ledger_accounts')) {
            Schema::create('ledger_accounts', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 20)->unique();
                $table->string('name');
                $table->string('type', 32);
                $table->string('normal_balance', 16);
                $table->boolean('is_active')->default(true);
            });
        }

        if (! Schema::hasTable('ledger_entries')) {
            Schema::create('ledger_entries', function (Blueprint $table): void {
                $table->bigIncrements('entry_id');
                $table->uuid('journal_entry_id')->index();
                $table->unsignedBigInteger('account_id')->index();
                $table->uuid('invoice_id')->nullable()->index();
                $table->uuid('payment_id')->nullable()->index();
                $table->uuid('subscriber_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->decimal('debit_bdt', 14, 2)->default(0.00);
                $table->decimal('credit_bdt', 14, 2)->default(0.00);
                $table->string('description');
                $table->timestamp('posted_at')->useCurrent();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            try {
                $hasCitus = DB::selectOne("SELECT 1 FROM pg_proc WHERE proname = 'create_reference_table'");
                if ($hasCitus) {
                    DB::statement("SELECT create_reference_table('ledger_accounts')");
                }
            } catch (Throwable) {
                // Already a reference table or non-Citus PostgreSQL node
            }
        }

        $accounts = [
            ['code' => '1010', 'name' => 'Cash & MFS Clearing', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true],
            ['code' => '1100', 'name' => 'Accounts Receivable', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true],
            ['code' => '2200', 'name' => 'NBR VAT Output Tax Payable (5%)', 'type' => 'liability', 'normal_balance' => 'credit', 'is_active' => true],
            ['code' => '4000', 'name' => 'Broadband Internet Service Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true],
            ['code' => '4100', 'name' => 'Sales Returns & Adjustments', 'type' => 'revenue', 'normal_balance' => 'debit', 'is_active' => true],
            ['code' => '4200', 'name' => 'Late Fee Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true],
            ['code' => '5100', 'name' => 'Payment Gateway Processing Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true],
        ];

        foreach ($accounts as $account) {
            DB::table('ledger_accounts')->updateOrInsert(
                ['code' => $account['code']],
                $account
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('ledger_accounts');
    }
};
