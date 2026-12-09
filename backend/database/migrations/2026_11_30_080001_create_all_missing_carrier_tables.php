<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('invoices')) {
            Schema::create('invoices', function (Blueprint $table) {
                $table->uuid('invoice_id')->primary();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->decimal('amount_bdt', 10, 2);
                $table->decimal('subtotal_bdt', 10, 2)->default(0);
                $table->decimal('vat_rate_percent', 5, 2)->default(5.00);
                $table->decimal('vat_amount_bdt', 10, 2)->default(0);
                $table->decimal('total_bdt', 10, 2);
                $table->string('status', 32)->default('issued'); // issued, paid, cancelled, overdue
                $table->timestamp('due_date')->nullable();
                $table->timestamp('paid_at')->nullable();
                $table->string('isp_bin_number', 64)->nullable();
                $table->string('mushak_6_3_number', 64)->nullable();
                $table->string('customer_bin_nid', 64)->nullable();
                $table->boolean('is_prorata')->default(false);
                $table->unsignedInteger('prorata_days')->nullable();
                $table->string('pdf_path', 255)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('payments')) {
            Schema::create('payments', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->uuid('invoice_id')->nullable()->index();
                $table->decimal('amount_bdt', 10, 2);
                $table->string('gateway', 32); // sslcommerz, bkash, nagad, cash
                $table->string('trx_id', 128)->unique();
                $table->string('status', 32)->default('completed');
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('otdr_traces')) {
            Schema::create('otdr_traces', function (Blueprint $table) {
                $table->id();
                $table->uuid('trace_id')->unique();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('circuit_or_port_ref', 128);
                $table->decimal('round_trip_time_ns', 12, 2)->nullable();
                $table->decimal('fiber_refractive_index', 6, 4)->default(1.4682);
                $table->decimal('optical_loss_db', 6, 2)->nullable();
                $table->decimal('fault_distance_meters', 10, 2)->nullable();
                $table->string('fault_type', 64)->default('fiber_break');
                $table->text('estimated_location_address')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('field_technicians')) {
            Schema::create('field_technicians', function (Blueprint $table) {
                $table->id();
                $table->uuid('technician_id')->unique();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('name', 128);
                $table->string('phone', 32);
                $table->string('zone', 64)->nullable();
                $table->string('status', 32)->default('available');
                $table->decimal('current_lat', 10, 7)->nullable();
                $table->decimal('current_lng', 10, 7)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('capacity_forecasts')) {
            Schema::create('capacity_forecasts', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('resource_type', 64);
                $table->string('resource_id', 128);
                $table->decimal('current_utilization_pct', 5, 2);
                $table->decimal('daily_growth_rate_pct', 5, 2);
                $table->unsignedInteger('days_to_exhaustion');
                $table->text('recommended_action');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cash_shifts')) {
            Schema::create('cash_shifts', function (Blueprint $table) {
                $table->id();
                $table->uuid('shift_id')->unique();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->unsignedBigInteger('cashier_user_id')->index();
                $table->decimal('starting_cash_bdt', 10, 2);
                $table->decimal('closing_cash_bdt', 10, 2)->nullable();
                $table->decimal('discrepancy_bdt', 10, 2)->default(0);
                $table->string('status', 32)->default('open');
                $table->text('notes')->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cash_collections')) {
            Schema::create('cash_collections', function (Blueprint $table) {
                $table->id();
                $table->uuid('collection_id')->unique();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('shift_id')->index();
                $table->uuid('subscriber_id')->index();
                $table->uuid('invoice_id')->nullable();
                $table->decimal('amount_bdt', 10, 2);
                $table->string('receipt_number', 64)->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('webhook_subscriptions')) {
            Schema::create('webhook_subscriptions', function (Blueprint $table) {
                $table->id();
                $table->uuid('subscription_id')->unique();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('target_url', 255);
                $table->json('events');
                $table->string('secret', 128);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('fup_quotas')) {
            Schema::create('fup_quotas', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->boolean('is_throttled')->default(false);
                $table->bigInteger('total_bytes_used')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('time_of_day_profiles')) {
            Schema::create('time_of_day_profiles', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('profile_name', 64);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('netflow_records')) {
            Schema::create('netflow_records', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->string('src_ip', 45);
                $table->string('dst_ip', 45);
                $table->string('protocol', 16);
                $table->unsignedInteger('src_port');
                $table->unsignedInteger('dst_port');
                $table->bigInteger('bytes');
                $table->bigInteger('packets');
                $table->string('category', 64)->default('other');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('cgnat_bindings')) {
            Schema::create('cgnat_bindings', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->string('private_ip', 45);
                $table->string('public_ip', 45);
                $table->unsignedInteger('port_start');
                $table->unsignedInteger('port_end');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('voip_cdrs')) {
            Schema::create('voip_cdrs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->string('call_id', 128)->unique();
                $table->uuid('subscriber_id')->index();
                $table->string('caller_e164', 32);
                $table->string('callee_e164', 32);
                $table->decimal('cost_bdt', 10, 4)->default(0);
                $table->string('disposition', 32)->default('ANSWERED');
                $table->timestamp('started_at')->nullable();
                $table->timestamp('answered_at')->nullable();
                $table->timestamp('ended_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('ledger_entries')) {
            Schema::create('ledger_entries', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('invoice_id')->nullable()->index();
                $table->string('description', 255);
                $table->decimal('debit_bdt', 12, 2)->default(0);
                $table->decimal('credit_bdt', 12, 2)->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('tickets')) {
            Schema::create('tickets', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('tenant_id')->default(1)->index();
                $table->uuid('subscriber_id')->index();
                $table->string('category', 64)->default('general');
                $table->string('priority', 32)->default('medium');
                $table->string('status', 32)->default('open');
                $table->text('subject');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('voip_cdrs');
        Schema::dropIfExists('cgnat_bindings');
        Schema::dropIfExists('netflow_records');
        Schema::dropIfExists('time_of_day_profiles');
        Schema::dropIfExists('fup_quotas');
        Schema::dropIfExists('webhook_subscriptions');
        Schema::dropIfExists('cash_collections');
        Schema::dropIfExists('cash_shifts');
        Schema::dropIfExists('capacity_forecasts');
        Schema::dropIfExists('field_technicians');
        Schema::dropIfExists('otdr_traces');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
    }
};
