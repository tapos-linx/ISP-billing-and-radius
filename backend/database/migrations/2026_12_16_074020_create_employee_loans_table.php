<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_loans', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->decimal('loan_amount_bdt', 15, 2);
            $table->decimal('interest_rate_percent', 5, 2)->default(0.00);
            $table->decimal('principal_paid_bdt', 15, 2)->default(0.00);
            $table->decimal('interest_paid_bdt', 15, 2)->default(0.00);
            $table->date('start_date');
            $table->date('due_date');
            $table->enum('status', ['active', 'repaid', 'defaulted', 'written_off'])->default('active');
            $table->text('purpose')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->foreign('employee_id')->references('id')->on('employees')->onDelete('cascade');
            $table->index('employee_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_loans');
    }
};
