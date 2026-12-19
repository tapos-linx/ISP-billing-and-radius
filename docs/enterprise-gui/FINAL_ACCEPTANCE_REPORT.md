# Final Acceptance Report — ISP Billing & FreeRADIUS (Part 19 Reconciliation)

**Project:** ISP Billing & FreeRADIUS — Carrier-Grade BSS/OSS Platform  
**Assessment Date (UTC):** 2026-12-20  
**Branch:** `feat/enterprise-gui-completion`  
**Verified Checkpoint SHA:** `67481771b26d684d4c8a10aa0fb4b005fabf446a` (`67481771`)  
**Production Release Verdict:** **`NO-GO (BLOCKED)`**  
**Isolated Demo / Staging Verdict:** **`CONDITIONAL GO`** *(isolated lab credentials only; no live ISP hardware, no real customer PII, no external payment keys)*

> Per `AGENTS.md` and Part 19 release governance, **no Production `GO` may be declared while any P0 release blocker remains open.**

---

## 1. Executive Summary

Since the superseded `2026-12-16` snapshot (which predated the `P0-1..P0-14` remediation waves, `P0-6` runtime alignment, `P0-9` full suite pass, `isp_app` least-privilege cutover, AAA `username` colocation, and Part 12 monitoring bring-up), **14 of 22** Part 19 release criteria are now **`[IMPLEMENTED & TESTED]`**, with **0 `[NOT RUN]`**.

### Clean Verdict Separation (Part 19)

| Target Environment | Verdict | Rationale |
|---|---|---|
| **Isolated Demo / Staging** | **`CONDITIONAL GO`** | Core billing, dunning, ledger, MFS webhook HMAC/idempotency, CoA, Filament UI, and RADIUS auth are green (`677/677` PHPUnit on `PHP 8.3.38`, `PHPStan L8: 0`, `Pint: passed`, `isp_app` `f\|f`, `4/4/4` non-Citus RLS, `4/4 UP` loopback monitoring, `66/4/4/4` restore drill, `50/50` wire UDP `Access-Accept` at `p50=3.88ms` / `avg=7.76ms`). Safe only with isolated non-production credentials and no live subscriber PII. |
| **Production** | **`NO-GO (BLOCKED)`** | Strictly blocked by the **3 remaining release blockers** listed in Section 2. |

---

## 2. The 3 Remaining Production Release Blockers

