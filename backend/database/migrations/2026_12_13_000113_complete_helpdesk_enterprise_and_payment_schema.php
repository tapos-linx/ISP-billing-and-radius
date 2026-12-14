<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, idempotent schema completion for behaviour that application code
 * already implements but no previous migration provisions:
 *
 *  - Helpdesk: `ticket_slas` / `ticket_canned_replies` / `ticket_comments` are
 *    read and written by TicketService/HelpdeskController via the TicketSla,
 *    TicketCannedReply and TicketComment models; `tickets.ticket_id` is the
 *    model primary key. Seeded with the default SLA policy matrix and the
 *    tenant-1 canned replies the helpdesk screens rely on.
 *  - Enterprise/VoIP/Wholesale: `enterprise_circuits` is missing the SLA
 *    threshold columns and subscriber link the SLA service writes,
 *    `sla_breaches`, `wholesale_carriers`, `l2tp_tunnels` and `sip_trunks`
 *    have models but no table.
 *  - Copilot: `radacct.terminatecause` is selected by
 *    AiCopilotController::diagnose() for RADIUS session telemetry.
 *  - CRM/Commercial: `leads`, `quotes`, `ecaf_submissions`, `reseller_wallets`
 *    and `reseller_transactions` back models and services that no previous
 *    migration provisions, so the sales pipeline, eKYC/eCAF verification and
 *    reseller prepaid wallet flows cannot persist.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ticket_slas')) {
            Schema::create('ticket_slas', function (Blueprint $table): void {
                $table->bigIncrements('sla_id');
                $table->string('priority');
                $table->unsignedInteger('response_time_minutes')->default(60);
                $table->unsignedInteger('resolution_time_minutes')->default(480);
            });
        }

        if (! Schema::hasTable('ticket_canned_replies')) {
            Schema::create('ticket_canned_replies', function (Blueprint $table): void {
                $table->bigIncrements('reply_id');
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('title');
                $table->text('body');
            });
        }

        if (! Schema::hasTable('ticket_comments')) {
            Schema::create('ticket_comments', function (Blueprint $table): void {
                $table->uuid('comment_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->uuid('ticket_id')->nullable()->index();
                $table->unsignedInteger('user_id')->nullable();
                $table->boolean('is_internal')->default(false);
                $table->text('comment');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('tickets') && ! Schema::hasColumn('tickets', 'ticket_id')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->uuid('ticket_id')->nullable();
            });

            // Backfill pre-existing rows so the unique index can be created.
            DB::statement('UPDATE tickets SET ticket_id = gen_random_uuid() WHERE ticket_id IS NULL');

            Schema::table('tickets', function (Blueprint $table): void {
                $table->unique('ticket_id', 'tickets_ticket_id_unique');
            });
        }

        if (! Schema::hasTable('wholesale_carriers')) {
            Schema::create('wholesale_carriers', function (Blueprint $table): void {
                $table->uuid('carrier_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('carrier_name');
                $table->string('carrier_code');
                $table->string('account_number');
                $table->decimal('rate_per_mbps_bdt', 10, 2)->default(150.00);
                $table->string('status')->default('active');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('l2tp_tunnels')) {
            Schema::create('l2tp_tunnels', function (Blueprint $table): void {
                $table->uuid('tunnel_id')->primary();
                $table->uuid('carrier_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('tunnel_name');
                $table->string('local_endpoint_ip', 45);
                $table->string('remote_endpoint_ip', 45);
                $table->string('shared_secret');
                $table->unsignedInteger('committed_mbps')->default(1000);
                $table->unsignedInteger('active_sessions')->default(0);
                $table->string('status')->default('up');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('sip_trunks')) {
            Schema::create('sip_trunks', function (Blueprint $table): void {
                $table->uuid('trunk_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('name');
                $table->string('host');
                $table->unsignedInteger('port')->default(5060);
                $table->string('auth_username')->nullable();
                $table->string('auth_password')->nullable();
                $table->unsignedInteger('max_channels')->default(30);
                $table->string('status')->default('registered');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('sla_breaches')) {
            Schema::create('sla_breaches', function (Blueprint $table): void {
                $table->uuid('breach_id')->primary();
                $table->uuid('circuit_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('billing_month', 7);
                $table->decimal('actual_availability_pct', 6, 3)->default(0);
                $table->unsignedInteger('downtime_minutes')->default(0);
                $table->decimal('penalty_credit_bdt', 12, 2)->default(0);
                $table->unsignedBigInteger('credit_note_id')->nullable();
                $table->string('status')->default('pending');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('enterprise_circuits')) {
            Schema::table('enterprise_circuits', function (Blueprint $table): void {
                if (! Schema::hasColumn('enterprise_circuits', 'subscriber_id')) {
                    $table->string('subscriber_id', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('enterprise_circuits', 'max_latency_ms')) {
                    $table->unsignedInteger('max_latency_ms')->nullable();
                }
                if (! Schema::hasColumn('enterprise_circuits', 'max_jitter_ms')) {
                    $table->unsignedInteger('max_jitter_ms')->nullable();
                }
                if (! Schema::hasColumn('enterprise_circuits', 'max_packet_loss_pct')) {
                    $table->decimal('max_packet_loss_pct', 6, 3)->nullable();
                }
            });
        }

        if (Schema::hasTable('network_alarms')) {
            Schema::table('network_alarms', function (Blueprint $table): void {
                if (! Schema::hasColumn('network_alarms', 'suppressed_by_alarm_id')) {
                    $table->unsignedBigInteger('suppressed_by_alarm_id')->nullable()->index();
                }
                if (! Schema::hasColumn('network_alarms', 'cleared_at')) {
                    $table->timestamp('cleared_at')->nullable();
                }
            });
        }

        if (Schema::hasTable('field_technicians') && ! Schema::hasColumn('field_technicians', 'email')) {
            Schema::table('field_technicians', function (Blueprint $table): void {
                $table->string('email', 160)->nullable();
            });
        }

        if (! Schema::hasTable('work_orders')) {
            Schema::create('work_orders', function (Blueprint $table): void {
                $table->uuid('order_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('order_number', 64);
                $table->string('subscriber_id', 255)->nullable()->index();
                $table->uuid('ticket_id')->nullable();
                $table->uuid('technician_id')->nullable()->index();
                $table->string('type')->default('repair');
                $table->string('priority')->default('medium');
                $table->string('status')->default('pending');
                $table->string('address');
                $table->decimal('lat', 10, 7)->nullable();
                $table->decimal('lng', 10, 7)->nullable();
                $table->timestamp('scheduled_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->text('notes')->nullable();
                $table->text('customer_signature')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('inventory_warehouses')) {
            Schema::create('inventory_warehouses', function (Blueprint $table): void {
                $table->uuid('warehouse_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('name');
                $table->string('location');
                $table->string('manager_name')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('inventory_items')) {
            Schema::create('inventory_items', function (Blueprint $table): void {
                $table->uuid('item_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->uuid('warehouse_id')->nullable()->index();
                $table->string('subscriber_id', 255)->nullable()->index();
                $table->string('serial_number')->unique();
                $table->string('model')->nullable();
                $table->string('item_type')->default('onu');
                $table->string('status')->default('in_stock');
                $table->decimal('unit_cost_bdt', 12, 2)->default(0);
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('dial_plan_rates')) {
            Schema::table('dial_plan_rates', function (Blueprint $table): void {
                if (! Schema::hasColumn('dial_plan_rates', 'destination_prefix')) {
                    $table->string('destination_prefix', 255)->nullable()->index();
                }
                if (! Schema::hasColumn('dial_plan_rates', 'destination_name')) {
                    $table->string('destination_name', 255)->nullable();
                }
                if (! Schema::hasColumn('dial_plan_rates', 'rate_per_minute_bdt')) {
                    $table->decimal('rate_per_minute_bdt', 10, 4)->nullable();
                }
                if (! Schema::hasColumn('dial_plan_rates', 'pulse_seconds')) {
                    $table->unsignedInteger('pulse_seconds')->nullable()->default(60);
                }
            });

            // The DialPlanRate model uses `rate_id` as its primary key; the
            // legacy table only exposes `id`. Mirror it as a stored generated
            // column so Eloquent inserts and lookups resolve.
            if (! Schema::hasColumn('dial_plan_rates', 'rate_id') && Schema::hasColumn('dial_plan_rates', 'id')) {
                DB::statement('ALTER TABLE dial_plan_rates ADD COLUMN rate_id bigint GENERATED ALWAYS AS (id) STORED');
            }
        }

        if (Schema::hasTable('radacct') && ! Schema::hasColumn('radacct', 'terminatecause')) {
            Schema::table('radacct', function (Blueprint $table): void {
                $table->string('terminatecause', 32)->nullable();
            });
        }

        if (Schema::hasTable('voip_cdrs')) {
            Schema::table('voip_cdrs', function (Blueprint $table): void {
                if (! Schema::hasColumn('voip_cdrs', 'cdr_id')) {
                    $table->uuid('cdr_id')->nullable();
                }
                if (! Schema::hasColumn('voip_cdrs', 'trunk_id')) {
                    $table->uuid('trunk_id')->nullable()->index();
                }
                if (! Schema::hasColumn('voip_cdrs', 'duration_seconds')) {
                    $table->unsignedInteger('duration_seconds')->nullable();
                }
                if (! Schema::hasColumn('voip_cdrs', 'billable_seconds')) {
                    $table->unsignedInteger('billable_seconds')->nullable();
                }
                if (! Schema::hasColumn('voip_cdrs', 'rate_per_minute_bdt')) {
                    $table->decimal('rate_per_minute_bdt', 10, 4)->nullable();
                }
            });

            if (Schema::hasColumn('voip_cdrs', 'cdr_id') && ! $this->hasIndex('voip_cdrs', 'voip_cdrs_cdr_id_unique')) {
                DB::statement('UPDATE voip_cdrs SET cdr_id = gen_random_uuid() WHERE cdr_id IS NULL');
                DB::statement('CREATE UNIQUE INDEX voip_cdrs_cdr_id_unique ON voip_cdrs (cdr_id)');
            }

            // The rating service ingests CDRs without a subscriber link.
            if (Schema::hasColumn('voip_cdrs', 'subscriber_id') && ! $this->isColumnNullable('voip_cdrs', 'subscriber_id')) {
                DB::statement('ALTER TABLE voip_cdrs ALTER COLUMN subscriber_id DROP NOT NULL');
            }
        }

        // NOTE: payments.payment_id DEFAULT gen_random_uuid() is owned by
        // 2026_12_13_000111_add_missing_not_null_defaults_and_ont_olt_port.

        if (! Schema::hasTable('leads')) {
            Schema::create('leads', function (Blueprint $table): void {
                $table->uuid('lead_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('name');
                $table->string('phone', 32);
                $table->string('email')->nullable();
                $table->string('address');
                $table->decimal('lat', 10, 7)->nullable();
                $table->decimal('lng', 10, 7)->nullable();
                $table->string('status')->default('new');
                $table->string('stage')->default('inquiry');
                $table->text('notes')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('quotes')) {
            Schema::create('quotes', function (Blueprint $table): void {
                $table->uuid('quote_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->uuid('lead_id')->nullable()->index();
                $table->unsignedBigInteger('tariff_id')->nullable();
                $table->decimal('installation_charge_bdt', 12, 2)->default(0);
                $table->decimal('monthly_recurring_bdt', 12, 2)->default(0);
                $table->string('status')->default('sent');
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('feasibility_checks')) {
            Schema::create('feasibility_checks', function (Blueprint $table): void {
                $table->uuid('feasibility_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->uuid('lead_id')->nullable()->index();
                $table->string('nearest_pop_or_fat')->nullable();
                $table->unsignedInteger('distance_meters')->default(0);
                $table->boolean('is_feasible')->default(false);
                $table->unsignedInteger('max_bandwidth_mbps')->default(0);
                $table->unsignedInteger('estimated_drop_fiber_meters')->default(0);
                $table->timestamp('checked_at')->nullable();
            });
        }

        if (! Schema::hasTable('ecaf_submissions')) {
            Schema::create('ecaf_submissions', function (Blueprint $table): void {
                $table->uuid('ecaf_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('subscriber_id', 255)->nullable()->index();
                $table->string('nid_number', 32);
                $table->date('dob')->nullable();
                $table->string('full_name_bangla')->nullable();
                $table->string('full_name_english');
                $table->string('father_name')->nullable();
                $table->string('mother_name')->nullable();
                $table->text('permanent_address')->nullable();
                $table->text('present_address');
                $table->string('nid_front_path')->nullable();
                $table->string('nid_back_path')->nullable();
                $table->string('live_selfie_path')->nullable();
                $table->string('customer_signature_path')->nullable();
                $table->string('verification_status')->default('pending');
                $table->timestamp('btrc_verified_at')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('reseller_wallets')) {
            Schema::create('reseller_wallets', function (Blueprint $table): void {
                $table->uuid('wallet_id')->primary();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->unsignedBigInteger('reseller_id')->index();
                $table->decimal('balance_bdt', 14, 2)->default(0);
                $table->decimal('credit_limit_bdt', 14, 2)->default(0);
                $table->decimal('commission_rate_pct', 5, 2)->default(15.00);
                $table->string('status')->default('active');
                $table->timestamp('updated_at')->nullable();
                $table->unique(['tenant_id', 'reseller_id'], 'reseller_wallets_tenant_reseller_unique');
            });
        }

        if (! Schema::hasTable('reseller_transactions')) {
            Schema::create('reseller_transactions', function (Blueprint $table): void {
                $table->uuid('transaction_id')->primary();
                $table->uuid('wallet_id')->nullable()->index();
                $table->unsignedBigInteger('tenant_id')->default(1)->index();
                $table->string('type');
                $table->decimal('amount_bdt', 14, 2)->default(0);
                $table->decimal('balance_after_bdt', 14, 2)->default(0);
                $table->string('reference_id')->nullable();
                $table->string('description')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('ticket_slas') && DB::table('ticket_slas')->count() === 0) {
            DB::table('ticket_slas')->insert([
                ['priority' => 'low', 'response_time_minutes' => 480, 'resolution_time_minutes' => 2880],
                ['priority' => 'medium', 'response_time_minutes' => 240, 'resolution_time_minutes' => 1440],
                ['priority' => 'high', 'response_time_minutes' => 120, 'resolution_time_minutes' => 720],
                ['priority' => 'critical', 'response_time_minutes' => 15, 'resolution_time_minutes' => 60],
            ]);
        }

        if (Schema::hasTable('ticket_canned_replies') && DB::table('ticket_canned_replies')->where('tenant_id', 1)->count() === 0) {
            DB::table('ticket_canned_replies')->insert([
                [
                    'tenant_id' => 1,
                    'title' => 'Fiber cut confirmed',
                    'body' => 'Our NOC has confirmed a fiber cut on the affected segment. Restoration is in progress and we will update you within 30 minutes.',
                ],
                [
                    'tenant_id' => 1,
                    'title' => 'ONU optical power low',
                    'body' => 'The ONU Rx power is below the operational threshold. A technician will inspect the drop fiber and replace the patch cord if needed.',
                ],
                [
                    'tenant_id' => 1,
                    'title' => 'Billing discrepancy acknowledged',
                    'body' => 'We have logged your billing discrepancy and escalated it to the finance team. A revised invoice will be issued within one business day.',
                ],
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_transactions');
        Schema::dropIfExists('reseller_wallets');
        Schema::dropIfExists('feasibility_checks');
        Schema::dropIfExists('ecaf_submissions');
        Schema::dropIfExists('quotes');
        Schema::dropIfExists('leads');

        if (Schema::hasTable('network_alarms')) {
            foreach (['cleared_at', 'suppressed_by_alarm_id'] as $column) {
                if (Schema::hasColumn('network_alarms', $column)) {
                    Schema::table('network_alarms', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('field_technicians') && Schema::hasColumn('field_technicians', 'email')) {
            Schema::table('field_technicians', function (Blueprint $table): void {
                $table->dropColumn('email');
            });
        }

        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('inventory_warehouses');
        Schema::dropIfExists('work_orders');

        if (Schema::hasTable('radacct') && Schema::hasColumn('radacct', 'terminatecause')) {
            Schema::table('radacct', function (Blueprint $table): void {
                $table->dropColumn('terminatecause');
            });
        }

        if (Schema::hasTable('enterprise_circuits')) {
            foreach (['subscriber_id', 'max_latency_ms', 'max_jitter_ms', 'max_packet_loss_pct'] as $column) {
                if (Schema::hasColumn('enterprise_circuits', $column)) {
                    Schema::table('enterprise_circuits', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('dial_plan_rates')) {
            if (Schema::hasColumn('dial_plan_rates', 'rate_id')) {
                DB::statement('ALTER TABLE dial_plan_rates DROP COLUMN rate_id');
            }

            foreach (['destination_prefix', 'destination_name', 'rate_per_minute_bdt', 'pulse_seconds'] as $column) {
                if (Schema::hasColumn('dial_plan_rates', $column)) {
                    Schema::table('dial_plan_rates', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
        }

        if (Schema::hasTable('voip_cdrs')) {
            if ($this->hasIndex('voip_cdrs', 'voip_cdrs_cdr_id_unique')) {
                DB::statement('DROP INDEX voip_cdrs_cdr_id_unique');
            }

            $cdrColumns = array_filter(
                ['cdr_id', 'trunk_id', 'duration_seconds', 'billable_seconds', 'rate_per_minute_bdt'],
                fn (string $column): bool => Schema::hasColumn('voip_cdrs', $column)
            );
            if ($cdrColumns !== []) {
                Schema::table('voip_cdrs', function (Blueprint $table) use ($cdrColumns): void {
                    $table->dropColumn($cdrColumns);
                });
            }

            if (Schema::hasColumn('voip_cdrs', 'subscriber_id')
                && $this->isColumnNullable('voip_cdrs', 'subscriber_id')
                && DB::table('voip_cdrs')->whereNull('subscriber_id')->count() === 0) {
                DB::statement('ALTER TABLE voip_cdrs ALTER COLUMN subscriber_id SET NOT NULL');
            }
        }

        if (Schema::hasTable('tickets') && Schema::hasColumn('tickets', 'ticket_id')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropUnique('tickets_ticket_id_unique');
                $table->dropColumn('ticket_id');
            });
        }

        Schema::dropIfExists('sla_breaches');
        Schema::dropIfExists('sip_trunks');
        Schema::dropIfExists('l2tp_tunnels');
        Schema::dropIfExists('wholesale_carriers');
        Schema::dropIfExists('ticket_comments');
        Schema::dropIfExists('ticket_canned_replies');
        Schema::dropIfExists('ticket_slas');
    }

    /**
     * Whether the given column currently accepts NULL.
     */
    private function isColumnNullable(string $table, string $column): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return false;
        }

        $row = DB::selectOne(
            'SELECT is_nullable FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
            [$table, $column]
        );

        return $row !== null && $row->is_nullable === 'YES';
    }

    /**
     * Whether the given named index already exists.
     */
    private function hasIndex(string $table, string $index): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return true;
        }

        $row = DB::selectOne(
            'SELECT 1 AS present FROM pg_indexes WHERE tablename = ? AND indexname = ?',
            [$table, $index]
        );

        return $row !== null;
    }
};
