# Antigravity Project Context — ISP Billing & RADIUS

**Last Updated (UTC):** 2026-12-20  
**Branch:** `feat/enterprise-gui-completion`  
**Verified Base SHA (before Antigravity commits):** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Latest Verified Checkpoint SHA:** `67481771b26d684d4c8a10aa0fb4b005fabf446a` (`67481771`) (+ this docs commit; synced with `origin/feat/enterprise-gui-completion`)  
**Baseline `origin/main` SHA:** `9b917288418c9ef8377efd42cf5b943281e82e23`  
**Constitution:** `AGENTS.md` & `.agent/rules/enterprise-development.md`

---

## 1. Execution Environment Reality (`billing-t-d`)
- **Primary Repo Workspace:** `/root/projects/ISP-billing-and-radius` (`feat/enterprise-gui-completion` @ `67481771`).
- **Runtime Deployment Checkout:** `/opt/isp-billing` (on `feat/enterprise-gui-completion` at `e8bd16b0`, aligned with synced runtime fixes in `AppServiceProvider.php`, `infra/Dockerfile.laravel`, `infra/nginx-local.conf`, `infra/freeradius/{entrypoint.sh,sql.conf,queries.conf,sites-available/status}`, plus untracked `infra/docker-compose.security-override.yml` and `0600` `infra/secrets/*`).
- **PHP 8.3 Parity:**
  - `laravel_bss_oss` (`infra-laravel_app:latest`): **PHP `8.3.37` / `8.3.38`** (`intl`, `zip`, `pdo_pgsql`, `pgsql`, `redis`, `bcmath`, `gd`, `sockets` active).
  - `backend/phpstan.neon` (`phpVersion: 80300`), `Dockerfile.laravel`, `Dockerfile.prod`, and CI workflows all target **PHP `8.3`**.
  - Host CLI remains **`PHP 8.5.4`** (missing `ext-bcmath`, causing 2 `bcsub()` failures when run directly on host; use `infra-laravel_app:latest` `PHP 8.3.38` for authoritative verification).
- **Live Hardened Core Stack (10 core containers + 7 loopback monitoring containers):**
  - **`laravel_bss_oss`:** `infra-laravel_app:latest`, bind-mounts `/opt/isp-billing/backend`, SHA-256 **`MATCH`** vs repo on `DunningStateMachine.php`, `AgentCommissionController.php`, and `config/database.php`. DB role: **`isp_app | rolsuper=false | rolbypassrls=false`**. Endpoints: `GET /up -> 200`, `GET /admin/login -> 200`, `GET /api/v1/metrics -> 200`. (`GET /metrics` returns `404`; Prometheus scrapes `/api/v1/metrics`.)
  - **`freeradius_aaa`:** `isp-billing/freeradius:3.2.3-libpq`, **`running | healthy | FailingStreak=0`**, `pidof radiusd` healthcheck, `libpq.so.5` linked, `login = "isp_app"`, `read_groups = no` (`radusergroup` = `0` rows), SQL pool `start=8, min=4, max=32, spare=8`, `radpostauth.pass` redacted to `''`, `radiusd -CX`: `Configuration appears to be OK`. Internal-only `Status-Server` on `0.0.0.0:18121` (`infra_isp_internal_net` ONLY, NOT published to host; host ports `1812-1813/udp`, `127.0.0.1:3799/udp`). `nas` row `id=3` removed after `/tmp/nas_backup.sql` (`0600`).
  - **`citus_master` (`127.0.0.1:5432`, DB `isp_bss_oss`, 66 public tables) + `citus_worker_1` + `citus_worker_2`:**
    - Non-superuser application role **`isp_app`** (`LOGIN NOSUPERUSER NOBYPASSRLS`, password ONLY in `0600` `/opt/isp-billing/infra/secrets/app_db_password.txt`), propagated `f/f/t` on both workers.
    - **`pg_dist_authinfo`** row `(nodeid=0, rolename='isp_app')` configured (zero `fe_sendauth` worker errors; rollback: `DELETE FROM pg_dist_authinfo WHERE rolename = 'isp_app' AND nodeid = 0;`).
    - Fail-closed PostgreSQL RLS **`4/4/4`** (`relrowsecurity=t`, `relforcerowsecurity=t`, `tenant_rls` policy) on non-Citus `dunning_events`, `olts`, `onus`, `tickets`. Verified under `isp_app` (`unset -> 0`, `tenant_1 -> 1 each, 0 leaks`).
    - AAA tables **`radcheck`**, **`radreply`**, **`radpostauth`** colocated in **group `5`**, distributed by **`username`** (`128` shards; `Task Count: 1` on `radcheck`/`radreply`). Legacy `*_old` tables retained for `<1s` rollback.
    - `citus_tables` P0-14 inventory: `invoices` (`distributed`, `subscriber_id`, `coloc=2`), `hotspot_vouchers`/`payments`/`radacct` (`distributed`, `tenant_id`, `coloc=4`), `billing_audit_logs` (`reference`, `isp_app`: `INSERT,SELECT`), `dunning_events` (`local`, `t|t`).
  - **`isp_test_citus` (`127.0.0.1:55432`):** Isolated test DB (`isp_bss_oss`, user `isp_admin` non-super/non-bypassrls).
  - **`isp_test_redis` (`127.0.0.1:56379`) & `redis_cluster` (`healthy`, `127.0.0.1:6379`):** `0600` runtime config files, zero `--requirepass` in `ps`/`Config.Cmd`, `maxmemory-policy = noeviction`.
  - **Loopback Monitoring Stack (Part 12, `127.0.0.1:9090/3000/3100/9187/9121/9812`):**
    - Grafana (`127.0.0.1:3000/api/health`): **`200`** (`11.2.2`, `"database": "ok"`).
    - Loki (`127.0.0.1:3100/ready`): **`200` (`ready`)**.
    - Prometheus (`127.0.0.1:9090/api/v1/targets`): **`4/4 UP`** — `laravel_bss`, `postgresql`, `redis`, and **`freeradius`** (`isp-billing/freeradius-exporter:local`, `USER nobody`, `radius_status_secret.txt` `0640 root:65534`, `radius_probe_healthy=1`, `rtt=1.98ms`).

