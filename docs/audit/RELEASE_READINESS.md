# Release Readiness Assessment — ISP Billing & FreeRADIUS

**Assessment Date (UTC):** 2026-12-19  
**Branch:** `feat/enterprise-gui-completion`  
**Checkpoint SHA:** `393961bd` (+ monitoring compose & docs commit)  
**Release Verdict:** **`NO-GO (BLOCKED)`**

> No release `GO` may be declared while any P0 gate remains `[BLOCKED]`, `[PARTIAL]`, `[NOT VERIFIED]`, or `[NOT RUN]`.

---

## Part 19 — 22 Release GO Criteria Scorecard

| # | Release GO Criterion | Status | Evidence at `420aa87a` |
|---:|---|---|---|
| 1 | Working tree clean & changes pushed to `origin` | **`[IMPLEMENTED & TESTED]`** | `feat/enterprise-gui-completion` synced to `420aa87a` (plus this docs commit). |
| 2 | Zero unresolved P0 security defects in repo code | **`[IMPLEMENTED & TESTED]`** | `P0-12` SSH injection (`SafeSshExecutor`), `AgentCommissionController` fail-closed tenant check, `MIKROTIK_INTEGRATION.md` L28/L32/L90 sanitized (`a95e0eb5`). |
| 3 | Zero unresolved historical secret exposure (`P0-11`) | **`[BLOCKED]`** | External provider rotation pending for `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433`. |
| 4 | Gitleaks tree scan clean (no tracked real secrets) | **`[IMPLEMENTED & TESTED]`** | Post-`laravel.log` rotation: `114 -> 8` (`6` `vendor/` FP, `1` gitignored `.env`, `1` `MIKROTIK_INTEGRATION.md:90` `<PLACEHOLDER>`). |
| 5 | Backend supply-chain audit clean (`composer audit`) | **`[IMPLEMENTED & TESTED]`** | `b617c02d`: **`0` advisories** (down from `91` across `18` packages); `advisories.block=false` removed. |
| 6 | Frontend/mobile supply-chain audit clean (`Trivy`) | **`[BLOCKED]`** | `ai_agent/backend`: `0`, but `mobile/package-lock.json`: **`39` HIGH/CRITICAL** (down from `45`; needs Expo SDK 52+/53+ upgrade). |
| 7 | SAST & Shell linting clean (`Semgrep`, `ShellCheck`, `bash -n`) | **`[IMPLEMENTED & TESTED]`** | `Semgrep (p/php)`: `0` findings; `ShellCheck -S error`: `0` errors (`25/25`); `bash -n`: `25/25 PASS`. |
| 8 | Static analysis clean (PHPStan Level 8) | **`[IMPLEMENTED & TESTED]`** | Live `billing-t-d`: `[OK] No errors` (`phpVersion: 80300`, zero rules weakened). |
| 9 | Code style clean (Laravel Pint) | **`[IMPLEMENTED & TESTED]`** | Live `billing-t-d`: `{"tool":"pint","result":"passed"}` (after formatting `2026_12_19_000003` & `2026_12_19_000004`). |
| 10 | Security PHPUnit suite green | **`[IMPLEMENTED & TESTED]`** | Live: `Security` `18/18` (`63` assertions), `WebhookSecurityTest` `10/10` (`16`), `PostgresRlsIsolationTest` `7/7` (`42`), `DunningLifecycleAndWalledGardenTest` `2/2` (`13`). |
| 11 | Full 677-test suite green at current HEAD (`P0-9`) | **`[IMPLEMENTED & TESTED]`** | Live `PHP 8.3.38` (`infra-laravel_app:latest`, `-d memory_limit=1G`): **`677 / 677 (100%)`, `3,360` assertions, `0` failures, `0` errors, `0` skipped, `62` deprecations** (`01:39.800`, `171.00 MB`). Host `PHP 8.5.4` lacks `ext-bcmath` (`675/677`). |
| 12 | PostgreSQL RLS enabled & forced on non-Citus tenant tables | **`[IMPLEMENTED & TESTED]`** | All 4 (`dunning_events`, `olts`, `onus`, `tickets`) have **`relrowsecurity=t, relforcerowsecurity=t`** AND fail-closed **`tenant_rls`** policies on `citus_master` (`4/4/4`), verified via `ROLLBACK` proof under `isp_app` (`unset -> 0`, `tenant_1 -> 1 each, 0 leaks`). |
| 13 | Engine-level RLS active on Citus distributed tables | **`[BLOCKED]`** | Citus 12.1 throws `unrecognized node type: 13` on `pg_dist_partition` tables (`docs/architecture/CITUS_RLS_CONSTRAINT.md`); compensating `TenantScope` active. |
| 14 | Live app & RADIUS run as non-superuser `NOBYPASSRLS` role | **`[PARTIAL]`** (worker auth bug caught!) | `laravel_bss_oss` (`isp_app \| f \| f`, `/up -> 200`, `/admin/login -> 200`) and `freeradius_aaa` (`healthy`, `login = "isp_app"`), **BUT** pure-Python UDP probe caught **`fe_sendauth: no password supplied`** on `isp_app@citus_worker_1:5432` because `pg_dist_authinfo` has `0` rows & `/var/lib/postgresql/.pgpass` only has `isp_admin`. |
| 15 | Live `laravel_bss_oss` code matches verified HEAD (`P0-6`) | **`[IMPLEMENTED & TESTED]`** | `/opt/isp-billing` at `e8bd16b0` + `AppServiceProvider`/`nginx` fixes, `intl`/`zip` active, SHA-256 **`MATCH`** on `DunningStateMachine.php`, `AgentCommissionController.php`, `config/database.php`; `GET /up -> 200`, `GET /admin/login -> 200`. |
| 16 | FreeRADIUS hardened, healthy, and config validated (`P0-2`) | **`[IMPLEMENTED & TESTED]`** | `isp-billing/freeradius:3.2.3-libpq` (`running \| healthy`), `pidof radiusd`, `radiusd -CX` OK, `nas` `id=3` removed (`id=1` duplicate minor item). |
| 17 | Redis hardened (`0600` conf, no argv secret, `noeviction`) (`P0-3`/`P0-4`) & isolated backup/restore drill | **`[IMPLEMENTED & TESTED]`** | Both `isp_test_redis` & `redis_cluster` (`healthy`) verified with zero `--requirepass` in `ps`/`Config.Cmd` and `noeviction`. Re-verified restore drill (`scripts/backup/01_verify_restore_drill.sh`): **`tables=66, rls_policies=4, rls_enabled=4, rls_forced=4, elapsed=2s, EXIT=0`**. |
| 18 | Compose secrets fail closed (`REPLICATION_PASSWORD`, `RADIUS_STATUS_SECRET`) (`P0-7`) | **`[IMPLEMENTED & TESTED]`** | Verified `:?FATAL_REPLICATION_PASSWORD_REQUIRED` in `compose.demo.yml`, `compose.prod.yml`, `infra/docker-compose.yml` and `FATAL_RADIUS_STATUS_SECRET_REQUIRED` in monitoring compose. |
| 19 | PHP runtime / CLI / CI version parity (`P0-5`) | **`[PARTIAL]`** | Docker/CI/`phpstan.neon`/`laravel_bss_oss` (`8.3.37`) and `php:8.3-cli` (`8.3.38`) align on **`8.3`**, but host CLI remains `PHP 8.5.4`. |
| 20 | Citus 1–10M scale / sharding sign-off (`P0-14`) | **`[PARTIAL]`** / **`[BLOCKED]`** | `invoices` (`subscriber_id`), `hotspot_vouchers`, `payments`, `radacct` (`tenant_id`) already distributed; `billing_audit_logs` is `reference`; offline re-sharding window open. |
| 21 | Part 16 audit & GUI docs present and reconciled | **`[PARTIAL]`** | `docs/audit/` complete (`5/5`); `DATABASE_CHANGELOG.md`, `RBAC_MATRIX.md`, `IMPLEMENTATION_PROGRESS.md`, `TEST_EVIDENCE.md` refreshed (`2026-12-19`). 5 GUI docs still dated `2026-12-16` (`RECONNAISSANCE.md`, `FEATURE_GAP_MATRIX.csv`, `GUI_ROUTE_CATALOG.md`, `FINAL_ACCEPTANCE_REPORT.md`, plus `ANTIGRAVITY_PROJECT_CONTEXT.md` at `9fae9ca5`). |
| 22 | Multi-vendor OLT live hardware transport (`P1-3`) & RBAC hygiene (`P1-1`) | **`[BLOCKED]`** | 5 OLT drivers remain mocked (`[MOCKED]`); `15/47` Filament resources lack dedicated Policy classes; `OltResource`/`OltDeviceResource` duplicated. |

