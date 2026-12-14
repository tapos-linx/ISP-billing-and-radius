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
        Schema::create('failed_coa_jobs', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('tenant_id')->default(1)->index();
            $table->uuid('subscriber_id')->index();
            $table->string('username', 64);
            $table->ipAddress('nas_ip');
            $table->string('action', 32);
            $table->text('error_reason');
            $table->timestamp('created_at')->index();

            $table->index(['tenant_id', 'subscriber_id']);
            $table->index(['tenant_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('failed_coa_jobs');
    }
};
