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
        if (! Schema::hasTable('import_batches')) {
            Schema::create('import_batches', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('batch_id', 64)->unique();
                $table->string('file_name', 255);
                $table->string('file_path', 512);
                $table->string('status', 32)->default('pending'); // pending, processing, completed, failed, partially_completed
                $table->integer('total_rows')->default(0);
                $table->integer('processed_rows')->default(0);
                $table->integer('success_rows')->default(0);
                $table->integer('failed_rows')->default(0);
                $table->integer('duplicate_rows')->default(0);
                $table->json('errors')->nullable();
                $table->json('duplicate_preview')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['tenant_id', 'status']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_batches');
    }
};
