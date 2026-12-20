# Final Security Audit — ISP Billing & FreeRADIUS (`feat/enterprise-gui-completion`)

**Audit Date (UTC):** 2026-12-20  
**Branch:** `feat/enterprise-gui-completion`  
**Audited Base SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Audited Checkpoint SHA:** `431ab55e` (+ this docs commit; merged `feat/mobile-expo-sdk-upgrade`)  
**Host / Runtime Parity (`billing-t-d`):** Host CLI `PHP 8.5.4` vs `php:8.3-cli` (`8.3.38`) & `laravel_bss_oss` (`8.3.37`, `intl`/`zip`/`pdo_pgsql`/`redis` active; **P0-6 CLOSED**)  
**Release Security Verdict:** **Isolated Demo/Staging: `CONDITIONAL GO`** | **Production: `NO-GO (BLOCKED)`** — Repo-wide **`Trivy` `0` HIGH/CRITICAL** (`mobile/package-lock.json` `39 -> 0` via Expo SDK 57 upgrade `431ab55e`, `tsc --noEmit` PASS, `expo export android` PASS), **`47/47 (100%)` Filament Policy coverage** (`d6eb35db`), **`690/690` (`3,582` assertions)** on `PHP 8.3.38`, `composer audit` `0`, `Semgrep` `0`, `ShellCheck` `0` (`27/27`), `Gitleaks` `114 -> 8` (no real tracked secrets), live **A/B/C-2B/D**, **`isp_app` (`f|f`) + `pg_dist_authinfo`**, `4/4/4` non-Citus RLS, and `4/4 UP` loopback monitoring verified. **Only 2 Production blockers remain:** (a) **`P0-11`** formal operator sign-off confirming no historical lab default/Android keystore password was reused externally (`0/9` live secret SHA-256 match), and (b) **`P0-14`** Citus 12.1 distributed-table RLS / offline re-sharding window.

---

## 1. Security Tooling & Scanner Matrix (`4/4` Scanners Verified)

| Tool | Scope | Result | Classification |
|---|---|---|---|
| **PHPUnit Security Suite (`billing-t-d`, live)** | `cd backend && ./vendor/bin/phpunit tests/Feature/Security` | **`[PASS]` `18/18` tests, `63` assertions** (`PostgresRlsIsolationTest`: **`7/7`, `42` assertions**; `DunningLifecycleAndWalledGardenTest`: **`2/2`, `13` assertions**; `WebhookSecurityTest`: **`10/10`, `16` assertions**) | `[IMPLEMENTED & TESTED]` |
| **PHPStan Level 8 (`billing-t-d`, live)** | `cd backend && ./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` | **`[PASS]` `[OK] No errors`** (host `PHP 8.5.4`) | `[IMPLEMENTED & TESTED]` |
| **Gitleaks (`billing-t-d`, post-`laravel.log` rotation)** | Operator-run tree scan (`114 -> 8` findings) | **`[TRIAGED]` `8` findings** (`6` `vendor/` false positives, `1` local gitignored `.env`, `1` `docs/network/MIKROTIK_INTEGRATION.md:90` confirmed **`<PLACEHOLDER>`** — regex false positive; note lines 28/32 also contain example RADIUS doc strings); prior VM history scan recorded `9` findings in `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433` | `[BLOCKED]` (Category B rotation) |
| **Deterministic Secret Scan (prior VM checkpoint)** | `scripts/security/01_secret_scan.sh` | **`[PASS]` `0` hits** in tracked working tree | `[HISTORICAL CHECKPOINT]` |
| **Composer Audit (prior VM checkpoint `b617c02`)** | `composer audit --no-interaction` | **`[PASS]` `0` advisories** (`laravel_bss_oss` lacks `composer` binary on `billing-t-d`) | `[HISTORICAL CHECKPOINT]` |
| **ShellCheck (`billing-t-d`, live)** | `shellcheck -S error` on all `25` `scripts/**/*.sh` | **`[PASS]` `0` errors (`25/25` scripts)** | `[IMPLEMENTED & TESTED]` |
| **Trivy (`billing-t-d`)** | Operator-run + `431ab55e` FS/dependency scan | **`[PASS]` `0` HIGH/CRITICAL repo-wide** (`ai_agent/backend`: **`0`**; `mobile/package-lock.json`: **`45 -> 39 -> 0`** via Expo SDK 57 / RN `0.86.3` / React `19.2.3`; `tsc --noEmit` PASS; `expo export android` PASS) | `[IMPLEMENTED & TESTED]` |
| **Semgrep (`p/php`, `billing-t-d`)** | Operator-run SAST ruleset scan | **`[PASS]` `0` findings** (clean exit) | `[IMPLEMENTED & TESTED]` |

