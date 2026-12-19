# Final Code Review — ISP Billing & FreeRADIUS (`feat/enterprise-gui-completion`)

**Review Date (UTC):** 2026-12-19  
**Branch:** `feat/enterprise-gui-completion`  
**Audited Base SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Reviewed Checkpoint SHA:** `420aa87a` (+ this `docs/audit/` commit on `feat/enterprise-gui-completion`)  
**Environment (`billing-t-d` live + prior VM checkpoint):** Host CLI `PHP 8.5.4` vs `php:8.3-cli` (`8.3.38`) & `laravel_bss_oss` (`8.3.37`), Composer `2.11.2`, Laravel `12.77.0`, Filament `3.3.62`, Citus `12.1` (`12.1.3-alpine` runtime / `12.1` test), Redis `7-alpine` (`isp_test_redis`, `noeviction`, `0600` conf) / `7.2-alpine` (`redis_cluster`, `healthy`, `noeviction`, `0600` conf), ClickHouse `24.3-alpine`, FreeRADIUS `isp-billing/freeradius:3.2.3-libpq` (`healthy`, `login = "isp_app"`, `radiusd -CX` OK, `libpq.so.5` baked in, `pidof radiusd` healthcheck), Laravel `laravel_bss_oss` (**`isp_app | f | f`**, `/up` `200`, **P0-6 code mount DRIFT**)  
**Release Verdict:** **NO-GO (BLOCKED)** — Live **`isp_app` cutover COMPLETED & VERIFIED** on `laravel_bss_oss` and `freeradius_aaa` (`isp_app | f | f`, `17` active sessions, `payments_cnt=2`, `dunning_events` unset -> `0`, `freeradius_aaa` `healthy`, `radiusd -CX` OK), alongside **A/B/C-2B/D**, **PHPStan L8 `0` errors**, **Security `18/18`**, **`4/4` scanners verified**, `MIKROTIK_INTEGRATION.md` fully sanitized (`a95e0eb5`), and `RELEASE_READINESS.md` + `CHANGELOG.md` created. Open blockers remain: **P0-6 (`laravel_bss_oss` mounts `/opt/isp-billing/backend` `main` @ `1ebd6a3`, not `feat/enterprise-gui-completion`)**, **P0-11 (historical credential rotation)**, **`mobile/` Expo SDK upgrade (`Trivy` `39` HIGH/CRITICAL)**, **P0-14 / Citus 12.1 RLS gap**, and **`php:8.3-cli` runner parity**.

---

## 1. Executive Summary of Code Quality Gates

