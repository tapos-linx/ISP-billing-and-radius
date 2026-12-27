# Tenant table security matrix — S0-P0-03

Base `51822af` plus the Wave 1 migration · 134 migrations in `backend/database/migrations` · **[NOT VERIFIED] on live Citus 12.1**

The forward migrations declare 152 distinct public base tables with a direct `tenant_id` column. The expected Citus layout has 142 local, 3 reference and 7 distributed tables. These are migration expectations for a clean installation with Citus available from the start. Conditional creation, existing schemas and extension timing can change the result. The source column gives the first tenant column declaration by migration timestamp, including guarded declarations. Rebuilds count once.

## How to read the matrix

- **Local** — `2026_12_25_000002_harden_postgresql_rls_fail_closed` scans public base tables, skips Citus metadata entries and users, then enables and forces RLS. The December 26 migrations 000001, 000002 and 000004–000006 apply the same protection to gateway, cash, staff, payroll and network tables.
- **tenant_rls** — FOR ALL with USING and WITH CHECK. Explicit `app.is_super_admin = 'true'` permits global access. Otherwise the row tenant must equal the nonempty `app.current_tenant_id`. Missing or empty settings grant no tenant access. The earlier permissive December 15 policy is superseded on local tables.
- **Identity** — users supports login before tenant binding and global administrators with a null tenant. It alone is exempt from the inventory policy requirement. The tenant registry (tenants.id) and billing_audit_logs have no tenant_id and fall outside the direct-column count, even when replicated.
- **Reference** — December 9 migration 000003 replicates nas and tariffs. The November 30 ledger migration attempts replication before extension creation and tolerates failure, so ledger_accounts can also be local. December 26 migration 000008 enforces its policy in either layout using NULLIF equality without an explicit IS NOT NULL test.
- **Distributed** — December 9 migration 000003 adds tenant_id to radcheck and radreply and distributes six tables. December 13 migrations 000125 and 000126 move cgnat_bindings from tenant_id to subscriber_id for colocation. Shard keys do not enforce tenant access.
- **Wave 1** — `2026_12_27_000001_force_rls_on_citus_tenant_tables.php` covers the nine tables skipped by the baseline migrations. It applies the ledger NULLIF comparison on both reads and writes in one PostgreSQL migration transaction. Missing tables or failed DDL abort the migration.
- **Wave 1b** — `2026_12_27_000002_force_rls_on_remaining_local_tenant_tables.php` covers `dunning_events`, `hotspot_vouchers` and `promotions`. These are Citus-tracked `local` tables (auto-promoted via FK to the reference `tenants` table), so the earlier dunning migration skipped them. The migration applies the same `tenant_rls` predicate for all roles and creates no FreeRADIUS access policy.
- **AAA** — on nas, radacct, radcheck and radreply, tenant_rls targets isp_app when present. Otherwise it applies to PUBLIC with the same tenant predicate as the other five tables. Only when freeradius_app exists does the migration add freeradius_aaa_access FOR ALL with true USING and WITH CHECK for that role alone. Existing SQL grants limit operations. Provision the service role across the cluster before migrating a FreeRADIUS deployment. The migration creates no roles or grants. See [the documented role split](../enterprise-gui/DATABASE_CHANGELOG.md).
- **Pre-auth** — verify resolver function ownership and pre-auth lookups under FORCE RLS. SECURITY DEFINER alone does not exempt a non-bypass owner from FORCE RLS.

## Expected coordinator catalog

