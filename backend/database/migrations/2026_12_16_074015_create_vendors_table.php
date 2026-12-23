<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vendors')) {
            Schema::create('vendors', function (Blueprint $table): void {
                $table->id();
                $table->string('vendor_code', 32)->unique(); // e.g., 'VSOL', 'MIKROTIK', 'CISCO'
                $table->string('vendor_name');
                $table->string('contact_person', 191)->nullable();
                $table->string('email', 191)->nullable();
                $table->string('phone', 32)->nullable();
                $table->string('address', 255)->nullable();
                $table->string('tax_id', 64)->nullable(); // TIN, VAT Reg, etc.
                $table->string('currency', 16)->default('BDT');
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->timestamps();

                $table->index(['tenant_id', 'vendor_code']);
                $table->index(['tenant_id', 'is_active']);
                $table->index(['tenant_id', 'is_active', 'currency']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vendors');
    }
};
