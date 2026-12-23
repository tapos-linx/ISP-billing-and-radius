<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Add reseller hierarchy columns to reseller_wallets table.
 *
 * Columns added:
 *   - parent_wallet_id (uuid, nullable, indexed) — self-referencing parent wallet id
 *   - hierarchy_depth (unsignedTinyInteger, default 0)
 *   - override_commission_pct (decimal 5, 2, nullable)
 *
 * The foreign key constraint on parent_wallet_id → reseller_wallets.wallet_id
 * is only applied when the driver is NOT SQLite (safe for both PostgreSQL and SQLite test runs).
 *
 * @p1-120
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reseller_wallets')) {
            return;
        }

        // Idempotent: only add columns that do not already exist
        if (! Schema::hasColumn('reseller_wallets', 'parent_wallet_id')) {
            Schema::table('reseller_wallets', function (Blueprint $table): void {
                $table->uuid('parent_wallet_id')->nullable()->index();
            });
        }

        if (! Schema::hasColumn('reseller_wallets', 'hierarchy_depth')) {
            Schema::table('reseller_wallets', function (Blueprint $table): void {
                $table->unsignedTinyInteger('hierarchy_depth')->default(0);
            });
        }

        if (! Schema::hasColumn('reseller_wallets', 'override_commission_pct')) {
            Schema::table('reseller_wallets', function (Blueprint $table): void {
                $table->decimal('override_commission_pct', 5, 2)->nullable();
            });
        }

        // Add foreign key constraint on parent_wallet_id for non-SQLite drivers only
        if (DB::getDriverName() !== 'sqlite') {
            if (Schema::hasColumn('reseller_wallets', 'parent_wallet_id')) {
                Schema::table('reseller_wallets', function (Blueprint $table): void {
                    $table->foreign('parent_wallet_id')
                        ->references('wallet_id')
                        ->on('reseller_wallets')
                        ->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('reseller_wallets')) {
            return;
        }

        // Drop foreign key constraint on non-SQLite drivers
        if (DB::getDriverName() !== 'sqlite') {
            try {
                Schema::table('reseller_wallets', function (Blueprint $table): void {
                    $table->dropForeign('reseller_wallets_parent_wallet_id_fk');
                });
            } catch (Exception $e) {
                // Foreign key may not exist; ignore silently
            }
        }

        // Drop the 3 added columns if they exist
        if (Schema::hasColumn('reseller_wallets', 'override_commission_pct')) {
            Schema::table('reseller_wallets', function (Blueprint $table): void {
                $table->dropColumn('override_commission_pct');
            });
        }

        if (Schema::hasColumn('reseller_wallets', 'hierarchy_depth')) {
            Schema::table('reseller_wallets', function (Blueprint $table): void {
                $table->dropColumn('hierarchy_depth');
            });
        }

        if (Schema::hasColumn('reseller_wallets', 'parent_wallet_id')) {
            Schema::table('reseller_wallets', function (Blueprint $table): void {
                $table->dropColumn('parent_wallet_id');
            });
        }
    }
};
