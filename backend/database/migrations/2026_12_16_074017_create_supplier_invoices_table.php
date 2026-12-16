<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('supplier_invoices')) {
            Schema::create('supplier_invoices', function (Blueprint $table): void {
                $table->id();
                $table->string('invoice_id', 32)->unique(); // e.g., SI-20261216-001
                $table->foreignId('vendor_id')->constrained('vendors')->onDelete('restrict');
                $table->foreignId('tenant_id')->default(1)->index();
                $table->foreignId('expense_category_id')->nullable()->constrained('expense_categories')->onDelete('set null');
                $table->string('reference_number', 64)->nullable();
                $table->decimal('subtotal_bdt', 15, 2)->default(0.00);
                $table->decimal('discount_amount_bdt', 15, 2)->default(0.00);
                $table->decimal('vat_amount_bdt', 15, 2)->default(0.00);
                $table->decimal('total_bdt', 15, 2)->default(0.00);
                $table->text('description')->nullable();
                $table->enum('status', ['draft', 'sent', 'paid', 'partial', 'overdue', 'cancelled'])->default('draft');
                $table->date('invoice_date')->default(now()->toDateString());
                $table->date('due_date')->nullable();
                $table->date('paid_date')->nullable();
                $table->string('payment_method', 32)->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'status']);
                $table->index(['tenant_id', 'invoice_date']);
                $table->index(['vendor_id']);
                $table->index(['expense_category_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoices');
    }
};
