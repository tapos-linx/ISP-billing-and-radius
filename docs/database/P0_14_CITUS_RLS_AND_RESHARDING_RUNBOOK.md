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
| **`distributed`** (`partmethod = h`) | **`19`** | **`6`** *(Wave 1A)* | **`6`** | **`6`** |
| **`reference`** (`partmethod = n`, `coloc_id=1`, `shards=1`) | **`13`** | **`5`** *(Wave 1A)* | **`5`** | **`5`** |
| **`local_non_citus`** | **`37`** | **`27`** | **`27`** | **`27`** |
| **Total (`public`)** | **`69`** | **`38`** | **`38`** | **`38`** |

### 1.1 Distributed Tables (`19` — Engine-Blocked in Citus 12.1)
Citus `12.1.3` rejects `CREATE POLICY` on distributed and reference tables in `pg_dist_partition` with **`unrecognized node type: 13`**.

| Colocation Group | Distribution Column | Shards | Tables |
|---:|---|---:|---|
| `2` | `subscriber_id` | `128` | `btrc_audit_logs`, `invoices`, `ont_devices`, `payment_webhooks`, `radcheck_old` (`52` rows), `radreply_old` (`102` rows), `subscribers` |
| `3` | `tenant_id` | `256` | `cgnat_pba_logs`, `netflow_records` |
| `4` | `tenant_id` | `128` | `copilot_diagnostic_logs`, `device_health_metrics`, `hotspot_vouchers`, `ip_allocations`, `notification_logs`, `payments` (`est=2`), `radacct` |
| `5` | `username` | `128` | `radcheck` (`52` rows), `radreply` (`102` rows), `radpostauth` (`154` rows) |

### 1.2 Reference Tables (`13` — `coloc_id=1`, `shards=1`, `partmethod=n`)
- **Reference Table Detail (`billing_audit_logs` — verified read-only `2026-12-20`):** **`6` exact rows**, `288 kB`, `reference` (`coloc_id=1`, `shards=1`, owner `isp_admin`), **`0` foreign keys**, **`NO tenant_id column`** (see §1.5). `isp_app` granted append-only `INSERT, SELECT` only.
- `hotspot_profiles`, `ip_pools`, `ledger_accounts`, `nas`, `notification_templates`, `radgroupcheck`, `radgroupreply`, `radpostauth_old` (**`104` exact rows**, `8192 bytes`), `radusergroup`, `tariffs`, `tenants`, `wireguard_peers`

### 1.3 Local Non-Citus Tables (`37`)
- **Enforced `ENABLE + FORCE RLS` + fail-closed `tenant_rls` (`27/27/27` — LIVE on `citus_master`, `2026-12-20`):**
  - *Original `4`:* `dunning_events`, `olts`, `onus`, `tickets`.
  - *Wave A (`18`, applied `2026-12-20`):* `capacity_forecasts`, `cash_collections`, `cash_shifts`, `cgnat_bindings`, `credit_notes`, `data_topups`, `dial_plan_rates`, `field_technicians`, `fup_quotas`, `ip_assignment_history`, `network_alarms`, `network_devices`, `otdr_traces`, `ticket_canned_replies`, `ticket_comments`, `time_of_day_profiles`, `voip_cdrs`, `webhook_subscriptions`.
  - *Wave B (`5`, code-prepped `490710cf` & applied `2026-12-20`):* `backup_runs`, `noc_action_audits`, `payment_webhook_logs`, `ledger_entries` (`7` rows), `ticket_slas`.
  - *(Resolved in `b99cae9d`: `RunEncryptedBackupCommand` guards `backup_runs.updated_at` via `Schema::hasColumn()` and `infra/init-citus-subscribers.sql` includes `updated_at`.)*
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
| `billing_audit_logs` | `reference` | `<none>` | `6` | Global hash-chain (`prev_hash`→`hash_signature`), **no `tenant_id` column** (§1.5) |

### 1.5 Pre-Flight Verified Node Versions & `public.billing_audit_logs` Schema (`2026-12-20`)

#### Cluster vs Test Node Parity
| Node | Compose Image | PostgreSQL | Citus Extension | Role / Topology |
|---|---|---|---|---|
| `citus_master` | `citusdata/citus:12.1.3-alpine` | `16.2` | `12.1-1` (`Citus 12.1.3`, Alpine `gcc 13.2.1`) | Coordinator (`nodeid=1`, `primary`) |
| `citus_worker_1` | `citusdata/citus:12.1.3-alpine` | `16.2` | `12.1-1` (`Citus 12.1.3`, Alpine `gcc 13.2.1`) | Worker (`nodeid=3`, `primary`) |
| `citus_worker_2` | `citusdata/citus:12.1.3-alpine` | `16.2` | `12.1-1` (`Citus 12.1.3`, Alpine `gcc 13.2.1`) | Worker (`nodeid=4`, `primary`) |
| `isp_test_citus` | `citusdata/citus:12.1` (Debian) | `16.6` (Debian) | `12.1-1` (`Citus 12.1.6`, Debian `gcc 12.2.0`) | **Single-node** (`1` active node; NO workers) |

- **Dry-run feasibility on `isp_test_citus`:**
  - **Safe to dry-run:** Citus upgrade/RLS `CREATE POLICY` syntax tests (simplified policy vs `nullif(...)` + `run_command_on_shards`), shadow-table swaps, and `billing_audit_logs` DDL tests.
  - **NOT sufficient alone:** Cannot validate multi-worker `pg_dist_authinfo`, cross-node shard propagation, `citus.enable_version_checks`, 2PC writes, or Alpine vs Debian collation differences. Before upgrading live `citus_master`, run the dry-run on a **disposable 3-node `citusdata/citus:<target>-alpine` clone** restored from the `0600` pre-flight `pg_dump`.
- **Citus distributed-table RLS upgrade nuance:** Citus supports RLS on distributed tables starting in Citus `11.0+` (and `12/13/14`), *but* fails with `SQLSTATE[XX000]: unrecognized node type: 13` when `CREATE POLICY` uses parse-tree nodes/expressions its distributed planner/DDL serializer cannot rewrite (or when coordinator/worker extension binaries drift). The pre-upgrade dry-run must test: (1) upgrading coordinator + both workers to identical Citus `12.1.x` / `13.x` PG `16` Alpine binaries, (2) simplified `tenant_id = current_setting('app.current_tenant_id', true)::int` policies (avoiding complex `nullif`/subqueries) with `citus.enable_ddl_propagation = off` + `run_command_on_shards(...)` if needed, or (3) **architectural alternative:** keep compensating `TenantScope` + `isp_app` `NOBYPASSRLS` (or evaluate `citus_schema_distribute` per tenant tier).

