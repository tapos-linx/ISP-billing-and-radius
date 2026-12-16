<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('expense_categories')) {
            Schema::create('expense_categories', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 32)->unique(); // e.g., 'ELEC', 'RENT', 'TRAVEL', 'OFFICE'
                $table->string('name');
                $table->string('type', 32)->default('operating'); // operating, capital, tax
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->timestamps();

                $table->index(['tenant_id', 'code']);
                $table->index(['tenant_id', 'is_active']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_categories');
    }
};
