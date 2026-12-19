# Antigravity Project Context — ISP Billing & RADIUS

**Last Updated (UTC):** 2026-12-19  
**Branch:** `feat/enterprise-gui-completion`  
**Verified Base SHA (before Antigravity commits):** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Latest Verified Checkpoint SHA:** `b617c02df92d9657f88d52bc48e1bfb41ee91215` (+ audit docs commit; pushed to `origin/feat/enterprise-gui-completion` with user Category B approval)  
**Baseline `origin/main` SHA:** `9b917288418c9ef8377efd42cf5b943281e82e23`  
**Constitution:** `.agent/rules/enterprise-development.md`

---

## 1. Execution Environment Reality
- **Active Environment:** Isolated Antigravity cloud VM (`antigravity@devbox`, user `antigravity`, Ubuntu 24.04) working in `/home/antigravity/tapos-linx/ISP-billing-and-radius`.
- **Remote Ubuntu Server (`/root/projects/ISP-billing-and-radius`):** `[NOT VERIFIED]` / `[BLOCKED]` from this cloud VM (`Permission denied`; no direct SSH session).
- **Local Verified Runtimes & Scanners:** PHP `8.3.6` (`pdo_pgsql`, `pgsql`, `redis`, `bcmath`, `gd`, `intl`, `sockets`), Composer `2.11.2`, Laravel `12.77.0`, Filament `3.3.62`, Node `v22.23.5`, Python `3.12.16`, Docker `29.10.0`, `shellcheck`, `gitleaks 8.16.0` (`trivy` and `semgrep` `[BLOCKED]`).
- **Local Isolated Test Containers (127.0.0.1 only):**
  - `isp-citus` (`citusdata/citus:12.1`, `:5432`, DB `isp_bss_oss`, user `isp_admin`)
  - `isp-redis` (`redis:7-alpine`, `:6379`)
  - `isp-clickhouse` (`clickhouse/clickhouse-server:24.3-alpine`, `:8123`)

---

## 2. Current Verified Quality & Architecture Snapshot
- **Static Analysis, Formatting & Supply Chain:** PHPStan `2.4.0` Level 8 (`phpVersion: 80300`) = **`0` errors**; Laravel Pint `1.33.0` = **`900/900` files PASS**; `composer audit` = **`0` advisories** (`91 -> 0`); `composer validate` = **valid (`0` warnings)**.
- **Test Suites (`670/670` PASS, `3,824` assertions, `0` failures, `0` timeouts):**
  - All **`18/18` bounded sub-suites** (`tests/Unit` + 17 `tests/Feature/*/` subdirectories): **`432/432` PASS (`1,810` assertions)**, including **`21/21` Filament (`186/186`)** and **`Security` (`18/18`)**.
  - All **`36/36` top-level `tests/Feature/*.php` files:** **`36/36` PASS (`238/238` tests, `2,014` assertions, `0` failures, `0` errors, `0` timeouts)**.
- **Database & Citus Topology:**
  - `119` migrations applied cleanly (including additive `2026_12_18_000002_complete_hrm_tables_and_tenant_scoping.php`, `2026_12_19_000001_align_agent_commissions_invoice_id_uuid.php`, and `2026_12_19_000002_widen_olts_encrypted_columns.php`).
  - PostgreSQL engine-level RLS active and verified on non-Citus `tickets`, `olts`, `onus`; Citus 12.1 distributed-table RLS constraint documented in `docs/architecture/CITUS_RLS_CONSTRAINT.md`.
  - Scale blockers (`P0-14`): `billing_audit_logs`, `dunning_events`, `hotspot_vouchers` remain Citus reference tables (`partmethod='n'`); `invoices`/`payments` distributed by `tenant_id`.

---

