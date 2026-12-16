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
        if (! Schema::hasTable('employee_departments')) {
            Schema::create('employee_departments', function (Blueprint $table) {
                $table->id('department_id');
                $table->string('name', 128);
                $table->string('code', 32)->unique();
                $table->text('description')->nullable();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_departments');
    }
};
