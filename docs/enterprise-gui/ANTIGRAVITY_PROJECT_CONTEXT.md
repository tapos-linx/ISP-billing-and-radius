# Antigravity Project Context — ISP Billing & RADIUS

**Last Updated (UTC):** 2026-12-18  
**Branch:** `feat/enterprise-gui-completion`  
**Verified Base SHA (before Antigravity commits):** `2461378970597fa3dbedfd1ee1b76e88ffd67f98`  
**Latest Verified Local Checkpoint SHA:** `84dd9be67c4c517c066f196ea928cb8a42ebc216` (+ Wave 3B commit; unpushed — Category B approval required before `git push`)  
**Baseline `origin/main` SHA:** `9b917288418c9ef8377efd42cf5b943281e82e23`  
**Constitution:** `.agent/rules/enterprise-development.md` (loaded from user-provided `Antigravity context 01.pdf`)

---

## 1. Execution Environment Reality
- **Active Environment:** Isolated Antigravity cloud VM (`antigravity@devbox`, user `antigravity`, Ubuntu 24.04) working in `/home/antigravity/tapos-linx/ISP-billing-and-radius`.
- **Remote Ubuntu Server (`/root/projects/ISP-billing-and-radius`):** `[NOT VERIFIED]` / `[BLOCKED]` from this cloud VM (`Permission denied`; no direct SSH session).
- **Local Verified Runtimes:** PHP `8.3.6` (`pdo_pgsql`, `pgsql`, `redis`, `bcmath`, `gd`, `intl`, `sockets`), Composer `2.11.2`, Node `v22.23.5`, Python `3.12.16`, Docker `29.10.0`, `shellcheck`.
- **Local Isolated Test Containers (127.0.0.1 only):**
  - `isp-citus` (`citusdata/citus:12.1`, `:5432`, DB `isp_bss_oss`, user `isp_admin`)
  - `isp-redis` (`redis:7-alpine`, `:6379`)
  - `isp-clickhouse` (`clickhouse/clickhouse-server:24.3-alpine`, `:8123`)

---

## 2. Current Verified Architecture Snapshot
- **Laravel / Filament Stack:** Laravel `v11.57.1`, Filament `v3.3.58`, PHPStan `2.3.7` (Level 8 in `backend/phpstan.neon` — **`0` errors**), PHPUnit `11.5.58`.
- **Codebase Inventory (`backend/`):** 116 migrations, 131 models, 31 policies, 47 Filament resources (203 Filament PHP files), 61 controllers, 119 services, 17 jobs, 82 Feature test files, 18 Unit test files.
- **Database & Citus Topology (Live `pg_dist_partition`):**
  - Hash-distributed by `subscriber_id` (`colocationid=6`): `subscribers`, `radcheck`, `radreply`, `radacct`, `cgnat_bindings`.
  - Hash-distributed by `tenant_id` (`colocationid=7`): `invoices`, `payments` (**scale skew risk at 1–10M subscribers**).
  - Reference tables (`partmethod='n'`): `tenants`, `tariffs`, `nas`, `ledger_accounts`, `promotions`, plus **high-growth tables `billing_audit_logs`, `dunning_events`, `hotspot_vouchers`** (**critical 1–10M scale blocker**).
  - PostgreSQL RLS: enabled on only **3/165** public tables (`tickets`, `olts`, `onus`); `olts` lacks an active `CREATE POLICY`, and Citus 12.1 rejects `CREATE POLICY` on distributed tables (`unrecognized node type: 13`).
- **Multi-Vendor Status:**
  - RADIUS VSA/CoA (`MultiVendorVsaService`, `RadiusCoaService`): `[IMPLEMENTED & TESTED]` (mock/sim).
  - Router SSH drivers (`Cisco`, `Huawei`, `Juniper`, `AccelPpp`, `OltTr069`): Hardened via `SafeSshExecutor` (`c29eff6`, `861cbf3`) — shell-free argv execution + `StrictHostKeyChecking=yes` `[IMPLEMENTED & TESTED]` (unit-tested; live hardware `[NOT VERIFIED]`).
  - GPON OLT drivers (`Huawei`, `ZTE`, `VSOL`, `C-Data`, `BDCOM`): `[MOCKED]` (synthetic arrays, no transport).
  - Payment webhooks (bKash/Nagad/SSLCommerz): `[IMPLEMENTED & TESTED]` (mock HMAC + Redis SETNX); BEFTN settlement `[BLOCKED]`.

---

