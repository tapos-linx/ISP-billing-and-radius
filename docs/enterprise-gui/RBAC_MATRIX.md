# HRM & Payroll RBAC Matrix
**Project:** ISP Billing & RADIUS — Enterprise GUI  
**Priority:** P0-11  
**Menu:** Menu #8 — HRM & Payroll  

## Overview
This matrix defines the Role-Based Access Control (RBAC) for all Human Resources and Payroll resources. **Strict confidentiality** is enforced: **salaries and payroll data are never exposed to technicians** (NocEngineer, ResellerAgent, etc.). Only SuperAdmin, BillingAuditor, and BillingClerk roles have access.

---

## Resource RBAC Summary

| Resource | Model | Viewable By | Create | Edit | Delete |
|----------|-------|-------------|--------|------|--------|
| **EmployeeResource** | `employee` | SuperAdmin, BillingAuditor, BillingClerk, Technicians (basic info only — salary fields hidden) | SuperAdmin, BillingAuditor, BillingClerk | SuperAdmin, BillingAuditor, BillingClerk | SuperAdmin only |
| **EmployeeDepartmentResource** | `employee_departments` | All roles with `employee_departments.view` permission | All roles with `employee_departments.create` permission | All roles with `employee_departments.update` permission | SuperAdmin or roles with `employee_departments.delete` |
| **DesignationResource** | `designations` | All roles with `designations.view` permission | All roles with `designations.create` permission | All roles with `designations.update` permission | SuperAdmin or roles with `designations.delete` |
| **AttendanceResource** | `attendances` | All roles with `attendance.view` permission | All roles with `attendance.create` permission | All roles with `attendance.update` permission | SuperAdmin or roles with `attendance.delete` |
| **LeaveResource** | `leaves` | All roles with `leaves.view` permission | All roles with `leaves.create` permission | All roles with `leaves.update` permission | SuperAdmin or roles with `leaves.delete` |
| **SalaryStructureResource** | `salary_structures` | **SuperAdmin, BillingAuditor, BillingClerk only** — **Technicians DENIED** | SuperAdmin, BillingAuditor, BillingClerk | SuperAdmin, BillingAuditor, BillingClerk | SuperAdmin only |
| **PayrollResource** | `payrolls` | **SuperAdmin, BillingAuditor, BillingClerk only** — **Technicians DENIED** | SuperAdmin, BillingAuditor, BillingClerk | SuperAdmin, BillingAuditor, BillingClerk | SuperAdmin only |

---

## Role-to-Permission Mapping

| Role | Employee | EmployeeDepartment | Designation | Attendance | Leave | SalaryStructure | Payroll |
|------|----------|-------------------|-------------|------------|-------|-----------------|---------|
| **SuperAdmin** | ✅ view/create/edit/delete | ✅ view/create/edit/delete | ✅ view/create/edit/delete | ✅ view/create/edit/delete | ✅ view/create/edit/delete | ✅ view/create/edit/delete | ✅ view/create/edit/delete |
| **TenantAdmin** | ❌ (hidden via `canViewAny`) | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ❌ (hidden) | ❌ (hidden) |
| **NocEngineer** | ❌ (salary fields hidden at policy level) | ❌ | ❌ | ✅ view/create/edit | ✅ view/create/edit | ❌ (hidden + policy block) | ❌ (hidden + policy block) |
| **ResellerAgent** | ❌ (salary fields hidden at policy level) | ❌ | ❌ | ✅ view/create/edit | ✅ view/create/edit | ❌ (hidden + policy block) | ❌ (hidden + policy block) |
| **BillingAuditor** | ✅ view (no salary fields) | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit |
| **BillingClerk** | ✅ view (no salary fields) | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit | ✅ view/create/edit |
| **Reseller** | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ |

---

## Negative RBAC Test Cases

The following test scenarios verify that **technicians and non-billing roles cannot access salary/payroll data**:

### Test 1: NocEngineer cannot view SalaryStructure resource
- **Action:** NocEngineer attempts to access `/salary-structures` in the Filament admin
- **Expected:** Resource is **hidden** from the navigation menu (`canViewAny()` returns `false`)
- **Policy fallback:** Even if directly accessed, `SalaryStructurePolicy::view()` returns `false`

### Test 2: NocEngineer cannot view Payroll resource
- **Action:** NocEngineer attempts to access `/payrolls` in the Filament admin
- **Expected:** Resource is **hidden** from the navigation menu (`canViewAny()` returns `false`)
- **Policy fallback:** Even if directly accessed, `PayrollPolicy::view()` returns `false`

