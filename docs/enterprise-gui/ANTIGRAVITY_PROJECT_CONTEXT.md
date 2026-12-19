# Antigravity Project Context — ISP Billing & RADIUS

**Last Updated (UTC):** 2026-12-19  
**Branch:** `feat/enterprise-gui-completion`  
**Verified Base SHA (before Antigravity commits):** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Latest Verified Local Checkpoint SHA:** `f416ea3db1333464001a1d9b225518b33496f64b` (+ audit docs commit; unpushed — Category B approval required before `git push`)  
**Baseline `origin/main` SHA:** `9b917288418c9ef8377efd42cf5b943281e82e23`  
**Constitution:** `.agent/rules/enterprise-development.md`

---

## 1. Execution Environment Reality
- **Active Environment:** Isolated Antigravity cloud VM (`antigravity@devbox`, user `antigravity`, Ubuntu 24.04) working in `/home/antigravity/tapos-linx/ISP-billing-and-radius`.
- **Remote Ubuntu Server (`/root/projects/ISP-billing-and-radius`):** `[NOT VERIFIED]` / `[BLOCKED]` from this cloud VM (`Permission denied`; no direct SSH session).
- **Local Verified Runtimes & Scanners:** PHP `8.3.6` (`pdo_pgsql`, `pgsql`, `redis`, `bcmath`, `gd`, `intl`, `sockets`), Composer `2.11.2`, Node `v22.23.5`, Python `3.12.16`, Docker `29.10.0`, `shellcheck`, `gitleaks 8.16.0` (`trivy` and `semgrep` `[BLOCKED]`).
- **Local Isolated Test Containers (127.0.0.1 only):**
  - `isp-citus` (`citusdata/citus:12.1`, `:5432`, DB `isp_bss_oss`, user `isp_admin`)
  - `isp-redis` (`redis:7-alpine`, `:6379`)
  - `isp-clickhouse` (`clickhouse/clickhouse-server:24.3-alpine`, `:8123`)

---

## 2. Current Verified Quality & Architecture Snapshot
- **Static Analysis & Formatting:** PHPStan `2.3.7` Level 8 (`phpVersion: 80300`) = **`0` errors**; Laravel Pint = **`898/898` files PASS**.
- **Test Suites:**
  - All **`18/18` bounded suites** (`tests/Unit` + 17 `tests/Feature/*/` subdirectories): **`432/432` PASS (`1,810` assertions)**, including **`21/21` Filament (`186/186`)** and **`Security` (`18/18`)**.
  - Top-level `tests/Feature/*.php`: **`28/36` PASS, `0` timeouts**, `8/36` pre-existing failures (`AccountingGuiTest`, `DoubleEntryLedgerAndComplianceTest`, `FundTransferFeatureTest`, `GeographicHierarchyFeatureTest`, `HrmFeatureTest`, `IpamTenantIsolationTest`, `OnboardPhysicalHardwareTest`, `P012LoanAdvanceAgentFeatureTest`).
- **Database & Citus Topology:**
  - `117` migrations applied cleanly (including additive `2026_12_18_000002_complete_hrm_tables_and_tenant_scoping.php`).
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
| `28c5d80` | Added missing HRM tables/tenant scoping migration, fixed HRM model PKs + `TenantScope`, guarded `TenantContext::reset()` | **Full `tests/Feature/Filament` `21/21` (`186/186` in `29.15s`)** |
| `bfdd5e1` | Fixed `PostgresRlsIsolationTest` on Citus 12.1 + authored `docs/architecture/CITUS_RLS_CONSTRAINT.md` | `tests/Feature/Security` **`18/18` (`63` assertions)** |
| `f416ea3` | Pinned `phpVersion: 80300`, hardened FreeRADIUS/monitoring compose files, fixed remaining 21 files with Pint | **Global Pint `898/898 PASS`**, PHPStan L8 `0`, Compose valid |
| *Current* | Switched last 2 `RefreshDatabase` tests (`GeographicHierarchyFeatureTest`, `RedisQueueTenantLifecycleTest`) to `DatabaseTransactions`; ran `gitleaks`; authored `FINAL_CODE_REVIEW.md` & `FINAL_SECURITY_AUDIT.md` | **`18/18` bounded suites (`432/432`)**, top-level `28/36`, `gitleaks` `0` leaks on `2461378..HEAD` |

---

## 4. Open Priorities & Release Gate Status
- **Release Verdict:** **NO-GO (BLOCKED)** — see `docs/audit/REMEDIATION_MATRIX.md`, `docs/audit/FINAL_CODE_REVIEW.md`, and `docs/audit/FINAL_SECURITY_AUDIT.md`.
- **Remaining Category A Queue:**
  1. Fix the 8 remaining failing top-level `tests/Feature/*.php` files (`AccountingGuiTest`, `DoubleEntryLedgerAndComplianceTest`, `FundTransferFeatureTest`, `GeographicHierarchyFeatureTest`, `HrmFeatureTest`, `IpamTenantIsolationTest`, `OnboardPhysicalHardwareTest`, `P012LoanAdvanceAgentFeatureTest`).
  2. Close remaining `15/47` missing Filament Policy classes and reconcile `docs/enterprise-gui/GUI_ROUTE_CATALOG.md`.
  3. Deduplicate `.github/workflows/ci.yml` vs `ci-quality-and-test.yml` and migrate PHPUnit `/** @test */` docblocks to `#[Test]`.
- **Awaiting Category B Approval:** `git push origin feat/enterprise-gui-completion`, Composer lockfile security updates (`P0-13`, 91 advisories), Ubuntu server redeploys (`freeradius_aaa`, `redis_cluster`, `laravel_bss_oss`), external key rotation (`P0-11`), and offline Citus re-sharding (`P0-14`).