| Table | Placement | Distribution key | RLS | FORCE | Policy | Exception or gap | Source |
|---|---|---|---|---|---|---|---|
| `anycast_nodes` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000118 |
| `attendances` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `backup_runs` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000004 |
| `bandwidth_samples_95th` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000128 |
| `bank_statement_lines` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000121 |
| `bank_statements` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000121 |
| `beftn_batches` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000118 |
| `beftn_transactions` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000119 |
| `bgp_peers` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000118 |
| `bgp_telemetry` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000118 |
| `billing_reconciliation_gaps` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100004 |
| `branches` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074019 |
| `branding` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074030 |
| `btrc_audit_logs` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_211639 |
| `btrc_regulatory_reports` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_211639 |
| `capacity_forecasts` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `cash_collections` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `cash_shifts` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `cgnat_bindings` | distributed | subscriber_id | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `cgnat_pba_logs` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000004 |
| `collection_strategies` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100003 |
| `copilot_diagnostic_logs` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000003 |
| `credit_notes` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000001 |
| `credit_profiles` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100003 |
| `credit_risk_alerts` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100003 |
| `cross_region_incidents` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100005 |
| `data_topups` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000006 |
| `designations` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `device_health_metrics` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000002 |
| `device_metrics` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000119 |
| `dial_plan_rates` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_070024 |
| `distribution_boxes` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074019 |
| `dns_sinkhole_hits` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000118 |
| `dns_sinkhole_rules` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000118 |
| `dr_failover_drills` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000118 |
| `dunning_events` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_193259 |
| `ecaf_submissions` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `employee_advances` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `employee_departments` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_073900 |
| `employee_loans` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `employees` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `enterprise_circuits` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_211834 |
| `expense_categories` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074013 |
| `expenses` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074014 |
| `export_batches` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_145930 |
| `failed_coa_jobs` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_211807 |
| `fault_correlation_rules` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100000 |
| `fault_correlations` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100000 |
| `feasibility_checks` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `fiber_paths` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000006 |
| `field_technicians` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `financial_anomalies` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100004 |
| `financial_anomaly_rules` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100004 |
| `fraud_cases` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100002 |
| `fraud_risk_scores` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100002 |
| `fraud_rules` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100002 |
| `fund_transfers` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074018 |
| `fup_quotas` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `hotspot_profiles` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_000005 |
| `hotspot_vouchers` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_193248 |
| `import_batches` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074029 |
| `inventory_items` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `inventory_movements` | local | — | Yes | Yes | tenant_rls | — | 2026_12_15_000001 |
| `inventory_warehouses` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `invoices` | distributed | tenant_id | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `ip_allocations` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000002 |
| `ip_assignment_history` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_070024 |
| `ip_pools` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_070024 |
| `journal_entries` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_000000 |
| `l2tp_tunnels` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `leads` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `leaves` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `ledger_accounts` | reference | — | Yes | Yes | tenant_rls | — | 2026_12_16_000001 |
| `ledger_entries` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `mobile_push_notifications` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000117 |
| `mobile_sync_events` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000129 |
| `nas` | reference | — | Yes | Yes | tenant_rls + conditional freeradius_aaa_access | AAA | 2026_11_28_000000 |
| `netflow_records` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `network_alarms` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_070024 |
| `network_devices` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_070024 |
| `network_sync_events` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074028 |
| `noc_action_audits` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000003 |
| `notification_logs` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000001 |
| `notification_preferences` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074025 |
| `notification_templates` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000001 |
| `olt_devices` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000001 |
| `olts` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_070024 |
| `onus` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_070024 |
| `otdr_traces` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `package_changes` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074024 |
| `packages` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_000006 |
| `payment_behavior_patterns` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100003 |
| `payment_gateway_configs` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000001 |
| `payment_tokens` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_210605 |
| `payment_webhook_logs` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000001 |
| `payment_webhooks` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_000007 |
| `payments` | distributed | tenant_id | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `payroll_run_items` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000005 |
| `payroll_runs` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000005 |
| `payrolls` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `pops` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000006 |
| `promotions` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_193236 |
| `purchase_orders` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074016 |
| `quotes` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `radacct` | distributed | subscriber_id | Yes | Yes | tenant_rls + conditional freeradius_aaa_access | AAA | 2026_11_28_000000 |
| `radcheck` | distributed | subscriber_id | Yes | Yes | tenant_rls + conditional freeradius_aaa_access | AAA | 2026_12_09_000003 |
| `radreply` | distributed | subscriber_id | Yes | Yes | tenant_rls + conditional freeradius_aaa_access | AAA | 2026_12_09_000003 |
| `rbac_audit_logs` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_145945 |
| `refunds` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000004 |
| `regional_alerts` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100005 |
| `regional_capacity_forecasts` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100005 |
| `regional_health_snapshots` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100005 |
| `reseller_transactions` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `reseller_wallets` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `revenue_leakage_trackers` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100004 |
| `roles` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_145933 |
| `saas_invoices` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100001 |
| `saas_subscriptions` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100001 |
| `saas_usage_records` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100001 |
| `salary_structures` | local | — | Yes | Yes | tenant_rls | — | 2026_12_18_000002 |
| `sip_trunks` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `sla_breaches` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `sms_deliveries` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074033 |
| `splitters` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000006 |
| `staff_advances` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000004 |
| `staff_commission_rules` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000004 |
| `staff_salary_structures` | local | — | Yes | Yes | tenant_rls | — | 2026_12_26_000004 |
| `subscriber_devices` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000117 |
| `subscriber_move_history` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074019 |
| `subscribers` | distributed | subscriber_id | Yes | Yes | tenant_rls | — | 2026_11_28_000000 |
| `subzones` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074019 |
| `supplier_invoices` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074017 |
| `tariffs` | reference | — | Yes | Yes | tenant_rls | — | 2026_11_28_000000 |
| `ticket_canned_replies` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `ticket_comments` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `tickets` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `time_of_day_profiles` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `users` | local | — | No | No | — | Identity | 2026_12_05_000001 |
| `vat_mushak_reports` | local | — | Yes | Yes | tenant_rls | — | 2026_12_12_211535 |
| `velocity_checks` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100002 |
| `vendor_audit_trails` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100006 |
| `vendor_certifications` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100006 |
| `vendor_compliance_assessments` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100006 |
| `vendor_performance_scorecards` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_100006 |
| `vendors` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074015 |
| `voip_cdrs` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `webhook_deliveries` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000121 |
| `webhook_subscriptions` | local | — | Yes | Yes | tenant_rls | — | 2026_11_30_080000 |
| `wholesale_carriers` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `wireguard_peers` | local | — | Yes | Yes | tenant_rls | — | 2026_11_23_000002 |
| `work_orders` | local | — | Yes | Yes | tenant_rls | — | 2026_12_13_000113 |
| `zones` | local | — | Yes | Yes | tenant_rls | — | 2026_12_16_074019 |

## Verification

TenantTablePolicyInventoryTest compares the full public catalog to the inventory and checks both policy expressions and RLS flags. DistributedTenantRlsCoverageTest checks Citus placement and protection for all tracked tenant tables. Both inspect coordinator metadata. Worker shard enforcement, application role privileges and live data isolation remain [NOT VERIFIED]. A failed protection check blocks closure of S0-P0-03.
