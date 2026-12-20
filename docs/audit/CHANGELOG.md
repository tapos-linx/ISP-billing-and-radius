# Audit & Remediation Changelog (`24613789..420aa87a`)

Branch: `feat/enterprise-gui-completion` | Release Verdict: **`NO-GO (BLOCKED)`**

---

## 2026-12-20

- **API Route Auth/RBAC Hardening (6 Public Read/Ops + 12 Auth-Only Routes) & `expire-overdue` Bug Fix** — Moved 6 unauthenticated Read/Ops routes behind `auth.token` + `role:`/`permission:` (`POST /webhooks/dispatch` → `role:SuperAdmin,TenantAdmin`); added `role:`/`permission:` to 12 auth-only routes (`POST /jobs/expire-overdue` → `role:SuperAdmin,TenantAdmin`; fixed missing `$tenantId` in `ExpireOverdueSubscribersJob::dispatch($tenantId)`). Removed `?? 1` & added cross-tenant IDOR checks in `getActiveAlarms`, `getWarehouseStock`, `dispatchWebhookEvent`, `syncOfflineEvents`, `getTrafficBreakdown`. Added `ApiRouteAuthorizationHardeningTest`. Verified on `PHP 8.3.38`: `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`932` files)**, PHPUnit **`114/114` (`529` assertions, `/tmp/phpunit_api_hardening.log`)**. *(13 M2M telemetry/ingest endpoints & 25 sibling `?? 1` lines queued.)*
- **`11fbcc7e`** — `fix(security,gui): enforce fail-closed canView() and tenant scoping across 2/2 Filament widgets`

- **100% Fail-Closed Filament Widget Authorization (`2/2` Widgets) + API Route Audit** — Hardened `AiCopilotDrawerWidget` (fail-closed `canView()`, tenant ownership check in `runDiagnostics()`) and `NocTelemetryStripWidget` (fail-closed `canView()`, tenant-scoped `radacct` & `ont_devices` via `subscribers` join, global Redis queue depth `SuperAdmin`-only). Added auto-discovering `FilamentWidgetAccessTest.php`. Verified on `PHP 8.3.38`: `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`931` files)**, PHPUnit **`20/20` (`309` assertions, `00:01.610`)**. Completed read-only audit of `339` API routes (`294` auth+RBAC, `12` auth-only, `33` no auth middleware).
- **`f9ace7f9`** — `fix(security,gui): enforce fail-closed canAccess() across 5/5 custom Filament pages`

- **100% Fail-Closed Custom Filament Page Authorization (`5/5` Pages)** — Hardened `NocCommandCenter.php` (fail-closed `canAccess()`, tenant-scoped `getAlarmQuery()`/`acknowledgeAlarm()`/`bulkAcknowledge()`), `IpamDashboard.php` (fixed vulnerable `canViewAny(): true`, delegated CRUD to `IpPoolPolicy`, added tenant-scoped `getEloquentQuery()`), and `IpamDashboard/Pages/IndexPage.php` (`canAccess()`). Added auto-discovering `FilamentPageAccessTest.php`. Verified on `PHP 8.3.38`: `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`930` files)**, PHPUnit **`26/26` (`387` assertions, `00:02.529`)**.
- **`278f1112`** — `fix(finops,security): harden BankReconciliation pages (no ?? 1), add BeftnBatchResource + Policy (49/49)`

- **Part 5 P0 #9 Hardening & `BeftnBatchResource` (`49/49` Active Policies)** — Added fail-closed `canAccess()` and removed all `?? 1` / `->default(1)` `tenant_id` fallbacks in `BankReconciliationPage.php` and `ImportBankStatementPage.php` via strict `resolveTenantId()`. Added `BeftnBatchPolicy`, `BeftnBatchResource` (`Financial Accounting`, sort `4`), `BeftnBatch::tenant(): BelongsTo`, and `BankReconciliationSecurityAndBeftnTest`. Updated `PolicyCoverageTest` to **`49/49 (100%)`** and corrected stale BEFTN `[DESIGNED ONLY]` note (`DirectDebitClearingService` implements ISO 20022 XML/batching/returns; live bank SFTP/API remains external). Verified on `PHP 8.3.38`: `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`929` files)**, PHPUnit **`32/32` (`387` assertions, `00:03.753`)**.
- **Post-`c2c41581` Full Verification Gate (`PHP 8.3.38`, `/tmp/phpunit_post_c2c41581.log`)** — **`694 / 694 (100%)`**, `3,707` assertions, `0` failures, `0` errors, `0` skipped, `56` deprecations (`01:35.921`, `173.00 MB`, `EXIT=0`).
- **`c2c41581`** — `refactor(olt,gui): retire duplicate OltDeviceResource, fix Olt::tenant(), keep 48/48 active policies`

