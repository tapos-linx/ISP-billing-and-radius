<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class TenantTablePolicyInventoryTest extends TestCase
{
    // Keep the migration inventory available in backend-only test containers.
    private const TABLES = <<<'TABLES'
        aaa_user_directory anycast_nodes attendances backup_runs bandwidth_samples_95th bank_statement_lines
        bank_statements beftn_batches beftn_transactions bgp_peers bgp_telemetry
        billing_reconciliation_gaps branches branding btrc_audit_logs btrc_regulatory_reports
        capacity_forecasts cash_collections cash_shifts cgnat_bindings cgnat_pba_logs cgnat_session_logs
        collection_strategies compliance_report_audits copilot_diagnostic_logs credit_notes credit_profiles
        credit_risk_alerts cross_region_incidents data_topups designations device_health_metrics
        device_metrics dial_plan_rates distribution_boxes dns_sinkhole_hits dns_sinkhole_rules
        dr_failover_drills dunning_events ecaf_submissions employee_advances employee_departments
        employee_loans employees enterprise_circuits expense_categories expenses export_batches
        failed_coa_jobs fault_correlation_rules fault_correlations feasibility_checks fiber_paths
        field_technicians financial_anomalies financial_anomaly_rules fraud_cases fraud_risk_scores
        fraud_rules fund_transfers fup_quotas hotspot_profiles hotspot_vouchers import_batch_item_radius_snapshots import_batch_items import_batches
        inventory_items inventory_movements inventory_warehouses invoice_payment_allocations invoices ip_allocations
        ip_assignment_history ip_pools journal_entries l2tp_tunnels leads leaves ledger_accounts
        ledger_entries mobile_push_notifications mobile_sync_events nas netflow_records
        network_alarms network_devices network_sync_events noc_action_audits notification_logs
        notification_preferences notification_templates olt_devices olts onu_fault_events onu_optical_telemetry onus otdr_traces
        package_changes packages payment_behavior_patterns payment_gateway_configs payment_tokens
        payment_webhook_logs payment_webhooks payments payroll_run_items payroll_runs payrolls pops
        promotions purchase_orders quotes radacct radcheck radreply rbac_audit_logs refunds
        regional_alerts regional_capacity_forecasts regional_health_snapshots reseller_transactions
        reseller_wallets revenue_leakage_trackers roles router_config_backups router_reconciliation_queue saas_invoices saas_subscriptions
        saas_usage_records salary_structures sip_trunks sla_breaches sms_deliveries splitters
        staff_advances staff_commission_rules staff_salary_structures subscriber_devices
        subscriber_move_history subscribers subzones supplier_invoices tariffs ticket_canned_replies
        ticket_comments tickets time_of_day_profiles users vat_mushak_reports velocity_checks
        vendor_audit_trails vendor_certifications vendor_compliance_assessments
        vendor_performance_scorecards vendors voip_cdrs webhook_deliveries webhook_subscriptions
        wholesale_carriers wireguard_peers work_orders zones
        TABLES;

    public function test_every_tenant_table_has_a_forced_read_and_write_policy(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL policy catalogs.');
        }

        $rows = DB::select(<<<'SQL'
            SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity,
                   p.policyname, p.cmd, p.qual, p.with_check, p.roles::text AS targets, p.permissive
            FROM pg_class c
            JOIN pg_attribute a ON a.attrelid = c.oid
            LEFT JOIN pg_policies p ON p.schemaname = 'public' AND p.tablename = c.relname
            WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p')
              AND a.attname = 'tenant_id' AND NOT a.attisdropped
            SQL);

        $aaa = ['aaa_user_directory', 'nas', 'radacct', 'radcheck', 'radreply'];
        $hasApp = DB::scalar("SELECT to_regrole('isp_app') IS NOT NULL");
        $hasRadius = DB::scalar("SELECT to_regrole('freeradius_app') IS NOT NULL");
        $radiusTables = [];
        $tenantTables = [];
        $tables = [];
        $errors = [];
        foreach ($rows as $row) {
            $table = $row->relname;
            $tables[$table] = true;
            if ($table === 'users') {
                continue; // Login must resolve identities before tenant binding.
            }

            if (! $row->relrowsecurity || ! $row->relforcerowsecurity) {
                $errors[] = "$table requires ENABLE and FORCE RLS";
            }
            if ($row->policyname === 'freeradius_aaa_access') {
                $radiusTables[] = $table;
                if ($row->targets !== '{freeradius_app}' || $row->cmd !== 'ALL'
                    || $row->permissive !== 'PERMISSIVE' || $row->qual !== 'true' || $row->with_check !== 'true') {
                    $errors[] = "$table has an invalid FreeRADIUS policy";
                }

                continue;
            }

            if ($row->policyname !== 'tenant_rls' || $row->cmd !== 'ALL') {
                $errors[] = "$table missing tenant_rls FOR ALL or has an unexpected policy";

                continue;
            }

            $tenantTables[] = $table;
            if (in_array($table, $aaa, true) && $row->targets !== ($hasApp ? '{isp_app}' : '{public}')) {
                $errors[] = "$table has an unexpected tenant policy role";
            }

            foreach (['qual', 'with_check'] as $clause) {
                $expression = $row->{$clause} ?? '';
                if (! str_contains($expression, 'app.current_tenant_id')
                    || ! str_contains($expression, 'app.is_super_admin')
                    || ! preg_match('/\btenant_id\b.*=\s*\(*NULLIF/i', $expression)
                    || preg_match('/\bIS NULL\b/i', $expression)) {
                    $errors[] = "$table has an unexpected $clause expression";
                }
            }
        }

        $expected = preg_split('/\s+/', trim(self::TABLES));
        $this->assertIsArray($expected);
        $this->assertEqualsCanonicalizing($expected, array_keys($tables));
        $this->assertEqualsCanonicalizing(array_diff($expected, ['users']), $tenantTables);
        $this->assertEqualsCanonicalizing($hasRadius ? $aaa : [], $radiusTables);
        $this->assertSame([], $errors, implode("\n", $errors));
    }
}