---

## 2. Current Verified Quality, Security & Performance Snapshot (`67481771`)
- **Full PHPUnit (`PHP 8.3.38`, `infra-laravel_app:latest`, `-d memory_limit=1G`):** **`677/677 (100%)`, `3,360` assertions, `0` failures, `0` errors, `0` skipped, `62` deprecations** (`01:39.800`, `171.00 MB`, `/tmp/phpunit_full_php83_billing_td.log`).
- **Static Analysis & Style:** PHPStan Level 8 (`phpVersion: 80300`) = **`[OK] No errors`**; Laravel Pint `--test` = **`passed`**; `composer audit` = **`0` advisories** (down from `91`).
- **Scanners (`4/4` verified):**
  - `ShellCheck -S error` & `bash -n`: **`0` errors (`27/27` scripts)**.
  - `Semgrep (p/php)`: **`0` findings** (clean exit).
  - `Gitleaks` (post-`laravel.log` rotation): **`114 -> 8`** (`6` `vendor/` FP, `1` gitignored local `.env`, `1` `docs/network/MIKROTIK_INTEGRATION.md:90` `<PLACEHOLDER>`).
  - `Trivy`: `ai_agent/backend`: **`0`**; `mobile/package-lock.json`: **`45 -> 39` HIGH/CRITICAL** (`tar`, `@xmldom/xmldom`, `image-size`, `postcss`; `cross-spawn` cleared; requires Expo SDK upgrade branch).
- **Backup & Restore Drill (`scripts/backup/01_verify_restore_drill.sh`):** Read-only `pg_dump --schema-only` -> disposable `isp_test_citus/isp_restore_drill`: **`tables=66, rls_policies=4, rls_enabled=4, rls_forced=4, elapsed=2s, EXIT=0`**.
- **Part 10 Isolated Lab Wire Benchmark (`[ISOLATED LAB BENCHMARK — NOT PRODUCTION]`, `/tmp/part10_benchmark_20261219_182245.log`):**
  - Pure-Python RFC 2865 UDP (`50` samples, `e2e_live_user`): **`50/50` `Access-Accept` (`0` drops)**, **`min=2.06ms`, `avg=7.76ms`, `p50=3.88ms` (`101×` faster than `393.03ms`), `p95=47.40ms`, `p99=56.17ms`, `max=56.17ms`**.
  - Isolated PHPUnit (`WebhookSecurityTest` + `DunningLifecycleAndWalledGardenTest`): **`12/12` (`29` assertions)**, `00:02.392`, wall `2940ms`.