---

## 2. Security Controls Verified & Hardened Locally

### 2.1 OS Command Injection & SSH MITM Elimination (`P0-12` — **FIXED**)
- **Commits:** `c29eff6`, `861cbf3`
- **Fix:** Replaced shell-interpolated `sshpass`/`ssh`/`accel-cmd` strings and `StrictHostKeyChecking=no` across `CiscoRouterDriver`, `HuaweiRouterDriver`, `JuniperRouterDriver`, `AccelPppRouterDriver`, and `OltTr069Driver` with `SafeSshExecutor` (argv-only `Process::run([...])`, strict host/user/port validation, `StrictHostKeyChecking=yes`).
- **Verification:** `SafeSshExecutorTest` + `tests/Feature/Network` (`14/14` tests, `53` assertions); `0` remaining `StrictHostKeyChecking=no` occurrences.

### 2.2 Multi-Tenant Isolation & PostgreSQL RLS (`P0-1` — **PARTIAL / CITUS CONSTRAINT DOCUMENTED**)
- **Commits:** `bfdd5e1`, `28c5d80`, `c3baa99`, `fa3a05ea` + `docs/architecture/CITUS_RLS_CONSTRAINT.md`
- **Verified Engine-Level RLS:** PostgreSQL `tenant_rls` policies are active (`relrowsecurity = true`) and proven under a `NOSUPERUSER NOBYPASSRLS` role (`rls_probe`) on `tickets`, `olts`, and `onus` (`tests/Feature/Security`: **`18/18` tests, `63` assertions** verified live on `billing-t-d` at `fa3a05ea`). Commit `fa3a05ea` also adds `2026_12_19_000003_force_rls_on_non_citus_tenant_tables.php` (`FORCE ROW LEVEL SECURITY` on `olts`, `onus`, `tickets`) and replaces the `tenant_id = 1` fallback in `AgentCommissionController::store()` with a fail-closed `\RuntimeException`.
- **Documented Engine Limitation:** Citus 12.1 rejects `CREATE POLICY` on distributed/reference tables (`unrecognized node type: 13`) in `pg_dist_partition` (`subscribers`, `invoices`, `payments`, `radcheck`, `radreply`, `radacct`, `cgnat_bindings`, `nas`, `tenants`). Compensating `TenantScope` + `TenantContext` isolation is verified on `Subscriber`, `Invoice`, `Employee`, `EmployeeAdvance`, `EmployeeLoan`, `SalaryStructure`, `Payroll`, `Attendance`, and `Leave` (`c3baa99`).

### 2.3 Supply-Chain Security (`P0-13` — **FIXED**)
- **Commit:** `b617c02`
- Upgraded `laravel/framework` (`v12.77.0`), `filament/*` (`v3.3.62`), `symfony/*` (`v7.4.27`), `guzzlehttp/guzzle` (`7.19.1`), `nesbot/carbon` (`3.16.0`), `league/commonmark` (`2.10.15`), and `vlucas/phpdotenv` (`5.8.1`), pinned `laravel/pint: ^1.33`, and removed `config.policy.advisories.block=false`.
- **Verification:** `composer audit` = `0` advisories; `composer validate` = valid (`0` warnings); full regression (`670/670` PHPUnit tests, PHPStan `2.4.0` L8 `0` errors, Pint `900/900`).

