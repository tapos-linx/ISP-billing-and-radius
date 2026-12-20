# Antigravity Project Context — ISP Billing & RADIUS

**Last Updated (UTC):** 2026-12-20  
**Branch:** `feat/enterprise-gui-completion`  
**Verified Base SHA (before Antigravity commits):** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Latest Verified Checkpoint SHA:** `7ce16ebb` (+ this docs commit; synced with `origin/feat/enterprise-gui-completion`)  
**Baseline `origin/main` SHA:** `9b917288418c9ef8377efd42cf5b943281e82e23`  
**Constitution:** `AGENTS.md` & `.agent/rules/enterprise-development.md`

---

## 1. Execution Environment Reality (`billing-t-d`)
- **Primary Repo Workspace:** `/root/projects/ISP-billing-and-radius` (`feat/enterprise-gui-completion` @ `7ce16ebb`).
- **Runtime Deployment Checkout:** `/opt/isp-billing` (fast-forwarded to **`7ce16ebb`**; SHA-256 **`MATCH`** verified on `RunEncryptedBackupCommand.php` and `MobileFieldOpsService.php`, plus untracked `infra/docker-compose.security-override.yml` and `0600` `infra/secrets/*`).
- **PHP 8.3 Parity:**
  - `laravel_bss_oss` (`infra-laravel_app:latest`): **PHP `8.3.37` / `8.3.38`** (`intl`, `zip`, `pdo_pgsql`, `pgsql`, `redis`, `bcmath`, `gd`, `sockets` active).
  - Host dev workspace `backend/vendor/` aligned to locked `composer.lock` (`laravel/framework v12.77.0`, `filament/filament v3.3.62`; `composer audit` unlocked and `--locked` both **`0` advisories**).
  - `backend/phpstan.neon` (`phpVersion: 80300`), `Dockerfile.laravel`, `Dockerfile.prod`, and CI workflows all target **PHP `8.3`**.
  - Host CLI remains **`PHP 8.5.4`** (missing `ext-bcmath`; use `infra-laravel_app:latest` `PHP 8.3.38` for authoritative verification).
- **Live Hardened Core Stack (10 core containers + 7 loopback monitoring containers):**
  - **`laravel_bss_oss`:** `infra-laravel_app:latest`, bind-mounts `/opt/isp-billing/backend` (`7ce16ebb`). DB role: **`isp_app | rolsuper=false | rolbypassrls=false`**. Smoke: `GET /up -> 200`, `GET /admin/login -> 200`, unauth `POST /api/v1/field-mobile/sync-offline -> 401`, unconfigured `POST /api/v1/ipdr/ingest -> 503`, `GET /api/v1/metrics -> 200`. (`GET /metrics` returns `404`; Prometheus scrapes `/api/v1/metrics`.)
  - **`freeradius_aaa`:** `isp-billing/freeradius:3.2.3-libpq`, **`running | healthy | FailingStreak=0`**, `pidof radiusd` healthcheck, `libpq.so.5` linked, `login = "isp_app"`, `read_groups = no` (`radusergroup` = `0` rows), SQL pool `start=8, min=4, max=32, spare=8`, `radpostauth.pass` redacted to `''`, `radiusd -CX`: `Configuration appears to be OK`. Internal-only `Status-Server` on `0.0.0.0:18121` (`infra_isp_internal_net` ONLY, NOT published to host; host ports `1812-1813/udp`, `127.0.0.1:3799/udp`). `nas` row `id=3` removed after `/tmp/nas_backup.sql` (`0600`).
  - **`citus_master` (`127.0.0.1:5432`, DB `isp_bss_oss`, `69` public tables) + `citus_worker_1` + `citus_worker_2`:**
    - Citus `12.1.3` table inventory (`/tmp/p0_14_post_23_local_rls.log`): **`19` `distributed`** (`0` RLS), **`13` `reference`** (`0` RLS), **`37` `local_non_citus`** (**`27/27/27` `FORCE RLS` LIVE**; only `users` excluded for pre-auth lookup).
    - Non-superuser application role **`isp_app`** (`LOGIN NOSUPERUSER NOBYPASSRLS`, password ONLY in `0600` `/opt/isp-billing/infra/secrets/app_db_password.txt`), propagated `f/f/t` on both workers.
    - **`pg_dist_authinfo`** row `(nodeid=0, rolename='isp_app')` configured (zero `fe_sendauth` worker errors).
    - Fail-closed PostgreSQL RLS **`27/27/27`** (`relrowsecurity=t`, `relforcerowsecurity=t`, `tenant_rls` `USING`+`WITH CHECK`) on all 27 tenant local non-Citus tables (`4` original + `18` Wave A + `5` Wave B). Verified via `isp_app` `ROLLBACK` proof (`unset=0`, `ledger_entries t1=7, t2=0`, cross-tenant `INSERT` blocked **`SQLSTATE 42501`**).
    - AAA tables **`radcheck`**, **`radreply`**, **`radpostauth`** colocated in **group `5`**, distributed by **`username`** (`128` shards; `Task Count: 1` on `radcheck`/`radreply`). Legacy `*_old` tables retained for `<1s` rollback.
  - **`isp_test_citus` (`127.0.0.1:55432`):** Isolated test DB (`isp_bss_oss`, user `isp_admin` non-super/non-bypassrls).
  - **`isp_test_redis` (`127.0.0.1:56379`) & `redis_cluster` (`healthy`, `127.0.0.1:6379`):** `0600` runtime config files, zero `--requirepass` in `ps`/`Config.Cmd`, `maxmemory-policy = noeviction`.
  - **Loopback Monitoring Stack (Part 12, `127.0.0.1:9090/3000/3100/9187/9121/9812`):**
    - Grafana (`127.0.0.1:3000/api/health`): **`200`** (`11.2.2`, `"database": "ok"`).
    - Loki (`127.0.0.1:3100/ready`): **`200` (`ready`)**.
    - Prometheus (`127.0.0.1:9090/api/v1/targets`): **`4/4 UP`** — `laravel_bss`, `postgresql`, `redis`, and **`freeradius`** (`isp-billing/freeradius-exporter:local`, `USER nobody`, `radius_status_secret.txt` `0640 root:65534`, `radius_probe_healthy=1`, `rtt=1.98ms`).