| # | Blocker | Current Verified State | Required Closure Action |
|---:|---|---|---|
| **1** | **`P0-11` — Historical Credential Rotation** | Redacted metadata scan of `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, and `b0fcdc1433` confirmed **`0` external provider key prefixes** (`AIza`, `sk-`, `ghp_`, `AKIA`, `xox`, `SG.`, `*_live_`, `PRIVATE KEY`) and `.env.example` `GEMINI_API_KEY` is a placeholder word. However, historical commits contain hardcoded local/lab defaults (`POSTGRES_PASSWORD`, `PGPASSWORD`, `RADIUS_SECRET`, Android `storePassword`/`keyPassword`, `radiusSecretInput`). Current tracked `MIKROTIK_INTEGRATION.md` lines 28/32/90 are sanitized (`<RADIUS_SECRET>` / `<PLACEHOLDER>`). | Operator confirms none of the historical lab/default values are reused in staging/production, rotates any reused value (especially DB/RADIUS/keystore passwords), and optionally strips legacy defaults from tracked scaffold files. |
| **2** | **`mobile/` Expo SDK Upgrade Branch (`Trivy`)** | `ai_agent/backend` has **`0`** findings and `composer audit` has **`0`** advisories (`91 -> 0`). Non-breaking `npm audit fix` reduced `mobile/package-lock.json` from **`45 -> 39` HIGH/CRITICAL** (`cross-spawn` cleared). Remaining findings (`tar`, `@xmldom/xmldom`, `image-size`, `postcss`) are transitive build/CLI dependencies of `expo ~51.0.0` / `react-native 0.74.1`. | Execute a dedicated Expo SDK 52+/53+ upgrade branch with mobile build/test verification (do **NOT** run `npm audit fix --force`). |
| **3** | **`P0-14` / Citus 12.1 Distributed-Table RLS Gap** | All 4 non-Citus tenant tables (`dunning_events`, `olts`, `onus`, `tickets`) have **`4/4/4` fail-closed RLS** on `citus_master` and pass `isp_app` `ROLLBACK` isolation proofs. However, Citus 12.1 rejects `CREATE POLICY` on `pg_dist_partition` tables (`unrecognized node type: 13`; documented in `docs/architecture/CITUS_RLS_CONSTRAINT.md`), `billing_audit_logs` remains a `reference` table, and offline sharding/colocation sign-off remains open. | Plan Citus upgrade / distributed-table RLS strategy (compensating `TenantScope` + `isp_app` `NOBYPASSRLS` currently active) and complete offline `P0-14` colocation sign-off for 1–10M subscribers. |

---

## 3. Verified Live Evidence Snapshot (`67481771` on `billing-t-d`)

| Gate / Subsystem | Result | Key Evidence |
|---|---|---|
| **Full PHPUnit (`PHP 8.3.38`)** | **`[IMPLEMENTED & TESTED]`** | **`677/677 (100%)`**, `3,360` assertions, `0` failures, `0` errors, `0` skipped, `62` deprecations (`01:39.800`, `171.00 MB`, `/tmp/phpunit_full_php83_billing_td.log`). |
| **Security Suite** | **`[IMPLEMENTED & TESTED]`** | `Security`: `18/18` (`63`); `WebhookSecurityTest`: `10/10` (`16`); `PostgresRlsIsolationTest`: `7/7` (`42`); `DunningLifecycleAndWalledGardenTest`: `2/2` (`13`). |
| **PHPStan Level 8 & Pint** | **`[IMPLEMENTED & TESTED]`** | PHPStan L8 (`phpVersion: 80300`): **`[OK] No errors`**; Pint `--test`: **`passed`**. |
| **SAST, Shell & Secret Scans** | **`[IMPLEMENTED & TESTED]`** | `Semgrep (p/php)`: **`0`**; `ShellCheck -S error` & `bash -n`: **`0` errors (`27/27`)**; `Gitleaks`: `114 -> 8` (`6` `vendor/` FP, `1` local `.env`, `1` sanitized `<PLACEHOLDER>`); `composer audit`: **`0`** (`91 -> 0`). |
| **Live Runtime Alignment (`P0-6`)** | **`[IMPLEMENTED & TESTED]`** | `laravel_bss_oss` (`infra-laravel_app:latest`, PHP `8.3.37`, `intl`/`zip`/`bcmath`), SHA-256 **`MATCH`** vs repo, `GET /up -> 200`, `GET /admin/login -> 200`, `GET /api/v1/metrics -> 200`. |
| **Least-Privilege DB (`isp_app`)** | **`[IMPLEMENTED & TESTED]`** | `isp_app` (`f \| f`) on `laravel_bss_oss` & `freeradius_aaa`, propagated `f/f/t` on workers, `pg_dist_authinfo` `(nodeid=0, rolename='isp_app')` active (zero `fe_sendauth` errors). |
| **Non-Citus RLS (`citus_master`)** | **`[IMPLEMENTED & TESTED]`** | `4/4/4` (`dunning_events`, `olts`, `onus`, `tickets`), verified via `ROLLBACK` proof under `isp_app` (`unset -> 0`, `tenant_1 -> 1 each, 0 leaks`). |
| **Redis & FreeRADIUS Hardening** | **`[IMPLEMENTED & TESTED]`** | Both Redis instances `0600` conf, no `--requirepass` in argv, `noeviction`. `freeradius_aaa` **`running \| healthy`** (`pidof radiusd`, `libpq.so.5`, redacted `radpostauth.pass`, `radiusd -CX` OK, internal-only `:18121`). |
| **AAA Colocation & Wire Latency** | **`[IMPLEMENTED & TESTED]`** | `radcheck`/`radreply`/`radpostauth` colocated in group `5` (`username`, `128` shards). Pure-Python UDP (`50` samples, `[ISOLATED LAB BENCHMARK]`): **`50/50` `Access-Accept`**, **`min=2.06ms`, `avg=7.76ms`, `p50=3.88ms`**, `p95=47.40ms`, `p99=56.17ms`, `max=56.17ms`. |
| **Backup & Restore Drill** | **`[IMPLEMENTED & TESTED]`** | `scripts/backup/01_verify_restore_drill.sh`: **`tables=66, rls_policies=4, rls_enabled=4, rls_forced=4, elapsed=2s, EXIT=0`**. |
| **Loopback Monitoring (Part 12)** | **`[IMPLEMENTED & TESTED]`** | Grafana `127.0.0.1:3000/api/health -> 200`, Loki `127.0.0.1:3100/ready -> 200`, Prometheus `127.0.0.1:9090/api/v1/targets ->` **`4/4 UP`** (`laravel_bss`, `postgresql`, `redis`, `freeradius`). |

---

## 4. Non-Blocking Follow-Ups (Post-Gate Backlog)

- **Host CLI PHP Alignment (`P0-5`):** Host CLI is `PHP 8.5.4` (missing `ext-bcmath`); align to `PHP 8.3` or run tooling via `infra-laravel_app:latest` (`8.3.38`).
- **FreeRADIUS Minor Hygiene:** Duplicate `nas` row `id=1` (`local-bras-test`) vs `clients.conf`; `ExpireOverdueSubscribersJob.php:50` still references `config('radius.secret')`.
- **RBAC / Filament / CI Hygiene:** `15/47` Filament resources lack dedicated Policies; `OltResource`/`OltDeviceResource` duplication; `62` PHPUnit `/** @test */` deprecations; duplicate CI workflows (`ci.yml` vs `ci-quality-and-test.yml`).
- **Multi-Vendor OLT Transport (`P1-3`):** 5 OLT drivers remain mocked (`[MOCKED]`); live SNMP/SSH/NETCONF/TL1 transport pending lab hardware access.
- **Older GUI Docs:** `RECONNAISSANCE.md`, `FEATURE_GAP_MATRIX.csv`, and `GUI_ROUTE_CATALOG.md` remain dated `2026-12-16` and should be refreshed in a later doc pass.

---

## 5. Sign-Off

| Role | Verdict | Date |
|---|---|---|
| Engineering / Audit Verification (`billing-t-d`) | **Demo/Staging: `CONDITIONAL GO`** / **Production: `NO-GO (BLOCKED)`** | 2026-12-20 |
| Security Lead (P0-11 Operator Rotation) | Pending | — |
| Mobile / Release Lead (Expo SDK Upgrade) | Pending | — |
| Data / Infrastructure Lead (P0-14 / Citus RLS) | Pending | — |