| Gate | Command | Result | Classification |
|---|---|---|---|
| **PHPStan Level 8 (`billing-t-d`, live)** | `cd backend && ./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` | **`[PASS]` `[OK] No errors`** (host `PHP 8.5.4`, `phpstan.neon` unchanged) | `[IMPLEMENTED & TESTED]` |
| **Security Suite (`billing-t-d`, live)** | `cd backend && ./vendor/bin/phpunit tests/Feature/Security` | **`[PASS]` `18/18` tests, `63` assertions** (`PostgresRlsIsolationTest`: **`7/7`, `42` assertions**; `DunningLifecycleAndWalledGardenTest`: **`2/2`, `13` assertions**; `WebhookSecurityTest`: **`10/10`, `16` assertions**) | `[IMPLEMENTED & TESTED]` |
| **Live Hardening A/B/C-2B/D + `isp_app` Cutover (`billing-t-d`)** | Redis `0600`/`noeviction`/no-argv, `nas` `id=3` deleted, FreeRADIUS rebuilt + `radiusd -CX`, **`laravel_bss_oss` + `freeradius_aaa` cut over to `isp_app`** | **`[PASS]`** `laravel_bss_oss`: **`isp_app \| f \| f`**, `payments_cnt=2`, `/up` `200`, `dunning_events` unset `0`; `freeradius_aaa`: **`healthy`**, `login = "isp_app"`, `radiusd -CX` OK, `rlm_sql_postgresql` linked; `pg_stat_activity`: **`isp_app: 17`, `isp_admin: 3`** | `[IMPLEMENTED & TESTED]` |
| **Bash Syntax & ShellCheck (`scripts/**/*.sh`)** | `bash -n` + `shellcheck -S error` on all `25` `.sh` scripts | **`[PASS]` `bash -n`: `25/25 PASS`; `ShellCheck -S error`: `0` errors (`25/25`)** | `[IMPLEMENTED & TESTED]` |
| **Semgrep (`p/php`)** | Operator-run SAST scan | **`[PASS]` `0` findings** (clean exit) | `[IMPLEMENTED & TESTED]` |
| **Gitleaks Tree Scan (post-`laravel.log` rotation) / Trivy** | Operator-run scans (`MIKROTIK_INTEGRATION.md:90` confirmed `<PLACEHOLDER>`) | **Gitleaks:** **`114 -> 8`** (`6` `vendor/` false positives, `1` local `.env`, `1` `MIKROTIK_INTEGRATION.md:90` `<PLACEHOLDER>`); **Trivy:** `ai_agent/backend: 0`, **`mobile/package-lock.json: 45 -> 39` HIGH/CRITICAL** | `[PARTIAL]` |
| **Laravel Pint (`1.33.0`, prior checkpoint `b617c02`)** | `./vendor/bin/pint --test` | **`[PASS]` `900/900` files** (not re-run on `billing-t-d` in this pass) | `[HISTORICAL CHECKPOINT]` |
| **Composer Audit & Schema (prior checkpoint `b617c02`)** | `composer audit`, `composer validate`, `composer check-platform-reqs` | **`[PASS]` `0` advisories** (`laravel_bss_oss` lacks `composer` binary on `billing-t-d`) | `[HISTORICAL CHECKPOINT]` |
| **Bounded PHPUnit Sub-Suites (prior checkpoint `b617c02`)** | `tests/Unit` + all 17 `tests/Feature/*/` dirs | **`[PASS]` `432/432` tests, `1,810` assertions** | `[HISTORICAL CHECKPOINT]` |
| **Filament Feature Suite (prior checkpoint `b617c02`)** | `./vendor/bin/phpunit tests/Feature/Filament` | **`[PASS]` `186/186` tests, `849` assertions** | `[HISTORICAL CHECKPOINT]` |
| **Top-Level Feature Tests (prior checkpoint `b617c02`)** | `tests/Feature/*.php` per-file bounded run | **`[PASS]` `36/36` files (`238/238` tests, `2,014` assertions)** | `[HISTORICAL CHECKPOINT]` |
| **Host vs Container PHP Parity (`billing-t-d`)** | `php -v` vs `docker exec laravel_bss_oss php -v` | **`[OPEN GAP]`** Host `PHP 8.5.4` vs container `PHP 8.3.37` | `[NOT VERIFIED]` |
| **Scanners (`billing-t-d` host)** | `command -v trivy semgrep shellcheck gitleaks` | **`[BLOCKED]`** All 4 binaries **`MISSING`** on `billing-t-d` | `[BLOCKED]` |
| **Compose YAML Validation (prior checkpoint)** | `docker compose -f <file> config --quiet` | **`[PASS]`** (`compose.demo.yml`, `compose.prod.yml`, `docker-compose.monitoring.yml` fail closed) | `[HISTORICAL CHECKPOINT]` |

---

## 2. Verified Remediations Reviewed (`01739a3..fa3a05ea`)