---

## 2. Current Verified Quality, Security & Performance Snapshot (`7ce16ebb`)
- **Full PHPUnit (`PHP 8.3.38`, `infra-laravel_app:latest`, `-d memory_limit=1G`):**
  - Full suite (`b99cae9d`, `/tmp/phpunit_post_d4b45772.log`): **`723/723 (100%)`, `72,848` assertions, `0` failures, `0` errors, `0` skipped, `0` PHPUnit deprecations** (`01:43.943`, `185.00 MB`).
  - Targeted `FieldMobile` suite (`7ce16ebb`, `+5` new `FieldMobileEndpointsTest` tests): **`30/30`, `69,096` assertions, `0` deprecations**.
- **Static Analysis & Style:** PHPStan Level 8 (`phpVersion: 80300`) = **`[OK] No errors`**; Laravel Pint `--test` = **`PASS` (`947` files)**; `composer dump-autoload --strict-psr` = **`0` warnings**; `composer audit` (unlocked & `--locked`) = **`0` advisories**.
- **Multi-Tenant Defense-in-Depth:** `27/27/27` local non-Citus `FORCE RLS`, **`0` hardcoded `?? 1` tenant fallbacks across ALL of `backend/app/` (`132/132` eliminated)**, **`49/49` Filament Resource Policies**, **`5/5` Custom Pages**, **`2/2` Widgets**, **`31/31` API/M2M routes hardened** (`18` auth/RBAC + `13` `auth.m2m` fail-closed).
- **Scanners (`4/4` verified):**
  - `ShellCheck -S error` & `bash -n`: **`0` errors (`28/28` scripts)**.
  - `Semgrep (p/php)`: **`0` findings** (`23` rules / `648` files).
  - `Gitleaks` (post-`laravel.log` rotation): **`114 -> 8`** (`6` `vendor/` FP, `1` gitignored local `.env`, `1` sanitized `<PLACEHOLDER>`).
  - `Trivy HIGH,CRITICAL`: **`0` repo-wide** (`backend/composer.lock` incl. dev: **`0`**, `ai_agent/requirements.txt`: **`0`**, `mobile/package-lock.json`: **`0`** after Expo SDK 57 upgrade).
- **Backup & Restore Drill (`scripts/backup/01_verify_restore_drill.sh`):** Read-only `pg_dump --schema-only` -> disposable `isp_test_citus/isp_restore_drill`: **`tables=69, rls_policies=27, rls_enabled=27, rls_forced=27, elapsed=4s, EXIT=0`**.
- **Part 10 Isolated Lab Wire Benchmark (`[ISOLATED LAB BENCHMARK — NOT PRODUCTION]`, `/tmp/part10_benchmark_20261219_182245.log`):**
  - Pure-Python RFC 2865 UDP (`50` samples, `e2e_live_user`): **`50/50` `Access-Accept` (`0` drops)**, **`min=2.06ms`, `avg=7.76ms`, `p50=3.88ms` (`101×` faster than `393.03ms`), `p95=47.40ms`, `p99=56.17ms`, `max=56.17ms`**.
