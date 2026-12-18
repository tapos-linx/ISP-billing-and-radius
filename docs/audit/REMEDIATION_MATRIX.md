# Enterprise Remediation Matrix — ISP Billing & RADIUS

**Generated (UTC):** 2026-12-18  
**Branch:** `feat/enterprise-gui-completion`  
**Historical Audit SHA:** `5baa672de68db51a7828facc41819a79b61fce72`  
**Current Audited Base SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Current Local Checkpoint SHA:** `84dd9be67c4c517c066f196ea928cb8a42ebc216` (+ Wave 3B commit)  
**Release Verdict:** **NO-GO (BLOCKED)**

---

## 1. Historical P0 Findings Reconciliation (Part 9, Baseline `5baa672`)

| ID | Historical Finding (`5baa672`) | Current Status | Classification | Verified Evidence |
|---|---|---|---|---|
| **P0-1** | PostgreSQL RLS tests fail with `SQLSTATE 25P02` | **OPEN** | `[PARTIAL]` / `[BLOCKED]` | `tests/Feature/Security/PostgresRlsIsolationTest.php` fails (`4 failed, 14 passed` in `tests/Feature/Security`). Root causes: (1) Citus 12.1 rejects `CREATE POLICY` on distributed tables (`unrecognized node type: 13`), leaving 7 distributed tables without DB-engine RLS; (2) `olts` has `ENABLE ROW LEVEL SECURITY` (`2026_12_18_000001_enable_rls_on_non_citus_tenant_tables.php`) without an active `CREATE POLICY`, returning `0` rows for Tenant A; (3) `RefreshDatabase` aborts mid-migration on Citus, leaving 14 migrations pending. Only `3/165` public tables have `rowsecurity=true`. |
| **P0-2** | FreeRADIUS PostgreSQL authentication failure for `isp_admin` & Alpine 3.13 runtime `apk add` | **OPEN** | `[PARTIAL]` / `[NOT VERIFIED]` | `infra/freeradius/Dockerfile` pins `freeradius/freeradius-server:3.2.3-alpine` and bakes `libpq` at build time. However, `compose.demo.yml` (lines 189, 210, 243, 264) still pulls raw image + runs runtime `apk add --no-cache libpq`, `compose.prod.yml:188` pulls raw image, and `infra/monitoring/docker-compose.monitoring.yml:132` retains `adminsecret` fallback. Live Ubuntu `freeradius_aaa` container & `nas` duplicate row: `[NOT VERIFIED]`. |
| **P0-3** | Redis password exposed in container command (`--requirepass`) | **FIXED IN REPO / RUNTIME OPEN** | `[IMPLEMENTED & TESTED]` (repo) / `[NOT VERIFIED]` (server) | `infra/docker-compose.yml`, `compose.demo.yml`, and `compose.prod.yml` write `requirepass` to `umask 077` `/tmp/redis-auth.conf` (`0` CLI `--requirepass` hits via `scripts/security/01_secret_scan.sh`). Credential rotation & container redeploy on user's Ubuntu server require **Category B approval** (`[NOT VERIFIED]`). |
| **P0-4** | Redis `noeviction` not verified | **FIXED IN REPO / RUNTIME OPEN** | `[IMPLEMENTED & TESTED]` (repo) / `[NOT VERIFIED]` (server) | All three compose files configure `maxmemory-policy noeviction`. Live `redis_cluster` runtime inspection & memory-exhaustion testing on Ubuntu server: `[NOT VERIFIED]`. |
| **P0-5** | PHP 8.5 host vs PHP 8.3 Docker mismatch | **PARTIAL / REMOTE OPEN** | `[IMPLEMENTED & TESTED]` (VM) / `[NOT VERIFIED]` (server) | Cloud VM runs PHP `8.3.6` with `composer check-platform-reqs` passing; `backend/phpstan.neon` does not yet pin `phpVersion: 80300`. User's Ubuntu dev server host PHP `8.5.4` vs container `8.3.37`: `[NOT VERIFIED]`. |
| **P0-6** | Docker application is older snapshot | **OPEN** | `[NOT VERIFIED]` | Requires rebuilding `laravel_bss_oss` on user's Ubuntu server from verified SHA (**Category B approval**). |
| **P0-7** | Demo Compose missing `REPLICATION_PASSWORD` | **PARTIAL** | `[PARTIAL]` | `docker compose -f compose.demo.yml config --quiet` (and `docker-compose.yml`, `compose.prod.yml`, `infra/docker-compose.yml`) fail closed with `FATAL_REPLICATION_PASSWORD_REQUIRED` when `REPLICATION_PASSWORD` is unset. Isolated demo `.env` provisioning runbook still needed. |
| **P0-8** | PHPStan Level 8 had 290 reported errors | **FIXED (LOCAL)** | `[IMPLEMENTED & TESTED]` | Burned down from `290` historically -> `127` (`2461378`) -> `123` (`5c88ae1`/`861cbf3`) -> `83` (Wave 1 `fbeee85`) -> `38` (Wave 2 `947b07a`) -> `23` (Wave 3A `84dd9be`) -> **`0` errors** (Wave 3B, 11 Filament files). Verified via `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` (`[OK] No errors`) with `backend/phpstan.neon` untouched and zero weakened rules. |
| **P0-9** | Full Feature suite timed out | **OPEN (DIAGNOSED)** | `[PARTIAL]` | Bounded suite runner passes `16/18` sub-suites. `tests/Feature/Security` fails (`4 failed` in `PostgresRlsIsolationTest`). `tests/Feature/Filament` timed out at `180s`; per-file breakdown after clean migration shows **9/21 PASS** (after `5c88ae1` fixed `AgentResourceTest` & `AgentCommissionResourceTest`), **10/21 FAIL/ERROR**, and **2/21 TIMEOUT >45s** (`EmployeeAdvanceResourceTest`, `EmployeeLoanResourceTest` due to `RefreshDatabase` on Citus). |
| **P0-10** | Independent ECC code/security reviews incomplete | **OPEN** | `[NOT VERIFIED]` | `docs/audit/FINAL_CODE_REVIEW.md` and `docs/audit/FINAL_SECURITY_AUDIT.md` do not exist yet; `gitleaks`, `trivy`, `semgrep` are not installed; `shellcheck` installed and active. |
| **P0-11** | Previously exposed API credentials | **OPEN** | `[BLOCKED]` | `scripts/security/01_secret_scan.sh` shows `0` hits for Google/NVIDIA/GitHub/PrivateKey patterns in current tracked tree and `0` tracked `.env`/key files. Actual external credential rotation requires **Category B approval** and operator execution. |

