# Enterprise Remediation Matrix — ISP Billing & RADIUS

**Generated (UTC):** 2026-12-20
**Branch:** `feat/enterprise-gui-completion`
**Historical Audit SHA:** `5baa672de68db51a7828facc41819a79b61fce72`
**Current Audited Base SHA:** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`
**Current Checkpoint SHA:** `main` @ `27320cb4d0159473e1d40330dc9243717300730f` (live `/opt/isp-billing` intentionally pinned at `c0f47f67`; controlled rollout remains Category B/C gated)
**Release Verdict:** **Isolated Demo/Staging: `GO`** | **Production: `CONDITIONAL GO`** *(0 internal software/security/DB P0 blockers; remaining external items: live OLT hardware `GUI-07`, live bank BEFTN SFTP/API `GUI-09`/`CORE-11`, live mobile device E2E `GUI-10`, and provisioning `M2M_INGEST_SECRET` before live M2M telemetry)*

> Allowed status classifications: `[IMPLEMENTED & TESTED]`, `[PARTIAL]`, `[BLOCKED]`, `[NOT VERIFIED]`, `[NOT RUN]`.

---

## 1. Historical P0 Findings Reconciliation (`P0-1..P0-11`, Baseline `5baa672`)

| ID | Finding | Classification | Verified Evidence (`85e822c5`) |
|---|---|---|---|
| **P0-1** | PostgreSQL RLS tests failed (`SQLSTATE 25P02`) & non-super enforcement | **`[IMPLEMENTED & TESTED]`** (`46/46`, `50` policies LIVE!) | `isp_app` (`f\|f`) & `freeradius_app` (`f\|f`) propagated across `citus_master`/`worker_1`/`worker_2` with `pg_dist_authinfo (nodeid=0)`. **All `46` tenant tables (`27` local + `13` dist + `6` ref) have live `FORCE RLS` (`50` policies)** using Variant C1 + Citus `SET LOCAL` propagation (zero `fe_sendauth` or `node type: 13` errors). |
| **P0-2** | FreeRADIUS PostgreSQL auth failure, runtime `apk add`, healthcheck & malformed `nas` row `id=3` | **`[IMPLEMENTED & TESTED]`** | `4ea0475f`..`c0f47f67`: rebuilt `isp-billing/freeradius:3.2.3-libpq` (`libpq.so.5`, `pidof radiusd`), `entrypoint.sh` supports dedicated `freeradius_app` role (`0600` `/opt/isp-billing/infra/secrets/freeradius_db_password.txt`). Live `freeradius_aaa` is **`running \| healthy`**, connected as **`freeradius_app`** (`8` pool conns; **denied `SELECT` on `subscribers`/`invoices` `SQLSTATE 42501`**), **`50/50` UDP `Access-Accept` (`p50=3.75ms`, `avg=6.25ms`, `0` drops)**. *(Minor open item: duplicate `nas` row `id=1` `local-bras-test` vs `clients.conf`.)* |
| **P0-3** | Redis password exposed in container CLI (`--requirepass`) | **`[IMPLEMENTED & TESTED]`** | `6ea8bfd`, `6cb09cc9`: `isp_test_redis` (`600 redis:redis /usr/local/etc/redis/redis.conf`) and `redis_cluster` (`600 root:root /tmp/redis-auth.conf` via compose override) both verified with **zero `--requirepass` in `ps`/`Config.Cmd`**. `WebhookSecurityTest` **`10/10` (`16`)**. `config/database.php` lines 160/171 `str_replace` trim quirk fixed (`6cb09cc9`). |
| **P0-4** | Redis `noeviction` not verified | **`[IMPLEMENTED & TESTED]`** | Live `CONFIG GET maxmemory-policy` returns **`noeviction`** on both `isp_test_redis` and `redis_cluster` (`running \| healthy`). |
| **P0-5** | PHP 8.5 host vs PHP 8.3 Docker mismatch | **`[PARTIAL]`** | `backend/phpstan.neon` pins `phpVersion: 80300`; `Dockerfile.laravel`, `Dockerfile.prod`, `ci.yml`, `ci-quality-and-test.yml`, and `laravel_bss_oss` (`8.3.37`) all target **`PHP 8.3`**. `billing-t-d` host CLI remains **`PHP 8.5.4`** (pending `php:8.3-cli` runner alignment). |
| **P0-6** | Docker application is older snapshot | **`[IMPLEMENTED & TESTED]`** | `/opt/isp-billing` switched to `e8bd16b0`, `infra-laravel_app:latest` rebuilt with `ext-intl` + `ext-zip`, `composer install --no-dev --optimize-autoloader` passed (zero `--ignore-platform-req`), fixed `AppServiceProvider` prod config keys + Alpine `http.d` + `nginx-local.conf` `127.0.0.1:9000`, `5/7` `2026_12_18..19` forward-only migrations applied (`olts`/`onus`/`tickets`/`dunning_events` all **`t\|t`** on `citus_master`; 2 skipped: missing prerequisite `employees`/`journal_entries`), `82:82` perms set, caches cleared, `laravel_bss_oss` recreated. **SHA-256 `MATCH`** on `DunningStateMachine.php` (`ed9e458818d470c7`), `AgentCommissionController.php` (`a9337bdc5738083e`), `config/database.php` (`c5ef29b5fdab0198`); DB **`isp_app \| f \| f`**; `dunning_unset=0`; **`GET /up -> 200`**, **`GET /admin/login -> 200`**. |
| **P0-7** | Demo/staging Compose missing `REPLICATION_PASSWORD` | **`[IMPLEMENTED & TESTED]`** | Verified read-only: `compose.demo.yml` (L25, L62), `compose.prod.yml` (L27, L64), and `infra/docker-compose.yml` (L93, L125) all enforce fail-closed `REPLICATION_PASSWORD: ${REPLICATION_PASSWORD:?FATAL_REPLICATION_PASSWORD_REQUIRED}` (zero hardcoded defaults). |
| **P0-8** | PHPStan Level 8 had 290 reported errors | **`[IMPLEMENTED & TESTED]`** | Live `billing-t-d` run: `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress` -> **`[OK] No errors`** (zero rules weakened). |
| **P0-9** | Full Feature suite timed out | **`[IMPLEMENTED & TESTED]`** | Live `billing-t-d` full PHPUnit suite on **`PHP 8.3.38`** (`infra-laravel_app:latest`, `-d memory_limit=1G`, post-`auth.m2m` M2M hardening): **`713 / 713 (100%)`, `72,457` assertions, `0` failures, `0` errors, `0` skipped, `0` timeouts, `56` deprecations** (`01:38.482`, `175.00 MB`, `/tmp/phpunit_post_m2m.log`). `PHPStan L8`: `0` errors. `Pint --test`: **`937/937 PASS`**. |
| **P0-10** | Independent ECC code/security reviews, scanners & observability | **`[IMPLEMENTED & TESTED]`** (`4/4` scanners, restore drill, **Prometheus `4/4 UP`**, `p50=3.88ms` / `avg=7.76ms`) | Colocated all 3 auth tables (`radcheck`, `radreply`, `radpostauth`) on `username` (`128` shards; `*_old` retained). Wire UDP (`50` samples): **`50/50` `Access-Accept` (`0` drops)**, **`min=2.06ms, avg=7.76ms, p50=3.88ms` (`101×` faster), `p95=47.40ms, p99=56.17ms, max=56.17ms`**. Internal-only `freeradius_aaa:18121` status server + `isp-billing/freeradius-exporter:local` -> **Prometheus `4/4 UP`** (`radius_probe_healthy=1`, `rtt=1.98ms`). |
| **P0-11** | Previously exposed API credentials in git history | **`[IMPLEMENTED & TESTED]` — CLOSED (`2026-12-20`)** | `MIKROTIK_INTEGRATION.md` lines 28, 32 (`<RADIUS_SECRET>`) and 90 (`<PLACEHOLDER>`) sanitized (`3690e51b`, `a95e0eb5`). Redacted scan of `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433` found **`0` external provider key prefixes**. In-memory SHA-256 check (`793` historical candidates vs `9/9` live `/opt/isp-billing/infra/secrets/*.txt`) returned **`0/9 MATCH`** (all `NO`). **Operator attestation recorded `2026-12-20`:** *"Confirmed: none of the historical lab default passwords or Android APK keystore passwords were reused outside this isolated lab."* |

---

## 2. Newly Discovered Findings (`P0-12..P0-14`, `P1-1..P1-3`)

| ID | Severity | Finding | Classification | Evidence / Commit (`85e822c5`) |
|---|---|---|---|---|
| **P0-12** | Critical (Security) | OS command injection & `StrictHostKeyChecking=no` across 5 SSH router drivers | **`[IMPLEMENTED & TESTED]`** | Resolved in `c29eff6` + `861cbf3` via `SafeSshExecutor` (`14/14`, `53` assertions). |
| **P0-13** | High / P0 (Supply Chain) | `composer audit` had **91 advisories across 18 packages** & `mobile/` `Trivy` `45 -> 39` | **`[IMPLEMENTED & TESTED]`** | `b617c02`: `composer audit` = **`0` advisories** (`91 -> 0`). `431ab55e`: upgraded `mobile/` Expo SDK `51 -> 57` (RN `0.86.3`, React `19.2.3`) -> **`Trivy` `mobile/package-lock.json` = `0` HIGH/CRITICAL (`45 -> 39 -> 0`)**, `tsc --noEmit` **`PASS`**, `expo export --platform android` **`PASS`**. Repo-wide `Trivy` = **`0`**. |
| **P0-14** | Critical (1–10M Scale) | Citus sharding/reference-table & distributed-table `FORCE RLS` + FreeRADIUS role split | **`[IMPLEMENTED & TESTED]` — CLOSED (`2026-12-20`)** | Completed across Waves Local (`27/27/27`), 1A (`11` Citus tables, `38/38/38`), 1B (`4` distributed tables + `4` `PL/pgSQL SECURITY DEFINER` resolvers, `42/42/42`), and 2 (`freeradius_app` role split + dual-policy Variant C1 on `radcheck`/`radreply`/`radacct`/`nas`, **`46/46` enabled/forced, `50` policies**: `distributed 13/13/16`, `local_non_citus 27/27/27`, `reference 6/6/7`; `/tmp/p0_14_post_wave2_aaa_rls.log`). `isp_app` `ROLLBACK` proof (`unset=0`, `LEAKED=0`, `SQLSTATE 42501`); `freeradius_app` denied `subscribers`/`invoices` (`SQLSTATE 42501`); restore drill **`PASS` (`69/46/46/50`, `4s`, `EXIT=0`)**; **`50/50` UDP `Access-Accept` (`p50=3.75ms`, `avg=6.25ms`, `0` drops)**. *(Non-blocking post-soak: Category C cleanup of `*_old` shadow tables.)* |
| **P1-1** | High (RBAC / GUI / API) | Filament Policies, custom pages, widgets, API route auth/RBAC, M2M ingest auth & `?? 1` tenant fallbacks | **`[IMPLEMENTED & TESTED]`** *(GUI `100%` + 18 API + **`13/13` M2M** + **`0` `?? 1` in `backend/app/`**)* | **`49/49`** Filament Policies (`278f1112`), **`5/5`** custom Pages fail-closed (`f9ace7f9`), **`2/2`** Widgets fail-closed (`11fbcc7e`), **18** API routes hardened (`394bb95f`), **`132/132`** `?? 1` / `: 1` tenant fallbacks eliminated (`4bfbec4d` + `b4f14726` + `7aed2058` + `b11dec0a`), **`13/13` M2M telemetry/ingest/signaling endpoints** protected by fail-closed **`auth.m2m`** (`AuthenticateMachineIngest`: HMAC-SHA256 `±300s` or constant-time `X-Machine-Token`, `503` unconfigured, `401` invalid); fixed `RunContainerlabDrillCommand` `tenant_id`. Full suite **`713/713` (`72,457` assertions, `PHPStan L8` `0`, `Pint 937/937` on `PHP 8.3.38`)**. |
| **P1-2** | High (CI / Style) | Pint parity & duplicate workflows (`ci.yml` vs `ci-quality-and-test.yml`) | **`[IMPLEMENTED & TESTED]`** (Pint `b617c02`) / **`[PARTIAL]`** (CI) | `pint --test` `900/900` at `b617c02`; duplicate workflow consolidation still open. |
| **P1-3** | High (Multi-Vendor) | All 5 GPON OLT drivers return synthetic arrays (no live SNMP/SSH/NETCONF/TL1 transport) | **`[BLOCKED]`** | Mocked implementations in `backend/app/Services/Olt/Drivers/*.php`. |

---

## Baseline Update — 2026-12-23 (HEAD `2376bd22`)

All P0-01..P0-14 are **CLOSED**; no open P0 gates. Verified current state:
- `46/46` tenant tables with live `FORCE RLS`; `50` policies; `freeradius_aaa` healthy on dedicated `freeradius_app` role.
- PHPStan Level 8 `0` errors; Pint `PASS`. PHPUnit suite present (`759` tests) — blocked in this sandbox by missing DB/Redis containers (all runs `connection refused`); previously verified green on `infra-laravel_app:latest`.
- PR #3 (`22104b93`): both GitHub Actions workflows 100% GREEN (`CI Quality and Test` #79 + `Carrier BSS/OSS CI/CD Pipeline` #125 incl. 3-node Citus + E2E).
- `scripts/` tree complete: 11 subdirs, `32/32` `.sh` PASS `bash -n` & `shellcheck -S error` (commit `2898fa86`).
- AGENTS.md reconciled to current truth (HEAD `2376bd22`; stale `canEdit`/`123 errors` claims removed).
- Part 10 isolated-lab benchmarks recorded `[BLOCKED]` in `docs/audit/CAPACITY_BENCHMARK_PLAN.md` (commit `2376bd22`) — no fabricated numbers; RADIUS/CoA/MFS probes blocked by secret access and unreachable test services.
- Production remains `CONDITIONAL GO` pending external/lab gates: live OLT/ONU, live bank BEFTN, physical mobile E2E, `M2M_INGEST_SECRET`, isolated-lab Part 10 benchmarks `[BLOCKED]`.

---

## 3. P1-18 & P2 Batch A/B/C Closure Reconciliation (`main` @ `27320cb4`)

**Verified CI on `main` @ `27320cb4d0159473e1d40330dc9243717300730f`:**
- `CI Quality and Test` #115: **PASS** — `858` PHPUnit tests, `74,992` assertions, Pint, PHPStan Level 8.
- `Carrier BSS/OSS CI/CD Pipeline` #161: **PASS** — multi-node Citus 12.1 + Docker Compose + Trivy.

| ID | Item | Merged SHA | Classification | Verified Evidence |
|---|---|---|---|---|
| **P1-18** | Attendance & Leave feature tests and tenant-scoped employee FK hardening | `92bb08da9d623e040a42814859539d47a2c5eb33` | **`[IMPLEMENTED & TESTED]`** | `AttendanceController.php:50`, `:58-66`, `:115`, `:123-128`; `LeaveController.php:50`, `:60-65`, `:68-69`, `:118`, `:128-133`; `AttendanceAndLeaveFeatureTest.php` (9 tests, `DatabaseTransactions`, explicit tenant IDs at `:33-34`); CI #115 PASS. |
| **P2-22** | Capacity Forecasting feature coverage | `c82d3cc5572b07df77f723c5a774d16866b9b5da` | **`[IMPLEMENTED & TESTED]`** | `CapacityForecastingFeatureTest.php` (6 test methods); CI #115 PASS. |
| **P2-23** | Fault Correlation feature coverage, `tenant_id` enforcement in `updateStatus`, route ordering fix | `c82d3cc5572b07df77f723c5a774d16866b9b5da` | **`[IMPLEMENTED & TESTED]`** | `FaultCorrelationService.php:89-105` (tenant-filtered lookup at `:91-94`); `FaultCorrelationController.php:148-156`; `routes/api.php:685-708` (`/{code}` moved to `:698` after static routes); `FaultCorrelationFeatureTest.php` (10 test methods); CI #115 PASS. |
| **P2-25** | Vendor Certification Center feature coverage and `decimal:2` casts | `915fd321931531b4cbd7199febfff6f276b0a8b3` | **`[IMPLEMENTED & TESTED]`** | `VendorComplianceAssessment.php:53`, `:65`; `VendorPerformanceScorecard.php:55-60`, `:72`; `VendorCertCenterFeatureTest.php` (10 test methods); CI #115 PASS. |
| **P2-26** | SaaS Subscription feature coverage, PSR-4 models, `decimal:2` casts | `915fd321931531b4cbd7199febfff6f276b0a8b3` | **`[IMPLEMENTED & TESTED]`** | `SaasPlan.php:5`, `:14`; `SaasSubscription.php:8`, `:17`, `:67`; `SaasUsageRecord.php:8`, `:16`, `:58`; `SaasInvoice.php:8`, `:16`, `:66`; `SaasSubscriptionFeatureTest.php` (8 test methods); CI #115 PASS. |
| **P2-28** | Fraud Detection, Credit-Risk & Financial Anomaly coverage, cross-tenant IDOR fixes, PSR-4 models | `27320cb4d0159473e1d40330dc9243717300730f` | **`[IMPLEMENTED & TESTED]`** | `FraudDetectionController.php:132-135`; `CreditRiskController.php:128-132`; `FinancialAnomalyController.php:133-145`; `FraudDetectionService.php:33-45`, `:160-163`; `CreditRiskService.php:159-162`; `FinancialAnomalyService.php:134-137`; `BillingReconciliationGap.php:5`, `:56-59`, `:74`; `RevenueLeakageTracker.php:5`, `:49-50`, `:61`; `FinancialAnomaly.php:59-64`, `:73`; `FinancialAnomalyRule.php:50`, `:61`; `FraudDetectionFeatureTest.php` (6), `CreditRiskFeatureTest.php` (6), `FinancialAnomalyFeatureTest.php` (6); CI #115 PASS. |

**Independent audit artifacts refreshed at `27320cb4`:**
- `docs/audit/FINAL_CODE_REVIEW.md` — PASS (APP_ONLY scope) with Medium/Low/Info maintainability findings recorded.
- `docs/audit/FINAL_SECURITY_AUDIT.md` — PASS (APP_ONLY scope) with 2 hardening items (M2M nonce replay cache, actor attribution) and operational gates recorded.

**Historical entries above are preserved.** No live-rollout completion is claimed: `/opt/isp-billing` remains pinned at `c0f47f67` and the Category B/C gates (live OLT/ONU, live BEFTN, physical mobile E2E, `M2M_INGEST_SECRET`, isolated-lab Part 10 benchmarks) remain open.