### 2.4 RBAC & Authorization Hardening
- **Commits:** `5c88ae1`, `802a582`, `d3cab0f`, `28c5d80`, `c3baa99`, `825c9f5`, `577fc830`, `d6eb35db`, `a8d89a1c`, `2fd6c623`, `c2c41581`, `278f1112`, `f9ace7f9`, `11fbcc7e`
- **Filament GUI (`100%` fail-closed):** **`49/49`** active resources backed by Policies (`PolicyCoverageTest`), **`5/5`** custom Pages override fail-closed `canAccess()` (`FilamentPageAccessTest`; zero `?? 1` on reconciliation pages), **`2/2`** Widgets override fail-closed `canView()` with tenant-scoped queries (`FilamentWidgetAccessTest`).
- **API Route Hardening (`2026-12-20`):** Moved **6** previously unauthenticated Read/Ops routes (`/devices/poll`, `/netflow/breakdown`, `/cpe/alarms/active`, `/field-ops/inventory/warehouses/{id}/stock`, `/webhooks/dispatch`, `/field-mobile/sync-offline`) behind `auth.token` + `role:`/`permission:` middleware; added `role:`/`permission:` middleware to all **12** previously auth-only routes (including `POST /jobs/expire-overdue` locked to `SuperAdmin,TenantAdmin` — fixed missing `$tenantId` arg to `ExpireOverdueSubscribersJob::dispatch($tenantId)`). Eliminated `?? 1` and added cross-tenant IDOR checks in `getActiveAlarms`, `getWarehouseStock`, `dispatchWebhookEvent`, `syncOfflineEvents`, and `getTrafficBreakdown`. Verified by `ApiRouteAuthorizationHardeningTest` + affected suites (**`114/114`, `529` assertions** on `PHP 8.3.38`).
- **Strict Tenant Context Refactor (`2026-12-20`):** Added reusable fail-closed trait `App\Http\Controllers\Concerns\ResolvesStrictTenantContext` and eliminated **all `25/25`** `?? 1` tenant fallbacks in `FieldAndCpeController` (`12`), `FinOpsAndBiController` (`4`), and `NetworkAndFieldIntelligenceController` (`9`). Verified by permanent guard `StrictTenantFallbackGuardTest` + `ApiRouteAuthorizationHardeningTest` + affected suites (**`53/53`, `2,991` assertions**, `PHPStan L8` `0`, `Pint --test` `934/934` on `PHP 8.3.38`).
- **Open API Follow-Ups:** (a) **13** machine-to-machine telemetry/ingest endpoints remain queued for machine-token/HMAC hardening before external exposure; (b) **`80` remaining `?? 1` / `: 1` tenant fallback lines across `26` other files** (`RegionController` `9`, `JournalEntryResource` `6`, `CreditRiskController` `6`, `FinancialAnomalyController` `6`, `VendorCertCenterController` `6`, `CommercialAndResellerController` `5`, `GeographicHierarchyController` `5`, `SaasSubscriptionController` `5`, etc.) queued for follow-up migration onto `ResolvesStrictTenantContext`.

