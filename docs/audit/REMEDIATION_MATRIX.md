# Enterprise Remediation Matrix — ISP Billing & RADIUS

**Generated (UTC):** 2026-12-19  
**Branch:** `feat/enterprise-gui-completion`  
**Historical Audit SHA:** `5baa672de68db51a7828facc41819a79b61fce72`  
**Current Audited Base SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Current Local Checkpoint SHA:** `f416ea3db1333464001a1d9b225518b33496f64b` (+ audit docs commit)  
**Release Verdict:** **NO-GO (BLOCKED)**

---

## 1. Historical P0 Findings Reconciliation (Part 9, Baseline `5baa672`)

| ID | Historical Finding (`5baa672`) | Current Status | Classification | Verified Evidence |
|---|---|---|---|---|
| **P0-1** | PostgreSQL RLS tests fail with `SQLSTATE 25P02` | **LOCAL GREEN / CITUS CONSTRAINT DOCUMENTED** | `[IMPLEMENTED & TESTED]` (non-Citus) / `[BLOCKED]` (Citus 12.1 DDL) | `bfdd5e1`: `tests/Feature/Security` passes **`18/18` (`63` assertions)**. Non-Citus `tickets`, `olts`, `onus` proven isolated under `NOSUPERUSER NOBYPASSRLS` (`rls_probe`) via real `pg_policies`. Citus 12.1 distributed-table `CREATE POLICY` limitation (`unrecognized node type: 13`) documented in `docs/architecture/CITUS_RLS_CONSTRAINT.md` with compensating `TenantScope` verification. |
| **P0-2** | FreeRADIUS PostgreSQL auth failure & Alpine runtime `apk add` | **FIXED IN REPO / RUNTIME OPEN** | `[IMPLEMENTED & TESTED]` (repo) / `[NOT VERIFIED]` (server) | `f416ea3`: `compose.demo.yml` and `compose.prod.yml` now build from `./infra/freeradius/Dockerfile` with `0` runtime `apk add libpq`, and `docker-compose.monitoring.yml` fails closed on `RADIUS_STATUS_SECRET` (removed `adminsecret` fallback). Live Ubuntu `freeradius_aaa` redeploy & `nas` duplicate row cleanup: `[NOT VERIFIED]` (Category B). |
| **P0-3** | Redis password exposed in container command (`--requirepass`) | **FIXED IN REPO / RUNTIME OPEN** | `[IMPLEMENTED & TESTED]` (repo) / `[NOT VERIFIED]` (server) | `infra/docker-compose.yml`, `compose.demo.yml`, `compose.prod.yml` write `requirepass` to `umask 077` `/tmp/redis-auth.conf` (`0` CLI `--requirepass` hits). Ubuntu server redeploy & rotation: `[NOT VERIFIED]` (Category B). |
| **P0-4** | Redis `noeviction` not verified | **FIXED IN REPO / RUNTIME OPEN** | `[IMPLEMENTED & TESTED]` (repo) / `[NOT VERIFIED]` (server) | All 3 compose files configure `maxmemory-policy noeviction`. Live `redis_cluster` runtime check on Ubuntu server: `[NOT VERIFIED]`. |
| **P0-5** | PHP 8.5 host vs PHP 8.3 Docker mismatch | **FIXED IN REPO / REMOTE OPEN** | `[IMPLEMENTED & TESTED]` (VM/config) / `[NOT VERIFIED]` (server) | `f416ea3`: `backend/phpstan.neon` now pins `phpVersion: 80300`; cloud VM runs PHP `8.3.6` with `composer check-platform-reqs` passing. Ubuntu dev server host PHP `8.5.4` alignment: `[NOT VERIFIED]`. |
| **P0-6** | Docker application is older snapshot | **OPEN** | `[NOT VERIFIED]` | Requires rebuilding `laravel_bss_oss` on user's Ubuntu server from verified SHA (**Category B approval**). |
| **P0-7** | Demo Compose missing `REPLICATION_PASSWORD` | **PARTIAL** | `[PARTIAL]` | Compose files fail closed (`FATAL_REPLICATION_PASSWORD_REQUIRED`); validated with `docker compose config --quiet`. Isolated demo `.env` operator runbook remains open. |
| **P0-8** | PHPStan Level 8 had 290 reported errors | **FIXED (LOCAL)** | `[IMPLEMENTED & TESTED]` | Burned down `290` -> `127` (`2461378`) -> `123` -> `83` (`fbeee85`) -> `38` (`947b07a`) -> `23` (`84dd9be`) -> **`0` errors** (`83da6da`, maintained through `f416ea3` with `phpVersion: 80300` and zero weakened rules). |
| **P0-9** | Full Feature suite timed out | **BOUNDED 18/18 GREEN / 8 TOP-LEVEL OPEN** | `[IMPLEMENTED & TESTED]` (18/18 sub-suites) / `[PARTIAL]` (top-level) | All **`18/18` bounded suites** (`tests/Unit` + 17 `tests/Feature/*/` dirs) pass: **`432/432` tests, `1,810` assertions** including **`21/21` Filament suites (`186/186` in `29.15s`)** and **`Security` (`18/18`)**. Eliminated all remaining `RefreshDatabase` calls (`GeographicHierarchyFeatureTest`, `RedisQueueTenantLifecycleTest`), jumping top-level `tests/Feature/*.php` to **`28/36` PASS, `0` timeouts** (`8/36` pre-existing failures documented in `FINAL_CODE_REVIEW.md`). |
| **P0-10** | Independent ECC code/security reviews incomplete | **PARTIAL (DOCS WRITTEN / TRIVY+SEMGREP BLOCKED)** | `[PARTIAL]` / `[BLOCKED]` | `docs/audit/FINAL_CODE_REVIEW.md` and `docs/audit/FINAL_SECURITY_AUDIT.md` authored with verified `shellcheck` (`0` warnings) and `gitleaks 8.16.0` (`0` leaks on `2461378..HEAD`). `trivy` and `semgrep` remain `[BLOCKED]` (not installed in VM). |
| **P0-11** | Previously exposed API credentials | **OPEN (HISTORY CONFIRMED)** | `[BLOCKED]` | `gitleaks` verified `0` leaks in tracked `HEAD` and `2461378..HEAD`, and corroborated `9` historical leaks in 4 older commits (`ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433`). External credential rotation requires **Category B approval**. |