#### Exact `public.billing_audit_logs` Schema (Read-Only Verified)
- **Table:** `reference`, `coloc_id=1`, `shards=1`, **`288 kB`**, **`6` exact rows**, owner `isp_admin`, **`0` foreign keys** (inbound or outbound).
- **Columns (`13` — NO `tenant_id` column):**
  `id` (`bigint NOT NULL`, `nextval('billing_audit_logs_id_seq')`), `event_id` (`uuid NOT NULL`), `event_type` (`varchar(64) NOT NULL`), `entity_type` (`varchar(64) NOT NULL`), `entity_id` (`varchar(128) NOT NULL`), `actor_type` (`varchar(64) NOT NULL`), `actor_id` (`varchar(128) NOT NULL`), `prev_state` (`jsonb`), `new_state` (`jsonb`), `ip_address` (`varchar(45)`), `hash_signature` (`char(64) NOT NULL`), `prev_hash` (`char(64) NOT NULL`), `created_at` (`timestamp(0) without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP`).
- **Indexes (`5`):**
  - `billing_audit_logs_pkey`: `UNIQUE (id)`
  - `billing_audit_logs_event_id_unique`: `UNIQUE (event_id)`
  - `billing_audit_logs_event_type_index`: `(event_type)`
  - `billing_audit_logs_entity_type_index`: `(entity_type)`
  - `billing_audit_logs_entity_id_index`: `(entity_id)`
- **Grants:** `isp_admin` (`SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER`); `isp_app` (**append-only `INSERT, SELECT` only**).

> **Pre-flight catch:** Because `billing_audit_logs` has **no `tenant_id` column**, enforces global `PRIMARY KEY (id)` + `UNIQUE (event_id)`, and maintains a global `prev_hash -> hash_signature` chain, directly calling `create_distributed_table('billing_audit_logs_v2', 'tenant_id')` would **fail immediately**. See corrected Phase C options below.

### 1.6 Empirical Disposable 3-Node Citus `12.1.3` Distributed-RLS Dry-Run (`2026-12-20`)

Executed via `scripts/database/03_dryrun_p0_14_citus_rls.sh --log-file /tmp/p0_14_dryrun_citus_rls.log` on an isolated `--internal` Docker network (`p0_14_dryrun_net`, `3` ephemeral `citusdata/citus:12.1.3-alpine` / PG `16.2` nodes, zero host ports, zero shared volumes, `EXIT` trap verified empty via `docker ps -a` and `docker network ls`).

**Baseline default:** `citus.propagate_set_commands = none`. Role `isp_app` (`LOGIN NOSUPERUSER NOBYPASSRLS`) auto-propagated `f|f` on both workers with `pg_dist_authinfo (nodeid=0)`.

| Variant | Policy Expression | `manual_shards` | `subscribers_dryrun` (`tenant_id`) | `radcheck_dryrun` (`username`) | `ref_dryrun` (`reference`) | Result / Exact Error |
|---|---|---:|---|---|---|---|
| **A (baseline)** | `nullif(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::text = current_setting('app.current_tenant_id', true)` | `0` | `ENABLE`/`FORCE`: **OK**; `CREATE POLICY`: **FAIL** | `ENABLE`/`FORCE`: **OK**; `CREATE POLICY`: **FAIL** | `ENABLE`/`FORCE`: **OK**; `CREATE POLICY`: **FAIL** | `ERROR: XX000: unrecognized node type: 17` (`transformExprRecurse, parse_expr.c:342`) |
| **B (NULLIF-free)** | `current_setting('app.current_tenant_id', true) IS NOT NULL AND current_setting('app.current_tenant_id', true) <> '' AND tenant_id::text = current_setting('app.current_tenant_id', true)` | `0` | `ENABLE`/`FORCE`: **OK**; `CREATE POLICY`: **FAIL** | `ENABLE`/`FORCE`: **OK**; `CREATE POLICY`: **FAIL** | `ENABLE`/`FORCE`: **OK**; `CREATE POLICY`: **FAIL** | `ERROR: XX000: unrecognized node type: 13` (`transformExprRecurse, parse_expr.c:342`) |
| **C1 (`COALESCE` int)** | `tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1)` | `0` | **`OK` (auto-propagated)** | **`OK` (auto-propagated)** | **`OK` (auto-propagated)** | **PASS** — fails closed (`-1`) on unset/empty GUC |
| **C2 (simple int)** | `tenant_id = current_setting('app.current_tenant_id', true)::integer` | `0` | **`OK` (auto-propagated)** | **`OK` (auto-propagated)** | **`OK` (auto-propagated)** | **PASS** — fails closed (`NULL`) on unset GUC *(note: empty string `''` needs `C1` to avoid cast error)* |
| **C3 (B + manual)** | Variant B expression via `citus.enable_ddl_propagation = off` + `run_command_on_shards` | `1` | **`OK` (`102008..102011`)** | **`OK` (`102012..102015`)** | **`OK` (`102016`)** | **PASS** — bypasses Citus DDL deparser |
| **C4 (C2 + manual)** | Variant C2 expression via `citus.enable_ddl_propagation = off` + `run_command_on_shards` | `1` | **`OK` (`102008..102011`)** | **`OK` (`102012..102015`)** | **`OK` (`102016`)** | **PASS** |