---

## 3. Recent Key Milestones on `feat/enterprise-gui-completion`
| SHA | Scope | Verification |
|---|---|---|
| `b617c02` | Composer upgrade (Laravel `12.77.0`, Filament `3.3.62`, Symfony `7.4.27`), PHPStan `2.4.0` L8 | `composer audit` `0` (`91 -> 0`), `670/670` PHPUnit |
| `fa3a05e` | Fail-closed `AgentCommissionController`, force-RLS migration, removed `phpunit.xml` `REDIS_PASSWORD` override | `Security` `18/18`, PHPStan L8 `0` |
| `6cb09cc` -> `d2af084` | Redis `0600`/`noeviction`/no-argv hardening, `config/database.php` trim fix, `pidof radiusd`, `vibe-deploy.sh` syntax fix | `WebhookSecurityTest` `10/10`, `freeradius_aaa` `healthy`, `25/25` `bash -n` |
| `3690e51` -> `a95e0eb` | `dunning_events` fail-closed RLS, `MIKROTIK_INTEGRATION.md` sanitization, `mobile/` non-breaking npm audit fix | `4/4` scanners verified, Trivy `45 -> 39` |
| `2f2eb3f` -> `85e822c` | Live `isp_app` cutover on `laravel_bss_oss` & `freeradius_aaa`, synced `entrypoint.sh`/`sql.conf` | `isp_app \| f \| f`, `freeradius_aaa` `healthy` |
| `e8bd16b` -> `ba5563d` | Closed `P0-6`: added `ext-intl`/`ext-zip`, fixed `AppServiceProvider` & Alpine nginx, applied 5/7 migrations | SHA-256 `MATCH`, `/up` & `/admin/login` `200` |
| `0a70940` -> `1a68ad0` | Closed `P0-9` on `PHP 8.3.38`, added restore drill, applied `4/4/4` `tenant_rls` on `citus_master` | `677/677` PHPUnit, restore drill `66/4/4/4` (`2s`) |
| `d519a72` -> `d1b8afc` | Launched loopback monitoring stack, fixed `pg_dist_authinfo` for `isp_app`, pure-Python UDP probe | Zero `fe_sendauth`, `20/20` wire `Access-Accept` |
| `8112503` -> `6748177` | Redacted `radpostauth.pass`, tuned pool, colocated `radcheck`/`radreply`/`radpostauth` on `username`, added `freeradius_exporter` | **`50/50` `Access-Accept`, `p50=3.88ms`, `avg=7.76ms`, Prometheus `4/4 UP`** |

---

## 4. Open Release Blockers & Non-Blocking Follow-Ups
- **Production Release Verdict:** **`NO-GO (BLOCKED)`** — see `docs/audit/REMEDIATION_MATRIX.md`, `docs/audit/RELEASE_READINESS.md`, and `docs/enterprise-gui/FINAL_ACCEPTANCE_REPORT.md`.
- **3 Remaining Release Blockers:**
  1. **`P0-11` Historical Credential Rotation:** Operator confirmation/rotation for commits `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433` (redacted scan confirmed `0` external provider key prefixes; lab defaults & keystore passwords tracked for operator check).
  2. **`mobile/` Expo SDK Upgrade Branch:** `39` HIGH/CRITICAL `Trivy` findings in `mobile/package-lock.json` (`expo ~51.0.0` / `react-native 0.74.1`; do NOT run `npm audit fix --force`).
  3. **`P0-14` / Citus 12.1 Distributed-Table RLS Gap:** `pg_dist_partition` tables reject `CREATE POLICY` (`unrecognized node type: 13`; compensating `TenantScope` active), `billing_audit_logs` is `reference`, offline colocation/sharding review open.
- **Non-Blocking Follow-Ups:** `nas` `id=1` (`local-bras-test`) duplicate warning, host CLI `PHP 8.5.4` missing `ext-bcmath`, 5 mocked OLT drivers, `15/47` missing Filament Policies, `OltResource`/`OltDeviceResource` duplication, 62 PHPUnit `/** @test */` deprecations, duplicate CI workflows, and older GUI docs (`RECONNAISSANCE.md`, `FEATURE_GAP_MATRIX.csv`, `GUI_ROUTE_CATALOG.md`).
