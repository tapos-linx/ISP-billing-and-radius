<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 191);
            $table->string('code', 32)->unique();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->decimal('commission_rate_percent', 5, 2)->default(15.00);
            $table->enum('status', ['active', 'inactive', 'suspended'])->default('active');
            $table->text('contact_info')->nullable();
            $table->text('address')->nullable();
            $table->timestamps();

            $table->foreign('employee_id')->references('id')->on('employees')->onDelete('set null');
            $table->index('code');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agents');
    }
};