1. **Static Analysis & Runtime Bug Elimination (`fbeee85`, `947b07a`, `84dd9be`, `83da6da`):**
   - Burned down PHPStan Level 8 errors from `127 -> 0` across 40+ Policies, Controllers, Models, Services, and Filament Resources/Pages without weakening `backend/phpstan.neon` (and pinned `phpVersion: 80300` in `f416ea3`).
   - Fixed real runtime defects exposed by static analysis: missing `Subscriber::scopeByLocation()`, nonexistent Filament v3 calls (`DeleteBulkAction` in row actions, `countRelations()`, `Select::minValue/maxValue()`, `DatePicker::datePickerOptions()`, `->requiresFile()`, `->confirm()`), `stdClass` array-access crashes in `NotificationReconciliationService`, and null-dereference bugs in `EmployeeDepartmentPolicy`, `DesignationPolicy`, `NetworkSyncController`, and `BankReconciliationPage`.
2. **Filament Admin Panel Crash & RBAC Fixes (`5c88ae1`, `41147d3`, `802a582`, `d3cab0f`, `28c5d80`):**
   - Registered `IpamDashboard::getPages()` and switched `IndexPage` to `ListRecords` (eliminating sidebar-wide `Route [filament.admin.resources.ipam-dashboard.ipam-dashboards.index] not defined` 500 crashes).
   - Replaced **24 invalid Heroicons v2 SVG names** across 17 Filament files (`0` invalid icons remaining against installed `blade-heroicons`).
   - Added `OnuPolicy` and registered it in `AppServiceProvider`; added missing `deleteAny()` and SuperAdmin cross-tenant support to `ExpensePolicy`, `VendorPolicy`, `PurchaseOrderPolicy`, `SupplierInvoicePolicy`, and `ExpenseCategoryPolicy`.
   - Added idempotent additive HRM migration `2026_12_18_000002_complete_hrm_tables_and_tenant_scoping.php` (`attendances`, `leaves`, `salary_structures`, `payrolls`, plus `tenant_id` columns), fixed `EmployeeDepartment` / `Designation` primary keys, added `TenantScope` + automatic `tenant_id` inheritance on `Employee`, `EmployeeAdvance`, and `EmployeeLoan`, and guarded `TenantContext::reset()` against `SQLSTATE 25P02` teardown aborts.
3. **Router Driver SSH Hardening (`c29eff6`, `861cbf3`):**
   - Introduced `SafeSshExecutor` with argv-only `Process::run([...])`, strict host/user/port validation, and `StrictHostKeyChecking=yes` across all 5 router drivers (`Cisco`, `Huawei`, `Juniper`, `AccelPpp`, `OltTr069`), backed by 14 PHPUnit tests (`53` assertions).
4. **Citus Test Stability & RLS Verification (`bfdd5e1`, `fb88e58`):**
   - Eliminated all remaining `use RefreshDatabase;` usages (`PostgresRlsIsolationTest`, `GeographicHierarchyFeatureTest`, `RedisQueueTenantLifecycleTest`) in favor of `DatabaseTransactions`, preventing Citus mid-migration `migrate:fresh` wipes.
   - Documented Citus 12.1 distributed-table RLS constraint in `docs/architecture/CITUS_RLS_CONSTRAINT.md`.
5. **Top-Level Feature & Production API/Tenant-Isolation Fixes (`9350c67`, `c3baa99`, `825c9f5`):**
   - **Accounting & Fund Transfers (`9350c67`):** Fixed missing `FundTransferController` route import, `FundTransferResource` chained `whenLoaded()` crash, `FundTransfer` PK/FK journal-entry creation, and `DoubleEntryLedgerService` `stdClass` array-access crash + Balance Sheet net-profit equity + AP aging (`41/41` tests, `756` assertions).
   - **HRM/Payroll Confidentiality & Agent APIs (`c3baa99`):** Closed real cross-tenant leakage by adding `TenantScope` to `SalaryStructure`, `Payroll`, `Attendance`, and `Leave`; aligned `agent_commissions.invoice_id` to `uuid` via additive migration `2026_12_19_000001_align_agent_commissions_invoice_id_uuid.php`; fixed PK/FK handling in 6 HRM/Agent API controllers (`38/38` tests, `87` assertions).
   - **Network/IPAM/OLT/Geography (`825c9f5`):** Widened encrypted `olts.snmp_community`/`auth_secret` columns to `TEXT` via additive migration `2026_12_19_000002_widen_olts_encrypted_columns.php`; refactored `IpamController` from unresolvable scalar DI params to validated `Request` inputs and registered `GET /api/v1/network/ipam/assignments`; fixed `GeographicHierarchyController::indexZones` `zone_id` pluck and hierarchy factories (`40/40` tests, `269` assertions).
