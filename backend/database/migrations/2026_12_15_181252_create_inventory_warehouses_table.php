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
        Schema::create('inventory_warehouses', function (Blueprint $table): void {
            $table->string('warehouse_id')->primary();
            $table->integer('tenant_id')->index();
            $table->string('name')->nullable()->default(null);
            $table->string('location')->nullable()->default(null);
            $table->string('manager_name')->nullable()->default(null);
            $table->string('created_at')->nullable();

            $table->index(['tenant_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('inventory_warehouses');
    }
};