## 3. Completed Antigravity Batches on `feat/enterprise-gui-completion`
| SHA | Scope | Verification |
|---|---|---|
| `01739a3` | Initial independent assessment (`ANTIGRAVITY_INITIAL_ASSESSMENT.md`) + `antigravity_recon.sh` & `antigravity_evidence_suite.sh` | `bash -n`, `--dry-run`, secret scan `0` hits |
| `5c88ae1` | Fixed `AgentResourceTest` & `AgentCommissionResourceTest` tenant fixture collision, `DeleteAction` row bug, Pint, and PHPStan L8 on Agent policies | PHPUnit `8/8` (`62` assertions), Pint `6/6`, PHPStan L8 `0` errors |
| `c29eff6` + `861cbf3` | Added `SafeSshExecutor` + unit tests; eliminated OS command injection & `StrictHostKeyChecking=no` across all 5 SSH router drivers | PHPUnit `14/14` (`53` assertions), Pint `7/7`, PHPStan L8 `0` errors |
| `50d2a06` | Persisted `.agent/rules/enterprise-development.md`, `ANTIGRAVITY_PROJECT_CONTEXT.md`, `REMEDIATION_MATRIX.md`, `scripts/README.md`, and Part 15 gate runner | `bash -n` + `shellcheck` (`0` warnings), Part 15 baseline executed |
| `fbeee85` | PHPStan L8 Wave 1 (`123 -> 83`, `-40` errors): null-safety in `EmployeeDepartmentPolicy`, `DesignationPolicy`, `NetworkSyncController`; int/Carbon fixes in `SaasSubscriptionController`; CSV/null fixes in `BankReconciliationPage` | PHPStan L8 `0` errors on 5 files (`83` total), Pint `5/5`, PHPUnit `75/75` (`253` assertions) |
| `947b07a` | PHPStan L8 Wave 2 (`83 -> 38`, `-45` errors): 7 Models (`SupplierInvoice`, `Role`, `Payroll`, `Employee`, `DistributionBox`, `Region`, `Attendance`) + 10 Services (`SelfCarePortalService`, `RegionalMonitoringService`, `GenericHttpSmsDriver`, `TwilioSmsGateway`, `SmsService`, `FundTransferService`, `ProfitabilityService`, `NotificationReconciliationService`, `FraudDetectionService`, `IpamService`) | PHPStan L8 `0` errors on 17 files (`38` total), Pint `17/17`, PHPUnit `164/164` (`555` assertions) |
| `84dd9be` | PHPStan L8 Wave 3A (`38 -> 23`, `-15` errors): 6 API Controllers (`RbacManagementController`, `ExportController`, `SelfCarePortalController`, `CreditRiskController`, `BrandingController`) + missing `Subscriber::scopeByLocation()` | PHPStan L8 `0` errors on 7 files (`23` total), Pint `7/7`, PHPUnit `59/59` (`161` assertions) |
| *Wave 3B* | PHPStan L8 Wave 3B (`23 -> 0`, `-23` errors): 11 Filament pages/resources (`ImportBankStatementPage`, `NocCommandCenter`, `AttendanceResource`, `ListCustomer360`, `EmployeeAdvanceResource`, `EmployeeDepartmentResource`, `EmployeeLoanResource`, `OnuReplacementPage`, `ProvisionOnu`, `ViewPackageChange`, `PayrollResource`) | **Global PHPStan L8 `[OK] No errors` (`0` errors)**, Pint `11/11`, PHPUnit `26/26` (`150` assertions) |

---

## 4. Open Priorities & Release Gate Status
- **Release Verdict:** **NO-GO (BLOCKED)** — see `docs/audit/REMEDIATION_MATRIX.md` for full P0-1..P0-14 status.
- **Active Autonomous Queue (Category A):**
  1. Stabilize failing Filament tests (`10` failing + `2` timeout) and close missing Filament policy coverage (`16/47` resources).
  2. Resolve non-Citus `olts` RLS policy & Citus test lifecycle (`PostgresRlsIsolationTest`).
  3. Clear remaining Laravel Pint formatting issues across untouched files so global `./vendor/bin/pint --test` passes.
  4. Pin `phpVersion: 80300` in `backend/phpstan.neon` and align compose FreeRADIUS image references (`compose.demo.yml` / `compose.prod.yml`).
- **Awaiting Category B Approval:** `git push` of local commits, Composer security updates (`composer.lock`), persistent Docker/FreeRADIUS/Redis redeploys on user's Ubuntu server, and offline Citus table re-distribution.
