# P0-14 — Citus 12.1 Distributed-Table RLS & Offline Re-Sharding Runbook

**Generated (UTC):** 2026-12-20  
**Branch:** `feat/enterprise-gui-completion`  
**Live Source:** Read-only inventory on `citus_master` (`isp_bss_oss`, **Citus `12.1.3`**, `3` active nodes: `citus_master`, `citus_worker_1`, `citus_worker_2`)  
**Audit Tool:** `scripts/database/02_verify_p0_14_citus_rls_audit.sh` (Category A, strictly read-only)  
**Production Gate Status:** **`[BLOCKED]`** (keeps Production Verdict at **`NO-GO (BLOCKED)`** until offline maintenance window executes and verifies)

---

## 1. Live `citus_master` Inventory Summary (`69` Public Tables)

| Citus Type | Table Count | `relrowsecurity=t` | `relforcerowsecurity=t` | RLS Policies |
|---|---:|---:|---:|---:|
| **`distributed`** (`partmethod = h`) | **`19`** | `0` | `0` | `0` |
| **`reference`** (`partmethod = n`, `coloc_id=1`, `shards=1`) | **`13`** | `0` | `0` | `0` |
| **`local_non_citus`** | **`37`** | **`27`** | **`27`** | **`27`** |
| **Total (`public`)** | **`69`** | **`27`** | **`27`** | **`27`** |

### 1.1 Distributed Tables (`19` — Engine-Blocked in Citus 12.1)
Citus `12.1.3` rejects `CREATE POLICY` on distributed and reference tables in `pg_dist_partition` with **`unrecognized node type: 13`**.

| Colocation Group | Distribution Column | Shards | Tables |
|---:|---|---:|---|
| `2` | `subscriber_id` | `128` | `btrc_audit_logs`, `invoices`, `ont_devices`, `payment_webhooks`, `radcheck_old` (`52` rows), `radreply_old` (`102` rows), `subscribers` |
| `3` | `tenant_id` | `256` | `cgnat_pba_logs`, `netflow_records` |
| `4` | `tenant_id` | `128` | `copilot_diagnostic_logs`, `device_health_metrics`, `hotspot_vouchers`, `ip_allocations`, `notification_logs`, `payments` (`est=2`), `radacct` |
| `5` | `username` | `128` | `radcheck` (`52` rows), `radreply` (`102` rows), `radpostauth` (`154` rows) |

### 1.2 Reference Tables (`13` — `coloc_id=1`, `shards=1`, `partmethod=n`)
- `billing_audit_logs` (**`6` exact rows**, `48 kB` — append-only; `isp_app` granted `INSERT, SELECT` only)
- `hotspot_profiles`, `ip_pools`, `ledger_accounts`, `nas`, `notification_templates`, `radgroupcheck`, `radgroupreply`, `radpostauth_old` (**`104` exact rows**, `8192 bytes`), `radusergroup`, `tariffs`, `tenants`, `wireguard_peers`

### 1.3 Local Non-Citus Tables (`37`)
- **Enforced `ENABLE + FORCE RLS` + fail-closed `tenant_rls` (`27/27/27` — LIVE on `citus_master`, `2026-12-20`):**
  - *Original `4`:* `dunning_events`, `olts`, `onus`, `tickets`.
  - *Wave A (`18`, applied `2026-12-20`):* `capacity_forecasts`, `cash_collections`, `cash_shifts`, `cgnat_bindings`, `credit_notes`, `data_topups`, `dial_plan_rates`, `field_technicians`, `fup_quotas`, `ip_assignment_history`, `network_alarms`, `network_devices`, `otdr_traces`, `ticket_canned_replies`, `ticket_comments`, `time_of_day_profiles`, `voip_cdrs`, `webhook_subscriptions`.
  - *Wave B (`5`, code-prepped `490710cf` & applied `2026-12-20`):* `backup_runs`, `noc_action_audits`, `payment_webhook_logs`, `ledger_entries` (`7` rows), `ticket_slas`.
  - *(Note: `citus_master.backup_runs` lacks an `updated_at` column compared to `RunEncryptedBackupCommand` — non-blocking schema drift follow-up.)*
