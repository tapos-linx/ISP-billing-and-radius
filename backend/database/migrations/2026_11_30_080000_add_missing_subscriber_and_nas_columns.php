<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (Schema::hasTable('subscribers')) {
            Schema::table('subscribers', function (Blueprint $table): void {
                if (! Schema::hasColumn('subscribers', 'pro_rata_balance')) {
                    $table->decimal('pro_rata_balance', 10, 2)->default(0.00);
                }
                if (! Schema::hasColumn('subscribers', 'grace_until')) {
                    $table->timestamp('grace_until')->nullable()->index();
                }
                if (! Schema::hasColumn('subscribers', 'vacation_until')) {
                    $table->timestamp('vacation_until')->nullable()->index();
                }
                if (! Schema::hasColumn('subscribers', 'dunning_state')) {
                    $table->string('dunning_state', 32)->default('active')->index();
                }
            });
        }

        if (Schema::hasTable('nas')) {
            Schema::table('nas', function (Blueprint $table): void {
                if (! Schema::hasColumn('nas', 'coa_port')) {
                    $table->unsignedInteger('coa_port')->default(3799);
                }
                if (! Schema::hasColumn('nas', 'api_host')) {
                    $table->string('api_host', 128)->nullable();
                }
                if (! Schema::hasColumn('nas', 'api_port')) {
                    $table->unsignedInteger('api_port')->default(8728);
                }
                if (! Schema::hasColumn('nas', 'api_username')) {
                    $table->string('api_username', 64)->nullable();
                }
                if (! Schema::hasColumn('nas', 'api_password_encrypted')) {
                    $table->text('api_password_encrypted')->nullable();
                }
                if (! Schema::hasColumn('nas', 'api_use_tls')) {
                    $table->boolean('api_use_tls')->default(true);
                }
                if (! Schema::hasColumn('nas', 'last_synced_at')) {
                    $table->timestamp('last_synced_at')->nullable();
                }
                if (! Schema::hasColumn('nas', 'sync_status')) {
                    $table->string('sync_status', 32)->default('pending');
                }
            });
        }
    }

    public function down(): void
    {
        // Non-destructive schema alignment migration
    }
};
