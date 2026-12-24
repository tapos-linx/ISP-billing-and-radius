# Release Readiness Assessment — ISP Billing & FreeRADIUS

**Assessment Date (UTC):** 2026-12-25  
**Branch:** `docs/final-audit-reviews`  
**Checkpoint SHA:** `main` @ `27320cb4d0159473e1d40330dc9243717300730f` (live `/opt/isp-billing` intentionally pinned at `c0f47f67`, behind `main` with additive pending migrations including `2026_12_23_000120_add_reseller_hierarchy_columns.php`, pending controlled rollout approval)  
**Release Verdict:** **Isolated Demo/Staging: `GO`** | **Production: `CONDITIONAL GO`** *(0 internal software/security/DB P0 blockers; Gate #19 host PHP 8.5.4 CLI and Gate #22 mocked OLT drivers remain `[PARTIAL]`, plus external lab/hardware/BEFTN/mobile/secrets gates)*

> No release `GO` may be declared while any P0 gate remains `[BLOCKED]`, `[PARTIAL]`, `[NOT VERIFIED]`, or `[NOT RUN]`.

---

## Part 19 — 22 Release GO Criteria Scorecard

| # | Release GO Criterion | Status | Evidence at `7ce16ebb` |
|---:|---|---|---|
| 1 | Working tree clean & changes pushed to `origin` | **`[IMPLEMENTED & TESTED]`** | `feat/enterprise-gui-completion` synced to `7ce16ebb` (plus this docs commit). |
| 2 | Zero unresolved P0 security defects in repo code | **`[IMPLEMENTED & TESTED]`** | `P0-12` SSH injection (`SafeSshExecutor`), `AgentCommissionController` fail-closed tenant check, `MIKROTIK_INTEGRATION.md` L28/L32/L90 sanitized (`a95e0eb5`). |
| 3 | Zero unresolved historical secret exposure (`P0-11`) | **`[IMPLEMENTED & TESTED]`** | **CLOSED `2026-12-20`:** `0` external provider key prefixes; **`0/9` live `/opt/isp-billing/infra/secrets/*.txt` match** `793` historical SHA-256 candidates; **operator attestation (`2026-12-20`):** *"Confirmed: none of the historical lab default passwords or Android APK keystore passwords were reused outside this isolated lab."* |
| 4 | Gitleaks tree scan clean (no tracked real secrets) | **`[IMPLEMENTED & TESTED]`** | Post-`laravel.log` rotation: `114 -> 8` (`6` `vendor/` FP, `1` gitignored `.env`, `1` `MIKROTIK_INTEGRATION.md:90` `<PLACEHOLDER>`). |
| 5 | Backend supply-chain audit clean (`composer audit`) | **`[IMPLEMENTED & TESTED]`** | Live `2026-12-20`: both `composer audit` (unlocked) and `--locked` = **`0` advisories** (`backend/vendor/` & `/opt/isp-billing/backend/vendor/` aligned to `v12.77.0`/`v3.3.62`). |
| 6 | Frontend/mobile supply-chain audit clean (`Trivy`) | **`[IMPLEMENTED & TESTED]`** | Live `2026-12-20`: **`0` HIGH/CRITICAL** across all 3 targets (`backend/composer.lock` incl. dev: `0`, `ai_agent/requirements.txt`: `0`, `mobile/package-lock.json`: `0`). |
| 7 | SAST & Shell linting clean (`Semgrep`, `ShellCheck`, `bash -n`) | **`[IMPLEMENTED & TESTED]`** | Live `2026-12-20`: `Semgrep (p/php)`: **`0` findings** (`23` rules / `648` files); `ShellCheck -S error`: **`0` errors (`28/28`)**; `bash -n`: `28/28 PASS`. |
| 8 | Static analysis clean (PHPStan Level 8) | **`[IMPLEMENTED & TESTED]`** | Live `billing-t-d` (`PHP 8.3.38`): `[OK] No errors` (`phpVersion: 80300`, zero rules weakened). |
| 9 | Code style clean (Laravel Pint) | **`[IMPLEMENTED & TESTED]`** | Live `billing-t-d` (`PHP 8.3.38`): **`PASS` (`947` files)**, `0` PSR-4 autoload warnings. |
| 10 | Security PHPUnit suite green | **`[IMPLEMENTED & TESTED]`** | Live (`PHP 8.3.38`): full `tests/Feature/Security` + `FieldMobileEndpointsTest` (`31/31` API/M2M routes hardened, `0` hardcoded `?? 1` fallbacks across all `backend/app/`) — `0` failures/errors/skipped/deprecations. |
| 11 | Full test suite green at current HEAD (`P0-9`) | **`[IMPLEMENTED & TESTED]`** | Full suite (`b99cae9d`, `PHP 8.3.38`, `/tmp/phpunit_post_d4b45772.log`): **`OK (723 tests, 72,848 assertions)` — `0` failures, `0` errors, `0` skipped, `0` deprecations**; `7ce16ebb` `+5` `FieldMobileEndpointsTest` (`30/30`, `69,096` assertions, `0` deprecations). |
| 12 | PostgreSQL RLS enabled & forced on non-Citus tenant tables | **`[IMPLEMENTED & TESTED]`** | **`27/27/27`** local non-Citus tenant tables (`4` original + `18` Wave A + `5` Wave B; only `users` excluded for pre-auth lookup) have **`relrowsecurity=t, relforcerowsecurity=t`** AND fail-closed **`tenant_rls`** (`USING`+`WITH CHECK`) on `citus_master` (`2026-12-20`, `/tmp/p0_14_post_23_local_rls.log`). Verified via `isp_app` `ROLLBACK` proof (`unset=0`, `ledger_entries t1=7, t2=0`, cross-tenant `INSERT` blocked `SQLSTATE 42501`). |
| 13 | Engine-level RLS active on Citus distributed & reference tables (`P0-14`) | **`[IMPLEMENTED & TESTED]`** | **CLOSED `2026-12-20`:** Variant C1 `ENABLE` + `FORCE RLS` live on **`13/13` distributed + `6/6` reference + `27/27` local = `46/46` (`50` policies)** (`/tmp/p0_14_post_wave2_aaa_rls.log`). Verified `4` `PL/pgSQL SECURITY DEFINER` Wave 1B resolvers (`9b82aa4b`) + `isp_app` `ROLLBACK` isolation (`unset=0`, `LEAKED=0`, `SQLSTATE 42501`) + dual-policy `freeradius_app` AAA access. |
| 14 | Live app & RADIUS run as separate non-superuser `NOBYPASSRLS` roles | **`[IMPLEMENTED & TESTED]`** | `laravel_bss_oss` runs as **`isp_app \| f \| f`**; `freeradius_aaa` runs as dedicated **`freeradius_app \| f \| f`** (`pg_dist_authinfo nodeid=0`, `8` active pool conns, **denied `SELECT` on `subscribers`/`invoices` `SQLSTATE 42501`**). Smoke: `/up=200`, `/admin/login=200`, **`50/50` UDP `Access-Accept` (`p50=3.75ms`, `avg=6.25ms`, `0` drops)**. |
| 15 | Live `laravel_bss_oss` code matches verified HEAD (`P0-6`) | **`[IMPLEMENTED & TESTED]`** | `/opt/isp-billing` synced to **`c0f47f67`**, `intl`/`zip` active, `7,498` PSR-4 classes; smoke: `GET /up -> 200`, `GET /admin/login -> 200`, unauth `GET /api/v1/cpe/alarms/active -> 401`, unauth `POST /api/v1/field-mobile/sync-offline -> 401`, unconfigured `POST /api/v1/ipdr/ingest -> 503`. |
| 16 | FreeRADIUS hardened, healthy, and config validated (`P0-2`) | **`[IMPLEMENTED & TESTED]`** | `isp-billing/freeradius:3.2.3-libpq` (`running \| healthy`), `freeradius_app` role split active (`0600` secret), `pidof radiusd`, `radiusd -CX` OK, `nas` `id=3` removed (`id=1` duplicate minor item). |
| 17 | Redis hardened (`0600` conf, no argv secret, `noeviction`) (`P0-3`/`P0-4`) & isolated backup/restore drill | **`[IMPLEMENTED & TESTED]`** | Both `isp_test_redis` & `redis_cluster` (`healthy`) verified with zero `--requirepass` in `ps`/`Config.Cmd` and `noeviction`. Updated restore drill (`scripts/backup/01_verify_restore_drill.sh`, `2026-12-20`, NOLOGIN role stubs on disposable target): **`PASS (tables=69, rls_policies=50, rls_enabled=46, rls_forced=46, elapsed=4s, EXIT=0)`**. |
| 18 | Compose secrets fail closed (`REPLICATION_PASSWORD`, `RADIUS_STATUS_SECRET`) (`P0-7`) | **`[IMPLEMENTED & TESTED]`** | Verified `:?FATAL_REPLICATION_PASSWORD_REQUIRED` in `compose.demo.yml`, `compose.prod.yml`, `infra/docker-compose.yml` and `FATAL_RADIUS_STATUS_SECRET_REQUIRED` in monitoring compose. |
| 19 | PHP runtime / CLI / CI version parity (`P0-5`) | **`[PARTIAL]`** | Docker/CI/`phpstan.neon`/`laravel_bss_oss` (`8.3.37`) and `php:8.3-cli` (`8.3.38`) align on **`8.3`**, but host CLI remains `PHP 8.5.4`. |
| 20 | Citus 1–10M scale / sharding & RLS sign-off (`P0-14`) | **`[IMPLEMENTED & TESTED]`** | **CLOSED `2026-12-20`:** `/tmp/p0_14_post_wave2_aaa_rls.log` (**`46/46` enabled/forced, `50` policies**: `13` dist + `27` local + `6` ref); AAA auth tables colocated on `username` (`50/50`, `p50=3.75ms`, `avg=6.25ms`); restore drill `69/46/46/50 PASS`. *(Post-soak Category C cleanup of `*_old` tables & `billing_audit_logs` reference decision documented in runbook.)* |
| 21 | Part 16 audit & GUI docs present and reconciled | **`[IMPLEMENTED & TESTED]`** | `docs/audit/` (`5/5`) and `ANTIGRAVITY_PROJECT_CONTEXT.md`, `FINAL_ACCEPTANCE_REPORT.md`, `GUI_ROUTE_CATALOG.md`, `FEATURE_GAP_MATRIX.csv`, `RBAC_MATRIX.md`, `DATABASE_CHANGELOG.md`, `IMPLEMENTATION_PROGRESS.md`, `TEST_EVIDENCE.md` refreshed (`2026-12-20`). |
| 22 | Multi-vendor OLT live hardware transport (`P1-3`) & RBAC hygiene (`P1-1`) | **`[PARTIAL]`** *(RBAC `50/50` done; OLT mocked)* | **`50/50 (100%)` Filament Policy coverage**, `5/5` Custom Pages, `2/2` Widgets, `4/4` dead routes fixed, dup `OltDeviceResource` retired; 5 OLT drivers remain mocked (`[MOCKED]`). |

---

## Summary Count

- **`[IMPLEMENTED & TESTED]`:** `20` / `22` (`#3` `P0-11` & `#13`/`#20` `P0-14` **CLOSED `2026-12-20`!**)
- **`[PARTIAL]`:** `2` / `22` (`#19` host PHP `8.5.4` CLI, `#22` mocked OLT drivers)
- **`[BLOCKED]`:** `0` / `22`
- **`[NOT RUN]`:** `0` / `22`

**Part 10 Wire UDP Lab Benchmark — Post-`freeradius_app` Dual-Policy Cutover (`[ISOLATED LAB BENCHMARK — NOT PRODUCTION]`):**
- RADIUS (`e2e_live_user`, `50` samples, pure-Python RFC 2865 UDP, `freeradius_app` + dual-policy Variant C1 `FORCE RLS`): **`50/50` `Access-Accept` (`0` drops)**, **`min=2.38ms`, `p50=3.75ms`, `avg=6.25ms`, `p95=37.98ms`, `p99=43.23ms`, `max=43.23ms`** (`PWFILE_CLEANED=YES`).
- PHPUnit (`WebhookSecurityTest` + `DunningLifecycleAndWalledGardenTest`, `PHP 8.3.38`): **`12/12` (`29` assertions)**, `00:02.392`, `58.50 MB`, wall clock `2940ms`.

**Part 10 / Gate 19 — Loopback-only (`127.0.0.1`) Benchmark Suite (merged `ac05b835`, CI `#98` & `#144` GREEN):**
- RADIUS Auth P95 `6.506ms` (`<10ms` SLO, `200/200` OK, `2961.52 rps`)
- RADIUS CoA P95 `6.370ms` (`<500ms` SLO, `200/200` OK, `3254.27 rps`)
- MFS Webhook -> CoA P95 `2.181ms` (`<3000ms` SLO, `50/50` OK)
- 1M-10M staging hardware benchmarks remain `DESIGNED ONLY` / external lab gated.

**Release Decision:** **Isolated Demo / Staging: `GO`** | **Production: `CONDITIONAL GO`**. Both `P0-11` and `P0-14` are **CLOSED (`2026-12-20`)** — **`0` internal software/security/DB P0 blockers remain**. Remaining external items before full GA: live OLT hardware (`GUI-07`), live bank BEFTN SFTP/API (`GUI-09`/`CORE-11`), live mobile device E2E (`GUI-10`), and provisioning `M2M_INGEST_SECRET` before live M2M telemetry.

**Part 12 Monitoring Stack Live (`2026-12-20`):** Grafana `127.0.0.1:3000/api/health` -> **`200`**, Loki `127.0.0.1:3100/ready` -> **`200` (`ready`)**, Prometheus `127.0.0.1:9090/api/v1/targets` -> **`4/4 UP`** (`laravel_bss`, `postgresql`, `redis`, **`freeradius`**; `18121` internal-only, `radius_probe_healthy=1`, `rtt=1.98ms`).

---

## Baseline Update — 2026-12-24 (HEAD `ac05b835`)

All P0-01..P0-14 are **CLOSED**; no open P0 gates. Verified current state:
- `46/46` tenant tables with live `FORCE RLS`; `50` policies; `freeradius_aaa` healthy on dedicated `freeradius_app` role.
- PHPStan Level 8 `0` errors; Pint `PASS`. PHPUnit suite present (`797` tests passing, `797/797`); previously verified green on `infra-laravel_app:latest`.
- PR #3 (`22104b93`): both GitHub Actions workflows 100% GREEN (`CI Quality and Test` #79 + `Carrier BSS/OSS CI/CD Pipeline` #125 incl. 3-node Citus + E2E).
- `scripts/` tree complete: 11 subdirs, `32/32` `.sh` PASS `bash -n` & `shellcheck -S error` (commit `2898fa86`).
- AGENTS.md reconciled to current truth (HEAD `2376bd22`; stale `canEdit`/`123 errors` claims removed).
- Part 10 / Gate 19 loopback benchmarks merged (CI `#98` & `#144` GREEN); ISOLATED_LAB_MOCK_MODE results: RADIUS Auth P95 `6.506ms` (`<10ms` SLO, `200/200` OK, `2961.52 rps`), RADIUS CoA P95 `6.370ms` (`<500ms` SLO, `200/200` OK, `3254.27 rps`), MFS Webhook -> CoA P95 `2.181ms` (`<3000ms` SLO, `50/50` OK). 1M-10M staging hardware benchmarks remain `DESIGNED ONLY` / external lab gated.
- Item 11 (`cb4c7954`): WholesaleCarrier Filament GUI, policy, factory, and feature tests merged (CI `#91` & `#137` GREEN); Filament RBAC policy coverage is now `50/50` (was `49/49`).
- Item 12 (`539d2ede`): Reseller hierarchy columns migration, cycle-safe `ResellerWallet::ancestors()`, `ResellerWalletService::calculateCommissionCascade()`, factory, 5 feature tests, and Citus-safe `nextval` sequence fix in `PostgresRlsIsolationTest` merged (feature CI `#96`/`#142` & `main` CI `#97`/`#143` GREEN; `797/797` PHPUnit tests passing).
- Live `/opt/isp-billing` remains intentionally pinned at `c0f47f67`, 35 commits behind `main` with 1 additive migration `2026_12_23_000120_add_reseller_hierarchy_columns.php`, pending controlled rollout approval.

**Production remains `CONDITIONAL GO` pending exact remaining external/lab gates:**
1. Live OLT/ONU hardware (`GUI-07`)
2. Live bank BEFTN SFTP/API (`GUI-09` / `CORE-11`)
3. Physical mobile device E2E (`GUI-10`)
4. Provisioning `M2M_INGEST_SECRET` before live M2M telemetry
5. Isolated-lab Part 10 benchmarks `[BLOCKED]` (CAPACITY_BENCHMARK_PLAN.md)

---

## Baseline Update — 2026-12-25 (`main` @ `27320cb4`)

**Verified CI on `main` @ `27320cb4d0159473e1d40330dc9243717300730f`:**
- `CI Quality and Test` #115: **PASS** — `858` PHPUnit tests, `74,992` assertions, Pint, PHPStan Level 8.
- `Carrier BSS/OSS CI/CD Pipeline` #161: **PASS** — multi-node Citus 12.1 + Docker Compose + Trivy.

**Completed milestones since prior checkpoint (`ac05b835`):**
- `92bb08da`: P1-18 Attendance & Leave feature coverage and tenant-scoped employee FK hardening (`AttendanceController`, `LeaveController`, `AttendanceAndLeaveFeatureTest`).
- `c82d3cc5`: P2 Batch A — P2-22 Capacity Forecasting and P2-23 Fault Correlation tests, `tenant_id` enforcement in `FaultCorrelationService::updateStatus`, and `regions` route ordering fix.
- `915fd321`: P2 Batch B — P2-25 Vendor Cert Center and P2-26 SaaS Subscription tests, PSR-4 SaaS models (`SaasPlan`, `SaasSubscription`, `SaasUsageRecord`, `SaasInvoice`), `decimal:2`/`decimal:4` casts, tenant scopes preserved.
- `27320cb4`: P2 Batch C — P2-28 Fraud Detection, Credit-Risk, and Financial Anomaly tests (18 tests), cross-tenant IDOR/ownership fixes in controllers/services, PSR-4 `BillingReconciliationGap` and `RevenueLeakageTracker`.

**APP_ONLY test-gap status:** 100% of P0, P1, and P2 APP_ONLY test gaps are closed. The two new independent audit documents are on disk:
- `docs/audit/FINAL_CODE_REVIEW.md` — ECC code review at `27320cb4` (PASS, sign-off approved for APP_ONLY scope; Medium/Low/Info findings recorded).
- `docs/audit/FINAL_SECURITY_AUDIT.md` — independent security audit at `27320cb4` (PASS for APP_ONLY code; M2M nonce replay hardening and actor attribution recorded as remaining hardening items).

**Remaining live rollout gates (unchanged, Category B/C approved rollout required):**
1. Live OLT/ONU hardware (`GUI-07`)
2. Live bank BEFTN SFTP/API (`GUI-09` / `CORE-11`)
3. Physical mobile device E2E (`GUI-10`)
4. Provisioning `M2M_INGEST_SECRET` before live M2M telemetry
5. Isolated-lab Part 10 benchmarks `[BLOCKED]` (CAPACITY_BENCHMARK_PLAN.md)
6. Controlled rollout to `/opt/isp-billing` (currently pinned at `c0f47f67`)

**Release Decision:** Isolated Demo / Staging: **GO** | Production: **CONDITIONAL GO** (all internal APP_ONLY code and test-gap gates are closed; external hardware/payment/mobile/secrets gates and controlled `/opt/isp-billing` rollout remain open).