- **Part 5 P0 #7 — Duplicate `OltDeviceResource` Retired & `Olt::tenant()` Bug Fixed (`48/48` Active Policies)** — Removed `OltDeviceResource.php`, its 4 `Pages/`, and `OltDeviceResourceTest.php` (kept `olt_devices` migration, `@deprecated` `OltDevice`, and `OltDevicePolicy` — zero DDL risk). Sole canonical OLT route is `/admin/{tenant}/olts`. Switched `TenStage5ResourcesIsolationTest` to `OltResource`, which caught & fixed missing `Olt::tenant(): BelongsTo` (prevented `500` under Filament tenancy) and verified `olts` PostgreSQL `FORCE RLS` blocks cross-tenant reads even without `TenantScope`. Verified on `PHP 8.3.38`: `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`923` files)**, `76/76` combined targeted PHPUnit (`TenStage5ResourcesIsolationTest` `46/46`, `131` assertions). P0 #7 remains **`[MOCKED]`** while GPON drivers have `real_transport=False`.
- **`2fd6c623`** — `feat(fieldops,gui): add FieldTechnicianResource + FieldTechnicianPolicy (49/49 policies, Part 5 P0 #8)`

- **Part 5 P0 #8 Admin GUI Complete — `FieldTechnicianResource` + `FieldTechnicianPolicy` (`49/49` Policy Coverage)** — Added Filament v3 `FieldTechnicianResource` (`Operations`, sort `3`, reusing existing `field_technicians` schema with `zone`/`status` filters, active job count, and safe availability actions), fail-closed `FieldTechnicianPolicy`, and `FieldTechnicianResourceTest`. Updated `PolicyCoverageTest` to **`49/49 (100%)`**. Verified on `PHP 8.3.38` (`infra-laravel_app:latest`): `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`929` files)**, PHPUnit **`25/25` (`313` assertions, `00:02.513`)**. Completed read-only `OltResource` vs `OltDeviceResource` recon (`olts` canonical; `olt_devices` standalone duplicate with `0` rows & `0` service/route refs).
- **`a8d89a1c`** — `feat(fieldops,gui): add WorkOrderResource + WorkOrderPolicy (48/48 policies, Part 5 P0 #8)`

- **Part 5 P0 #8 — `WorkOrderResource` + `WorkOrderPolicy` (`48/48` Policy Coverage)** — Added Filament v3 `WorkOrderResource` (`Operations`, sort `2`, backed by existing `work_orders`/`field_technicians` & `FieldWorkforceService`, zero schema changes) with tenant-scoped table/forms/filters and `assign`/`start`/`complete`/`cancel` actions, fail-closed `WorkOrderPolicy`, and `WorkOrderResourceTest`. Updated `PolicyCoverageTest` to **`48/48 (100%)`**. Verified on `PHP 8.3.38` (`infra-laravel_app:latest`): `PHPStan L8` `0` errors, `Pint --test` **`PASS` (`923` files)**, PHPUnit **`20/20` (`250` assertions, `00:02.151`)**.
- **`7bcfd5d0`** — `docs(arch): add Part 14 HARDWARE_AND_CAPACITY_PLAN anchored to 9305aa04`

