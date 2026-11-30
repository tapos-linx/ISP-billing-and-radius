<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
public function up(): void
{
    if (! Schema::hasTable('billing_audit_logs')) {
        Schema::create('billing_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('event_type', 64)->index();
            $table->string('entity_type', 64)->index();
            $table->string('entity_id', 128)->index();
            $table->string('actor_type', 64);
            $table->string('actor_id', 128);
            $table->jsonb('prev_state')->nullable();
            $table->jsonb('new_state')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->char('hash_signature', 64);
            $table->char('prev_hash', 64);
            $table->timestamp('created_at')->useCurrent();
        });
    }

    if (DB::getDriverName() === 'pgsql') {
        try {
            DB::statement("SELECT create_reference_table('billing_audit_logs');");
        } catch (\Throwable $e) {
            // Already a reference/distributed table or running on single-node PostgreSQL
        }

        // Citus reference tables disallow triggers; enforce append-only via rules + optional trigger
        DB::statement('CREATE OR REPLACE RULE billing_audit_logs_no_update AS ON UPDATE TO billing_audit_logs DO INSTEAD NOTHING;');
        DB::statement('CREATE OR REPLACE RULE billing_audit_logs_no_delete AS ON DELETE TO billing_audit_logs DO INSTEAD NOTHING;');

        try {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_billing_audit_log_modification()
                RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'billing_audit_logs is append-only and immutable';
                END;
                $$ LANGUAGE plpgsql;
            SQL);
            DB::statement('DROP TRIGGER IF EXISTS trg_protect_billing_audit_logs ON billing_audit_logs;');
            DB::statement(<<<'SQL'
                CREATE TRIGGER trg_protect_billing_audit_logs
                BEFORE UPDATE OR DELETE ON billing_audit_logs
                FOR EACH ROW
                EXECUTE FUNCTION prevent_billing_audit_log_modification();
            SQL);
        } catch (\Throwable $e) {
            // Reference tables use DO INSTEAD NOTHING rules above
        }
    }
}

public function down(): void
{
    // Append-only audit table preserved on rollback
}
};