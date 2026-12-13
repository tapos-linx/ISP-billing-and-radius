<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23 fix-up 5:
 * - cgnat_bindings.subscriber_id joins subscribers.subscriber_id (varchar PK);
 *   subscribers is a Citus-distributed table on that column, so the local FK
 *   column is aligned to varchar instead.
 * - payment_webhooks.tenant_id defaults to 1 (matches payment_webhook_logs) so
 *   webhook inserts without an authenticated tenant context no longer fail.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cgnat_bindings')) {
            $column = DB::select(
                "select data_type from information_schema.columns
                 where table_schema = current_schema() and table_name = 'cgnat_bindings' and column_name = 'subscriber_id'"
            );

            if ($column !== [] && $column[0]->data_type === 'uuid') {
                DB::statement('ALTER TABLE cgnat_bindings ALTER COLUMN subscriber_id TYPE varchar(255) USING subscriber_id::varchar');
            }
        }

        if (Schema::hasTable('payment_webhooks')) {
            $column = DB::select(
                "select column_default from information_schema.columns
                 where table_schema = current_schema() and table_name = 'payment_webhooks' and column_name = 'tenant_id'"
            );

            if ($column !== [] && $column[0]->column_default === null) {
                DB::statement('ALTER TABLE payment_webhooks ALTER COLUMN tenant_id SET DEFAULT 1');
            }
        }
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payment_webhooks ALTER COLUMN tenant_id DROP DEFAULT');
        // The varchar column is left as-is on rollback: converting back to
        // uuid is only safe when every row is a valid UUID.
    }
};