---

## 2. Newly Discovered Findings (Independent Antigravity Audit, `2026-12-18..19`)

| ID | Severity | Finding | Current Status | Classification | Evidence / Commit |
|---|---|---|---|---|---|
| **P0-12** | Critical (Security) | OS command injection & `StrictHostKeyChecking=no` across 5 SSH router drivers (`Cisco`, `Huawei`, `Juniper`, `AccelPpp`, `OltTr069`) + `accel-cmd` shell interpolation | **FIXED (LOCAL)** | `[IMPLEMENTED & TESTED]` | Resolved in `c29eff6` + `861cbf3` via `SafeSshExecutor`. Verified by `SafeSshExecutorTest` + `tests/Feature/Network` (`14/14`, `53` assertions), Pint `7/7`, PHPStan L8 `0` errors. |
| **P0-13** | High / P0 (Supply Chain) | `composer audit` reports **91 advisories across 18 packages** (`filament/*`, `laravel/framework`, `guzzlehttp/guzzle`, `symfony/*`, `vlucas/phpdotenv`); `composer validate` warns on `laravel/pint: "*"` | **OPEN** | `[BLOCKED]` | Verified via `composer audit --format=json`. Lockfile upgrades require **Category B approval**. |
| **P0-14** | Critical (1–10M Scale) | Citus reference-table bloat (`billing_audit_logs`, `dunning_events`, `hotspot_vouchers` have `partmethod='n'`) and single-tenant hot-shard skew (`invoices`/`payments` distributed by `tenant_id` instead of `subscriber_id`) | **OPEN** | `[PARTIAL]` / `[BLOCKED]` | Verified via live `pg_dist_partition`. Offline migration runbook & **Category B approval** required. |
| **P1-1** | High (RBAC / GUI) | `docs/enterprise-gui/GUI_ROUTE_CATALOG.md` lists 22+ non-existent Filament resources; `15/47` actual resources still lack dedicated Policy classes (added `OnuPolicy` in `802a582`); `OltResource` & `OltDeviceResource` duplicated | **OPEN (IMPROVED)** | `[PARTIAL]` | Fixed `IpamDashboard` missing route + 24 invalid Heroicons (`41147d3`), added `OnuPolicy` (`802a582`), added `deleteAny()` to 5 procurement policies (`d3cab0f`). |
| **P1-2** | High (CI / Style) | Laravel Pint failed on 25+ files on `feat/enterprise-gui-completion`; duplicate workflows `ci.yml` and `ci-quality-and-test.yml` exist | **PINT FIXED / CI WORKFLOW OPEN** | `[IMPLEMENTED & TESTED]` (Pint) / `[PARTIAL]` (CI) | `f416ea3`: Global `./vendor/bin/pint --test` passes **`898/898` files**. |
| **P1-3** | High (Multi-Vendor) | All 5 GPON OLT drivers (`Huawei`, `ZTE`, `VSOL`, `C-Data`, `BDCOM`) return hardcoded synthetic arrays with zero SNMP/SSH/NETCONF/TL1 transport | **OPEN** | `[MOCKED]` | Verified in `backend/app/Services/Olt/Drivers/*.php`. |