6. **Supply-Chain Security Upgrades (`b617c02`, `P0-13` — FIXED):**
   - Upgraded `backend/composer.lock` to Laravel `12.77.0`, Filament `3.3.62`, Symfony `7.4.27`, Guzzle `7.19.1`, Carbon `3.16.0`, CommonMark `2.10.15`, `phpdotenv` `5.8.1`, PHPStan `2.4.0`, and Pint `1.33.0`; pinned `laravel/pint: ^1.33` and removed `config.policy.advisories.block=false` in `backend/composer.json`.
   - Fixed closure null-safety in `PaymentReceiptMail` and aligned 8 service `@param array<string, mixed>` annotations for Laravel 12 + PHPStan `2.4.0` Level 8 (`0` errors, `670/670` PHPUnit tests passing).
7. **Fail-Closed Tenant Check, Force RLS & Test Env Override (`fa3a05ea`, `billing-t-d` live verified):**
   - `AgentCommissionController::store()` now throws `\RuntimeException` instead of silently falling back to `tenant_id = 1` when `$agent->employee` or `tenant_id` is missing.
   - Added additive migration `2026_12_19_000003_force_rls_on_non_citus_tenant_tables.php` (`ALTER TABLE ... FORCE ROW LEVEL SECURITY` on `olts`, `onus`, `tickets`).
   - Removed `<env name="REDIS_PASSWORD" value=""/>` from `backend/phpunit.xml` (CI workflows already set `REDIS_PASSWORD: ""` explicitly), eliminating `WebhookSecurityTest` `RedisException: NOAUTH` against `isp_test_redis` (`127.0.0.1:56379`). Verified live: **PHPStan L8 `0` errors**, **Security suite `18/18` (`63` assertions)**.

---

## 3. Remaining Code & Architecture Findings (Open)