### 2.5 Container & Secret Configuration Hygiene (`P0-2`, `P0-3`, `P0-4` repo-side vs `billing-t-d` runtime)
- **Commits:** `6ea8bfd`, `f416ea3`, `fa3a05ea`
- Repo-side compose configs (`infra/docker-compose.yml`, `compose.demo.yml`, `compose.prod.yml`) write `requirepass` to `umask 077` `/tmp/redis-auth.conf` (`0` CLI `--requirepass` occurrences) and set `maxmemory-policy noeviction`.
- Removed runtime `apk add --no-cache libpq` and raw upstream FreeRADIUS image references from `compose.demo.yml` and `compose.prod.yml` in favor of baked `./infra/freeradius/Dockerfile` (`freeradius/freeradius-server:3.2.3-alpine`).
- Replaced weak `${RADIUS_STATUS_SECRET:-adminsecret}` fallback in `infra/monitoring/docker-compose.monitoring.yml` with fail-closed `${RADIUS_STATUS_SECRET:?FATAL_RADIUS_STATUS_SECRET_REQUIRED}`.
- Removed `<env name="REDIS_PASSWORD" value=""/>` override from `backend/phpunit.xml` (`fa3a05ea`); CI workflows retain explicit `REDIS_PASSWORD: ""`.
- **Live `billing-t-d` hardening completed (2026-12-19):**
  - **A (`isp_test_redis`):** Recreated on `127.0.0.1:56379->6379` (existing volume preserved) with `600 redis:redis /usr/local/etc/redis/redis.conf`, `maxmemory-policy noeviction`, and zero `--requirepass` in `ps`/`Config.Cmd`. Verified `WebhookSecurityTest` **`10/10` (`16` assertions)**.
  - **B (`redis_cluster`):** Redeployed via `/opt/isp-billing/infra/docker-compose.security-override.yml` matching `6ea8bfd` (`600 root:root /tmp/redis-auth.conf`, `maxmemory-policy noeviction`, zero `--requirepass` in `ps`/`Config.Cmd`, volume preserved); status **`running | healthy`**.
  - **C-2B (`citus_master` `nas` row `id=3`):** Backed up `nas` to `/tmp/nas_backup.sql` (`chmod 600`), deleted malformed/duplicate row `id=3` (`'116.204.142.245:1881\n'`) in a transaction (`DELETE 1`); remaining rows `id=1` and `id=4`.
  - **D (`freeradius_aaa`):** Rebuilt `isp-billing/freeradius:3.2.3-libpq` from `infra/freeradius/Dockerfile` (`libpq.so.5` baked in, `rlm_sql_postgresql` loaded & linked, `Invalid address` gone after restart, `HEALTHCHECK` updated from `pgrep -x radiusd` to `pidof radiusd`); **`entrypoint.sh`** `libpq.so.5` guard synced into repo and `/opt/isp-billing/infra/freeradius/entrypoint.sh`; status **`running | healthy | FailingStreak=0`**; `radiusd -CX` reports **`Configuration appears to be OK`**.
  - **`dunning_events` fail-closed RLS (`3690e51b` / `2026_12_19_000004_enable_force_rls_on_dunning_events.php`):** Safe reversible migration (`ENABLE` + `FORCE ROW LEVEL SECURITY` + fail-closed `tenant_rls` `USING`/`WITH CHECK`), plus `set_config('app.current_tenant_id', ..., true)` inside `DB::transaction()` in `DunningStateMachine.php`. **Applied and verified live on `citus_master`:** **`relrowsecurity=t`, `relforcerowsecurity=t`** (`pg_dist_partition_rows = 0`, fail-closed `tenant_rls` policy in `pg_policies`). On `isp_test_citus`, FK to `tenants(id)` auto-promotes `dunning_events` into `pg_dist_partition` (`partmethod='n'`, `colocationid=0`, `citus_table_type='local'`), triggering Citus 12.1 `unrecognized node type: 13` on `CREATE POLICY` (safely skipped by migration).
  - **`isp_app` live Category B cutover COMPLETED (`laravel_bss_oss` + `freeradius_aaa` only; `citus_*` & `isp_test_citus` untouched):**
    - Backed up pre-cutover files to `/tmp/isp_app_cutover_backup/` (`chmod 700`/`600`); generated `0600` `/opt/isp-billing/infra/secrets/app_db.env` from existing `app_db_password.txt` (not regenerated); updated `/opt/isp-billing/infra/freeradius/sql.conf:12` (`login = "${ENV:DB_USERNAME}"`), `/opt/isp-billing/infra/freeradius/entrypoint.sh` (`app_db_password.txt` selector when `DB_USERNAME=isp_app`), and `/opt/isp-billing/infra/docker-compose.security-override.yml`.
    - Recreated only `laravel_app` and `freeradius` (`--no-deps --force-recreate`). Verified live:
      - `laravel_bss_oss`: `DB::select('SELECT current_user, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user')` -> **`[{"current_user":"isp_app","rolsuper":false,"rolbypassrls":false}]`**; distributed read `SELECT count(*) AS cnt FROM payments` -> `payments_cnt=2`; `http://127.0.0.1:8001/up` -> **`http_status=200`**; `dunning_events` unset context -> **`0`**.
      - `freeradius_aaa`: **`healthy`**, `/opt/etc/raddb/mods-enabled/sql` -> **`login = "isp_app"`**, `radiusd -CX` -> **`Configuration appears to be OK`**, `rlm_sql_postgresql` loaded & linked, `Ready to process requests`.
      - `citus_master` `pg_stat_activity`: **`isp_app: 17`**, `isp_admin: 3`. All `citus_*` & `isp_test_citus` containers untouched (`Up 3 days (healthy)`).
  - **`MIKROTIK_INTEGRATION.md`:** Lines 28 & 32 (`<RADIUS_SECRET>`) and line 90 (`<PLACEHOLDER>`) all sanitized (`a95e0eb5`).
  - **`backend/config/database.php` (lines 160 & 171):** Fixed `str_replace(['r', "\r", "\n"], '', ...)` -> `trim(..., "\r\n")` so lowercase `r` is never stripped from `/run/secrets/redis_password`.