#### End-to-End `isp_app` Isolation Proof (Verified Identically Across C1, C2, C3, C4)
- **GUC unset (`SELECT count(*)`):** **`0`** on all 3 tables (fail-closed).
- **`SET LOCAL app.current_tenant_id = '1'` with default `citus.propagate_set_commands = none`:** `subscribers_dryrun`: `t1_visible=0`; `radcheck_dryrun`: `t1_visible=0`; `ref_dryrun`: `t1_visible=1` (**fail-closed, zero leaks** — worker shards did not receive the GUC).
- **`SELECT set_config('app.current_tenant_id', '1', true)` (even WITH `set_config('citus.propagate_set_commands', 'local', true)`):** `subscribers_dryrun`: `t1_visible=0`; `radcheck_dryrun`: `t1_visible=0`; `ref_dryrun`: `t1_visible=1` (**CRITICAL:** Citus `12.1.3` propagates `SET LOCAL` commands, **NOT** `set_config()` calls!).
- **`SET LOCAL citus.propagate_set_commands = 'local'; SET LOCAL app.current_tenant_id = '1';`:**
  - `subscribers_dryrun`: **`t1_visible=2, leaked=0`**
  - `radcheck_dryrun`: **`t1_visible=2, leaked=0`**
  - `ref_dryrun`: **`t1_visible=1, leaked=0`**
  - Cross-tenant `INSERT (tenant_id=2)`: **`ERROR: 42501: new row violates row-level security policy for table "<shard>"`** on all 3 tables (`subscribers_dryrun_102011`, `radcheck_dryrun_102015`, `ref_dryrun_102016`)!
  - Cross-tenant `UPDATE` / `DELETE` (`WHERE tenant_id = 2`): **`UPDATE 0 DELETE 0`** on all 3 tables; post-proof `isp_admin` rows intact (`4/2`, `4/2`, `2/1`).

> **Key Architectural Takeaway:** Engine-level distributed-table `FORCE RLS` **IS viable on Citus `12.1.3` WITHOUT upgrading Citus** — provided we (1) use **Variant C1** (`tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1)`), AND (2) switch **all Laravel & FreeRADIUS worker-scoped tenant GUC setters** from `SELECT set_config(...)` to **`SET LOCAL citus.propagate_set_commands = 'local'; SET LOCAL app.current_tenant_id = '<int>';`** (implemented in `App\Services\Tenant\PostgresTenantGuc`!) **before** enabling `FORCE RLS` on live distributed tables — otherwise distributed queries will fail closed returning `0` rows!

### 1.7 Exact Rollout Classification of All `32` Citus Tables (`19` Distributed + `13` Reference)

Verified read-only on `citus_master` (`isp_admin`, exact `COUNT(*)`) and `freeradius_aaa` (`/etc/raddb/mods-enabled/sql`). **Critical Live Finding:** FreeRADIUS `rlm_sql_postgresql` currently authenticates as **`login = "isp_app"`** (NOT `BYPASSRLS`, NOT `isp_admin`), with `read_clients = yes` and `read_groups = no`.

#### (a) Safe Wave 1 — Laravel `isp_app`-Only, Has `tenant_id` (`15` Tables: `10` Distributed + `5` Reference)
Ready for **Variant C1** `ENABLE + FORCE RLS` once every background/webhook/M2M writer touching them runs inside a transaction calling `PostgresTenantGuc::set($tenantId)` (recommended rollout order: `0`-row telemetry/config tables first, then core `subscribers`/`invoices`/`payments`/`tariffs`):

| Table | Citus Type | Dist Column | `tenant_id` | Exact Rows | `isp_app` Grants | Notes |
|---|---|---|---|---:|---|---|
| `cgnat_pba_logs` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | Safe Wave 1 (coloc `3`) |
| `copilot_diagnostic_logs` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | Safe Wave 1 (coloc `4`) |
| `device_health_metrics` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | Safe Wave 1 (coloc `4`) |
| `hotspot_vouchers` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | Safe Wave 1 (coloc `4`) |
| `ip_allocations` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | Safe Wave 1 (coloc `4`) |
| `netflow_records` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | Safe Wave 1 (coloc `3`) |
| `notification_logs` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | Safe Wave 1 (coloc `4`) |
| `invoices` | `distributed` | `subscriber_id` | Yes | `1` | `SIUD` | Wave 1 core billing (coloc `2`) |
| `payments` | `distributed` | `tenant_id` | Yes | `2` | `SIUD` | Wave 1 core billing (coloc `4`) |
| `subscribers` | `distributed` | `subscriber_id` | Yes | `51` | `SIUD` | Wave 1 core CRM (coloc `2`) — verify auth/sync callers first |
| `hotspot_profiles` | `reference` | `<none>` | Yes | `0` | `SIUD` | Safe Wave 1 ref |
| `ip_pools` | `reference` | `<none>` | Yes | `0` | `SIUD` | Safe Wave 1 ref |
| `notification_templates` | `reference` | `<none>` | Yes | `0` | `SIUD` | Safe Wave 1 ref |
| `tariffs` | `reference` | `<none>` | Yes | `2` | `SIUD` | Wave 1 ref |
| `wireguard_peers` | `reference` | `<none>` | Yes | `0` | `SIUD` | Safe Wave 1 ref |

#### (b) FreeRADIUS `rlm_sql` Tables (`8` Tables: `4` Distributed + `4` Reference — **EXCLUDE** While Sharing `isp_app`!)
Because live `freeradius_aaa` runs as **`isp_app`** (stateless queries without `app.current_tenant_id`, plus startup `read_clients = yes` on `nas`), forcing Variant C1 RLS on these tables today **would immediately return `0` rows and break all PPPoE/RADIUS authentication**. Pre-requisite before adding RLS here: split FreeRADIUS onto a dedicated `freeradius_app` DB role with explicit `FOR ALL TO freeradius_app USING (true) WITH CHECK (true)` alongside `tenant_rls` for `isp_app`.

| Table | Citus Type | Dist Column | `tenant_id` | Exact Rows | `isp_app` Grants | FreeRADIUS Usage |
|---|---|---|---|---:|---|---|
| `radcheck` | `distributed` | `username` | Yes | `52` | `SIUD` | `authcheck_table` (`Access-Request`) |
| `radreply` | `distributed` | `username` | Yes | `102` | `SIUD` | `authreply_table` (`Access-Accept`) |
| `radacct` | `distributed` | `tenant_id` | Yes | `0` | `SIUD` | `acct_table1` / `acct_table2` |
| `radpostauth` | `distributed` | `username` | **No** | `154` | `SIUD` | `postauth_table` (also lacks `tenant_id`) |
| `nas` | `reference` | `<none>` | Yes | `2` | `SIUD` | `client_table` (`read_clients = yes` at startup) |
| `radgroupcheck` | `reference` | `<none>` | **No** | `0` | `SIUD` | `groupcheck_table` (`read_groups = no`) |
| `radgroupreply` | `reference` | `<none>` | **No** | `0` | `SIUD` | `groupreply_table` (`read_groups = no`) |
| `radusergroup` | `reference` | `<none>` | **No** | `0` | `SIUD` | `usergroup_table` (`read_groups = no`) |

