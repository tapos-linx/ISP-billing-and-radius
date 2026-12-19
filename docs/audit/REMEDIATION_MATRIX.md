# Enterprise Remediation Matrix — ISP Billing & RADIUS

**Generated (UTC):** 2026-12-19  
**Branch:** `feat/enterprise-gui-completion`  
**Historical Audit SHA:** `5baa672de68db51a7828facc41819a79b61fce72`  
**Current Audited Base SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Current Checkpoint SHA:** `420aa87a14ec7376fe1cb342064e7f167e75a56e` (`420aa87a`)  
**Release Verdict:** **NO-GO (BLOCKED)**

> Allowed status classifications: `[IMPLEMENTED & TESTED]`, `[PARTIAL]`, `[BLOCKED]`, `[NOT VERIFIED]`, `[NOT RUN]`.

---

## 1. Historical P0 Findings Reconciliation (`P0-1..P0-11`, Baseline `5baa672`)

| ID | Finding | Classification | Verified Evidence (`85e822c5`) |
|---|---|---|---|
| **P0-1** | PostgreSQL RLS tests failed (`SQLSTATE 25P02`) & non-super enforcement | **`[IMPLEMENTED & TESTED]`** (non-Citus & `dunning_events` on `citus_master`) / **`[BLOCKED]`** (Citus 12.1 distributed DDL) | `bfdd5e1`, `fa3a05ea`, `3690e51b`: `tests/Feature/Security` **`18/18` (`63` assertions)**, `PostgresRlsIsolationTest` **`7/7` (`42`)**, `DunningLifecycleAndWalledGardenTest` **`2/2` (`13`)**. `dunning_events` RLS is `relrowsecurity=t, relforcerowsecurity=t` on `citus_master` (fail-closed `tenant_rls`). `isp_app` (`f/f`) shadow & live cutover **PASS** on `laravel_bss_oss` + `freeradius_aaa` (`2f2eb3fe`, `85e822c5`). Citus 12.1 `pg_dist_partition` tables still throw `unrecognized node type: 13` (`docs/architecture/CITUS_RLS_CONSTRAINT.md`). |
| **P0-2** | FreeRADIUS PostgreSQL auth failure, runtime `apk add`, healthcheck & malformed `nas` row `id=3` | **`[IMPLEMENTED & TESTED]`** | `4ea0475f`, `d2af084b`, `2f2eb3fe`, `85e822c5`: rebuilt `isp-billing/freeradius:3.2.3-libpq` (`libpq.so.5` baked in, `pidof radiusd` healthcheck), `entrypoint.sh` guarded `apk add` + parameterized `DB_USERNAME`/`app_db_password.txt`, `sql.conf` synced into repo. `nas` `id=3` deleted after `/tmp/nas_backup.sql` (`Invalid address` gone). Live `freeradius_aaa` is **`running \| healthy`**, `login = "isp_app"`, `radiusd -CX`: `Configuration appears to be OK`. *(Minor open item: duplicate `nas` row `id=1` `local-bras-test` vs `clients.conf`.)* |
| **P0-3** | Redis password exposed in container CLI (`--requirepass`) | **`[IMPLEMENTED & TESTED]`** | `6ea8bfd`, `6cb09cc9`: `isp_test_redis` (`600 redis:redis /usr/local/etc/redis/redis.conf`) and `redis_cluster` (`600 root:root /tmp/redis-auth.conf` via compose override) both verified with **zero `--requirepass` in `ps`/`Config.Cmd`**. `WebhookSecurityTest` **`10/10` (`16`)**. `config/database.php` lines 160/171 `str_replace` trim quirk fixed (`6cb09cc9`). |
| **P0-4** | Redis `noeviction` not verified | **`[IMPLEMENTED & TESTED]`** | Live `CONFIG GET maxmemory-policy` returns **`noeviction`** on both `isp_test_redis` and `redis_cluster` (`running \| healthy`). |
| **P0-5** | PHP 8.5 host vs PHP 8.3 Docker mismatch | **`[PARTIAL]`** | `backend/phpstan.neon` pins `phpVersion: 80300`; `Dockerfile.laravel`, `Dockerfile.prod`, `ci.yml`, `ci-quality-and-test.yml`, and `laravel_bss_oss` (`8.3.37`) all target **`PHP 8.3`**. `billing-t-d` host CLI remains **`PHP 8.5.4`** (pending `php:8.3-cli` runner alignment). |
| **P0-6** | Docker application is older snapshot | **`[BLOCKED]`** | Attempted Option (a) rollback-safe cutover from `1ebd6a3` -> `e88db63f`: backup created (`/tmp/pre_p06_align_20261219_225938`), **aborted cleanly at Step 3 (`composer install --no-dev`)** because **`php:8.3-cli` AND `laravel_bss_oss` (`infra/Dockerfile.laravel` / `infra/Dockerfile.prod`) are missing `ext-intl` (`icu-dev`) and `ext-zip` (`libzip-dev`)** required by `filament/support v3.3.62` and `openspout/openspout v4.33.0`. Rolled back `/opt/isp-billing` cleanly to `1ebd6a3` (`/up` `200`, `isp_app \| f \| f`). Zero DB/vendor changes made. |
| **P0-7** | Demo/staging Compose missing `REPLICATION_PASSWORD` | **`[IMPLEMENTED & TESTED]`** | Verified read-only: `compose.demo.yml` (L25, L62), `compose.prod.yml` (L27, L64), and `infra/docker-compose.yml` (L93, L125) all enforce fail-closed `REPLICATION_PASSWORD: ${REPLICATION_PASSWORD:?FATAL_REPLICATION_PASSWORD_REQUIRED}` (zero hardcoded defaults). |
| **P0-8** | PHPStan Level 8 had 290 reported errors | **`[IMPLEMENTED & TESTED]`** | Live `billing-t-d` run: `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` -> **`[OK] No errors`** (zero rules weakened). |
| **P0-9** | Full Feature suite timed out | **`[IMPLEMENTED & TESTED]`** (prior checkpoint `b617c02`) / **`[NOT RUN]`** (full 670-test sweep at `85e822c5`) | `670/670` (`3,824` assertions) passed at `b617c02`. Subsequent targeted runs on `billing-t-d` passed: `Security` **`18/18`**, `WebhookSecurityTest` **`10/10`**, `PostgresRlsIsolationTest` **`7/7`**, `DunningLifecycleAndWalledGardenTest` **`2/2`**. Full sweep at `85e822c5` is `[NOT RUN]`. |
| **P0-10** | Independent ECC code/security reviews & scanners incomplete | **`[IMPLEMENTED & TESTED]`** (`4/4` scanners & Part 16 `docs/audit/` complete) | `ShellCheck -S error`: **`0` errors (`25/25`)**; `bash -n`: **`25/25 PASS`** (`d2af084b`); `Semgrep (p/php)`: **`0` findings** (clean exit); `Gitleaks` (post-`laravel.log` rotation): **`114 -> 8`** (`6` `vendor/` FP, `1` local `.env`, `1` `MIKROTIK_INTEGRATION.md:90` `<PLACEHOLDER>`); `Trivy`: `ai_agent/backend: 0`, `mobile/package-lock.json: 45 -> 39` HIGH/CRITICAL (`57ee0e54`). `RELEASE_READINESS.md` and `CHANGELOG.md` created. |
| **P0-11** | Previously exposed API credentials in git history | **`[BLOCKED]`** | `MIKROTIK_INTEGRATION.md` lines 28, 32 (`<RADIUS_SECRET>`) and 90 (`<PLACEHOLDER>`) sanitized (`3690e51b`, `a95e0eb5`). Historical commits `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433` still require manual provider-console credential rotation. |