- **Part 14 Hardware & Capacity Plan (`docs/architecture/HARDWARE_AND_CAPACITY_PLAN.md`)** — Anchored to `9305aa04`; grounded in verified `billing-t-d` baseline (`16` vCPU / `15 GiB` RAM / `62 GiB` disk, wire RADIUS `p50=3.88ms`/`avg=7.76ms`/`p95=47.40ms`/`p99=56.17ms`, Laravel `/up` `35.92–51.49ms`, `690/690` PHPUnit on `PHP 8.3.38`, Citus `12.1` `1+2`, Redis `noeviction`, Prometheus `4/4 UP`). Defines Tier 1 (Dev/Demo), Tier 2 (`100K–250K`), and Tier 3 (`1M–10M`) with explicit `[BENCHMARK-VERIFIED]` vs `[ESTIMATED / MODELED]` labeling.
- **`9305aa04`** — `docs(audit,gui): record 690/690 PHPUnit, 47/47 Policies, Trivy 0 (431ab55e), and Demo CONDITIONAL GO / Prod NO-GO` *(+ `/opt/isp-billing` synced & live smoke `200/200`, `isp_app|f|f`, `6/6` SHA-256 `MATCH`)*

- **`431ab55e`** — `chore(mobile): upgrade Expo SDK 51 -> 57 (RN 0.86.3 / React 19.2.3), clear 39/39 Trivy HIGH/CRITICAL` (fast-forward merged into `feat/enterprise-gui-completion` & pushed; `tsc --noEmit` **`PASS`**, `expo export --platform android --clear` **`PASS`** `691` modules / `1.6MB` HBC, repo-wide **`Trivy` `0` HIGH/CRITICAL**).
- **Full Suite Post-47/47 Policy Coverage (`PHP 8.3.38`, `/tmp/phpunit_post_policy47.log`)** — **`690 / 690 (100%)`**, `3,582` assertions, `0` failures, `0` errors, `0` skipped, `62` deprecations (`01:35.022`, `171.00 MB`, `EXIT=0`).
- **`d6eb35db`** — `feat(rbac): add 9 fail-closed policies for 47/47 (100%) Filament resource coverage`

- **100% Filament Resource Policy Coverage (`47/47`, `45` Policy Classes)** — Added & registered 9 fail-closed tenant-scoped Policies in `AppServiceProvider.php`: `BranchPolicy`, `ZonePolicy`, `SubzonePolicy`, `DistributionBoxPolicy`, `IpPoolPolicy`, `PackagePolicy`, and append-only `IpAssignmentHistoryPolicy`, `PackageChangePolicy`, `JournalEntryPolicy` (`update`/`delete`/`deleteAny` unconditionally `false`, even for `SuperAdmin`). Added `PolicyCoverageTest.php` asserting all `47/47` resources resolve to a registered Policy (explicitly mapping model-less `Customer360Resource` → `SubscriberPolicy` and `JournalEntryResource` → `JournalEntryPolicy`). Verified on `PHP 8.3.38` (`infra-laravel_app:latest`): `PHPStan L8` `0` errors, `Pint --test` `PASS` (`917` files), targeted PHPUnit **`77/77` (`397` assertions, `5` deprecations, `00:14.610`)**.
- **`577fc830`** — `fix(gui,rbac): fix 4 dead Filament routes, remove 3 stray backups, add 4 fail-closed financial policies`

- **GUI Hygiene, Dead Routes & 4 Financial Policies (Category A)** — Fixed all `4/4` dead Filament `route()` calls (`LedgerEntryResource.php:258,266` -> `static::getUrl('index')`, `ListIpPools.php:24` -> `IpPoolResource::getUrl('create')`, `NocCommandCenter.php:233` -> safe in-place `Notification` action). Removed `3/3` stray backup files (`JournalEntryResource.php.{bak,fixed}`, `WebhookSubscriptionResource.php.bak`). Added & registered fail-closed tenant-scoped `BankStatementPolicy`, `BankStatementLinePolicy`, `LedgerAccountPolicy`, and append-only immutable `LedgerEntryPolicy` (`36` policy files / `37/47` resources covered). Added `GuiRoutesAndFinancialPoliciesTest.php`. Verified on `PHP 8.3.38` (`infra-laravel_app:latest`): `PHPStan L8` `0` errors, `Pint --test` `PASS` (`907` files), targeted PHPUnit **`41/41` (`346` assertions, `00:06.470`)**.
- **`53fc6bb1`** — `docs(gui,audit): refresh GUI_ROUTE_CATALOG and FEATURE_GAP_MATRIX from live routes, record P0-11 0/9 hash check`
- **`05b69c8d`** — `docs(gui): refresh ANTIGRAVITY_PROJECT_CONTEXT and FINAL_ACCEPTANCE_REPORT to 67481771`
- **`67481771`** — `perf(aaa),feat(monitoring): colocate radpostauth on username (p50=3.88ms, avg=7.76ms) and reach Prometheus 4/4 UP`