#### (c) Non-Tenant Global / System & Legacy `*_old` Tables (`9` Tables: `5` Distributed + `4` Reference — Keep Excluded)
| Table | Citus Type | Dist Column | `tenant_id` | Exact Rows | `isp_app` Grants | Exclusion Justification |
|---|---|---|---|---:|---|---|
| `btrc_audit_logs` | `distributed` | `subscriber_id` | **No** | `1` | `SIUD` | No `tenant_id`; scoped via `subscriber_id` |
| `ont_devices` | `distributed` | `subscriber_id` | **No** | `0` | `SIUD` | No `tenant_id`; scoped via `subscriber_id` |
| `payment_webhooks` | `distributed` | `subscriber_id` | **No** | `1` | `SIUD` | No `tenant_id`; external MFS callback / `subscriber_id` |
| `radcheck_old` | `distributed` | `subscriber_id` | Yes | `52` | `SIUD` | Legacy pre-swap rollback table (Category C cleanup) |
| `radreply_old` | `distributed` | `subscriber_id` | Yes | `102` | `SIUD` | Legacy pre-swap rollback table (Category C cleanup) |
| `billing_audit_logs` | `reference` | `<none>` | **No** | `6` | `IS` only | Global append-only hash-chain (§1.5, Option 2A) |
| `ledger_accounts` | `reference` | `<none>` | **No** | `7` | `SIUD` | Shared chart of accounts |
| `tenants` | `reference` | `<none>` | **No** | `2` | `SIUD` | Global tenant directory |
| `radpostauth_old` | `reference` | `<none>` | **No** | `104` | `SIUD` | Legacy pre-swap rollback table (Category C cleanup) |

*(Count reconciliation: Distributed `10 + 4 + 5 = 19`; Reference `5 + 4 + 4 = 13`; Total = **`32`**. Grants shorthand: `SIUD` = `SELECT,INSERT,UPDATE,DELETE`; `IS` = `INSERT,SELECT`.)*

### 1.8 Wave 1 Pre-Rollout Audit & Exact Category B SQL (`2026-12-20`)

#### Verified `SET` vs `SET LOCAL` Propagation on `citusdata/citus:12.1.3-alpine` (`PG 16.2`, 3 Nodes)
- **Non-transactional session `SET` (`citus.propagate_set_commands = 'local'`):** `sub_sess_no_tx = 0`, `ref_sess_no_tx = 1` (**does NOT propagate to distributed workers**).
- **Non-transactional session `SET` followed by `BEGIN; SELECT ...; COMMIT;` (without `SET LOCAL`):** `sub_sess_sess_in_tx = 0` (**still does NOT propagate!**).
- **Inside transaction with `SET LOCAL citus.propagate_set_commands = 'local'; SET LOCAL app.current_tenant_id = '1';`:** `sub_sess_tx_setlocal = 2`, `ref_sess_tx_setlocal = 1` (**WORKS!**).
- **Session `SET citus.propagate_set_commands = 'local'` + `BEGIN; SET LOCAL app.current_tenant_id = '1';`:** `sub_sess_prop_sess_setlocal_tx = 2` (**WORKS!**).

