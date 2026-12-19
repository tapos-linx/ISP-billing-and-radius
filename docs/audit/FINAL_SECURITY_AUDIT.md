# Final Security Audit — ISP Billing & FreeRADIUS (`feat/enterprise-gui-completion`)

**Audit Date (UTC):** 2026-12-19  
**Branch:** `feat/enterprise-gui-completion`  
**Audited Base SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Audited Checkpoint SHA:** `f416ea3db1333464001a1d9b225518b33496f64b` (+ this commit)  
**Release Security Verdict:** **NO-GO (BLOCKED)** — High-impact local security defects (`P0-12` SSH injection, `P0-1` non-Citus RLS tests, compose FreeRADIUS/monitoring hardening) are fixed and verified, but **P0-13 (`91` Composer advisories)**, **P0-11 (historical key rotation)**, **Citus 12.1 distributed-table RLS constraint**, **missing `trivy`/`semgrep` scans**, and **live Ubuntu server runtime checks** remain open.

---

## 1. Security Tooling & Scanner Matrix

| Tool | Scope | Result | Classification |
|---|---|---|---|
| **Gitleaks (`8.16.0`) — Tracked Working Tree** | `gitleaks detect --source . --no-git --redact` | **0 leaks in tracked files** (3 redacted hits strictly in gitignored `backend/.env` & `backend/storage/logs/laravel.log`) | `[IMPLEMENTED & TESTED]` |
| **Gitleaks (`8.16.0`) — Antigravity Commits** | `gitleaks detect --log-opts="2461378..HEAD" --redact` | **`0` leaks across 15 commits** (`RC=0`) | `[IMPLEMENTED & TESTED]` |
| **Gitleaks (`8.16.0`) — Full Git History** | `gitleaks detect --redact` (245 commits) | **`9` historical findings** across 4 older commits (`ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433`) — corroborates `P0-11` | `[BLOCKED]` (Category B rotation) |
| **Deterministic Secret Scan** | `scripts/security/01_secret_scan.sh` | **`[PASS]` `0` hits** in tracked working tree | `[IMPLEMENTED & TESTED]` |
| **Composer Audit** | `composer audit --format=json` | **`[FAIL]` `91` advisories across `18` packages** (`filament/*`, `laravel/framework`, `symfony/*`, `guzzlehttp/guzzle`, `vlucas/phpdotenv`) | `[BLOCKED]` (Category B lockfile upgrade) |
| **ShellCheck** | `scripts/audit/antigravity_*.sh` | **`[PASS]` `0` warnings** | `[IMPLEMENTED & TESTED]` |
| **Trivy** | Container/IaC/FS vulnerability scan | **`[BLOCKED]`** — `trivy` binary not installed in VM | `[NOT VERIFIED]` |
| **Semgrep** | SAST ruleset scan | **`[BLOCKED]`** — `semgrep` binary not installed in VM | `[NOT VERIFIED]` |

---

## 2. Security Controls Verified & Hardened Locally

### 2.1 OS Command Injection & SSH MITM Elimination (`P0-12` — **FIXED**)
- **Commits:** `c29eff6`, `861cbf3`
- **Fix:** Replaced shell-interpolated `sshpass`/`ssh`/`accel-cmd` strings and `StrictHostKeyChecking=no` across `CiscoRouterDriver`, `HuaweiRouterDriver`, `JuniperRouterDriver`, `AccelPppRouterDriver`, and `OltTr069Driver` with `SafeSshExecutor` (argv-only `Process::run([...])`, strict host/user/port validation, `StrictHostKeyChecking=yes`).
- **Verification:** `SafeSshExecutorTest` + `tests/Feature/Network` (`14/14` tests, `53` assertions); `0` remaining `StrictHostKeyChecking=no` occurrences.

### 2.2 Multi-Tenant Isolation & PostgreSQL RLS (`P0-1` — **PARTIAL / CITUS CONSTRAINT DOCUMENTED**)
- **Commit:** `bfdd5e1` + `docs/architecture/CITUS_RLS_CONSTRAINT.md`
- **Verified Engine-Level RLS:** PostgreSQL `tenant_rls` policies are active (`relrowsecurity = true`) and proven under a `NOSUPERUSER NOBYPASSRLS` role (`rls_probe`) on `tickets`, `olts`, and `onus` (`tests/Feature/Security`: **18/18 tests, 63 assertions**).
- **Documented Engine Limitation:** Citus 12.1 rejects `CREATE POLICY` on distributed/reference tables (`unrecognized node type: 13`) in `pg_dist_partition` (`subscribers`, `invoices`, `payments`, `radcheck`, `radreply`, `radacct`, `cgnat_bindings`, `nas`, `tenants`). Compensating `TenantScope` + `TenantContext` isolation is verified on `Subscriber` and `Invoice`, and additionally enforced on `Employee`, `EmployeeAdvance`, and `EmployeeLoan` (`28c5d80`).

### 2.3 RBAC & Authorization Hardening
- **Commits:** `5c88ae1`, `802a582`, `d3cab0f`, `28c5d80`
- Added `OnuPolicy` (SuperAdmin management, same-tenant TenantAdmin read-only).
- Added missing `deleteAny()` and SuperAdmin scope on `ExpensePolicy`, `VendorPolicy`, `PurchaseOrderPolicy`, `SupplierInvoicePolicy`, and `ExpenseCategoryPolicy`.
- Fixed cross-tenant HR Manager / Agent / Loan / Advance isolation tests (`21/21` Filament suites green, `186/186` tests).

### 2.4 Container & Secret Configuration Hygiene (`P0-2`, `P0-3`, `P0-4` repo-side)
- **Commit:** `f416ea3`
- Removed runtime `apk add --no-cache libpq` and raw upstream FreeRADIUS image references from `compose.demo.yml` and `compose.prod.yml` in favor of baked `./infra/freeradius/Dockerfile`.
- Replaced weak `${RADIUS_STATUS_SECRET:-adminsecret}` fallback in `infra/monitoring/docker-compose.monitoring.yml` with fail-closed `${RADIUS_STATUS_SECRET:?FATAL_RADIUS_STATUS_SECRET_REQUIRED}`.
- Redis compose configs (`infra/docker-compose.yml`, `compose.demo.yml`, `compose.prod.yml`) write `requirepass` to `umask 077` `/tmp/redis-auth.conf` (`0` CLI `--requirepass` occurrences) and set `maxmemory-policy noeviction`.

---

## 3. Open Security Blockers Requiring Operator / Category B Action

1. **P0-13 (`composer audit`):** Upgrade `backend/composer.lock` to remediate **91 advisories across 18 packages** (requires Category B approval + regression run).
2. **P0-11 (Historical Git Secret Rotation):** Rotate all external credentials ever committed in historical SHAs (`ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433`) — never rely solely on removal from `HEAD`.
3. **Remote Ubuntu Server Runtime (`[NOT VERIFIED]`):** Rebuild/redeploy `freeradius_aaa`, `redis_cluster`, and `laravel_bss_oss` from verified commits, remove duplicate `local-bras-test` row in `nas`, sync server `.env` secrets, and verify `isp_admin` non-superuser `NOBYPASSRLS` in live test/prod DBs.
4. **External SAST & Container Scanning:** Run `trivy` (image + filesystem + config) and `semgrep` in CI or on the Ubuntu host before any release sign-off.
