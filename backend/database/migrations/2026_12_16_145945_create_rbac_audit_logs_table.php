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
        Schema::create('rbac_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('action', 64)->index();
            $table->string('entity_type', 32)->index(); // role, permission
            $table->unsignedBigInteger('entity_id')->index();
            $table->json('details')->nullable();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedInteger('tenant_id')->nullable()->index();
            $table->timestamps();

            $table->index(['entity_type', 'entity_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rbac_audit_logs');
    }
};
