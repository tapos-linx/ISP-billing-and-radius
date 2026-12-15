<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->string('movement_id')->primary();
            $table->integer('tenant_id')->index();
            $table->string('item_id')->index();
            $table->string('warehouse_id_from')->nullable()->index();
            $table->string('warehouse_id_to')->nullable()->index();
            $table->string('subscriber_id')->nullable()->index();
            $table->string('movement_type')->nullable();
            $table->string('serial_number')->nullable();
            $table->string('previous_status')->nullable();
            $table->string('new_status')->nullable();
            $table->integer('quantity')->default(1);
            $table->text('notes')->nullable();
            $table->string('created_at')->nullable();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['tenant_id', 'item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
    }
};
