<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packages', function (Blueprint $table) {
            $table->id('package_id');
            $table->unsignedInteger('tenant_id')->index();
            $table->string('name', 64)->unique();
            $table->string('rate_limit', 64)->comment('e.g. 20 Mbps, 50M/50M');
            $table->string('description', 255)->nullable();
            $table->decimal('vat_rate_percent', 5, 2)->default(5.00);
            $table->decimal('price_bdt', 10, 2)->nullable();
            $table->integer('validity_days')->default(30);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('packages');
    }
};
