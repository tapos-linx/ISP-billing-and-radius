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
        Schema::create('vat_mushak_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->string('year_month', 7)->unique(); // YYYY-MM format
            $table->unsignedInteger('total_invoices_count')->default(0);
            $table->decimal('gross_revenue_bdt', 15, 2)->default(0);
            $table->decimal('taxable_subtotal_bdt', 15, 2)->default(0);
            $table->decimal('vat_collected_5_percent_bdt', 15, 2)->default(0);
            $table->decimal('exempt_amount_bdt', 15, 2)->default(0);
            $table->string('mushak_version', 32)->default('Mushak-6.3');
            $table->timestamp('generated_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('vat_mushak_reports');
    }
};