### Test 3: BillingClerk can view SalaryStructure but not modify it beyond allowed fields
- **Action:** BillingClerk accesses the SalaryStructure resource
- **Expected:** Resource is visible, salary fields are editable, non-salary fields are also editable
- **Restriction:** Only `basic_salary`, `grade_pay`, `allowances`, `deductions`, `tax_slab`, `is_active` are editable

### Test 4: Technician cannot view any salary-related data in EmployeeResource
- **Action:** Technician views an Employee record in the Filament admin
- **Expected:** Employee basic info is visible, but **salary-related fields are omitted** from the form and table
- **Implementation:** `EmployeePolicy::view()` excludes salary data for non-billing roles

### Test 5: Payroll resource is invisible to non-billing roles
- **Action:** ResellerAgent attempts to access the Payroll resource
- **Expected:** Resource is **not visible** in the sidebar (`canViewAny()` returns `false`)
- **Policy:** `PayrollPolicy::viewAny()` restricts to `[SuperAdmin, BillingAuditor, BillingClerk]`

---

## RBAC Enforcement Layers

The confidentiality protection operates across **three layers**:

1. **Filament Navigation Layer** (`canViewAny()` in Resources)
   - Resources invisible to unauthorized roles in the sidebar
   - `SalaryStructureResource::canViewAny()` → only SuperAdmin/BillingAuditor/BillingClerk
   - `PayrollResource::canViewAny()` → only SuperAdmin/BillingAuditor/BillingClerk

2. **Policy Layer** (`*Policy.php` files)
   - `SalaryStructurePolicy::view()` → strict role check
   - `PayrollPolicy::view()` → strict role check
   - `EmployeePolicy::view()` → hides salary fields for non-billing roles
   - All policies registered in `AppServiceProvider::registerPolicies()`

3. **API Layer** (implicit via policy gates)
   - All controller actions use `Gate::allows()` 
   - RBACService cross-tenant isolation enforced
   - No salary data exposed via API to unauthorized roles

---

## Implementation Notes

- **`canViewAny()`** controls sidebar visibility in Filament
- **`Gate::allows()`** in resource authorization methods (consistent with `EmployeeLoanResource` pattern)
- **Policies** handle field-level and operation-level access control, registered in `AppServiceProvider::registerPolicies()`
- **Never modify** the policy logic to add technician access — the confidentiality requirement is strict
- All 7 resources follow the existing codebase patterns (see `EmployeeResource`, `EmployeeDepartmentResource` for reference)
- Negative test cases are in `backend/tests/Feature/HrmFeatureTest.php` (API layer)
- Filament resource-level negative RBAC tests are in `backend/tests/Feature/Filament/HrmResourceRbacTest.php`

### RbacService adjustments for P0-11

- Added `employees.view` to `NocEngineer` and `ResellerAgent` role permissions so `Gate::allows('viewAny', Employee::class)` resolves correctly.
- Safe because the `Employee` model carries **no salary/compensation fields** — salary data lives exclusively on `SalaryStructure` and `Payroll` models, which are strictly gated to `[SuperAdmin, BillingAuditor, BillingClerk]`.

---

## Checkpoint Sync (`0a709408`, 2026-12-19) — Additional Verified Controls

