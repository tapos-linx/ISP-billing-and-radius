<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('journal_entry_id')->unique()->index();
            $table->unsignedBigInteger('tenant_id')->default(1)->index();
            $table->string('reference_type', 64)->index();
            $table->uuid('reference_id')->nullable()->index();
            $table->text('description')->nullable();
            $table->timestamp('posted_at')->useCurrent()->index();
            $table->boolean('is_reversed')->default(false)->index();
            $table->uuid('reversed_by')->nullable()->index();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
        });

        // Add foreign key for reversed_by
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->foreign('reversed_by')->references('journal_entry_id')->on('journal_entries')->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_entries');
    }
};