#### Code-Prep Hardening Completed (Category A — Verified `33/33`, `69,208` Assertions)
- **`AuthenticateApiToken::terminate()`, `BindOptionalApiToken::terminate()` & `BindFilamentTenantPostgresGuc`:** Persistent Filament tenant middleware registered in `AdminPanelProvider.php` (`->tenantMiddleware([BindFilamentTenantPostgresGuc::class], isPersistent: true)`) validates positive tenant IDs + anti-IDOR ownership, binds `TenantContext` + `PostgresTenantGuc::set($tenantId)`, and always calls `PostgresTenantGuc::reset()` on `terminate()` so pooled workers never leak tenant context.
- **Jobs hardened with `DB::transaction()` + `PostgresTenantGuc::set($tenantId)` + explicit `tenant_id` scoping + `finally` reset:** `ProcessAutoPayJob` *(also removed legacy hardcoded password fallback — fails closed with `RuntimeException` and rolls back)*, `ExpireOverdueSubscribersJob`, `ReconcileMfsPaymentsJob` *(also fixed Citus `0A000` cross-table `whereNotExists` join!)*, `RestoreSubscriberOnPaymentJob`, `SendTransactionalNotificationJob`, `ExportSubscriberJob`.
- **Webhooks & M2M hardened:** `MfsWebhookController` (`PostgresTenantGuc::set($tenantId)` inside settlement `DB::transaction`), `SslCommerzWebhookController` (`PostgresTenantGuc::set($tenantId)` + `tenant_id` filter on `invoices`/`subscribers`), `NetflowAnalysisService::ingestFlows()` (per-tenant grouped `DB::transaction()` + `PostgresTenantGuc::set()` + fail-closed `<= 0`).
- **Pre-Rollout Gate Status:**
  - **Wave 1A (`11` tables — LIVE `2026-12-20`, `/tmp/p0_14_post_wave1a_rls.log`):** `/opt/isp-billing` synced to `7c3cb5b4` (`7,497` PSR-4 classes, `0` warnings, `optimize:clear`), `0600` backup `/tmp/pre_wave1a_citus_rls_20261220_214106.sql` (`154,675` bytes), applied atomically via `BEGIN; SET LOCAL citus.multi_shard_modify_mode TO 'sequential'; ... COMMIT;` (Variant C1) across `6` distributed (`cgnat_pba_logs`, `copilot_diagnostic_logs`, `device_health_metrics`, `ip_allocations`, `netflow_records`, `notification_logs`) + `5` reference (`hotspot_profiles`, `ip_pools`, `notification_templates`, `tariffs`, `wireguard_peers`). Verified: **`38/38/38`** total RLS (`distributed 6/6/6`, `reference 5/5/5`, `local_non_citus 27/27/27`), restore drill **`PASS` (`tables=69, rls_policies=38, rls_enabled=38, rls_forced=38, elapsed=4s, EXIT=0`)**, `isp_app` `ROLLBACK` proof (`netflow_records`: `unset=0`, `t1=0`, cross-tenant `INSERT` **`SQLSTATE 42501`**; `tariffs`: `unset=0`, `t1=2, leaked=0`, cross-tenant `INSERT` **`SQLSTATE 42501`**), HTTP smoke (`/up=200`, `/admin/login=200`, `/api/v1/cpe/alarms/active=401`, `/api/v1/field-mobile/sync-offline=401`, `/api/v1/ipdr/ingest=503`), FreeRADIUS UDP **`Access-Accept` (`code=2`, `PWFILE_CLEANED=YES`)**. *(Schema drift noted: live `citus_master.netflow_records` uses `start_time`/`end_time`/int `protocol` without `subscriber_id`/`category`/`captured_at`.)*
  - **Wave 1B (`4` tables — LIVE `2026-12-20`, `/tmp/p0_14_post_wave1b_rls.log`):** `subscribers`, `invoices`, `payments`, and `hotspot_vouchers`.
    - **Critical Citus 12.1.3 catch & fix (`9b82aa4b`):** Initial `LANGUAGE sql` `SECURITY DEFINER` resolvers failed live under `isp_app` (`could not create distributed plan — use of parameters in SQL functions, which is not supported in Citus`). Rolled back cleanly in `<1s`, converted all 4 functions to **`LANGUAGE plpgsql` `SECURITY DEFINER STABLE`** (`SET search_path = public, pg_temp; REVOKE ALL FROM PUBLIC; GRANT EXECUTE TO isp_app;`, owned by `isp_admin`), added regression guard in `Wave1BDistributedRlsPrepTest`, synced `/opt/isp-billing` to `9b82aa4b`, and applied cleanly.
    - **Pre-flight backup:** `/tmp/pre_wave1b_citus_rls_20261220_233020.sql` (`0600`, `161,574` bytes, schema-only).
    - **Verified live (`42/42/42` total):**
      - `02_verify_p0_14_citus_rls_audit.sh` (`/tmp/p0_14_post_wave1b_rls.log`): **`distributed: 10/10/10` (of `19`), `local_non_citus: 27/27/27` (of `37`), `reference: 5/5/5` (of `13`) → `42/42/42` total**.
      - `isp_app` `ROLLBACK` isolation proof: `UNSET=0` across all 4 tables; `PL/pgSQL SECURITY DEFINER` resolvers under `isp_app` while unset returned `sub_tid=1, inv_tid=1, bind_ok=1, bind_bad=NULL, vouch_missing=NULL`; `SET LOCAL citus.propagate_set_commands='local'; SET LOCAL app.current_tenant_id='1';` returned `T1_SUBSCRIBERS=17, T1_INVOICES=1, T1_PAYMENTS=2, T1_HOTSPOT_VOUCHERS=0` (all `LEAKED=0`); cross-tenant `INSERT (tenant_id=2)` blocked **`SQLSTATE 42501`** on all 4 tables.
      - `01_verify_restore_drill.sh`: **`PASS (tables=69, rls_policies=42, rls_enabled=42, rls_forced=42, elapsed=3s, EXIT=0)`**.
      - HTTP smoke (`/up=200`, `/admin/login=200`, `/api/v1/cpe/alarms/active=401`, `/api/v1/field-mobile/sync-offline=401`, `/api/v1/ipdr/ingest=503`) and FreeRADIUS UDP **`RADIUS_CODE=2 (Access-Accept)`** (`PWFILE_CLEANED=YES`).
      - Zero FreeRADIUS tables touched (`radcheck`, `radreply`, `radacct`, `radpostauth`, `nas`, `radgroupcheck`, `radgroupreply`, `radusergroup` remain excluded until the final `P0-14` `freeradius_app` role split: `42/42/42 → 46/46/46`).
    - *Secondary schema drift noted:* live `citus_master.hotspot_vouchers` uses `(id bigint, tenant_id, profile_id int, code, password, status, ...)` vs Laravel test migration's `voucher_id uuid`.
- **Legacy hardcoded RADIUS password fallbacks — `0` REMAINING (`2026-12-20`):** Removed all `6` remaining sites across `5` files (`StripeGateway.php`, `SslCommerzGateway.php`, `PlanChangeService.php`, `DunningPipelineService.php` ×2, `MfsWebhookController.php`) in addition to `ProcessAutoPayJob.php`. Verified `grep -rn` in `backend/app/` = `0` hits; permanently guarded by `Wave1BDistributedRlsPrepTest`.
- **Pre-existing test-schema drift noted (non-blocking for live Wave 1B):** `isp_test_citus.dunning_events` (from legacy `2026_12_12_193259_create_dunning_events_table.php`) lacks `id` and has enum CHECK `('active','expired','walled_garden')`, whereas live `citus_master.dunning_events` has `id integer PK` and `stage varchar(32)` with no CHECK constraint.

#### Exact Category B Forward SQL (Variant C1 — All `15` Wave 1 Tables; Execute Only After Pre-Flight `0600` Backup & Approval)
```sql
BEGIN;
DO $$
DECLARE
  t text;
  wave1 text[] := ARRAY[
    -- Wave 1A (11 tables)
    'cgnat_pba_logs','copilot_diagnostic_logs','device_health_metrics',
    'ip_allocations','netflow_records','notification_logs',
    'hotspot_profiles','ip_pools','notification_templates','tariffs','wireguard_peers',
    -- Wave 1B (4 tables — enable ONLY after pre-resolution/transaction wrap verified)
    'hotspot_vouchers','invoices','payments','subscribers'
  ];
BEGIN
  FOREACH t IN ARRAY wave1 LOOP
    EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', t);
    EXECUTE format('ALTER TABLE public.%I FORCE ROW LEVEL SECURITY', t);
    EXECUTE format('DROP POLICY IF EXISTS tenant_rls ON public.%I', t);
    EXECUTE format(
      $pol$CREATE POLICY tenant_rls ON public.%I FOR ALL
           USING (tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1))
           WITH CHECK (tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1))$pol$,
      t
    );
  END LOOP;
END $$;
COMMIT;
```