### Policies & API Authorization
- **`OnuPolicy` (`802a582c`):** Registered in `AppServiceProvider::registerPolicies()` — SuperAdmin full management; same-tenant TenantAdmin read-only; cross-tenant denied.
- **Procurement/Expense `deleteAny()` (`d3cab0f8`):** Added missing `deleteAny()` and SuperAdmin cross-tenant support to `ExpensePolicy`, `VendorPolicy`, `PurchaseOrderPolicy`, `SupplierInvoicePolicy`, and `ExpenseCategoryPolicy`.
- **HRM/Payroll `TenantScope` (`c3baa994`):** Added `TenantScope` to `SalaryStructure`, `Payroll`, `Attendance`, and `Leave` (closing cross-tenant API/model leakage).
- **`AgentCommissionController::store()` Fail-Closed Tenant Check (`fa3a05ea`):** Throws `\RuntimeException` instead of falling back to `tenant_id = 1` when `$agent->employee` or `tenant_id` is missing.
- **Financial & Immutable Ledger Policies (`577fc830`, 2026-12-20):** Added & registered fail-closed tenant-scoped `BankStatementPolicy`, `BankStatementLinePolicy`, `LedgerAccountPolicy`, and append-only `LedgerEntryPolicy` (`update`/`delete`/`deleteAny` unconditionally `false`, even for `SuperAdmin`). Verified by `GuiRoutesAndFinancialPoliciesTest` (`41/41`, `346` assertions on `PHP 8.3.38`).
- **100% Active Filament Resource Policy Coverage (`49/49`, `48` policy classes, 2026-12-20):** Added fail-closed `BeftnBatchPolicy` + fail-closed `canAccess()` & `resolveTenantId()` on `BankReconciliationPage` / `ImportBankStatementPage` (`278f1112`).
- **100% Custom Filament Page Access Control (`5/5` pages, 2026-12-20):** Added fail-closed `canAccess()` (plus tenant-scoped queries/actions) to `NocCommandCenter`, `IpamDashboard`, and `IpamDashboard/Pages/IndexPage` (`f9ace7f9`). Verified by `FilamentPageAccessTest`.
- **100% Filament Widget Authorization & Tenant Scoping (`2/2` widgets, 2026-12-20):** Added fail-closed `canView()` to `AiCopilotDrawerWidget` and `NocTelemetryStripWidget` (`11fbcc7e`).
- **API Route Authorization Hardening (18 routes, `394bb95f`, 2026-12-20):** Hardened **6** previously unauthenticated Read/Ops routes behind `auth.token` + `role:`/`permission:` middleware (`POST /webhooks/dispatch` → `role:SuperAdmin,TenantAdmin`), added `role:`/`permission:` middleware to all **12** previously auth-only routes (`POST /jobs/expire-overdue` → `role:SuperAdmin,TenantAdmin`, fixed missing `$tenantId` arg to `ExpireOverdueSubscribersJob::dispatch($tenantId)`), verified by `ApiRouteAuthorizationHardeningTest` (**`114/114`, `529` assertions** on `PHP 8.3.38`).
- **Fail-Closed M2M Authentication (`13/13` telemetry/ingest/signaling routes, `auth.m2m`, 2026-12-20):** Added `App\Http\Middleware\AuthenticateMachineIngest` (`auth.m2m` alias) reading `services.m2m_ingest.secret` (`/run/secrets/m2m_ingest_secret` or `M2M_INGEST_SECRET`, default `null` — fails closed `503` when unset). Accepts HMAC-SHA256 (`X-Ingest-Timestamp` ±300s + `X-Ingest-Signature`) or constant-time `X-Machine-Token` on all `13` M2M routes (`/anycast/nodes/{code}/health`, `/cpe/alarms/event`, `/enterprise/circuits/{id}/samples`, `/hotspot/vouchers/auth-verify`, `/hotspot/vouchers/{code}/consume`, `/ipdr/ingest`, `/netflow/ingest`, `/network/bgp/peers/{id}/telemetry`, `/network/dns/evaluate`, `/sip/authorize-invite`, `/sip/process-bye`, `/sip/release-reservation`, `/voip/cdrs`). Verified by `M2mIngestAuthTest` + full suite (**`713/713`, `72,457` assertions**).
- **Zero Hardcoded Tenant Fallbacks (`4bfbec4d`, `b4f14726`, `7aed2058`, `b11dec0a`, 2026-12-20):** **`132/132`** hardcoded `?? 1` / `: 1` tenant fallbacks eliminated across **ALL of `backend/app/`** (`0` code matches remaining), permanently enforced by `StrictTenantFallbackGuardTest`.
- **Bearer Token Auth Endpoints (`AuthController`, 2026-12-20):** `POST /api/v1/auth/login` (`throttle:auth-endpoints` `10/min/IP`, `Hash::check()`, fail-closed `403` for null-tenant non-`SuperAdmin`, stores HMAC-SHA256-hashed `users.api_token`, zero password/token leaks), `GET /api/v1/auth/me` (`auth.token`), `POST /api/v1/auth/logout` (`auth.token`, revokes token immediately). Verified by `ApiAuthLoginTest` + `ApiRouteAuthorizationHardeningTest` + `M2mIngestAuthTest` (**`12/12`, `168` assertions** on `PHP 8.3.38`).

### Database Role Least-Privilege (`isp_app`, `2f2eb3fe`, `85e822c5`, `ba5563df`)
- **Runtime services (`laravel_bss_oss`, `freeradius_aaa`):** Authenticate to `citus_master` as **`isp_app`** (`LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT NOREPLICATION NOBYPASSRLS`; `rolsuper=f, rolbypassrls=f` confirmed live and propagated to `citus_worker_1` & `citus_worker_2`).
- **Table grants:** `DELETE, INSERT, SELECT, UPDATE` on `public` tables (`INSERT, SELECT` only on append-only `billing_audit_logs`); `USAGE, SELECT` on sequences; no `CREATE` on `public`.
- **Admin/DDL role (`isp_admin`):** Reserved strictly for cluster bootstrap, migrations, and backup/admin tooling — never runtime app/RADIUS traffic.
