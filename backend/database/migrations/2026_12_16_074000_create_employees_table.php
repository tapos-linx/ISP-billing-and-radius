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
        if (! Schema::hasTable('employees')) {
            Schema::create('employees', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable()->unique()->index();
                $table->string('employee_id', 32)->unique()->comment('Employee identification number');
                $table->unsignedBigInteger('department_id')->nullable()->index();
                $table->unsignedBigInteger('designation_id')->nullable()->index();
                $table->date('date_of_joining')->nullable();
                $table->string('phone', 32)->nullable();
                $table->string('emergency_contact', 32)->nullable();
                $table->text('address')->nullable();
                $table->string('status', 32)->default('active')->index(); // active, inactive, terminated, on_leave
                $table->timestamps();
                $table->softDeletes();

                $table->foreign('user_id')->references('id')->on('users')->onDelete('set null');
                $table->foreign('department_id')->references('department_id')->on('employee_departments')->onDelete('set null');
                $table->foreign('designation_id')->references('designation_id')->on('designations')->onDelete('set null');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