#### Exact `<1s` Rollback SQL (All `15` Wave 1 Tables)
```sql
BEGIN;
DO $$
DECLARE
  t text;
  wave1 text[] := ARRAY[
    'cgnat_pba_logs','copilot_diagnostic_logs','device_health_metrics',
    'ip_allocations','netflow_records','notification_logs',
    'hotspot_profiles','ip_pools','notification_templates','tariffs','wireguard_peers',
    'hotspot_vouchers','invoices','payments','subscribers'
  ];
BEGIN
  FOREACH t IN ARRAY wave1 LOOP
    EXECUTE format('DROP POLICY IF EXISTS tenant_rls ON public.%I', t);
    EXECUTE format('ALTER TABLE public.%I NO FORCE ROW LEVEL SECURITY', t);
    EXECUTE format('ALTER TABLE public.%I DISABLE ROW LEVEL SECURITY', t);
  END LOOP;
END $$;
COMMIT;
```

---

### 1.9 Wave 2 — Final `4` AAA Tables (`radcheck`, `radreply`, `radacct`, `nas`) & `freeradius_app` Role-Split Cutover (`42/42/42 → 46/46`, `50` Policies)

> **Status (`2026-12-20`): LIVE & CLOSED (`P0-14` COMPLETE!)** — Dedicated `freeradius_app` role (`LOGIN NOSUPERUSER NOBYPASSRLS`, `0600` `/opt/isp-billing/infra/secrets/freeradius_db_password.txt`, `pg_dist_authinfo nodeid=0`, `8` active pool conns, `0` access to billing/PII tables) and dual-policy Variant C1 `FORCE RLS` (`tenant_rls` `TO isp_app` + `freeradius_aaa_access` `TO freeradius_app`) live on `radcheck`, `radreply`, `radacct`, and `nas` (`c0f47f67`).
> - **Pre-flight backup:** `/tmp/pre_wave2_aaa_rls_20261220_234611.sql` (`0600`, `168,360` bytes).
> - **Audit (`/tmp/p0_14_post_wave2_aaa_rls.log`):** **`46/46` enabled/forced, `50` policies** (`distributed: 13/13/16`, `local_non_citus: 27/27/27`, `reference: 6/6/7`).
> - **`isp_app` `ROLLBACK` proof:** `UNSET=0` across all 4 tables; `SET LOCAL` `T1=52/102/0/2` (`LEAKED=0`); cross-tenant `INSERT (tenant_id=2)` blocked **`SQLSTATE 42501`** on all 4.
> - **`freeradius_app` least-privilege proof:** `radcheck=52, radreply=102, nas=2`; `SELECT` on `subscribers` & `invoices` **DENIED (`SQLSTATE 42501`)**.
> - **50/50 UDP burst:** **`50/50` `Access-Accept` (`0` drops), `min=2.38ms, p50=3.75ms, avg=6.25ms, p95=37.98ms, p99=43.23ms, max=43.23ms`** (`PWFILE_CLEANED=YES`).
> - **Restore drill (`01_verify_restore_drill.sh`, updated with `NOLOGIN` role stubs on disposable target):** **`PASS (tables=69, rls_policies=50, rls_enabled=46, rls_forced=46, elapsed=4s, EXIT=0)`**.
> - **HTTP smoke:** `/up=200`, `/admin/login=200`, `/api/v1/cpe/alarms/active=401`, `/api/v1/field-mobile/sync-offline=401`, `/api/v1/ipdr/ingest=503`.

#### Hardened Laravel Callers (`14` Runtime Files + `NocConsoleController`)
- **Write/Sync:** `RadiusSyncService::syncSubscriber()` (fail-closed positive `tenant_id`, `tenant_id` written on `radcheck`/`radreply` inserts, `PostgresTenantGuc::set()` inside `DB::transaction()`, tenant-scoped `Nas` lookup), `DunningStateMachine::transition()` (atomic `DB::transaction()` covering `subscribers` + `radreply` + `dunning_events` with `PostgresTenantGuc::set()`), `SubscriberController::store()` (`PostgresTenantGuc::set()` + `tenant_id` on `radcheck` insert), `ExpireOverdueSubscribersJob` (`->where('tenant_id', $this->tenantId)` on `radreply` update), `RouterOsApiService` (`DB::transaction()` + `PostgresTenantGuc::set()` + `tenant_id` on `nas` updates).
- **Read/Telemetry:** `MfsWebhookController` (`radcheck`/`nas` reads wrapped in `DB::transaction()` + `PostgresTenantGuc::set()`), `RadiusCoaService` (`findNasByIp()` + `resolveDefaultNAS()` scoped via `PostgresTenantGuc::set()` when tenant resolved), `NocConsoleController::resources('nas')` (fixed unscoped `DB::table('nas')->get()` via `$this->tenantScope(...)`), `NocTelemetryStripWidget`, `FupManagementService`, `SubscriberUsageService`, `PortalDashboardController`, `AiCopilotController`, `CopilotToolRegistry`, `Tier1AiSupportBotService`.
- **Global operator/admin tools (expected to run as `isp_admin` / SuperAdmin, NOT tenant `isp_app`):** `ClientsConfGenerator::render()` (global `clients.conf` across all NAS rows), `ComplianceReportingService::generateBtrcRegulatoryReport()` (national BTRC aggregate), and CLI ops commands (`BenchmarkReconnectStormCommand`, `ProbeAaaLatencyCommand`, `OnboardPhysicalHardwareCommand`, `ConfigDriftCheckCommand`).

#### Exact Minimal Category B Cutover Plan (`freeradius_app` — Zero Billing/PII Access)
1. **Sync runtime FIRST:** Fast-forward `/opt/isp-billing` to the Wave 2 prep commit, rebuild PSR-4 autoload (`composer dump-autoload --strict-psr --no-interaction`), and run `php artisan optimize:clear` inside `laravel_bss_oss`.
2. **Pre-flight `0600` backup:**
   ```bash
   umask 077
   BACKUP="/tmp/pre_wave2_aaa_rls_$(date +%Y%m%d_%H%M%S).sql"
   docker exec citus_master pg_dump -U isp_admin -d isp_bss_oss -s > "$BACKUP"
   chmod 600 "$BACKUP" && test -s "$BACKUP"
   ```