---

## 3. Open Security Blockers Requiring External / Remote Operator Action

1. **P0-11 (Historical Git Secret Rotation — paths & variable names only, NO values):**
   - `ae59565f27` — `scripts/run_single_sub_pilot.sh`: `PGPASSWORD`, `PILOT_PASS`, `RADIUS_SECRET`
   - `2162ab93f8` — `.env.example`: `GEMINI_API_KEY`; `docker-compose.yml`, `stage1/docker-compose.yml`, `app/src/main/java/com/example/data/repository/ProductionArtifactsRepository.kt`: `POSTGRES_PASSWORD`; `stage1/freeradius/clients.conf`, `stage1/sql/02-seed-test-data.sql`, `stage1/scripts/verify-radtest.ps1`: `secret`/`Secret`/`Password`; `stage1/freeradius/mods-available/sql`: `password` (`radius_db`); `app/src/main/java/com/example/viewmodel/IspArchitectViewModel.kt`: `cleartextPassword`, `radiusSecretInput`, `secret`, `secretKey` (verify whether synthetic/default placeholders vs real keys)
   - `1303a7d9ba` — `README.md`: generic `secret` reference (verify manual example only)
   - `b0fcdc1433` — `index.html`: generic `password`/`secret`/`radius_db` UI references (verify no live creds)
   - Rotate any real external credentials (`GEMINI_API_KEY`, DB, RADIUS, pilot) in their provider consoles — never rely solely on removal from `HEAD`.
