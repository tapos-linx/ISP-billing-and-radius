<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Align agent_commissions.invoice_id (bigint) with invoices.invoice_id (uuid)
 * so Eloquent belongsTo(Invoice::class, 'invoice_id', 'invoice_id') and API
 * validation against invoices.invoice_id work cleanly on PostgreSQL/Citus.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_commissions') || ! Schema::hasColumn('agent_commissions', 'invoice_id')) {
            return;
        }

        $column = DB::selectOne(
            "SELECT data_type FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'agent_commissions' AND column_name = 'invoice_id'"
        );

        if ($column !== null && $column->data_type !== 'uuid') {
            DB::statement('ALTER TABLE agent_commissions ALTER COLUMN invoice_id TYPE uuid USING NULL::uuid');
        }
    }

    public function down(): void
    {
        // Non-destructive rollback intentionally left as no-op to protect UUID invoice links.
    }
};