## 3. Completed Antigravity Batches on `feat/enterprise-gui-completion`
| SHA | Scope | Verification |
|---|---|---|
| `01739a3` | Initial independent assessment (`ANTIGRAVITY_INITIAL_ASSESSMENT.md`) + `antigravity_recon.sh` & `antigravity_evidence_suite.sh` | `bash -n`, `--dry-run`, secret scan `0` hits |
| `5c88ae1` | Fixed `AgentResourceTest` & `AgentCommissionResourceTest` tenant isolation, row `DeleteAction`, Pint, PHPStan L8 | PHPUnit `8/8`, Pint `6/6`, PHPStan L8 `0` |
| `c29eff6` + `861cbf3` | Added `SafeSshExecutor`; eliminated OS command injection & `StrictHostKeyChecking=no` across 5 router drivers | PHPUnit `14/14`, Pint `7/7`, PHPStan L8 `0` |
| `50d2a06` | Persisted `.agent/rules/enterprise-development.md`, project context, remediation matrix, scripts README, Part 15 gate runner | `bash -n` + `shellcheck` (`0` warnings) |
| `fbeee85` -> `83da6da` | PHPStan Level 8 burn-down Waves 1–3B (`123 -> 83 -> 38 -> 23 -> 0` errors across 40+ files) | **Global PHPStan L8 `0` errors** |
| `41147d3` | Registered `IpamDashboard::getPages()` + replaced 24 invalid Heroicons v2 SVGs across 17 Filament files | `Subscription`/`WebhookSubscription`/`TenStage5` `64/64` |
| `802a582` | Added `OnuPolicy`, registered in `AppServiceProvider`, fixed OLT/ONU/Customer360/PackageChange Filament tests | PHPUnit `33/33`, Pint `7/7`, PHPStan L8 `0` |
| `d3cab0f` | Added `deleteAny()` to 5 procurement/expense policies and fixed `ExpenseVendorPurchaseManagementTest` | PHPUnit `21/21`, Pint `6/6`, PHPStan L8 `0` |
| `28c5d80` | Added missing HRM tables/tenant scoping migration, fixed HRM model PKs + `TenantScope`, guarded `TenantContext::reset()` | **Full `tests/Feature/Filament` `21/21` (`186/186`)** |
| `bfdd5e1` | Fixed `PostgresRlsIsolationTest` on Citus 12.1 + authored `docs/architecture/CITUS_RLS_CONSTRAINT.md` | `tests/Feature/Security` **`18/18` (`63` assertions)** |
| `f416ea3` | Pinned `phpVersion: 80300`, hardened FreeRADIUS/monitoring compose files, fixed remaining 21 files with Pint | **Global Pint `898/898 PASS`**, PHPStan L8 `0`, Compose valid |
| `fb88e58` | Switched last 2 `RefreshDatabase` tests to `DatabaseTransactions`; ran `gitleaks`; authored `FINAL_CODE_REVIEW.md` & `FINAL_SECURITY_AUDIT.md` | `18/18` bounded suites (`432/432`), `gitleaks` `0` leaks |
| `9350c67` | Fixed `FundTransfer` route/resource/service/model, `DoubleEntryLedgerService` trial balance/balance sheet/AP aging, and `AccountingGuiTest` | PHPUnit **`41/41` (`756` assertions)**, Pint `9/9`, PHPStan L8 `0` |
| `c3baa99` | Enforced `TenantScope` on `SalaryStructure`, `Payroll`, `Attendance`, `Leave`; migrated `agent_commissions.invoice_id` to `uuid`; fixed 6 HRM/Agent API controllers & tests | PHPUnit **`38/38` (`87` assertions)**, Pint `14/14`, PHPStan L8 `0` |
| `825c9f5` | Widened encrypted `olts` columns to `TEXT`; fixed `IpamController` request handling & `/assignments` route; fixed `GeographicHierarchyController` & factories | PHPUnit **`40/40` (`269` assertions)**; **all `36/36` top-level Feature PASS** |
| `b617c02` | Category B `P0-13`: Upgraded Composer stack to Laravel `12.77.0`, Filament `3.3.62`, Symfony `7.4.27`; pinned `laravel/pint: ^1.33`; removed advisory bypass; fixed PHPStan `2.4.0` strict checks | **`composer audit` `0` advisories (`91 -> 0`)**, **`670/670` PHPUnit PASS (`3,824` assertions)**, PHPStan `2.4.0` L8 `0`, Pint `900/900` |

---

## 4. Open Priorities & Release Gate Status
- **Release Verdict:** **NO-GO (BLOCKED)** — see `docs/audit/REMEDIATION_MATRIX.md`, `docs/audit/FINAL_CODE_REVIEW.md`, and `docs/audit/FINAL_SECURITY_AUDIT.md`.
- **Remaining Category A Queue:**
  1. Close remaining `15/47` missing Filament Policy classes and reconcile `docs/enterprise-gui/GUI_ROUTE_CATALOG.md`.
  2. Deduplicate `.github/workflows/ci.yml` vs `ci-quality-and-test.yml` and migrate remaining PHPUnit `/** @test */` docblocks (`55`) to `#[Test]`.
- **Remaining Remote / External Blockers (`[BLOCKED]` / `[NOT VERIFIED]` from cloud VM):** Ubuntu server redeploys (`freeradius_aaa`, `redis_cluster`, `laravel_bss_oss`), external provider key rotation (`P0-11`), offline Citus re-sharding (`P0-14`), and `trivy`/`semgrep` scans.
