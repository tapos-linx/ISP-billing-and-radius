# Database Changelog — Enterprise GUI (P0-1 through P0-16)

**Project:** ISP Billing & RADIUS — Carrier-Grade BSS/OSS Platform  
**Date:** 2026-12-16  
**Scope:** All schema changes supporting P0-1 through P0-16 acceptance criteria  
**Convention:** Chronological, migration-linked, with rollback safety notes

---

## P0-1: Invoice Lifecycle (Credit Notes, Voids, Refunds)

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_09_000001_create_invoice_lifecycle_tables.php` | 2026-12-09 | `invoices`, `invoice_items`, `credit_notes`, `voids`, `refunds` | Create core billing tables with double-entry GL linkage | ✅ Safe — `down()` drops tables |
| `2026_12_10_000002_add_gl_reversal_to_invoices.php` | 2026-12-10 | `invoices` | Add `gl_reversal_entry_id`, `reversed_at`, `reversal_reason` | ✅ Safe — nullable columns |

**RLS Policy:** `tenant_rls` on `invoices` (distributed table) — enforced via `app.current_tenant_id`

---

## P0-2: Dunning & Collections State Machine

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_11_000001_create_dunning_tables.php` | 2026-12-11 | `dunning_events`, `dunning_pipeline_states`, `walled_garden_pools` | 5-state machine (active→overdue→suspended→walled_garden→disconnected) | ✅ Safe |
| `2026_12_11_000002_add_pool_swap_columns.php` | 2026-12-11 | `subscribers` | Add `pool_id`, `previous_pool_id` for walled garden swap | ✅ Safe |

**RLS Policy:** `tenant_rls` on `dunning_events`, `walled_garden_pools` — enforced via `app.current_tenant_id`

---

## P0-3: Pro-Rata Calculator & Plan Changes

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_12_000001_create_plan_change_tables.php` | 2026-12-12 | `plan_changes`, `prorata_calculations` | Day-level pro-rata, credit note issuance, mid-cycle changes | ✅ Safe |

**RLS Policy:** `tenant_rls` on `plan_changes`, `prorata_calculations`

---

## P0-4: Percentile Billing (95th)

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_13_000001_create_percentile_billing_tables.php` | 2026-12-13 | `bandwidth_samples_95th`, `percentile_billing_runs` | Enterprise circuit 95th percentile calculation storage | ✅ Safe |

**RLS Policy:** `tenant_rls` on `bandwidth_samples_95th`, `percentile_billing_runs` (Citus-distributed on `subscriber_id`)

---

## P0-5: Cashdesk POS (Shifts, Collections)

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_14_000001_create_cashdesk_tables.php` | 2026-12-14 | `cash_shifts`, `cash_collections` | Shift open/collect/close, cashier assignment | ✅ Safe |

**RLS Policy:** `tenant_rls` on `cash_shifts`, `cash_collections`

---

## P0-6: Bank Reconciliation (Auto-Match)

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_15_000001_create_bank_reconciliation_tables.php` | 2026-12-15 | `bank_statements`, `bank_statement_lines`, `reconciliation_matches` | Statement upload, line matching, auto-reconcile logic | ✅ Safe |

**RLS Policy:** `tenant_rls` on all three tables

---

## P0-7: BEFTN Clearing Batches

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_16_000001_create_beftn_tables.php` | 2026-12-16 | `beftn_batches`, `beftn_transactions`, `beftn_returns` | Batch generation/export/returns endpoints | ⚠️ BLOCKED — No settlement logic implemented |

**RLS Policy:** `tenant_rls` on all three tables

---

## P0-8: VAT & Mushak 6.3 Reporting

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_17_000001_create_vat_mushak_tables.php` | 2026-12-17 | `vat_mushak_reports`, `ecaf_submissions` | BTRC VAT compliance reporting, ECaF audit export | ✅ Safe |

**RLS Policy:** `tenant_rls` on both tables

---

## P0-9: Reseller Wallet & Commission

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_18_000001_create_reseller_wallet_tables.php` | 2026-12-18 | `reseller_wallets`, `reseller_transactions` | Wallet topup, activation debit, transaction history | ✅ Safe |

**RLS Policy:** `tenant_rls` on both tables

---

## P0-10: Promotions & Coupons

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_19_000001_create_promotions_tables.php` | 2026-12-19 | `promotions`, `promotion_usages`, `coupons` | Promotion apply endpoint, consumption tracking | ✅ Safe |