- **Mobile (`mobile/`, Expo SDK 57 / RN 0.86.3 / React 19.2.3):** Email+Password `POST /api/v1/auth/login` + `GET /me` + `POST /logout` wired into `LoginScreen` & `ResellerDashboardScreen`; `tsc --noEmit` **`0`**, `expo export --platform android --clear` **`PASS` (`693` modules)**, `Trivy` **`0` HIGH/CRITICAL**.

---

## 3. Recent Key Milestones on `feat/enterprise-gui-completion`
| SHA | Scope | Verification |
|---|---|---|
| `b617c02`..`6748177` | Composer upgrade, Redis/FreeRADIUS hardening, `isp_app` + `pg_dist_authinfo`, `P0-6`, `P0-9`, AAA colocation (`group 5`), loopback monitoring `4/4 UP` | `50/50` `Access-Accept` (`p50=3.88ms`), Prometheus `4/4 UP` |
| `d6eb35d`..`431ab55` | `47/47` Filament Policies + `4/4` dead routes fixed; `mobile/` Expo SDK 57 upgrade | `Trivy` `mobile/` **`39 -> 0`** |
| `c2c4158`..`b11dec0` | `WorkOrderResource`, `FieldTechnicianResource`, retired dup `OltDeviceResource`, `BeftnBatchResource`, `5/5` Pages, `2/2` Widgets, Waves 1–3 tenant fallback elimination | **`49/49` Policies**, **`0` `?? 1` across `backend/app/` (`132/132`)** |
| `4bc0422`..`2a9d5d6` | `auth.m2m` on `13/13` M2M routes, Reseller Mobile + `AuthController` (`login`/`me`/`logout`), eliminated all `56` PHPUnit deprecations, host `vendor/` synced | **`718/718 OK`, `0` deprecations**, `4/4` scanners `0` |
| `79ea421`..`d4b4577` | P0-14 audit script + runbook, 8 PSR-4 model splits, Wave B prep, live `23`-table local `FORCE RLS` rollout | **`27/27/27` live RLS**, restore drill **`69/27/27/27` (`4s`)** |
| `b99cae9` | Guarded `backup_runs.updated_at` schema drift + `init-citus-subscribers.sql` | **`723/723 OK` (`72,848` assertions, `0` deprecations)** |
| **`7ce16eb`** | Hardened `field-mobile/*` (`permission:nas.view`, ONU fallback, deterministic idempotency, `ksort` reorder fix) + synced `/opt/isp-billing` | **`GUI-08` / `CORE-12` `[IMPLEMENTED & TESTED]`**, **`30/30`**, smoke **`200/200/401/503`** |

---

## 4. Open Release Blockers & Non-Blocking Follow-Ups
- **Part 19 Verdict:** Isolated Demo/Staging **`CONDITIONAL GO`** | **Production: `NO-GO (BLOCKED)`** — see `docs/audit/REMEDIATION_MATRIX.md`, `docs/audit/RELEASE_READINESS.md`, and `docs/enterprise-gui/FINAL_ACCEPTANCE_REPORT.md`.
- **2 Remaining Production Release Blockers:**
  1. **`P0-11` Historical Credential Rotation Sign-Off:** Operator confirmation for commits `ae59565f27`, `1303a7d9ba`, `2162ab93f8`, `b0fcdc1433` (`0` external provider prefixes; `0/9` live `/opt/isp-billing/infra/secrets/*.txt` match `793` historical SHA-256 candidates).
  2. **`P0-14` / Citus 12.1 Distributed-Table RLS & Offline Re-Sharding Window:** `pg_dist_partition` tables (`19` `distributed`, `13` `reference`) reject `CREATE POLICY` (`unrecognized node type: 13`; compensating `TenantScope` + `isp_app` `NOBYPASSRLS` + `27/27/27` local `FORCE RLS` active).
- **Non-Blocking Follow-Ups:** `nas` `id=1` (`local-bras-test`) duplicate warning, host CLI `PHP 8.5.4` missing `ext-bcmath`, 5 mocked OLT drivers (external hardware), live bank SFTP/API BEFTN transport (external), mobile Jest/RNTL runner & live device E2E, duplicate CI workflows, and stale `GUI-02`/`GUI-03`/`GUI-05` rows in `FEATURE_GAP_MATRIX.csv`.
