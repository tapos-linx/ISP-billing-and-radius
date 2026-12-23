<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('expenses')) {
            Schema::create('expenses', function (Blueprint $table): void {
                $table->id();
                $table->string('expense_id', 32)->unique(); // e.g., EXP-20261216-001
                $table->foreignId('expense_category_id')->constrained('expense_categories')->onDelete('restrict');
                $table->foreignId('tenant_id')->default(1)->index();
                $table->string('reference_number', 64)->nullable(); // vendor invoice ref, check number, etc.
                $table->decimal('amount_bdt', 15, 2)->default(0.00);
                $table->decimal('vat_amount_bdt', 15, 2)->default(0.00);
                $table->decimal('total_bdt', 15, 2)->default(0.00);
                $table->text('description')->nullable();
                $table->string('paid_by', 64)->nullable(); // who paid: 'cash', 'bank', 'mfs'
                $table->string('payment_method', 32)->nullable(); // cash, bkash, nagad, bank_transfer, card
                $table->date('expense_date')->default(now()->toDateString());
                $table->date('payment_date')->nullable();
                $table->boolean('is_reimbursable')->default(false);
                $table->boolean('is_tax_deductible')->default(true);
                $table->timestamps();

                $table->index(['tenant_id', 'expense_date']);
                $table->index(['expense_category_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
