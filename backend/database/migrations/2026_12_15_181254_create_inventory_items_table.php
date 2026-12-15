<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table): void {
            $table->string('item_id')->primary();
            $table->integer('tenant_id')->index();
            $table->string('warehouse_id')->nullable()->index();
            $table->string('subscriber_id')->nullable()->index();
            $table->string('serial_number')->nullable()->default(null);
            $table->string('model')->nullable()->default(null);
            $table->string('item_type')->nullable()->default('onu');
            $table->string('status')->nullable()->default('in_stock');
            $table->decimal('unit_cost_bdt', 15, 2)->nullable()->default(null);
            $table->string('created_at')->nullable();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'item_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_items');
    }
};
