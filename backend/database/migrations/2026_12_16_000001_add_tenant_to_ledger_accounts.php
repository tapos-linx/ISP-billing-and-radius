<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_accounts', function (Blueprint $table): void {
            if (! Schema::hasColumn('ledger_accounts', 'tenant_id')) {
                $table->unsignedBigInteger('tenant_id')->default(1)->after('is_active')->index();
            }
            if (! Schema::hasColumn('ledger_accounts', 'opening_balance_bdt')) {
                $table->decimal('opening_balance_bdt', 14, 2)->default(0.00)->after('tenant_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ledger_accounts', function (Blueprint $table): void {
            $table->dropColumn(['tenant_id', 'opening_balance_bdt']);
        });
    }
};
