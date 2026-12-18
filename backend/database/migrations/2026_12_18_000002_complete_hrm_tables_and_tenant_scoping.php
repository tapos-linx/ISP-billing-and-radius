<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('employees') && ! Schema::hasColumn('employees', 'tenant_id')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->unsignedBigInteger('tenant_id')->default(1)->index()->after('id');
            });
        }

        if (Schema::hasTable('designations') && ! Schema::hasColumn('designations', 'tenant_id')) {
            Schema::table('designations', function (Blueprint $table): void {
                $table->unsignedBigInteger('tenant_id')->default(1)->index()->after('designation_id');
            });
        }

        if (Schema::hasTable('employee_loans') && ! Schema::hasColumn('employee_loans', 'tenant_id')) {
            Schema::table('employee_loans', function (Blueprint $table): void {
                $table->unsignedBigInteger('tenant_id')->default(1)->index()->after('id');
            });
        }

        if (Schema::hasTable('employee_advances') && ! Schema::hasColumn('employee_advances', 'tenant_id')) {
            Schema::table('employee_advances', function (Blueprint $table): void {
                $table->unsignedBigInteger('tenant_id')->default(1)->index()->after('id');
            });
        }

        if (! Schema::hasTable('attendances')) {
            Schema::create('attendances', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->date('date')->index();
                $table->time('check_in')->nullable();
                $table->time('check_out')->nullable();
                $table->string('status', 32)->default('present')->index();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->foreign('employee_id')
                    ->references('id')
                    ->on('employees')
                    ->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('leaves')) {
            Schema::create('leaves', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->string('leave_type', 32)->default('casual');
                $table->date('start_date');
                $table->date('end_date');
                $table->unsignedInteger('days_requested')->default(1);
                $table->string('status', 32)->default('pending')->index();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->text('reason')->nullable();
                $table->timestamps();

                $table->foreign('employee_id')
                    ->references('id')
                    ->on('employees')
                    ->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('salary_structures')) {
            Schema::create('salary_structures', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->unsignedBigInteger('designation_id')->index();
                $table->decimal('basic_salary', 15, 2)->default(0);
                $table->decimal('grade_pay', 15, 2)->default(0);
                $table->decimal('allowances', 15, 2)->default(0);
                $table->decimal('deductions', 15, 2)->default(0);
                $table->string('tax_slab', 64)->nullable();
                $table->date('effective_from')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();

                $table->foreign('designation_id')
                    ->references('designation_id')
                    ->on('designations')
                    ->onDelete('cascade');
            });
        }

        if (! Schema::hasTable('payrolls')) {
            Schema::create('payrolls', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->unsignedBigInteger('employee_id')->index();
                $table->unsignedBigInteger('salary_structure_id')->nullable()->index();
                $table->date('period_start');
                $table->date('period_end');
                $table->decimal('gross_salary', 15, 2)->default(0);
                $table->decimal('net_salary', 15, 2)->default(0);
                $table->decimal('tax_amount', 15, 2)->default(0);
                $table->string('status', 32)->default('draft')->index();
                $table->date('paid_at')->nullable();
                $table->string('payment_method', 64)->nullable();
                $table->timestamps();

                $table->foreign('employee_id')
                    ->references('id')
                    ->on('employees')
                    ->onDelete('cascade');

                $table->foreign('salary_structure_id')
                    ->references('id')
                    ->on('salary_structures')
                    ->onDelete('set null');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payrolls');
        Schema::dropIfExists('salary_structures');
        Schema::dropIfExists('leaves');
        Schema::dropIfExists('attendances');
    }
};
