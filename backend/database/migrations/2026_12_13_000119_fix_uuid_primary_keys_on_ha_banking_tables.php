<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23 fix-up: the HA/banking models use HasUuids, so their primary keys
 * are uuid strings named id. 000118 created them with a bigint id; recreate
 * the (empty) tables with uuid primary keys and add beftn_transactions.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['beftn_batches', 'anycast_nodes', 'dr_failover_drills', 'beftn_transactions'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            // Only rebuild while empty — never destroy live rows.
            if (DB::table($table)->count() > 0) {
                continue;
            }

            Schema::drop($table);
        }

        if (! Schema::hasTable('beftn_batches')) {
            Schema::create('beftn_batches', function (Blueprint $table): void {
                $table->uuid('id')->primary();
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
                $table->uuid('id')->primary();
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
                $table->uuid('id')->primary();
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

        if (! Schema::hasTable('beftn_transactions')) {
            Schema::create('beftn_transactions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->uuid('batch_id')->index();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->uuid('invoice_id')->nullable();
                $table->string('debit_reference', 64)->nullable();
                $table->decimal('amount_bdt', 14, 2);
                $table->string('status', 32)->default('pending');
                $table->string('bank_response_code', 8)->nullable();
                $table->text('bank_response_message')->nullable();
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('beftn_transactions');
        Schema::dropIfExists('dr_failover_drills');
        Schema::dropIfExists('anycast_nodes');
        Schema::dropIfExists('beftn_batches');
    }
};