- **Auth lookup table excluded intentionally (`1`):** `users` (`est=1`, queried by email/hashed `api_token` before tenant context exists).
- **Global/framework tables without `tenant_id` (`9`):** `cache`, `cache_locks`, `failed_coa_jobs`, `failed_jobs`, `job_batches`, `jobs`, `migrations`, `password_reset_tokens`, `sessions`.

### 1.4 Special Exact Row Counts (Legacy AAA Shadow Tables & Audit Log)
| Table | Citus Type | Dist Col | Exact Rows | Notes |
|---|---|---|---:|---|
| `radcheck` | `distributed` | `username` | `52` | Active auth table (`coloc_id=5`, `128` shards) |
| `radcheck_old` | `distributed` | `subscriber_id` | `52` | Retained pre-swap rollback table |
| `radreply` | `distributed` | `username` | `102` | Active reply table (`coloc_id=5`, `128` shards) |
| `radreply_old` | `distributed` | `subscriber_id` | `102` | Retained pre-swap rollback table |
| `radpostauth` | `distributed` | `username` | `154` | Active post-auth table (`+50` rows post-swap) |
| `radpostauth_old` | `reference` | `<none>` | `104` | Retained pre-swap rollback table |
| `billing_audit_logs` | `reference` | `<none>` | `6` | Re-evaluate distribution key during P0-14 window |

---

## 2. Verified Defense-in-Depth Currently Active (Compensating Controls)

While Citus `12.1.3` blocks distributed-table `CREATE POLICY`, the following layers are implemented and verified:
1. **Least-privilege DB role (`isp_app`):** `LOGIN NOSUPERUSER NOBYPASSRLS` propagated across `citus_master`, `citus_worker_1`, `citus_worker_2` via `pg_dist_authinfo` (`nodeid=0`). Live `laravel_bss_oss` & `freeradius_aaa` run as `isp_app | f | f`.
2. **Engine-level `FORCE RLS` (`27/27/27`):** Active on **ALL `27`** non-auth local non-Citus tenant tables (`4` original + `18` Wave A + `5` Wave B; only `users` excluded for pre-auth lookup). Verified via `ROLLBACK` proof under `isp_app` (`unset -> 0` across all probed tables, `ledger_entries` t1=`7`, t2=`0`, cross-tenant `INSERT` blocked with SQLSTATE `42501`), read-only audit (`/tmp/p0_14_post_23_local_rls.log`), and restore drill (`tables=69, rls_policies=27, rls_enabled=27, rls_forced=27, EXIT=0`).
3. **Zero hardcoded tenant fallbacks (`132/132` eliminated):** **`0`** `?? 1` / `: 1` tenant fallbacks remain anywhere across `backend/app/` (`4bfbec4d`, `b4f14726`, `7aed2058`, `b11dec0a`), permanently guarded by `StrictTenantFallbackGuardTest`.
4. **Fail-closed authorization:** `49/49` Filament resource Policies, `5/5` custom Pages, `2/2` Widgets, `18` hardened API routes, `13/13` M2M routes behind `auth.m2m`, and `POST /api/v1/auth/login` rejecting null-tenant non-`SuperAdmin` accounts (`403`).
5. **Full regression green:** `718/718` (`72,638` assertions, `0` failures/errors/skipped/deprecations) on `PHP 8.3.38`; `composer audit --locked` & unlocked both `0`; `Trivy` `0`; `Semgrep p/php` `0`; `ShellCheck` `0`.

---

## 3. Offline Maintenance-Window Plan (Category B/C — Operator Approval Required)

> **Never execute these steps without a scheduled maintenance window, tested off-site backup, and explicit Category B/C approval.**