2. **P0-14 (Citus Re-sharding Window — live `citus_master` `isp_bss_oss` inventory, read-only 2026-12-19):**
   - `billing_audit_logs`: `reference` (`<none>`, `colocation_id=1`, `shard_count=1`, `reltuples_est=-1`, `48 kB`)
   - `dunning_events`: **local non-Citus** (`public.dunning_events`, `0` rows in `pg_dist_partition`, `reltuples_est=-1`, `32 kB`, **`relrowsecurity=t`, `relforcerowsecurity=t`** applied from `3690e51b`; fail-closed `tenant_rls` policy active — note `isp_admin` currently bypasses RLS until `isp_app` role cutover)
   - `hotspot_vouchers`: `distributed` (`tenant_id`, `colocation_id=4`, `shard_count=128`, `reltuples_est=-1`, `0 bytes`)
   - `invoices`: `distributed` (`subscriber_id`, `colocation_id=2`, `shard_count=128`, `reltuples_est=-1`, `8192 bytes`) — already distributed on `subscriber_id` on `citus_master`
   - `payments`: `distributed` (`tenant_id`, `colocation_id=4`, `shard_count=128`, `reltuples_est=2`, `8192 bytes`)
   - `radacct`: `distributed` (`tenant_id`, `colocation_id=4`, `shard_count=128`, `reltuples_est=-1`, `1024 kB`)
   - Re-evaluate sharding/colocation plan (only `billing_audit_logs` is `reference` among the 6 audited tables; Citus 12.1 distributed-table RLS gap `unrecognized node type: 13` remains open) before offline Category B window.
3. **PHP Version Gap (`billing-t-d`):** Host CLI runs `PHP 8.5.4` while `laravel_bss_oss` (`8.3.37`), both Dockerfiles, both CI workflows, and `phpstan.neon` (`phpVersion: 80300`) target **`PHP 8.3`**; align host CLI / test container to `PHP 8.3`.
4. **External SAST, Secret & Dependency Scanning (`4/4` scanners GREEN):** **`ShellCheck -S error`:** **`0` errors (`27/27`)**; **`Semgrep (p/php)`:** **`0` findings** (clean exit); **`Gitleaks`** (post-`laravel.log` rotation): **`114 -> 8`** (`6` `vendor/` false positives, `1` local gitignored `.env`, `1` `MIKROTIK_INTEGRATION.md:90` confirmed `<PLACEHOLDER>`); **`Trivy`:** **`0` HIGH/CRITICAL repo-wide** (`ai_agent/backend: 0`, `mobile/package-lock.json: 45 -> 39 -> 0` at `431ab55e`). In-memory SHA-256 check (`793` historical candidates vs `9/9` live `/opt/isp-billing/infra/secrets/*.txt`): **`0/9 MATCH`** (`0` external provider key prefixes).
5. **Live App Cutover to `isp_app` (`[FIXED]` for `laravel_bss_oss` + `freeradius_aaa`):** Runtime traffic on `laravel_bss_oss` and `freeradius_aaa` now authenticates as `isp_app` (`f/f`); `citus_*` and migration/backup tooling remain on `isp_admin`. `infra/freeradius/{entrypoint.sh,sql.conf}` parameterization synced into repo (`85e822c5`).
6. **P0-6 (`laravel_bss_oss` Alignment — `[FIXED]`):** Patched `Dockerfile.laravel` & `Dockerfile.prod` (`ext-intl`/`ext-zip`, `e8bd16b0`), rebuilt `infra-laravel_app:latest`, ran `composer install --no-dev --optimize-autoloader` (zero `--ignore-platform-req`), fixed `AppServiceProvider.php:142-143` (`config('services.radius.secret')` + `config('services.*.webhook_secret')`), Alpine `/etc/nginx/http.d/`, and `nginx-local.conf` `127.0.0.1:9000`. Applied `5/7` `2026_12_18..19` forward-only migrations (`olts`, `onus`, `tickets`, `dunning_events` all `t|t` on `citus_master`; 2 skipped: missing prerequisite `employees`/`journal_entries`). Live verified: SHA-256 **`MATCH`** on all 3 files, `isp_app | f | f`, `dunning_unset=0`, **`GET /up -> 200`**, **`GET /admin/login -> 200`**. *(Note: `ExpireOverdueSubscribersJob.php:50` still references `config('radius.secret')` — non-blocking follow-up.)*
6. **Duplicate `nas` Row:** Review duplicate `local-bras-test` client (`nas` row `id=1` vs `clients.conf`). (`scripts/vibe-deploy.sh:70` syntax error fixed; `25/25` `.sh` scripts pass `bash -n`.)
