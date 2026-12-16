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
        if (! Schema::hasTable('notification_templates')) {
            Schema::create('notification_templates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('channel', 32); // 'email', 'sms', 'whatsapp', 'push'
                $table->string('code', 64); // e.g. 'welcome', 'invoice_due', 'payment_received'
                $table->string('subject', 255)->nullable();
                $table->text('body');
                $table->json('variables')->nullable(); // expected variable names
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['tenant_id', 'channel', 'code']);
                $table->index(['tenant_id', 'channel', 'is_active']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notification_templates');
    }
};