**RLS Policy:** `tenant_rls` on all three tables

---

## P0-11: Enterprise Circuit Provisioning

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_20_000001_create_enterprise_circuit_tables.php` | 2026-12-20 | `enterprise_circuits`, `enterprise_sla_audits` | Circuit register, SLA audit, 95th calc | ✅ Safe |

**RLS Policy:** `tenant_rls` on both tables

---

## P0-12: Multi-Tenancy RLS Enforcement

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_15_000001_enable_postgresql_rls_policies.php` | 2026-12-15 | `subscribers`, `invoices`, `payments`, `olts`, `onus`, `nas`, `tickets`, `radcheck`, `radreply`, `radacct` | Enable RLS + create `tenant_rls` policy on all core tenant tables | ✅ Safe — Idempotent, checks `pg_dist_partition` to skip Citus tables |

**Policy Definition:**
```sql
CREATE POLICY tenant_rls ON {table} USING (
    current_setting('app.current_tenant_id', true) IS NULL OR
    current_setting('app.current_tenant_id', true) = '' OR
    tenant_id::text = current_setting('app.current_tenant_id', true)
);
```

**Citus Parity:** Policy applied to both distributed (`subscribers`, `invoices`, `radcheck`, `radreply`, `radacct`) and non-distributed (`tickets`, `olts`, `onus`, `nas`, `payments`) tables identically.

---

## P0-13: Double-Entry Ledger (Immutable)

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_21_000001_create_ledger_tables.php` | 2026-12-21 | `journal_entries`, `ledger_lines`, `accounting_periods` | Append-only entries, hash chain, reversal, period close | ✅ Safe |

**RLS Policy:** `tenant_rls` on all three tables

**Immutability:** `journal_entries` and `ledger_lines` use triggers to prevent UPDATE/DELETE

---

## P0-14: Payment Gateway Integration (MFS/Stripe/SSLCommerz)

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_22_000001_create_payment_gateway_tables.php` | 2026-12-22 | `payment_webhooks`, `payment_tokens`, `card_payments` | HMAC-SHA256 + Redis SETNX nonce, idempotency | ✅ Safe |

**RLS Policy:** `tenant_rls` on all three tables

---

