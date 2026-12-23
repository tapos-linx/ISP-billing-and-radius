<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('purchase_orders')) {
            Schema::create('purchase_orders', function (Blueprint $table): void {
                $table->id();
                $table->string('po_number', 64)->unique(); // e.g., PO-20261216-001
                $table->foreignId('vendor_id')->constrained('vendors')->onDelete('restrict');
                $table->foreignId('tenant_id')->default(1)->index();
                $table->string('reference_number', 64)->nullable();
                $table->decimal('subtotal_bdt', 15, 2)->default(0.00);
                $table->decimal('discount_amount_bdt', 15, 2)->default(0.00);
                $table->decimal('vat_amount_bdt', 15, 2)->default(0.00);
                $table->decimal('total_bdt', 15, 2)->default(0.00);
                $table->text('description')->nullable();
                $table->enum('status', ['draft', 'pending', 'approved', 'received', 'cancelled'])->default('draft');
                $table->date('order_date')->default(now()->toDateString());
                $table->date('expected_delivery_date')->nullable();
                $table->date('received_date')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'status']);
                $table->index(['tenant_id', 'order_date']);
                $table->index(['vendor_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_orders');
    }
};