---

## 2. Newly Discovered Findings (`P0-12..P0-14`, `P1-1..P1-3`)

| ID | Severity | Finding | Classification | Evidence / Commit (`85e822c5`) |
|---|---|---|---|---|
| **P0-12** | Critical (Security) | OS command injection & `StrictHostKeyChecking=no` across 5 SSH router drivers | **`[IMPLEMENTED & TESTED]`** | Resolved in `c29eff6` + `861cbf3` via `SafeSshExecutor` (`14/14`, `53` assertions). |
| **P0-13** | High / P0 (Supply Chain) | `composer audit` had **91 advisories across 18 packages** | **`[IMPLEMENTED & TESTED]`** | Resolved in `b617c02`: Laravel `12.77.0`, Filament `3.3.62`, Symfony `7.4.27`, `composer audit` = **`0` advisories**. *(Separate `mobile/package-lock.json` still has `39` HIGH/CRITICAL `Trivy` findings requiring Expo SDK 52+/53+ upgrade — **`[PARTIAL]` / `[BLOCKED]`**.)* |
| **P0-14** | Critical (1–10M Scale) | Citus sharding/reference-table review (corrected live `citus_master` inventory) | **`[PARTIAL]`** / **`[BLOCKED]`** | Read-only `citus_tables` verified `invoices` (`distributed`, `subscriber_id`), `hotspot_vouchers` (`distributed`, `tenant_id`), `payments` (`distributed`, `tenant_id`), and `radacct` (`distributed`, `tenant_id`) are **already distributed**; `billing_audit_logs` is `reference`; `dunning_events` is local non-Citus (`relrowsecurity=t, relforcerowsecurity=t`). Offline re-sharding/colocation window remains open. |
| **P1-1** | High (RBAC / GUI) | `GUI_ROUTE_CATALOG.md` lists 22+ non-existent resources; `15/47` actual resources lack dedicated Policies; `OltResource` & `OltDeviceResource` duplicated | **`[PARTIAL]`** | `IpamDashboard` + 24 Heroicons (`41147d3`), `OnuPolicy` (`802a582`), `deleteAny()` on 5 procurement policies (`d3cab0f`). |
| **P1-2** | High (CI / Style) | Pint parity & duplicate workflows (`ci.yml` vs `ci-quality-and-test.yml`) | **`[IMPLEMENTED & TESTED]`** (Pint `b617c02`) / **`[PARTIAL]`** (CI) | `pint --test` `900/900` at `b617c02`; duplicate workflow consolidation still open. |
| **P1-3** | High (Multi-Vendor) | All 5 GPON OLT drivers return synthetic arrays (no live SNMP/SSH/NETCONF/TL1 transport) | **`[BLOCKED]`** | Mocked implementations in `backend/app/Services/Olt/Drivers/*.php`. |