### Phase A — Pre-Flight Backup & Baseline (`0600` Permissions)
1. Capture read-only baseline:
   ```bash
   ./scripts/database/02_verify_p0_14_citus_rls_audit.sh --log-file /tmp/p0_14_pre_window.log
   ```
2. Create encrypted / `0600` pre-flight `pg_dump` (schema + data) of `isp_bss_oss` from `citus_master` (never print password):
   ```bash
   umask 077
   docker exec citus_master pg_dump -U isp_admin -d isp_bss_oss -Fc > "/tmp/p0_14_preflight_$(date -u +%Y%m%d_%H%M%S).dump"
   chmod 600 /tmp/p0_14_preflight_*.dump
   ```
3. Confirm restore viability into disposable DB on `isp_test_citus` via `./scripts/backup/01_verify_restore_drill.sh`.

### Phase B — Local Non-Citus `FORCE RLS` Expansion (Pre-Upgrade Quick Win)
- **Wave B Code Prep COMPLETE (`2026-12-20`, verified by `WaveBLocalRlsPrepTest`):** All `5` previously unguarded local tables now carry fail-closed `app.current_tenant_id` GUC binding and/or `TenantScope` + `BelongsToTenant`:
  - `backup_runs`: `RunEncryptedBackupCommand` requires `--tenant-id=<id>` (or active `TenantContext`, else exit `1`), wraps INSERT/UPDATEs in `DB::transaction()` with `set_config('app.current_tenant_id', ?, true)`.
  - `noc_action_audits`: `ForceDisconnectSessionJob` rejects `$tenantId <= 0`, binds `TenantContext`, wraps INSERT in `DB::transaction()` with `set_config('app.current_tenant_id', ?, true)`.
  - `payment_webhook_logs`: `WebhookIdempotencyService::recordSuccess()` rejects `$tenantId <= 0`, wraps `updateOrInsert` in `DB::transaction()` with `set_config('app.current_tenant_id', ?, true)`.
  - `ledger_entries`: `LedgerEntry` now includes `BelongsToTenant` + `TenantScope` + `'tenant_id' => 'integer'` cast; `DoubleEntryLedgerService` (all 3 writers) and `FundTransferService::createLedgerEntries()` set `set_config('app.current_tenant_id', ?, true)` inside transactions; `LedgerEntryResource::reverseEntry` fails closed (`abort_if($tenantId <= 0, 403)`).
  - `ticket_slas`: `TicketSla` now includes `tenant_id` (`$fillable` + `integer` cast), `BelongsToTenant`, and `TenantScope`.
- **Combined `23`-Table Category B Execution — COMPLETED (`2026-12-20`):**
  1. `/opt/isp-billing` synced to `490710cf`, `composer dump-autoload --strict-psr` (`7495` classes, `0` warnings), `php artisan optimize:clear`.
  2. `0600` schema backup saved to `/tmp/pre_local_rls_23_20261220_200528.sql` (`104K`).
  3. Applied `ENABLE` + `FORCE ROW LEVEL SECURITY` + fail-closed `tenant_rls` (`USING` + `WITH CHECK`) across all `23` tables atomically inside `BEGIN; ... COMMIT;`.
  4. Verified live: `02_verify_p0_14_citus_rls_audit.sh` -> **`27/27/27`** local `FORCE RLS` (only `users` excluded); `01_verify_restore_drill.sh` -> **`tables=69, rls_policies=27, rls_enabled=27, rls_forced=27, elapsed=4s, EXIT=0`**; `isp_app` `ROLLBACK` proof (`unset=0`, `ledger_entries t1=7, t2=0`, cross-tenant `INSERT` blocked `SQLSTATE 42501`); HTTP smoke `/up=200`, `/admin/login=200`, `/api/v1/cpe/alarms/active=401`, `/api/v1/ipdr/ingest=503`.

