<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23: add the HA / banking tables consumed by BeftnBatch, AnycastNode
 * and DrFailoverDrill, and enforce append-only immutability on the audit
 * ledgers (the guard migration ran before these tables were distributed, so
 * its guarded creation was skipped).
 *
 * billing_audit_logs is a Citus reference table: triggers are unsupported
 * there, so append-only protection uses raising rules instead.
 * ledger_entries is a local table and gets a regular trigger.
 *
 * Additive and reversible; every step is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('beftn_batches')) {
            Schema::create('beftn_batches', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('batch_number', 64)->unique();
                $table->date('settlement_date');
                $table->string('clearing_type', 32)->default('BEFTN');
                $table->unsignedInteger('total_count')->default(0);
                $table->decimal('total_amount_bdt', 14, 2)->default(0);
                $table->string('status', 32)->default('pending');
                $table->string('originator_bank_code', 16)->nullable();
                $table->string('originator_routing_no', 16)->nullable();
                $table->string('originator_account_no', 64)->nullable();
                $table->string('originator_name', 128)->nullable();
                $table->string('file_reference', 128)->nullable();
                $table->text('batch_payload')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('anycast_nodes')) {
            Schema::create('anycast_nodes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('node_code', 32)->unique();
                $table->string('region', 32)->default('dhaka');
                $table->string('pop_name', 64)->nullable();
                $table->string('vip_ipv4', 45)->nullable();
                $table->string('physical_ip', 45)->nullable();
                $table->unsignedInteger('bgp_asn')->nullable();
                $table->string('bgp_community', 32)->nullable();
                $table->unsignedInteger('weight')->default(100);
                $table->string('status', 32)->default('healthy');
                $table->boolean('is_announced')->default(true);
                $table->unsignedInteger('auth_latency_ms')->nullable();
                $table->unsignedInteger('replication_lag_seconds')->nullable();
                $table->timestamp('last_heartbeat_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('dr_failover_drills')) {
            Schema::create('dr_failover_drills', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('drill_name', 128);
                $table->string('drill_type', 32)->default('game_day');
                $table->string('initiated_by', 128)->nullable();
                $table->string('primary_region', 32)->default('dhaka');
                $table->string('secondary_region', 32)->default('singapore');
                $table->string('status', 32)->default('running');
                $table->unsignedInteger('rto_seconds')->nullable();
                $table->unsignedInteger('rpo_seconds')->nullable();
                $table->boolean('sentinel_failover_verified')->default(false);
                $table->boolean('replica_promotion_verified')->default(false);
                $table->boolean('s3_wal_restored')->default(false);
                $table->boolean('anycast_diverted')->default(false);
                $table->string('audit_hash', 64)->nullable();
                $table->text('drill_log')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }

        // ledger_entries is a local table: a trigger enforces append-only.
        if (Schema::hasTable('ledger_entries')) {
            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION gentle_ai_prevent_mutation_ledger_entries()
RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'ledger_entries is strictly append-only: % denied', TG_OP;
END;
$$ LANGUAGE plpgsql;
SQL);
            DB::statement('DROP TRIGGER IF EXISTS trg_protect_ledger_entries ON ledger_entries');
            DB::statement(
                'CREATE TRIGGER trg_protect_ledger_entries BEFORE UPDATE OR DELETE ON ledger_entries
                 FOR EACH ROW EXECUTE FUNCTION gentle_ai_prevent_mutation_ledger_entries();'
            );
        }

        // billing_audit_logs is a Citus reference table: triggers are
        // unsupported, so raising rules provide the append-only guard.
        if (Schema::hasTable('billing_audit_logs')) {
            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION gentle_ai_prevent_mutation_billing_audit_logs()
RETURNS void AS $$
BEGIN
    RAISE EXCEPTION 'billing_audit_logs is strictly append-only: UPDATE/DELETE denied';
END;
$$ LANGUAGE plpgsql;
SQL);
            DB::statement('DROP RULE IF EXISTS billing_audit_logs_no_update ON billing_audit_logs');
            DB::statement('DROP RULE IF EXISTS billing_audit_logs_no_delete ON billing_audit_logs');
            DB::statement(
                'CREATE RULE billing_audit_logs_no_update AS ON UPDATE TO billing_audit_logs
                 DO INSTEAD SELECT gentle_ai_prevent_mutation_billing_audit_logs();'
            );
            DB::statement(
                'CREATE RULE billing_audit_logs_no_delete AS ON DELETE TO billing_audit_logs
                 DO INSTEAD SELECT gentle_ai_prevent_mutation_billing_audit_logs();'
            );
        }
    }

    public function down(): void
    {
        DB::statement('DROP RULE IF EXISTS billing_audit_logs_no_update ON billing_audit_logs');
        DB::statement('DROP RULE IF EXISTS billing_audit_logs_no_delete ON billing_audit_logs');
        DB::statement('DROP FUNCTION IF EXISTS gentle_ai_prevent_mutation_billing_audit_logs()');
        DB::statement('DROP TRIGGER IF EXISTS trg_protect_ledger_entries ON ledger_entries');
        DB::statement('DROP FUNCTION IF EXISTS gentle_ai_prevent_mutation_ledger_entries()');

        Schema::dropIfExists('dr_failover_drills');
        Schema::dropIfExists('anycast_nodes');
        Schema::dropIfExists('beftn_batches');
    }
};