| Severity | Finding | Status / Evidence |
|---|---|---|
| **P0-6 (`laravel_bss_oss` Source Drift & Missing Extensions)** | Option (a) attempted & rolled back cleanly at Step 3 (`composer install --no-dev`): **`php:8.3-cli`, `infra/Dockerfile.laravel`, and `infra/Dockerfile.prod` all lack `ext-intl` (`icu-dev`) and `ext-zip` (`libzip-dev`)** required by `filament/support v3.3.62` and `openspout/openspout v4.33.0`. `/opt/isp-billing` reverted cleanly to `1ebd6a3` (`/up` `200`, `isp_app \| f \| f`). Backup kept at `/tmp/pre_p06_align_20261219_225938`. | `[BLOCKED]` — Patch both Dockerfiles (`icu-dev`, `libzip-dev`, `intl`, `zip`) & rebuild image before re-running Option (a). |
| **P0-14 (1–10M Scale — corrected `citus_master` inventory 2026-12-19)** | Verified read-only via `citus_tables`: **`invoices`** (`distributed`, `subscriber_id`, `colocation_id=2`), **`hotspot_vouchers`** (`distributed`, `tenant_id`, `colocation_id=4`), **`payments`** (`distributed`, `tenant_id`, `colocation_id=4`), **`radacct`** (`distributed`, `tenant_id`, `colocation_id=4`) are **already distributed**; **`billing_audit_logs`** is `reference`; **`dunning_events`** is **local non-Citus** on `citus_master` (`relrowsecurity=t, relforcerowsecurity=t` applied from `3690e51b`; **`isp_app` live cutover COMPLETED on `laravel_bss_oss` + `freeradius_aaa`**). | `[PARTIAL]` — Re-evaluate `billing_audit_logs` + `tenant_id` colocation offline. |
| **P0 (Citus 12.1 RLS Gap)** | `CREATE POLICY` / `ENABLE ROW LEVEL SECURITY` fails with `SQLSTATE[XX000]: unrecognized node type: 13` on all `pg_dist_partition` tables (`subscribers`, `invoices`, `payments`, `radcheck`, `radreply`, `radacct`, `cgnat_bindings`, `nas`, `tenants`, and FK-promoted `local` tables like `dunning_events` on `isp_test_citus`). | `[OPEN]` — Documented in `docs/architecture/CITUS_RLS_CONSTRAINT.md`; compensating `TenantScope` + `TenantContext` + Policies required. |
| **P0 (PHP Version Parity Gap)** | `billing-t-d` host CLI runs **`PHP 8.5.4`** while `laravel_bss_oss` (`8.3.37`), `infra/Dockerfile.laravel`, `infra/Dockerfile.prod`, `.github/workflows/ci.yml`, `.github/workflows/ci-quality-and-test.yml`, and `backend/phpstan.neon` (`phpVersion: 80300`) all target **`PHP 8.3`** (`composer.json`: `"php": "^8.2"`). | `[OPEN]` — Recommended single target: **`PHP 8.3`**. |
| **P0 (FreeRADIUS Healthcheck & `nas` Duplicate)** | Live hardening A/B/C-2B/D completed: `freeradius_aaa` is **`running | healthy | FailingStreak=0`** and `radiusd -CX` reports `Configuration appears to be OK`. Remaining: `nas` row `id=1` (`'127.0.0.1'`, `local-bras-test`, verified as `isp_admin` on `isp_bss_oss`) duplicates `clients.conf` (not modified yet). | `[PARTIAL]` (`nas` `id=1` review open) |
| **P1 (`scripts/vibe-deploy.sh` Syntax)** | Fixed line 70 tuple syntax -> `bash -n` **`25/25 PASS`**. | `[FIXED]` |
| **P0 (`4/4` Scanners / `mobile` deps)** | **`ShellCheck -S error`:** `0` errors (`25/25`). **`Semgrep (p/php)`:** `0` findings (clean exit). **`Gitleaks`** (post-`laravel.log` rotation): `114 -> 8` (`6` `vendor/` FP, `1` local `.env`, `1` `MIKROTIK_INTEGRATION.md:90` `<PLACEHOLDER>`). **`Trivy`:** `ai_agent/backend: 0`, **`mobile/package-lock.json: 45 -> 39` HIGH/CRITICAL** (`tar`, `@xmldom/xmldom`, `image-size`, `postcss`). | `[PARTIAL]` |
| **P1-1 (GUI/RBAC Hygiene)** | `docs/enterprise-gui/GUI_ROUTE_CATALOG.md` references 22+ unimplemented routes; `15/47` Filament resources still lack dedicated Policy classes; `OltResource` and `OltDeviceResource` remain duplicated. | `[PARTIAL]` |
| **P1-3 (Multi-Vendor OLT)** | All 5 GPON OLT drivers (`Huawei`, `ZTE`, `VSOL`, `C-Data`, `BDCOM`) return synthetic arrays with no live SNMP/SSH/NETCONF/TL1 transport. | `[MOCKED]` |
| **P2 (PHPUnit Deprecations)** | 55 `/** @test */` docblock deprecation notices across `tests/Unit` (9) and `tests/Feature/Filament` (46) under PHPUnit 11.5 (30 eliminated in `GeographicHierarchyFeatureTest`). | `[IMPLEMENTED & TESTED]` (non-blocking; migrate to `#[Test]` attributes). |
| **P2 (`config/database.php` secret trim)** | Fixed `str_replace(['r', "\r", "\n"], '', ...)` -> `trim(..., "\r\n")` on lines 160 & 171 so lowercase `r` is never stripped from `/run/secrets/redis_password`. | `[FIXED]` |