### Phase C — Citus Distributed-Table RLS & Re-Sharding (`billing_audit_logs` & `invoices`)
1. **Option 1 (Preferred long-term):** Upgrade Citus cluster (`12.1.3` → latest supported release with distributed-table RLS support) on a staging clone first; verify `CREATE POLICY` succeeds across `pg_dist_partition` tables without `unrecognized node type: 13`, run `PostgresRlsIsolationTest` + Part 10 wire RADIUS benchmark (`p50 < 10ms`).
2. **Option 2 (If staying on Citus `12.1.3` during re-sharding):** Keep compensating `TenantScope` + `ResolvesStrictTenantContext` + `isp_app`, and re-shard `billing_audit_logs` (`reference` → `distributed` on `tenant_id`, colocated with group `4`) via atomic shadow-table swap:
   - Create `billing_audit_logs_v2` matching exact columns, indexes, constraints, and append-only `isp_app` grants (`INSERT, SELECT` ONLY — zero `UPDATE`/`DELETE`).
   - Distribute `billing_audit_logs_v2` on `tenant_id` (`colocate_with => 'payments'`).
   - Inside a brief write-quiesce transaction: copy rows (`INSERT INTO ... SELECT ...`), verify exact row count parity, and atomically rename:
     ```sql
     BEGIN;
     ALTER TABLE billing_audit_logs RENAME TO billing_audit_logs_old;
     ALTER TABLE billing_audit_logs_v2 RENAME TO billing_audit_logs;
     COMMIT;
     ```
   - Retain `billing_audit_logs_old` for rollback soak.
3. **Evaluate `invoices` (`coloc_id=2`, `subscriber_id`):** Keep colocated with `subscribers`/`ont_devices`/`payment_webhooks`/`btrc_audit_logs` (optimal for single-subscriber invoice lookup) unless multi-tenant cross-subscriber billing analytics requires `tenant_id` colocation (document decision before swapping).

### Phase D — Verification & `<1s` Rollback
- **Verify:**
  - Re-run `./scripts/database/02_verify_p0_14_citus_rls_audit.sh --log-file /tmp/p0_14_post_window.log` and diff against `/tmp/p0_14_pre_window.log`.
  - Verify `laravel_bss_oss`: `GET /up -> 200`, `GET /admin/login -> 200`, DB role `isp_app | f | f`.
  - Verify `freeradius_aaa`: `healthy`, `50/50` wire UDP `Access-Accept` (`p50 < 10ms`).
  - Run `./scripts/backup/01_verify_restore_drill.sh`.
- **`<1s` Rollback (if any shadow-table swap fails verification):**
  ```sql
  BEGIN;
  ALTER TABLE billing_audit_logs RENAME TO billing_audit_logs_v2_failed;
  ALTER TABLE billing_audit_logs_old RENAME TO billing_audit_logs;
  COMMIT;
  ```
  For Citus major/minor upgrade failure, restore the `0600` pre-flight `.dump` onto the pre-upgrade image snapshot.

---

## 4. Category C–Gated Post-Soak Cleanup Checklist (`*_old` Shadow Tables)

> **NEVER drop `*_old` tables without explicit Category C operator approval after a full soak window.**

- [ ] Minimum soak elapsed (e.g., 7–14 days with zero auth/accounting incidents and `0` references to `*_old` in app/RADIUS configs or queries).
- [ ] Latest `0600` backup & isolated restore drill (`01_verify_restore_drill.sh`) verified `EXIT=0`.
- [ ] Explicit row-count reconciliation logged:
  - `radcheck_old` (`52` rows) superseded by `radcheck` (`52` rows)
  - `radreply_old` (`102` rows) superseded by `radreply` (`102` rows)
  - `radpostauth_old` (`104` rows) archived/exported if historical audit retention requires pre-swap rows (`radpostauth` has `154` rows)
- [ ] Written Category C operator sign-off recorded in `docs/audit/CHANGELOG.md` before executing any `DROP TABLE` on `radcheck_old`, `radreply_old`, or `radpostauth_old`.
