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
        Schema::create('promotions', function (Blueprint $table) {
            $table->uuid('promo_id')->primary();
            $table->foreignId('tenant_id')->constrained()->onDelete('cascade');
            $table->string('code');
            $table->string('discount_type');
            $table->decimal('discount_value', 10, 2);
            $table->integer('min_plan_amount_bdt');
            $table->timestamp('valid_from');
            $table->timestamp('valid_until');
            $table->integer('usage_limit')->default(null)->nullable();
            $table->integer('used_count')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('promotions');
    }
};