---

## 2. Newly Discovered Findings (Independent Antigravity Audit, `2026-12-18`)

| ID | Severity | Finding | Current Status | Classification | Evidence / Commit |
|---|---|---|---|---|---|
| **P0-12** | Critical (Security) | OS command injection & `StrictHostKeyChecking=no` across 5 SSH router drivers (`Cisco`, `Huawei`, `Juniper`, `AccelPpp`, `OltTr069`) + `accel-cmd` shell interpolation | **FIXED (LOCAL)** | `[IMPLEMENTED & TESTED]` | Resolved in `c29eff6` + `861cbf3` via `SafeSshExecutor` (argv-only `Process::run([...])`, strict host/user/port validation, `StrictHostKeyChecking=yes`). Verified by `SafeSshExecutorTest` + `tests/Feature/Network` (`14/14`, `53` assertions), Pint `7/7`, PHPStan L8 `0` errors. |
| **P0-13** | High / P0 (Supply Chain) | `composer audit` reports **91 advisories across 18 packages** (`filament/*`, `laravel/framework`, `guzzlehttp/guzzle`, `symfony/*`, `vlucas/phpdotenv`); `composer validate` warns on `laravel/pint: "*"` | **OPEN** | `[IMPLEMENTED UNTESTED]` / `[BLOCKED]` | Verified via `composer audit --format=json` & `composer validate`. Lockfile upgrades require compatibility verification and **Category B approval**. |
| **P0-14** | Critical (1–10M Scale) | Citus reference-table bloat (`billing_audit_logs`, `dunning_events`, `hotspot_vouchers` have `partmethod='n'`) and single-tenant hot-shard skew (`invoices`/`payments` distributed by `tenant_id` instead of `subscriber_id`) | **OPEN** | `[PARTIAL]` / `[BLOCKED]` | Verified via live `SELECT logicalrelid::text, partmethod, colocationid FROM pg_dist_partition`. Offline migration runbook required (**Category B approval** before persistent DB changes). |
| **P1-1** | High (RBAC / GUI) | `docs/enterprise-gui/GUI_ROUTE_CATALOG.md` lists 22+ non-existent Filament resources; `16/47` actual resources lack dedicated Policy classes; `OltResource` & `OltDeviceResource` are duplicated | **OPEN** | `[PARTIAL]` | Verified via direct scan of `backend/app/Filament/Resources/` and `backend/app/Policies/`. |
| **P1-2** | High (CI / Style) | Laravel Pint fails on 25+ files on `feat/enterprise-gui-completion`; duplicate workflows `ci.yml` and `ci-quality-and-test.yml` both exist | **OPEN** | `[PARTIAL]` | Verified via `./vendor/bin/pint --test` and `.github/workflows/` listing. |
| **P1-3** | High (Multi-Vendor) | All 5 GPON OLT drivers (`Huawei`, `ZTE`, `VSOL`, `C-Data`, `BDCOM`) return hardcoded synthetic arrays with zero SNMP/SSH/NETCONF/TL1 transport | **OPEN** | `[MOCKED]` | Verified in `backend/app/Services/Olt/Drivers/*.php`. |