- **`radpostauth` Colocated Swap (`p50=3.88ms`, `avg=7.76ms`) + Prometheus `4/4 UP`** — Swapped `radpostauth` (`104` rows) to `username`-distributed colocated with `radcheck`/`radreply` (group `5`, `128` shards; `radpostauth_old` retained). Wire UDP (`50` samples, `/tmp/part10_benchmark_20261219_182245.log`): **`50/50` `Access-Accept`**, **`min=2.06ms, avg=7.76ms, p50=3.88ms` (`101×` faster), `p95=47.40ms, p99=56.17ms, max=56.17ms`**; PHPUnit **`12/12` (`00:02.392`, wall `2940ms`)**. Enabled internal-only `freeradius_aaa:18121` status server + built `isp-billing/freeradius-exporter:local` (RFC 2865/2869 pure-Python `Status-Server`, `18121` never published to host) -> **Prometheus `4/4 UP`** (`radius_probe_healthy=1`, `rtt=1.98ms`).
- **`81125030`** — `perf(aaa),security(radius): redact radpostauth pass, tune pool, swap radcheck/radreply to username (p50 393ms -> 7.79ms)`

- **Phase 1 + Phase 2 AAA Performance Swap (`p50: 393.03ms -> 7.79ms`, `50×` Speedup!)** — Phase 1: redacted `infra/freeradius/queries.conf:742` (`radpostauth.pass` -> `''`, verified `pass_redacted=t`), set `read_groups = no` (`radusergroup=0`), tuned SQL pool (`start=8, min=4, max=32, spare=8`); `freeradius_aaa` `running | healthy`. Phase 2: swapped `radcheck` (`52` rows) & `radreply` (`102` rows) to `username`-distributed colocated tables (`128` shards, `Task Count: 128 -> 1`; `radcheck_old`/`radreply_old` retained for `<1s` rollback). Wire UDP benchmark (`50` samples, `/tmp/part10_benchmark_20261219_181824.log`): **`50/50` `Access-Accept` (`0` drops)**, **`min=5.43ms, avg=17.01ms, p50=7.79ms, p95=115.94ms, p99=135.48ms, max=135.48ms`**; PHPUnit **`12/12` (`29` assertions, `00:02.274`, wall `2846ms`)**.
- **`d1b8afcb`** — `docs(audit,gui): record pg_dist_authinfo isp_app fix and pure-Python UDP wire benchmark (20/20 Accept, p50=393ms)`

- **`pg_dist_authinfo` Fixed for `isp_app` + Pure-Python UDP Wire Benchmark (`20/20` `Access-Accept`)** — Upserted `nodeid=0, rolename='isp_app'` into `citus_master.pg_dist_authinfo` via stdin SQL (zero secrets logged; rollback: `DELETE FROM pg_dist_authinfo WHERE rolename = 'isp_app' AND nodeid = 0;`). Direct TCP `isp_app` (`f|f`): **`radcheck_cnt=52`, `payments_cnt=2`** (zero `fe_sendauth`). Re-ran `01_part10_lab_benchmark.sh` (`pure-python-rfc2865-udp`, `/tmp/part10_benchmark_20261219_181001.log`): **`20/20` `Access-Accept` (`0` drops)**, **`min=206.95ms, avg=376.01ms, p50=393.03ms, p95=503.54ms, p99=565.55ms, max=565.55ms`** *(above `<10ms` SLA target — profile SQL/shard fan-out)*; PHPUnit **`12/12` (`29` assertions, `00:02.464`, wall `2998ms`, `exit=0`)**. Restored `RELEASE_READINESS.md` `#14` to `[IMPLEMENTED & TESTED]`.
- **`d519a721`** — `feat(monitoring),docs(audit): harden & launch loopback monitoring stack (3/4 UP), record isp_app worker-auth bug`

