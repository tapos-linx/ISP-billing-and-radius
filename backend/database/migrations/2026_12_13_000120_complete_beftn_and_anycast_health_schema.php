<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stage 23 fix-up 2: complete the BEFTN clearing and anycast health schema —
 * beftn_transactions gains the DirectDebitClearingService columns, latency
 * columns become float (the models cast them), and anycast_health_checks is
 * created. Empty-table guard keeps this additive and reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('anycast_nodes')) {
            if (Schema::hasColumn('anycast_nodes', 'auth_latency_ms')) {
                DB::statement('ALTER TABLE anycast_nodes ALTER COLUMN auth_latency_ms TYPE double precision');
            }
            if (Schema::hasColumn('anycast_nodes', 'replication_lag_seconds')) {
                DB::statement('ALTER TABLE anycast_nodes ALTER COLUMN replication_lag_seconds TYPE double precision');
            }
        }

        if (Schema::hasTable('beftn_transactions') && DB::table('beftn_transactions')->count() === 0) {
            Schema::drop('beftn_transactions');
        }

        if (! Schema::hasTable('beftn_transactions')) {
            Schema::create('beftn_transactions', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('batch_id')->index();
                $table->uuid('invoice_id')->nullable()->index();
                $table->uuid('subscriber_id')->index();
                $table->string('instruction_id', 64)->nullable();
                $table->string('mandate_reference', 64)->nullable();
                $table->string('customer_bank_name', 128)->nullable();
                $table->string('customer_routing_no', 16)->nullable();
                $table->string('customer_account_no', 64)->nullable();
                $table->string('account_title', 128)->nullable();
                $table->decimal('amount_bdt', 14, 2);
                $table->string('status', 32)->default('pending');
                $table->string('return_code', 8)->nullable();
                $table->text('failure_reason')->nullable();
                $table->timestamp('settled_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('anycast_health_checks')) {
            Schema::create('anycast_health_checks', function (Blueprint $table): void {
                $table->id();
                $table->uuid('node_id')->index();
                $table->double('auth_latency_ms')->nullable();
                $table->double('acct_latency_ms')->nullable();
                $table->double('replication_lag_seconds')->nullable();
                $table->boolean('bgp_session_up')->default(true);
                $table->double('packet_loss_pct')->default(0);
                $table->boolean('is_healthy')->default(true);
                $table->json('details')->nullable();
                $table->timestamp('checked_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('anycast_health_checks');

        if (DB::table('beftn_transactions')->count() === 0) {
            Schema::drop('beftn_transactions');
        }

        DB::statement('ALTER TABLE anycast_nodes ALTER COLUMN auth_latency_ms TYPE integer');
        DB::statement('ALTER TABLE anycast_nodes ALTER COLUMN replication_lag_seconds TYPE integer');
    }
};