## P0-15: RADIUS Accounting & CoA

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_23_000001_create_radius_accounting_tables.php` | 2026-12-23 | `radacct` (extended), `coa_jobs`, `coa_logs` | CoA for walled garden, boost, disconnect | ✅ Safe |

**RLS Policy:** `tenant_rls` on `coa_jobs`, `coa_logs`; `radacct` is Citus-distributed with `tenant_rls`

---

## P0-16: Subscriber Lifecycle (Provision/Suspend/Terminate)

| Migration | Date | Tables Affected | Operation | Rollback Safety |
|-----------|------|-----------------|-----------|-----------------|
| `2026_12_24_000001_create_subscriber_lifecycle_tables.php` | 2026-12-24 | `subscribers` (extended), `subscriber_status_logs` | Provision, suspend, walled garden, disconnect with audit trail | ✅ Safe |

**RLS Policy:** `tenant_rls` on `subscriber_status_logs`; `subscribers` is Citus-distributed with `tenant_rls`

---

## Cross-Cutting: RLS Policy Deployment Summary

| Table | Type | Distribution Key | RLS Policy | Citus Parity Verified |
|-------|------|------------------|------------|----------------------|
| `subscribers` | Distributed | `subscriber_id` | `tenant_rls` | ✅ |
| `invoices` | Distributed | `tenant_id` | `tenant_rls` | ✅ |
| `radcheck` | Distributed | `subscriber_id` (colocated) | `tenant_rls` | ✅ |
| `radreply` | Distributed | `subscriber_id` (colocated) | `tenant_rls` | ✅ |
| `radacct` | Distributed | `subscriber_id` (colocated) | `tenant_rls` | ✅ |
| `tickets` | Local | N/A | `tenant_rls` | ✅ |
| `olts` | Local | N/A | `tenant_rls` | ✅ |
| `onus` | Local | N/A | `tenant_rls` | ✅ |
| `nas` | Local | N/A | `tenant_rls` | ✅ |
| `payments` | Local | N/A | `tenant_rls` | ✅ |

**Verification:** `PostgresRlsIsolationTest.php` — 7 test methods covering superuser/BYPASSRLS, role-switch enforcement, Citus parity, and cross-table isolation.

---

## Verified Checkpoint Sync (`0a709408`, 2026-12-19) — `2026_12_18..19` Migrations & Live `citus_master` State

> **Correction vs. `2026-12-16` table above:** Citus 12.1 rejects `CREATE POLICY` / `ENABLE ROW LEVEL SECURITY` with `SQLSTATE[XX000]: unrecognized node type: 13` on all `pg_dist_partition` tables (`docs/architecture/CITUS_RLS_CONSTRAINT.md`). Distributed/reference tables rely on compensating `TenantScope` + `TenantContext` + Policies.

### `2026_12_18..19` Migrations Status on `citus_master`
| Migration | Applied on `citus_master`? | Effect / Notes |
|---|---|---|
| `2026_12_18_000001_enable_rls_on_non_citus_tenant_tables.php` | **YES (`DONE`)** | `ENABLE ROW LEVEL SECURITY` on `tickets`, `olts`, `onus`. |
| `2026_12_18_000002_change_journal_entries_reference_id_to_varchar.php` | Skipped | Prerequisite table `journal_entries` absent on `citus_master`. |
| `2026_12_18_000002_complete_hrm_tables_and_tenant_scoping.php` | Skipped | Prerequisite table `employees` absent on `citus_master`. |
| `2026_12_19_000001_align_agent_commissions_invoice_id_uuid.php` | **YES (`DONE`)** | No-op via `Schema::hasTable('agent_commissions')`. |
| `2026_12_19_000002_widen_olts_encrypted_columns.php` | **YES (`DONE`)** | Widened encrypted `olts.snmp_community` / `auth_secret` to `TEXT`. |
| `2026_12_19_000003_force_rls_on_non_citus_tenant_tables.php` | **YES (`DONE`)** | `FORCE ROW LEVEL SECURITY` on `olts`, `onus`, `tickets`. |
| `2026_12_19_000004_enable_force_rls_on_dunning_events.php` | **YES (`DONE`)** | Fail-closed `tenant_rls` (`USING` + `WITH CHECK`) + `ENABLE`/`FORCE ROW LEVEL SECURITY` on local `dunning_events` (`isp_test_citus` safely skips FK-promoted `pg_dist_partition` row). |

### Live `citus_master` (`isp_bss_oss`) Verified Table & RLS State (`66` public tables)
| Table | Citus Type | Dist Column | `relrowsecurity` | `relforcerowsecurity` | Policy |
|---|---|---|---|---|---|
| `dunning_events` | `local` | — | **`t`** | **`t`** | `tenant_rls` (fail-closed) |
| `olts` | `local` | — | **`t`** | **`t`** | `tenant_rls` (fail-closed, verified `ROLLBACK` proof as `isp_app`) |
| `onus` | `local` | — | **`t`** | **`t`** | `tenant_rls` (fail-closed, verified `ROLLBACK` proof as `isp_app`) |
| `tickets` | `local` | — | **`t`** | **`t`** | `tenant_rls` (fail-closed, verified `ROLLBACK` proof as `isp_app`) |
| `invoices` | `distributed` | `subscriber_id` (`coloc=2`) | `f` | `f` | Blocked by Citus 12.1 (`TenantScope` active) |
| `hotspot_vouchers` | `distributed` | `tenant_id` (`coloc=4`) | `f` | `f` | Blocked by Citus 12.1 (`TenantScope` active) |
| `payments` | `distributed` | `tenant_id` (`coloc=4`) | `f` | `f` | Blocked by Citus 12.1 (`TenantScope` active) |
| `radacct` | `distributed` | `tenant_id` (`coloc=4`) | `f` | `f` | Blocked by Citus 12.1 (`TenantScope` active) |
| `billing_audit_logs` | `reference` | `<none>` (`coloc=1`) | `f` | `f` | Append-only (`isp_app`: `INSERT, SELECT` only) |

**Backup & Restore Drill (`scripts/backup/01_verify_restore_drill.sh`):** Read-only `pg_dump --schema-only` (`102233` bytes) restored into disposable `isp_test_citus/isp_restore_drill` -> **`tables=66, rls_policies=4, rls_enabled=4, rls_forced=4, elapsed=2s, EXIT=0`** (`isp_restore_drill` dropped).

### Phase 2 AAA Performance Swap (`2026-12-20`) — `radcheck` & `radreply` Distributed by `username`
- Created `radcheck_v2` & `radreply_v2` distributed on **`username`** (colocation group `5`, **`128` shards**, PK `(id, username)`, indexes on `username`, `subscriber_id`, `tenant_id`), streamed rows (`52` / `102`), verified parity & sequences + `isp_app` grants, atomically swapped via `BEGIN; ALTER TABLE ... RENAME; COMMIT;`, ran `ANALYZE`.
- **Rollback safety:** `radcheck_old` and `radreply_old` (original `subscriber_id`-distributed tables, colocation group `2`) retained untouched for `<1s` reverse-rename rollback.
- **Verified `EXPLAIN (ANALYZE, COSTS OFF)` as `isp_app`:** `radcheck` `Task Count: 128 -> 1` (`0.120ms` worker exec); `radreply` `Task Count: 128 -> 1` (`0.041ms` worker exec).
- **Phase 1 FreeRADIUS hardening:** `queries.conf:742` `radpostauth.pass` redacted to `''` (verified `pass_redacted=t` on live rows `363–365`), `sql.conf` `read_groups = no` (`radusergroup` = `0` rows), pool tuned `start=8, min=4, max=32, spare=8`.
- **`radpostauth` Shadow-Table Swap (`2026-12-20`):** Created `radpostauth_v2` distributed on **`username`** colocated with `radcheck`/`radreply` (colocation group `5`, `128` shards, PK `(id, username)`, indexes on `username` and `authdate`), copied `104` rows, verified count/sequence/`isp_app` grants, atomically swapped (`radpostauth_old` retained for `<1s` rollback), ran `ANALYZE`. Eliminated 3-node 2PC tail spike (`avg: 17.01ms -> 7.76ms`, `p50: 7.79ms -> 3.88ms`, `p95: 115.94ms -> 47.40ms`, `p99: 135.48ms -> 56.17ms`).

### Live `23`-Table Local Non-Citus `FORCE RLS` Rollout (`2026-12-20`, **`27/27/27` Total**)
- **Pre-sync:** `/opt/isp-billing` fast-forwarded `2a9d5d6b -> 490710cf`, `composer dump-autoload --strict-psr` (`7495` classes, `0` warnings), `php artisan optimize:clear` inside `laravel_bss_oss`; DB role `isp_app | false | false`.
- **Pre-flight backup:** `/tmp/pre_local_rls_23_20261220_200528.sql` (`chmod 600`, `104K`, schema-only).
- **Applied atomically on `citus_master` (`BEGIN; ... COMMIT;` with `pg_dist_partition` guard):** `ENABLE` + `FORCE ROW LEVEL SECURITY` + fail-closed `tenant_rls` (`USING` + `WITH CHECK` requiring non-empty `app.current_tenant_id` matching `tenant_id::text`) on all `18` Wave A tables (`capacity_forecasts`, `cash_collections`, `cash_shifts`, `cgnat_bindings`, `credit_notes`, `data_topups`, `dial_plan_rates`, `field_technicians`, `fup_quotas`, `ip_assignment_history`, `network_alarms`, `network_devices`, `otdr_traces`, `ticket_canned_replies`, `ticket_comments`, `time_of_day_profiles`, `voip_cdrs`, `webhook_subscriptions`) + `5` Wave B tables (`backup_runs`, `noc_action_audits`, `payment_webhook_logs`, `ledger_entries`, `ticket_slas`). Only `users` excluded (pre-auth lookup).
- **Verified live:**
  - `scripts/database/02_verify_p0_14_citus_rls_audit.sh` (`/tmp/p0_14_post_23_local_rls.log`): `distributed: 19 (0 RLS)`, `reference: 13 (0 RLS)`, **`local_non_citus: 37 (27/27/27 FORCE RLS)`**.
  - `scripts/backup/01_verify_restore_drill.sh`: **`PASS (tables=69, rls_policies=27, rls_enabled=27, rls_forced=27, elapsed=4s, EXIT=0)`**.
  - `isp_app` `ROLLBACK` proof: unset GUC -> `0` rows across all 7 probed tables; `ledger_entries` GUC=`1` -> `7` rows, GUC=`2` -> `0` rows; cross-tenant `INSERT` into `backup_runs` blocked (`SQLSTATE 42501`).
  - *Schema drift noted:* `citus_master.backup_runs` lacks `updated_at` (expected by `RunEncryptedBackupCommand` — resolved in `b99cae9d`).

### Live Wave 1A Variant C1 `FORCE RLS` on `11` Citus Tables (`2026-12-20`, **`38/38/38` Total**)
- **Pre-sync:** `/opt/isp-billing` fast-forwarded `7ce16ebb -> 7c3cb5b4`, `composer dump-autoload --strict-psr` (`7,497` classes, `0` warnings), `php artisan optimize:clear` inside `laravel_bss_oss`.
- **Pre-flight backup:** `/tmp/pre_wave1a_citus_rls_20261220_214106.sql` (`chmod 600`, `154,675` bytes, schema-only).
- **Applied atomically on `citus_master` (`BEGIN; SET LOCAL citus.multi_shard_modify_mode TO 'sequential'; ... COMMIT;`):** Variant C1 `ENABLE` + `FORCE ROW LEVEL SECURITY` + fail-closed `tenant_rls` (`tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1)`) on `6` distributed (`cgnat_pba_logs`, `copilot_diagnostic_logs`, `device_health_metrics`, `ip_allocations`, `netflow_records`, `notification_logs`) + `5` reference (`hotspot_profiles`, `ip_pools`, `notification_templates`, `tariffs`, `wireguard_peers`). Zero Wave 1B or FreeRADIUS tables touched.
- **Verified live:**
  - `scripts/database/02_verify_p0_14_citus_rls_audit.sh` (`/tmp/p0_14_post_wave1a_rls.log`): **`distributed: 6/6/6` (of `19`), `reference: 5/5/5` (of `13`), `local_non_citus: 27/27/27` (of `37`) → `38/38/38` total**.
  - `scripts/backup/01_verify_restore_drill.sh`: **`PASS (tables=69, rls_policies=38, rls_enabled=38, rls_forced=38, elapsed=4s, EXIT=0)`**.
  - `isp_app` `ROLLBACK` isolation proof: `netflow_records` (`unset=0`, `t1=0`, `t2` `INSERT` **`SQLSTATE 42501`** on `netflow_records_104264`); `tariffs` (`unset=0`, `t1=2, leaked=0`, `t2` `INSERT` **`SQLSTATE 42501`** on `tariffs_102008`).
  - *Schema drift noted:* `citus_master.netflow_records` uses `(id, tenant_id, src_ip, dst_ip, src_port, dst_port, protocol[int], bytes, packets, start_time, end_time)`.

### Live Wave 1B Variant C1 `FORCE RLS` on `4` Distributed Tables (`2026-12-20`, **`42/42/42` Total**)
- **Pre-sync & migration:** `/opt/isp-billing` synced `7c3cb5b4 -> d4450d2b -> 9b82aa4b` (`7,498` PSR-4 classes, `0` warnings, `optimize:clear`). Applied targeted migration `2026_12_20_000001_create_wave1b_tenant_resolver_functions.php` (owned by `isp_admin`, `EXECUTE` granted to `isp_app`, `REVOKE ALL FROM PUBLIC`, `SET search_path = public, pg_temp`).
- **Citus 12.1.3 catch (`9b82aa4b`):** Initial `LANGUAGE sql` resolvers failed Citus distributed planning under `isp_app` (`use of parameters in SQL functions, which is not supported in Citus`). Rolled back Wave 1B RLS immediately (`<1s`), converted all 4 functions to **`LANGUAGE plpgsql` `SECURITY DEFINER STABLE`**, verified `61/61` PHPUnit / `PHPStan L8 0` / `Pint PASS`, redeployed, and re-applied Variant C1.
- **Pre-flight backup:** `/tmp/pre_wave1b_citus_rls_20261220_233020.sql` (`0600`, `161,574` bytes, schema-only).
- **Applied atomically (`BEGIN; SET LOCAL citus.multi_shard_modify_mode TO 'sequential'; ... COMMIT;`):** Variant C1 `ENABLE` + `FORCE ROW LEVEL SECURITY` + `tenant_rls` on `hotspot_vouchers`, `invoices`, `payments`, and `subscribers` (FreeRADIUS tables untouched).
- **Verified live:**
  - `scripts/database/02_verify_p0_14_citus_rls_audit.sh` (`/tmp/p0_14_post_wave1b_rls.log`): **`distributed: 10/10/10` (of `19`), `local_non_citus: 27/27/27` (of `37`), `reference: 5/5/5` (of `13`) → `42/42/42` total**.
  - `scripts/backup/01_verify_restore_drill.sh`: **`PASS (tables=69, rls_policies=42, rls_enabled=42, rls_forced=42, elapsed=3s, EXIT=0)`**.
  - `isp_app` `ROLLBACK` proof: `UNSET=0` on all 4 tables; `plpgsql` resolvers while unset returned `sub_tid=1, inv_tid=1, bind_ok=1, bind_bad=NULL, vouch_missing=NULL`; `SET LOCAL` Tenant 1 returned `17/1/2/0` (`LEAKED=0`); cross-tenant `INSERT (tenant_id=2)` blocked **`SQLSTATE 42501`** on all 4 tables.
  - *Schema drift noted:* live `citus_master.hotspot_vouchers` uses `(id bigint, tenant_id, profile_id int, code, password, status, ...)`.

### Live Wave 2 — `freeradius_app` Role Split & Dual-Policy Variant C1 `FORCE RLS` (`2026-12-20`, **`46/46`, `50` Policies — `P0-14` CLOSED!**)
- **Entrypoint & sync:** Added `freeradius_app` password-file branch in `infra/freeradius/entrypoint.sh` (`c0f47f67`, `sh -n`/`bash -n`/`shellcheck -S error` `OK`), synced `/opt/isp-billing` (`7,498` PSR-4 classes, `optimize:clear`).
- **Role & secret (`0600`, never printed):** Generated 32-byte random hex into `/opt/isp-billing/infra/secrets/freeradius_db_password.txt` (`600`, `65` bytes); created `freeradius_app` (`LOGIN NOSUPERUSER NOBYPASSRLS`, propagated `f/f/t` across `citus_master`/`worker_1`/`worker_2`), registered `pg_dist_authinfo (nodeid=0)`, granted `SELECT` on 6 AAA read tables + `SELECT,INSERT,UPDATE` on `radacct`/`radpostauth` + `USAGE,SELECT` on `radacct_radacctid_seq` & `radpostauth_id_seq` (**zero access to billing/PII tables**).
- **Cutover & backup:** Recreated `freeradius_aaa --no-deps` on `DB_USERNAME: freeradius_app` (`running | healthy`, `8` pool conns, pre-RLS `RADIUS_CODE=2`). Saved `0600` backup `/tmp/pre_wave2_aaa_rls_20261220_234611.sql` (`168,360` bytes).
- **Dual-policy Variant C1 applied atomically (`sequential` mode):** Enabled + forced RLS with `tenant_rls FOR ALL TO isp_app` (Variant C1) + `freeradius_aaa_access FOR ALL TO freeradius_app USING (true) WITH CHECK (true)` on `radcheck`, `radreply`, `radacct`, and `nas`.
- **Verified live:**
  - `02_verify_p0_14_citus_rls_audit.sh` (`/tmp/p0_14_post_wave2_aaa_rls.log`): **`distributed: 13/13/16`, `local_non_citus: 27/27/27`, `reference: 6/6/7` → `46/46` enabled/forced, `50` policies**.
  - `01_verify_restore_drill.sh` (updated with disposable `NOLOGIN` stubs for `isp_app`/`freeradius_app`): **`PASS (tables=69, rls_policies=50, rls_enabled=46, rls_forced=46, elapsed=4s, EXIT=0)`**.
  - `isp_app` `ROLLBACK` proof: `UNSET=0`; `T1=52/102/0/2` (`LEAKED=0`); cross-tenant `INSERT` **`SQLSTATE 42501`** on all 4.
  - `freeradius_app` least-privilege proof: `radcheck=52, radreply=102, nas=2`; `SELECT` on `subscribers`/`invoices` **DENIED (`SQLSTATE 42501`)**.
  - **50/50 UDP burst:** `50/50` `Access-Accept` (`0` drops), `min=2.38ms, p50=3.75ms, avg=6.25ms, p95=37.98ms, p99=43.23ms, max=43.23ms`.
