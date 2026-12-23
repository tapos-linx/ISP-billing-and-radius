# Antigravity Independent Enterprise Assessment — ISP Billing & RADIUS

**Generated (UTC):** 2026-12-18  
**Audit Host / User:** `antigravity@devbox` (isolated Ubuntu 24.04 cloud sandbox VM)  
**Verified Local Repository:** `/home/antigravity/tapos-linx/ISP-billing-and-radius`  
**Verified Branch:** `feat/enterprise-gui-completion`  
**Verified HEAD SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98` (`wip(filament): add agent tenant-scoping edits and AGENTS.md handover`)  
**Verified `origin/main` SHA:** `9b917288418c9ef8377efd42cf5b943281e82e23` (`chore(release): merge P1 enterprise hardening`)  
**Previous Audit SHA (`audit/STATE.md` / `01_repo_recon.sh`):** `009909ac05f71f56be0870ea9deb2107bce0270d` / `5baa672de68db51a7828facc41819a79b61fce72` — **SUPERSEDED**  
**Release Verdict:** **NO-GO (BLOCKED)** — multiple P0 static-analysis, RLS, multi-tenant GUI, and router-driver command-injection gates remain open.

---

## 1. Environment, Constitution & Git Baseline Verification

### 1.1 Environment & Constitution Reality Check

| Item | Status | Evidence |
|---|---|---|
| Target path `/root/projects/ISP-billing-and-radius` | **BLOCKED / NOT VERIFIED** | This session runs inside the isolated cloud VM (`antigravity@devbox`); `/root/projects/ISP-billing-and-radius` returns `Permission denied`. Work was performed against the verified GitHub clone at `/home/antigravity/tapos-linx/ISP-billing-and-radius`. |
| `.agent/rules/enterprise-development.md` | **BLOCKED / NOT VERIFIED** | File does not exist on `origin/main`, `origin/feat/enterprise-gui-completion`, or any remote branch in `tapos-linx/ISP-billing-and-radius`. Applied verified repository rules in `AGENTS.md` and `.antigravity/rules.md`. |
| Remote Ubuntu server containers (`laravel_bss_oss`, `citus_master`, `freeradius_aaa`, `redis_cluster`) | **NOT VERIFIED** | Not reachable from the cloud sandbox VM. Local isolated test containers (`isp-citus` `citusdata/citus:12.1`, `isp-redis` `redis:7-alpine`, `isp-clickhouse` `clickhouse/clickhouse-server:24.3-alpine`) were spun up on `127.0.0.1` for live verification. |
| Local PHP / Stack Runtime | **IMPLEMENTED & TESTED** | PHP `8.3.6`, Composer `2.11.2`, Node `v22.23.5`, Python `3.12.16`, Laravel `v11.57.1`, Filament `v3.3.58`, PHPStan `2.3.7`. `composer check-platform-reqs` passed on PHP 8.3.6. |
| Security CLI Scanners (`shellcheck`, `gitleaks`, `trivy`, `semgrep`) | **NOT VERIFIED / MISSING** | None of the 4 scanners are installed in this VM; deterministic secret scan (`scripts/security/01_secret_scan.sh`) passed with 0 hits. |

### 1.2 Git State & Codebase Inventory (`2461378970597fa3dbedfd1ee1b76e88ffd67f98`)

- **Branch delta:** `feat/enterprise-gui-completion` is **42 commits ahead** of `origin/main` (`9b917288418c9ef8377efd42cf5b943281e82e23`).
- **Working tree before script creation:** Clean.
- **Verified `backend/` inventory** (via `scripts/audit/antigravity_recon.sh`):
  - **116** Migrations (`backend/database/migrations/`)
  - **131** Models (`backend/app/Models/`)
  - **31** Policies (`backend/app/Policies/`)
  - **47** Filament Resources (`203` total PHP files under `backend/app/Filament/`)
  - **61** Controllers (`backend/app/Http/Controllers/`)
  - **119** Services (`backend/app/Services/`)
  - **17** Jobs (`backend/app/Jobs/`)
  - **82** Feature Test files / **18** Unit Test files
  - **2** GitHub Workflows (`.github/workflows/ci.yml`, `.github/workflows/ci-quality-and-test.yml`)

---

## 2. Available Antigravity Agents, Skills & Automation Capabilities

- **Subagents available:** `self`, `research`, `browser`, `teamwork`, `firestore-rules-author`.
- **Connected plugins:** `github` (`tapos-linx`), `gdrive` (`tapos.py@gmail.com`), `firebase`.
- **MCP servers (lazy-loaded):** `chrome-devtools-plugin` (UI/DOM/network/performance/a11y auditing), `gemini-api` (docs lookup).
- **Relevant Antigravity skills:** `env-setup`, `github`, `gdrive`, `chrome-devtools`, `a11y-debugging`, `cookie-debugging`, `web-app-development`, `generative_ui`, `agy-customizations`.
- **Repository rules/skills found:** `AGENTS.md`, `.antigravity/rules.md`, `CLAUDE.md`, `.cursorrules`, `.claude/skills/isp-billing-radius-ops/SKILL.md` (note: `.claude/skills/.../SKILL.md` contains non-UTF-8 bytes).
- **ECC plugins:** None detected inside the repository or cloud VM (`[NOT VERIFIED]` on user's Ubuntu dev server).

---

## 3. Reusable Reconnaissance & Evidence Scripts Authored

Existing scripts `scripts/audit/01_repo_recon.sh` and `scripts/audit/02_p0_readonly_checks.sh` defaulted to `/root/projects/ISP-billing-and-radius` and checked `app/`, `database/`, `composer.json` at repo root instead of `backend/`. Two new portable, read-only/bounded scripts were authored and `bash -n` validated:

1. `scripts/audit/antigravity_recon.sh` — Auto-detects `REPO_ROOT`, inspects Git state, runtime/package versions, `backend/` inventory, agent/skill files, and Docker containers (`--help`, `--dry-run`, `--output`).
2. `scripts/audit/antigravity_evidence_suite.sh` — Enforces `MIKROTIK_MOCK_MODE=true` and bounded timeouts to collect Pint, PHPStan Level 8 JSON category breakdown, PHPUnit, A2UI `pytest`, and `mobile` TypeScript typecheck evidence (`--help`, `--dry-run`, `--all`, `--quality`, `--phpunit`, `--a2ui`, `--mobile`).

---

## 4. Historical P0 Reproduction Matrix

| P0 ID | Finding | Current Classification | Fresh Evidence (`HEAD 2461378`) |
|---|---|---|---|
| **P0-1** | PostgreSQL RLS tenant isolation (`PostgresRlsIsolationTest`) | **OPEN (FAIL)** | `tests/Feature/Security/PostgresRlsIsolationTest.php` failed (`4 failed, 14 passed` in Security suite). Two distinct root causes: (a) Citus 12.1 distributed tables (`subscribers`, etc.) skip RLS due to `unrecognized node type: 13`, leaking Tenant B rows under raw SQL; (b) non-Citus table `olts` has `ENABLE ROW LEVEL SECURITY` (`2026_12_18_000001_enable_rls_on_non_citus_tenant_tables.php`) with no matching `CREATE POLICY` permitting Tenant A rows, returning `0` rows. Only **3 of 165** public tables have `rowsecurity=true`. Additionally, running `RefreshDatabase` against Citus aborts mid-migration leaving 14 migrations pending. |
| **P0-2** | FreeRADIUS `libpq` baking & compose hygiene | **PARTIAL / OPEN** | `infra/freeradius/Dockerfile` pins `freeradius/freeradius-server:3.2.3-alpine` and bakes `libpq` at build time (**FIXED in Dockerfile**). However, `compose.demo.yml` (lines 189, 210, 243, 264) still pulls raw upstream image + runs runtime `apk add --no-cache libpq`, `compose.prod.yml` (line 188) pulls raw image, and `infra/monitoring/docker-compose.monitoring.yml:132` retains fallback `--radius.secret=${RADIUS_STATUS_SECRET:-adminsecret}`. Live `freeradius_aaa` container & `nas` duplicate row: `[NOT VERIFIED]`. |
| **P0-3** | Redis CLI `--requirepass` exposure & `noeviction` | **FIXED IN REPO / RUNTIME NOT VERIFIED** | `infra/docker-compose.yml`, `compose.demo.yml`, and `compose.prod.yml` all write `requirepass` to `umask 077` `/tmp/redis-auth.conf` with `maxmemory-policy noeviction` (`0` hits for `REDIS_CLI_REQUIREPASS`). Live `redis_cluster` runtime: `[NOT VERIFIED]`. |
| **P0-4** | PHP Host vs Container Version Parity | **NOT VERIFIED (REMOTE)** | Cloud VM runs PHP `8.3.6` with `composer check-platform-reqs` passing; remote Ubuntu server drift (`8.5.4` host vs `8.3.37` container) is `[NOT VERIFIED]`. |
| **P0-5** | `compose.demo.yml` / Compose validation | **PARTIAL / OPEN** | `docker compose -f compose.demo.yml config --quiet` (and `docker-compose.yml`, `compose.prod.yml`, `infra/docker-compose.yml`) fail-fast when `REPLICATION_PASSWORD` is unset (`FATAL_REPLICATION_PASSWORD_REQUIRED` — safe fail-closed behavior, but CI/dev tooling needs explicit env documentation). |
| **P0-6** | PHPStan Level 8 static analysis | **OPEN (FAIL)** | **127 errors across 43 files** (`argument.type: 39`, `return.type: 24`, `argument.unresolvableType: 10`, `property.notFound: 10`, `method.notFound: 9`, `method.unresolvableReturnType: 8`, `property.nonObject: 6`, `identical.alwaysFalse: 4`, `missingType.parameter: 4`, `nullCoalesce.expr: 4`, `varTag.nativeType: 4`, `offsetAccess.nonOffsetAccessible: 2`). |
| **P0-7** | Feature/Filament test suites & Pint style | **OPEN (FAIL)** | **Pint:** FAILED on 25+ files. **Bounded sub-suites:** `16/18` PASS (`Unit`, `Api`, `Auth`, `Billing`, `Citus`, `ClickHouse`, `Compliance`, `Console`, `Network`, `Notifications`, `P010`, `Payments`, `Queue`, `Radius`, `SelfCare`, `Ui`). **2/18 FAIL/TIMEOUT:** `Security` (`4 failed` in `PostgresRlsIsolationTest`) and `Filament` (per-file audit after clean migration: **7/21 PASS**, **12/21 FAIL/ERROR**, **2/21 TIMEOUT >45s**). **A2UI pytest:** `6/6` PASS. **Mobile typecheck:** PASS. |
| **P0-8** | Independent review docs & security scanners | **OPEN** | `docs/audit/FINAL_CODE_REVIEW.md` and `docs/audit/FINAL_SECURITY_AUDIT.md` are missing; `shellcheck`, `gitleaks`, `trivy`, `semgrep` are not installed. |
| **P0-9 (NEW)** | **OS Command Injection & Disabled Host-Key Verification in 5 Router SSH Drivers** | **OPEN (CRITICAL)** | `CiscoRouterDriver`, `HuaweiRouterDriver`, `JuniperRouterDriver`, `AccelPppRouterDriver`, and `OltTr069Driver` interpolate unescaped `$username`, `$host`, `$port`, and `$command` directly into `Process::run("ssh -o StrictHostKeyChecking=no ...")`. Safe only while `network.dry_run=true`. |
| **P0-10 (NEW)** | Dual GitHub Actions Workflows (`ci.yml` + `ci-quality-and-test.yml`) | **OPEN** | Both workflow files remain present in `.github/workflows/`. |

---

## 5. Enterprise GUI Modules & Workflow Audit

### 5.1 Documentation Drift (CRITICAL)
`docs/enterprise-gui/GUI_ROUTE_CATALOG.md` lists 22+ Filament resources (`CreditNoteResource`, `VoidResource`, `RefundResource`, `DunningEventResource`, `DunningPipelineResource`, `WalledGardenPoolResource`, `PlanChangeResource`, `ProrataCalculationResource`, `EnterpriseCircuitResource`, `PercentileBillingResource`, `SLAReporterResource`, `CashShiftResource`, `CashCollectionResource`, `ReconciliationMatchResource`, `BeftnBatchResource`, `VatMushakReportResource`, `ECaFSubmissionResource`, `ResellerWalletResource`, `PromotionResource`, `CouponResource`, `CoAJobResource`, `RadAcctResource`) that **do not exist on disk**.

### 5.2 Actual 47 Filament Resources & Authorization Gaps
- **Present on disk:** 47 resources across Network/AAA (`Tenant`, `Subscriber`, `Subscription`, `Customer360`, `Package`, `PackageChange`, `Nas`, `OltDevice`, `Olt` [duplicate OLT GUI], `Onu`, `CgnatLog`, `IpPool`, `IpAssignment`, `Voucher`, `Ticket`, `WebhookSubscription`), Geo (`Zone`, `Subzone`, `Branch`, `DistributionBox`), Billing/Accounting (`Invoice`, `Payment`, `LedgerAccount`, `LedgerEntry`, `JournalEntry`, `BankStatement`, `BankStatementLine`, `ExpenseCategory`, `Expense`), Inventory/Procurement (`Inventory`, `InventoryWarehouse`, `InventoryMovement`, `Vendor`, `PurchaseOrder`, `SupplierInvoice`), Resellers/Agents (`Reseller`, `Agent`, `AgentCommission`), and HRM (`EmployeeDepartment`, `Designation`, `Employee`, `SalaryStructure`, `Attendance`, `Leave`, `EmployeeAdvance`, `EmployeeLoan`, `Payroll`), plus `NocCommandCenter` page and 2 NOC/AI widgets.
- **Policy / Gate gaps:** **16 of 47** resources have no dedicated `*Policy.php` class (`BankStatement`, `BankStatementLine`, `Branch`, `Customer360`, `DistributionBox`, `IpAssignment`, `IpPool`, `JournalEntry`, `LedgerAccount`, `LedgerEntry`, `Onu`, `Package`, `PackageChange`, `Subzone`, `Voucher`, `Zone`); **9 of 47** do not call `Gate::`; **34 of 47** do not override `getEloquentQuery()`.
- **Immediate Agent/AgentCommission bug root-caused:**
  1. `AgentResourceTest::hrManager()` and `AgentCommissionResourceTest::hrManager()` (and `billingClerk()`) reuse a single static email (`hrmanager.p0.12.agent@example.isp` / `hrmanager.p0.12.comm@example.isp`) across distinct `$tenantId` calls, collapsing Tenant 1 and Tenant 2 into the same `User` row.
  2. `AgentResource.php:148` and `AgentCommissionResource.php:166` place `DeleteBulkAction::make()` inside row `->actions([...])` instead of `DeleteAction::make()`.

---

## 6. Architectural Risks for 1–10 Million Subscribers

Verified directly against live PostgreSQL `pg_dist_partition` (`15` Citus tables) and migrations:

1. **Catastrophic Reference-Table Bloat (`billing_audit_logs`, `dunning_events`, `hotspot_vouchers`):** Live `pg_dist_partition` confirms all three are `partmethod = 'n'` (Citus **reference tables** replicated 100% via 2PC to every worker node). At 1–10M subscribers, `billing_audit_logs` and `dunning_events` reach 100M+ rows and will saturate worker disk, memory, and 2PC write latency. Must be converted offline to hash-distributed tables (co-located with `subscribers` or `tenant_id` + time-partitioned).
2. **Hot-Shard Skew & Cross-Shard Joins (`invoices` & `payments` sharded by `tenant_id`):** `subscribers`, `radcheck`, `radreply`, `radacct`, `cgnat_bindings` are hash-distributed by `subscriber_id` (`colocationid=6`), while `invoices` and `payments` are hash-distributed by `tenant_id` (`colocationid=7`). A single Tier-1 ISP tenant with 2M–10M subscribers hashes all invoices/payments to **1 shard**, and every `subscribers JOIN invoices` forces coordinator repartitioning.
3. **Citus 12.1 Distributed-Table RLS Gap:** Only 3/165 tables enforce PostgreSQL RLS; all 7 distributed tables lack DB-engine RLS because Citus 12.1 rejects `CREATE POLICY` (`unrecognized node type: 13`). Defense-in-depth requires strict `TenantScope`, mandatory `tenant_id` predicate enforcement, policy coverage on all 47 Filament resources, and upgrading/validating Citus RLS compatibility before claiming DB-level isolation.
4. **No Native `radacct` Time-Partitioning in Migrations:** While Stage 1 SQL references monthly `radacct` partitions, Laravel migrations distribute `radacct` without automated partition rotation/pruning—risking multi-terabyte single-shard table bloat at 10M subscribers.
5. **Test-Suite `RefreshDatabase` vs Citus:** Tests using `RefreshDatabase` trigger `migrate:fresh` across 116 migrations + Citus distribution, causing 45s+ timeouts and partial-migration corruption of shared test DBs.

---

## 7. Multi-Vendor Integration Architecture Audit

| Layer | Vendors Implemented | Classification | Key Findings |
|---|---|---|---|
| **RADIUS VSA & CoA (`MultiVendorVsaService`, `RadiusCoaService`)** | MikroTik, Cisco IOS-XE/ASR, Juniper Junos, Huawei VRP/ME60, ZTE ZXR10, Nokia SROS, Accel-PPP, OLT TR-069 | **IMPLEMENTED & TESTED (Mock/Sim)** | DB-backed `VendorProfile` + Redis/cache fallback + CoA/VSA formatting verified by unit/feature tests. Live hardware interoperability is `[NOT VERIFIED]`. |
| **BNG / Router Drivers (`app/Services/Network/Drivers/`)** | MikroTik (HTTP REST), Cisco, Huawei, Juniper, Accel-PPP, OLT TR-069 (SSH) | **PARTIAL / CRITICAL SECURITY RISK** | `MikrotikRouterDriver` uses Laravel `Http::` with `dry_run`/mock mode. All 5 SSH drivers (`Cisco`, `Huawei`, `Juniper`, `AccelPpp`, `OltTr069`) build raw shell strings with `Process::run("ssh -o StrictHostKeyChecking=no ...")` — vulnerable to OS command injection & SSH MITM if `network.dry_run=false`. |
| **GPON OLT Drivers (`app/Services/Olt/Drivers/`)** | Huawei, ZTE, VSOL, C-Data, BDCOM via `OltManagerService` | **MOCKED** | All 5 drivers return hardcoded synthetic discovery/optical diagnostic arrays (`-19.45 dBm`, etc.) with zero SNMP/SSH/TL1/NETCONF transport. |
| **Payment / MFS Gateways** | bKash, Nagad, SSLCommerz, Stripe, BEFTN | **IMPLEMENTED & TESTED (Mock) / BEFTN BLOCKED** | MFS HMAC-SHA256 + Redis `SETNX` webhook idempotency tests pass (`WebhookSecurityTest`). BEFTN settlement/return parsing remains incomplete (`BLOCKED`). |

---

## 8. Prioritized Remediation & Development Roadmap

### Batch 1 — Immediate Safe Fixes (Execute Autonomously Now)
1. **Fix `AgentResourceTest` & `AgentCommissionResourceTest` + Row Actions (`P0-7` handover #1):** Make `hrManager()` / `billingClerk()` emails tenant-scoped (`.t{$tenantId}`), assert real `AgentResource::getEloquentQuery()` / `AgentCommissionResource::getEloquentQuery()` isolation, replace invalid `DeleteBulkAction::make()` inside row `->actions()` with `DeleteAction::make()`, and clean Pint formatting on touched files.
2. **Harden SSH Router Drivers (`P0-9`):** Replace shell-string interpolation in `CiscoRouterDriver`, `HuaweiRouterDriver`, `JuniperRouterDriver`, `AccelPppRouterDriver`, and `OltTr069Driver` with array-based `Process::run([...])`, validate host/port/username inputs, and replace `StrictHostKeyChecking=no` with configurable strict host-key policy.
3. **Fix Pint Formatting Across Modified Files:** Run targeted formatting verification to restore clean Pint gate.

### Batch 2 — PHPStan Level 8 Burn-Down (`127 -> 0` Errors, `P0-6`)
- Systematically fix `argument.type` (39), `return.type` (24), `property.notFound` / `method.notFound` (19), and `unresolvableType` (18) without blanket ignores or unsafe casts; pin `phpVersion: 80300` in `phpstan.neon`.

### Batch 3 — Filament GUI Test & RBAC Stabilization (`12/21` Failing Filament Tests)
- Repair `Customer360ResourceTest`, `HrmResourceRbacTest`, `OltResourceTest`/`OltDeviceResourceTest` (consolidate duplicate OLT resources), `OnuProvisioningResourceTest`, `ExpenseVendorPurchaseManagementTest`, `SubscriptionResourceTest`, `TenStage5ResourcesIsolationTest`, `WebhookSubscriptionResourceTest`, and add missing Policies for the 16 uncovered Filament resources.
- Replace `RefreshDatabase` with `DatabaseTransactions` where Citus compatibility requires it so `EmployeeAdvanceResourceTest` / `EmployeeLoanResourceTest` finish in `<2s`.

### Batch 4 — PostgreSQL RLS & Citus 1–10M Scale Architecture (`P0-1` + Scale)
- Add explicit `CREATE POLICY` for `olts` (and all non-Citus tenant tables) so `PostgresRlsIsolationTest` passes on non-Citus tables and documents Citus 12.1 distributed-table RLS explicitly.
- Draft offline Citus migration runbooks (requiring approval before production execution) to: (a) convert `billing_audit_logs`, `dunning_events`, `hotspot_vouchers` from reference tables to distributed tables; (b) evaluate co-locating `invoices`/`payments` by `subscriber_id` (or composite key) to eliminate single-tenant hot-shard skew; (c) add monthly `radacct` partitioning.

### Batch 5 — Infrastructure, Compose & Security Gates (Requires Approval for Persistent Infra Changes)
- Update `compose.demo.yml` and `compose.prod.yml` to build/use `infra/freeradius/Dockerfile` (removing runtime `apk add libpq`) and remove `adminsecret` fallback in `infra/monitoring/docker-compose.monitoring.yml`.
- Consolidate `.github/workflows/ci-quality-and-test.yml` into `ci.yml`.
- On user's Ubuntu dev server (requires operator approval): redeploy `freeradius_aaa` & `redis_cluster`, clean duplicate `local-bras-test` NAS row, align PHP `8.3` CLI parity, and run `shellcheck`, `gitleaks`, `trivy`, `semgrep` to produce `docs/audit/FINAL_CODE_REVIEW.md` and `docs/audit/FINAL_SECURITY_AUDIT.md`.
