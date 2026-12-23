<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fund_transfers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('journal_entry_id')->nullable()->index();
            $table->unsignedBigInteger('tenant_id')->default(1)->index();
            $table->string('from_wallet_id')->index();
            $table->string('to_wallet_id')->index();
            $table->decimal('amount_bdt', 14, 2);
            $table->string('reference_id')->unique();
            $table->string('maker_id')->nullable();
            $table->string('checker_id')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'completed'])
                ->default('pending');
            $table->text('description')->nullable();
            $table->timestamps();

            // Indexes for common queries
            $table->index(['from_wallet_id', 'status']);
            $table->index(['to_wallet_id', 'status']);
            $table->index(['tenant_id', 'status']);
        });

        // Add foreign key after table creation (ledger_entries.journal_entry_id is unique)
        Schema::table('fund_transfers', function (Blueprint $table): void {
            $table->foreign('journal_entry_id')
                ->references('journal_entry_id')
                ->on('journal_entries')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fund_transfers');
    }
};