3. **Create least-privilege `freeradius_app` role + secret file (`0600`, NEVER printed):**
   - Generate random strong password into `/opt/isp-billing/infra/secrets/freeradius_db_password.txt` (`chmod 600`, owner readable by container).
   - Via stdin SQL (never CLI argv!), create role on `citus_master` (Citus propagates role to workers) and upsert `pg_dist_authinfo`:
     ```sql
     CREATE ROLE freeradius_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOBYPASSRLS PASSWORD '<from_stdin>';
     -- Upsert Citus worker authinfo (nodeid = 0) via stdin SQL:
     INSERT INTO pg_dist_authinfo (nodeid, rolename, authinfo)
     VALUES (0, 'freeradius_app', 'password=<from_stdin>')
     ON CONFLICT (nodeid, rolename) DO UPDATE SET authinfo = EXCLUDED.authinfo;
     ```
   - **Exact Least-Privilege Grants (`0` access to `subscribers`, `invoices`, `payments`, `ledger_entries`, `users`, or any PII/billing tables):**
     ```sql
     REVOKE ALL ON SCHEMA public FROM freeradius_app;
     GRANT USAGE ON SCHEMA public TO freeradius_app;
     GRANT SELECT ON public.radcheck, public.radreply, public.nas,
                     public.radgroupcheck, public.radgroupreply, public.radusergroup
       TO freeradius_app;
     GRANT SELECT, INSERT, UPDATE ON public.radacct, public.radpostauth TO freeradius_app;
     GRANT USAGE, SELECT ON SEQUENCE public.radacct_radacctid_seq, public.radpostauth_id_seq
       TO freeradius_app;
     ```
4. **Update FreeRADIUS credential wiring & recreate ONLY `freeradius_aaa` (`--no-deps`):**
   - In `infra/freeradius/entrypoint.sh` (and `/opt/isp-billing/infra/freeradius/entrypoint.sh`), add the `freeradius_app` branch right after `isp_app`:
     ```sh
     elif [ "${DB_USERNAME}" = "freeradius_app" ] && [ -f "${SECRETS_DIR}/freeradius_db_password.txt" ]; then
         DB_PASSWORD=$(cat "${SECRETS_DIR}/freeradius_db_password.txt" | tr -d '\r\n')
     ```
     *(Both `/opt/isp-billing/infra/secrets -> /run/secrets (ro)` and `/opt/isp-billing/infra/freeradius -> /tmp/custom_raddb (ro)` are already bind-mounted.)*
   - In `/opt/isp-billing/infra/docker-compose.security-override.yml`, set `services.freeradius.environment.DB_USERNAME: freeradius_app` (never embed password in compose!).
   - Run `docker compose ... config --quiet`, recreate ONLY `freeradius_aaa` (`--no-deps`), and verify `running | healthy`, `radiusd -CX` OK, and `rlm_sql_postgresql` connected as `freeradius_app`.
   - Verify `freeradius_app` **is denied** `SELECT` on `public.subscribers` (`SQLSTATE 42501`) and **succeeds** on `radcheck`/`radreply`/`nas`/`radpostauth`.
5. **Apply Dual-Policy Variant C1 `ENABLE` + `FORCE ROW LEVEL SECURITY` on ONLY the `4` AAA tables (`42/42/42 → 46/46/46`):**
   ```sql
   BEGIN;
   SET LOCAL citus.multi_shard_modify_mode TO 'sequential';
   DO $$
   DECLARE
     t text;
     aaa text[] := ARRAY['radcheck', 'radreply', 'radacct', 'nas'];
   BEGIN
     FOREACH t IN ARRAY aaa LOOP
       EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', t);
       EXECUTE format('ALTER TABLE public.%I FORCE ROW LEVEL SECURITY', t);
       EXECUTE format('DROP POLICY IF EXISTS tenant_rls ON public.%I', t);
       EXECUTE format('DROP POLICY IF EXISTS freeradius_aaa_access ON public.%I', t);
       EXECUTE format(
         $pol$CREATE POLICY tenant_rls ON public.%I FOR ALL TO isp_app
              USING (tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1))
              WITH CHECK (tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1))$pol$,
         t
       );
       EXECUTE format(
         $pol$CREATE POLICY freeradius_aaa_access ON public.%I FOR ALL TO freeradius_app
              USING (true) WITH CHECK (true)$pol$,
         t
       );
     END LOOP;
   END $$;
   COMMIT;
   ```
   *(Note: `radpostauth`, `radgroupcheck`, `radgroupreply`, and `radusergroup` have no `tenant_id` column and remain free of `FORCE RLS`.)*
6. **Live Verification Gate:**
   - `isp_app` `ROLLBACK` proof on `radcheck`, `radreply`, `radacct`, `nas`: GUC unset → `0` rows; `SET LOCAL` t1 → only t1 (`LEAKED=0`); cross-tenant `INSERT (tenant_id=2)` → `SQLSTATE 42501`.
   - `freeradius_app` read/write smoke: `50/50` UDP `Access-Accept` (`RADIUS_CODE=2`, `p50 < 10ms`) via pure-Python RFC 2865 probe (`scripts/performance/01_part10_lab_benchmark.sh` or equivalent, temp password file deleted on `EXIT`).
   - `02_verify_p0_14_citus_rls_audit.sh` → **`46/46/46`** (`distributed: 13/13/13`, `local_non_citus: 27/27/27`, `reference: 6/6/6`).
   - `01_verify_restore_drill.sh` → **`PASS` (`tables=69`, `rls_enabled=46`, `rls_forced=46`, `rls_policies=50` [42 single + 4×2 dual])**.
   - Live HTTP smoke (`200/200/401/401/503`).

#### Exact `<1s` Rollback Plan
```sql
BEGIN;
SET LOCAL citus.multi_shard_modify_mode TO 'sequential';
DO $$
DECLARE
  t text;
  aaa text[] := ARRAY['radcheck', 'radreply', 'radacct', 'nas'];
BEGIN
  FOREACH t IN ARRAY aaa LOOP
    EXECUTE format('DROP POLICY IF EXISTS freeradius_aaa_access ON public.%I', t);
    EXECUTE format('DROP POLICY IF EXISTS tenant_rls ON public.%I', t);
    EXECUTE format('ALTER TABLE public.%I NO FORCE ROW LEVEL SECURITY', t);
    EXECUTE format('ALTER TABLE public.%I DISABLE ROW LEVEL SECURITY', t);
  END LOOP;
END $$;
COMMIT;
```
Revert `DB_USERNAME: isp_app` in `docker-compose.security-override.yml` and recreate `freeradius_aaa --no-deps` (keep `freeradius_db_password.txt` / role cleanup optional after verification).