---

## Summary Count

- **`[IMPLEMENTED & TESTED]`:** `13` / `22` (`#14` downgraded to `[PARTIAL]` pending `isp_app` `pg_dist_authinfo`/`.pgpass` fix!)
- **`[PARTIAL]`:** `4` / `22` (`#14`, `#19`, `#20`, `#21`)
- **`[BLOCKED]`:** `5` / `22` (`#3`, `#6`, `#13`, `#22` + `#20` offline window)
- **`[NOT RUN]`:** `0` / `22` (raw host-UDP RADIUS latency without `docker exec` & CoA/observability gates remain open)

**Part 10 Isolated Lab Benchmark (`[ISOLATED LAB BENCHMARK — NOT PRODUCTION]`, `/tmp/part10_benchmark_20261219_175640.log`):**
- RADIUS (`e2e_live_user`, `20` samples via `docker exec` + `/opt/bin/radclient`): **`20/20` `Access-Accept` (`0` drops)**, `min=1300.57ms`, `avg=1395.62ms`, `p50=1456.43ms`, `p95=1498.39ms`, `p99=1498.56ms`, `max=1498.56ms` *(includes per-sample `docker exec` overhead)*.
- PHPUnit (`WebhookSecurityTest` + `DunningLifecycleAndWalledGardenTest`, `PHP 8.3.38`): **`12/12` (`29` assertions)**, `00:02.443`, `58.50 MB`, wall clock `3010ms`.

**Release Decision:** **`NO-GO (BLOCKED)`**. Immediate P0 fix needed: add `isp_app` worker credentials to `citus_master` `pg_dist_authinfo` / `/var/lib/postgresql/.pgpass` and re-run the pure-Python UDP probe. Also close `P0-11` (external key rotation), `mobile/` Expo SDK upgrade, `P0-14` / Citus 12.1 RLS gap, and `freeradius_exporter` status port alignment.

**Part 12 Monitoring Stack Live (`2026-12-20`):** Grafana `127.0.0.1:3000/api/health` -> **`200`**, Loki `127.0.0.1:3100/ready` -> **`200` (`ready`)**, Prometheus `127.0.0.1:9090/api/v1/targets` -> **`3/4 UP`** (`laravel_bss`, `postgresql`, `redis`; `freeradius` `down`, profiled under `freeradius-exporter`).
