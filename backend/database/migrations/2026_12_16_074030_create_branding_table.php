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
        if (! Schema::hasTable('branding')) {
            Schema::create('branding', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->unique()->index();
                $table->string('company_name', 255);
                $table->string('company_slug', 100)->unique();
                $table->string('logo_url', 512)->nullable();
                $table->string('favicon_url', 512)->nullable();
                $table->string('primary_color', 16)->default('#007bff');
                $table->string('secondary_color', 16)->default('#6c757d');
                $table->string('accent_color', 16)->default('#28a745');
                $table->string('custom_domain', 255)->nullable();
                $table->string('email_from_name', 255)->nullable();
                $table->string('email_from_address', 255)->nullable();
                $table->string('sms_signature', 160)->nullable();
                $table->json('custom_css')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['tenant_id', 'is_active']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branding');
    }
};