- **Part 12 Monitoring Stack Live (`3/4` Targets UP) + Critical `isp_app` Citus Worker-Auth Bug Caught** — Hardened `infra/monitoring/docker-compose.monitoring.yml` (`:?` fail-closed secrets, pinned `redis_exporter:v1.63.0`, `infra_isp_internal_net`, `postgres_exporter` on `isp_app`, `promtail` read-only mounts, `freeradius_exporter` profiled separately) + `0600` `/opt/isp-billing/infra/secrets/monitoring.env`. Verified Grafana **`200`**, Loki **`ready (200)`**, Prometheus **`3/4 UP`** (`laravel_bss`, `postgresql`, `redis`). Pure-Python RFC 2865 UDP probe (`393961bd`) caught **`0/20` `Access-Accept`**: `isp_app@citus_worker_1:5432` fails with `fe_sendauth: no password supplied` (`pg_dist_authinfo` empty; `.pgpass` only has `isp_admin`). PHPUnit re-run **`12/12` (`29` assertions, `00:02.479`, wall `3046ms`)**.
- **`393961bd`** — `feat(perf): use pure-Python RFC 2865 UDP probe when host radclient is absent`

## 2026-12-19

- **Part 10 Isolated Lab Benchmark (`PASS`, `[ISOLATED LAB BENCHMARK — NOT PRODUCTION]`)** — Ran `scripts/performance/01_part10_lab_benchmark.sh` (`c4da6a0c`) read-only against `e2e_live_user`: **`20/20` `Access-Accept` (`0` drops)**, `min=1300.57ms`, `avg=1395.62ms`, `p50=1456.43ms`, `p95=1498.39ms`, `p99=1498.56ms`, `max=1498.56ms` *(includes `docker exec` overhead)*. Isolated PHPUnit (`WebhookSecurityTest` + `DunningLifecycleAndWalledGardenTest`, `PHP 8.3.38`): **`12/12` (`29` assertions)**, `00:02.443`, `58.50 MB`, wall `3010ms`, `exit=0`. Temp password file deleted (`TEMP_PW_DELETED=OK`).
- **`c4da6a0c`** — `feat(perf): add Category A Part 10 isolated lab benchmark harness (RADIUS P50/P95/P99 + webhook/dunning PHPUnit)`
- **`1a68ad05`** — `docs(audit,gui): record citus_master 4/4/4 tenant_rls policies, isp_app proof, and 66/4/4/4 restore drill`
- **`citus_master` Fail-Closed `tenant_rls` Policies (`4/4/4`) + Drill Re-Verified** — Applied fail-closed `tenant_rls` (`FOR ALL`, `USING` + `WITH CHECK` via `nullif(current_setting('app.current_tenant_id', true), '') IS NOT NULL`) to `olts`, `onus`, and `tickets` on `citus_master` (matching `dunning_events`). Verified `pg_policies=4, rls_enabled=4, rls_forced=4`, `ROLLBACK` proof under `isp_app` (`unset -> 0`, `tenant_1 -> 1 each, 0 leaks`), and restore drill parity **`tables=66, rls_policies=4, rls_enabled=4, rls_forced=4, elapsed=2s, EXIT=0`** (`102233` bytes).
- **`cb83512c`** — `feat(backup),docs(audit,gui): add isolated restore drill (66 tables/1 policy/4 RLS), refresh DATABASE_CHANGELOG and RBAC_MATRIX`
- **`0a709408`** — `style(migrations),docs(audit): format 2 RLS migrations with Pint and close P0-9 (677/677 on PHP 8.3.38)`
- **P0-9 CLOSED (Full 677-Test Suite Green on `PHP 8.3.38`)** — Verified zero drift between repo and `/opt/isp-billing` (`AppServiceProvider.php`, `Dockerfile.laravel`, `nginx-local.conf`), formatted 2 RLS migrations (`2026_12_19_000003`/`000004`) to pass global `pint --test`, `PHPStan L8` `0` errors. Full PHPUnit suite on `PHP 8.3.38` (`infra-laravel_app:latest`, `-d memory_limit=1G`): **`677 / 677 (100%)`, `3,360` assertions, `0` failures, `0` errors, `0` skipped, `62` deprecations** (`01:39.800`, `171.00 MB`). *(Host `PHP 8.5.4` lacks `ext-bcmath`: `675/677`.)*
- **`ba5563df`** — `docs(audit): close P0-6 after live laravel_bss_oss rebuild, migrations, and HTTP 200 verification`
- **`d13b0b58`** — `fix(prod): use services.* config keys in AppServiceProvider and fix Alpine nginx path/upstream`
- **P0-6 CLOSED (Live `laravel_bss_oss` Aligned & Verified)** — Patched `Dockerfile.laravel` & `Dockerfile.prod` (`ext-intl`/`ext-zip`, `e8bd16b0`), fixed `AppServiceProvider.php` prod config keys (`config('services.*')`), Alpine `/etc/nginx/http.d/`, and `nginx-local.conf` (`127.0.0.1:9000`). Rebuilt `infra-laravel_app:latest`, ran `composer install --no-dev --optimize-autoloader` (zero `--ignore-platform-req`), applied `5/7` `2026_12_18..19` migrations (`olts`/`onus`/`tickets`/`dunning_events` all `t|t` on `citus_master`; 2 skipped: missing `employees`/`journal_entries`), set `82:82` perms, cleared caches, recreated `laravel_bss_oss`. Verified SHA-256 `MATCH` on all 3 files, `isp_app | f | f`, `dunning_unset=0`, `GET /up -> 200`, `GET /admin/login -> 200`.
- **`e8bd16b0`** — `fix(docker): install ext-intl and ext-zip in Laravel/prod PHP 8.3 images`
- **`ee599bd3`** — `docs(audit): record P0-6 Option (a) rollback due to missing ext-intl/ext-zip`
- **`e88db63f`** — `docs(audit): record P0-6 drift, php:8.3-cli lint, RELEASE_READINESS and CHANGELOG`
- **`420aa87a`** — `docs(audit,gui): sync REMEDIATION_MATRIX and IMPLEMENTATION_PROGRESS to 85e822c5 (P0-1..P0-14)`
- **`85e822c5`** — `fix(freeradius): parameterize DB_USERNAME and select app_db_password.txt for isp_app`
- **`2f2eb3fe`** — `docs(audit): record live isp_app cutover on laravel_bss_oss and freeradius_aaa` (`isp_app | f | f`, `/up` `200`, `freeradius_aaa` `healthy`, `17` active `isp_app` sessions)
- **`a95e0eb5`** — `docs(security): replace example RADIUS secrets with <RADIUS_SECRET> placeholder` (`docs/network/MIKROTIK_INTEGRATION.md` lines 28, 32)
- **`d73faf18`** — `docs(audit): record 4/4 scanners verified, isp_app worker check, and MIKROTIK placeholder` (`ShellCheck` `0`, `Semgrep` `0`, `Gitleaks` `114 -> 8`, `Trivy` `ai_agent/backend: 0` / `mobile: 45 -> 39`)
- **`c52adbff`** — `docs(audit): record dunning_events RLS, isp_admin bypass finding, and mobile Trivy drop` (`isp_app` shadow verified on `citus_master`)
- **`57ee0e54`** — `fix(deps): non-breaking npm audit fix in mobile (Trivy HIGH/CRITICAL 45 -> 39)` (`cross-spawn` cleared)
- **`3690e51b`** — `fix(security,rls,audit): sanitize MIKROTIK doc, add fail-closed dunning_events RLS migration, update audit docs` (applied `t|t` on `citus_master`; safe skip on `isp_test_citus` FK-promoted `pg_dist_partition`)
- **`d2af084b`** — `fix(scripts,audit): fix vibe-deploy.sh loop syntax (25/25 bash -n), record radiusd -CX and PHP 8.3 target`
- **`4ea0475f`** — `fix(freeradius,docs): use pidof healthcheck, sync libpq guard, update scripts README and audit docs` (`freeradius_aaa` `running | healthy`)
- **`6cb09cc9`** — `fix(redis,audit): trim secret newlines properly and record A/B/C-2B/D live hardening` (`config/database.php` L160/L171 `str_replace` -> `trim`)
- **`7cd60412`** — `docs(audit): update final code review and security audit for live billing-t-d run`
- **`fa3a05ea`** — `fix(security,ledger): fail-closed tenant check, force RLS migration, remove phpunit REDIS_PASSWORD override` (`AgentCommissionController`, `2026_12_19_000003`, `phpunit.xml`; `Security` `18/18`)
- **`9fae9ca5`** — `docs(audit): record P0-13 closure (0 composer advisories) and 670/670 pass on Laravel 12.77`
- **`b617c02d`** — `security(deps): remediate 91 Composer advisories (P0-13) via Laravel 12.77/Filament 3.3.62/Symfony 7.4.27 upgrades`
- **`ac230926`** — `docs(audit): record 36/36 top-level feature pass and Batches T1-T3 verification`
- **`825c9f58`** — `fix(network): widen OLT encrypted columns, fix IPAM request handling/route, and fix geography factories and tests`
- **`c3baa994`** — `fix(hrm): enforce TenantScope on HR/payroll models and fix HRM/agent API controllers and tests`
- **`9350c677`** — `fix(accounting): resolve fund transfer, double-entry ledger, and accounting feature suite failures`
- **`fb88e584`** — `docs(audit),test(citus): replace remaining RefreshDatabase traits and publish FINAL_CODE_REVIEW & FINAL_SECURITY_AUDIT`