---

## 2. Verified Defense-in-Depth Currently Active (Compensating Controls)

While Citus `12.1.3` blocks distributed-table `CREATE POLICY`, the following layers are implemented and verified:
1. **Least-privilege DB role (`isp_app`):** `LOGIN NOSUPERUSER NOBYPASSRLS` propagated across `citus_master`, `citus_worker_1`, `citus_worker_2` via `pg_dist_authinfo` (`nodeid=0`). Live `laravel_bss_oss` & `freeradius_aaa` run as `isp_app | f | f`.
2. **Engine-level `FORCE RLS` (`27/27/27`):** Active on **ALL `27`** non-auth local non-Citus tenant tables (`4` original + `18` Wave A + `5` Wave B; only `users` excluded for pre-auth lookup). Verified via `ROLLBACK` proof under `isp_app` (`unset -> 0` across all probed tables, `ledger_entries` t1=`7`, t2=`0`, cross-tenant `INSERT` blocked with SQLSTATE `42501`), read-only audit (`/tmp/p0_14_post_23_local_rls.log`), and restore drill (`tables=69, rls_policies=27, rls_enabled=27, rls_forced=27, EXIT=0`).
3. **Zero hardcoded tenant fallbacks (`132/132` eliminated):** **`0`** `?? 1` / `: 1` tenant fallbacks remain anywhere across `backend/app/` (`4bfbec4d`, `b4f14726`, `7aed2058`, `b11dec0a`), permanently guarded by `StrictTenantFallbackGuardTest`.
4. **Fail-closed authorization:** `49/49` Filament resource Policies, `5/5` custom Pages, `2/2` Widgets, `18` hardened API routes, `13/13` M2M routes behind `auth.m2m`, and `POST /api/v1/auth/login` rejecting null-tenant non-`SuperAdmin` accounts (`403`).
5. **Full regression green:** Full suite `723/723` (`72,848` assertions, `0` failures/errors/skipped/deprecations) on `PHP 8.3.38` (`b99cae9d`) + `30/30` `FieldMobile` suite (`7ce16ebb`); `composer audit --locked` & unlocked both `0`; `Trivy` `0`; `Semgrep p/php` `0`; `ShellCheck` `0` (`28/28`).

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

### Phase C — Citus Distributed-Table RLS & `billing_audit_logs` / `invoices` Decision
1. **Option 1 (RECOMMENDED — Zero Citus Upgrade Needed, Proven in §1.6!):**
   - First update Laravel tenant GUC setters (and verify FreeRADIUS auth queries!) to issue **`SET LOCAL citus.propagate_set_commands = 'local'; SET LOCAL app.current_tenant_id = '<int>';`** (or configure `ALTER ROLE isp_app SET citus.propagate_set_commands = 'local';` + `SET LOCAL` instead of `set_config()`), and dry-run against PHPUnit + RADIUS wire latency (`p50 < 10ms`) — **mandatory** because `set_config()` does **not** propagate to workers in Citus `12.1.3`!
   - *(Caution: For `radcheck`/`radreply`/`radpostauth`, FreeRADIUS `rlm_sql` runs stateless single queries without a tenant GUC — do **NOT** enable `FORCE RLS` on `radcheck`/`radreply`/`radpostauth` unless FreeRADIUS explicitly sets `app.current_tenant_id` or uses a separate `freeradius_app` policy/role!)*
   - Apply **Variant C1** (`ENABLE` + `FORCE ROW LEVEL SECURITY` + `CREATE POLICY tenant_rls ... USING (tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1)) WITH CHECK (...)`) to tenant-scoped distributed/reference tables with auto-propagation (`manual_shards=0`).
   - Optional long-term: upgrade coordinator + workers identically to newer Citus `12.1.x`/`13.x` PG `16` Alpine when convenient.
2. **Option 2A (Recommended for `billing_audit_logs` if global hash-chain is preserved):** Keep `billing_audit_logs` as a **global append-only `reference` table** (`isp_app`: `INSERT, SELECT` only). Preserves `PRIMARY KEY (id)`, `UNIQUE (event_id)`, global `prev_hash -> hash_signature` tamper-evidence, and zero downtime/breaking schema change (at `6` rows / `288 kB`, reference replication overhead is negligible).
3. **Option 2B (Only if tenant-sharding `billing_audit_logs` is explicitly mandated in a Category C window):** Requires an additive migration + writer update **before** shadow-table swap:
   - Create `billing_audit_logs_v2` adding `tenant_id integer NOT NULL`, replacing single-column unique keys with Citus-compatible composite `PRIMARY KEY (tenant_id, id)` and `UNIQUE (tenant_id, event_id)`, recreating `event_type`/`entity_type`/`entity_id` indexes, preserving `isp_app` `INSERT, SELECT` only (no `UPDATE`/`DELETE`), and switching `prev_hash` chaining to per-tenant.
   - Distribute `billing_audit_logs_v2` on `tenant_id` (`colocate_with => 'payments'`, `128` shards).
   - Inside a brief write-quiesce transaction: backfill/copy all `6` rows with verified `tenant_id`, verify exact row-count parity, and atomically rename:
     ```sql
     BEGIN;
     ALTER TABLE billing_audit_logs RENAME TO billing_audit_logs_old;
     ALTER TABLE billing_audit_logs_v2 RENAME TO billing_audit_logs;
     COMMIT;
     ```
   - Retain `billing_audit_logs_old` for rollback soak.
4. **Evaluate `invoices` (`coloc_id=2`, `subscriber_id`):** Keep colocated with `subscribers`/`ont_devices`/`payment_webhooks`/`btrc_audit_logs` (optimal for single-subscriber invoice lookup) unless multi-tenant cross-subscriber billing analytics requires `tenant_id` colocation (document decision before swapping).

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