---

## 2026-12-18

- **`f416ea3d`** — `chore(hygiene,compose): pin phpVersion 80300, harden FreeRADIUS/monitoring compose, and pass global Pint (898/898)`
- **`bfdd5e10`** — `fix(security,rls): fix PostgresRlsIsolationTest on Citus 12.1 and document CITUS_RLS_CONSTRAINT`
- **`28c5d805`** — `fix(hrm,filament): add missing HRM tables/tenant_id scoping, guard TenantContext reset, and pass 21/21 Filament suites (186/186)`
- **`d3cab0f8`** — `fix(filament,rbac): add deleteAny to 5 procurement/expense policies and fix Gate tests (18/21)`
- **`802a582c`** — `fix(filament,rbac): add OnuPolicy and fix OLT/ONU/Customer360/PackageChange Filament tests (17/21)`
- **`41147d36`** — `fix(filament): register IpamDashboard index page and replace 24 invalid Heroicons v2 SVGs`
- **`83da6daf`** — `fix(phpstan,filament): resolve final 23 PHPStan L8 Filament bugs (23 -> 0)`
- **`84dd9be6`** — `fix(phpstan,api): resolve 15 PHPStan L8 controller errors and add missing Subscriber::scopeByLocation (38 -> 23)`
- **`947b07a1`** — `fix(phpstan): resolve 45 PHPStan L8 model relation and service type bugs (83 -> 38)`
- **`fbeee85a`** — `fix(phpstan,security): resolve 40 PHPStan L8 and null-safety bugs across top 5 hotspots (123 -> 83)`
- **`50d2a06a`** — `docs(constitution,audit): persist enterprise constitution, project context, P0 remediation matrix, scripts README, and Part 15 gate runner`
- **`861cbf36`** — `fix(security): route AccelPppRouterDriver::testConnection through SafeSshExecutor for PHPStan L8 cleanliness`
- **`c29eff69`** — `fix(security): eliminate SSH/accel-cmd shell injection and StrictHostKeyChecking=no across 5 router drivers`
- **`5c88ae16`** — `fix(filament,rbac): fix Agent/AgentCommission tenant isolation tests, row DeleteAction, Pint, and PHPStan L8`
- **`01739a3c`** — `docs(audit): add independent initial assessment and reusable recon/evidence scripts`
