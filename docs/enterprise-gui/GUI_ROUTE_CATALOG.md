# GUI Route Catalog — Live Enterprise GUI Inventory

**Project:** ISP Billing & RADIUS — Carrier-Grade BSS/OSS Platform  
**Last Audited (UTC):** 2026-12-20  
**Branch / Verified SHA:** `feat/enterprise-gui-completion` @ `05b69c8d`  
**Source of Truth:** Live `docker exec laravel_bss_oss php artisan route:list --json` + `backend/app/Filament/`  
**Route Totals:** **`518` total routes** — **`157` Filament `/admin` routes**, **`339` `/api/` routes**, **`22` web/other routes**  
**Filament Surface:** **`49` Resources** (+ `IpamDashboard` resource directory), **`3` custom Pages**, **`2` Widgets**, **`48` dedicated Policies** *(incl. kept `OltDevicePolicy` for `@deprecated` `OltDevice`)* covering **`49/49 (100%)`** active resources *(47 direct Eloquent models + `Customer360Resource` → `SubscriberPolicy` + `JournalEntryResource` → `JournalEntryPolicy`)*

> This document supersedes the stale `2026-12-16` catalog which referenced 22+ non-existent resource classes.

---

## 1. Part 5 — 10 P0 Core GUI Modules Reconciliation

| # | Part 5 P0 Module | Status | Filament Resources / Pages | Admin / API Routes | Key Tests | Verified Gaps / Caveats |
|---:|---|---|---|---:|---|---|
| 1 | **Inventory** | **`[IMPLEMENTED & TESTED]`** | `InventoryWarehouseResource`, `InventoryResource`, `InventoryMovementResource`, `PurchaseOrderResource`, `VendorResource`, `SupplierInvoiceResource` | 16 / 19 | `InventoryGuiFeatureTest`, `ExpenseVendorPurchaseManagementTest`, `FieldOpsAndCpeTest` | All 6 resources have dedicated Policies (`6/6`). |
| 2 | **Accounting** | **`[PARTIAL]`** | `LedgerAccountResource`, `LedgerEntryResource`, `JournalEntryResource`, `ExpenseCategoryResource`, `ExpenseResource`, `SupplierInvoiceResource` | 13 / 5 | `AccountingGuiTest`, `DoubleEntryLedgerAndComplianceTest`, `GuiRoutesAndFinancialPoliciesTest`, `PolicyCoverageTest` | `LedgerAccountPolicy`, immutable `LedgerEntryPolicy`, and immutable `JournalEntryPolicy` registered; **2 dead route refs fixed**; `JournalEntryResource` remains `$model = null` (backed by `JournalEntryPolicy`). |
| 3 | **IPAM** | **`[IMPLEMENTED & TESTED]`** | `IpPoolResource`, `IpAssignmentResource`, `CgnatLogResource`, `IpamDashboard` | 11 / 11 | `IpamTenantIsolationTest`, `NetworkOperationsAndIpamTest`, `CgnatLogResourceTest`, `GuiRoutesAndFinancialPoliciesTest`, `PolicyCoverageTest` | `IpPoolPolicy` & append-only `IpAssignmentHistoryPolicy` registered (`4/4` covered); **dead route ref fixed** (`IpPoolResource::getUrl('create')`). |
| 4 | **HRM / Payroll** | **`[IMPLEMENTED & TESTED]`** | `EmployeeResource`, `EmployeeDepartmentResource`, `DesignationResource`, `AttendanceResource`, `LeaveResource`, `SalaryStructureResource`, `PayrollResource`, `EmployeeLoanResource`, `EmployeeAdvanceResource` | 27 / 18 | `HrmResourceRbacTest`, `HrmFeatureTest`, `EmployeeAdvanceResourceTest`, `EmployeeLoanResourceTest` | All 9 resources have dedicated Policies (`9/9`). |
| 5 | **Branch / Zone / Subzone** | **`[IMPLEMENTED & TESTED]`** | `BranchResource`, `ZoneResource`, `SubzoneResource`, `DistributionBoxResource` | 12 / 6 | `GeographicHierarchyFeatureTest`, `Api/GeographicHierarchyTest`, `TenStage5ResourcesIsolationTest`, `PolicyCoverageTest` | All 4 fail-closed tenant-scoped Policies registered (`BranchPolicy`, `ZonePolicy`, `SubzonePolicy`, `DistributionBoxPolicy`). |
| 6 | **Customer 360** | **`[IMPLEMENTED & TESTED]`** | `Customer360Resource`, `SubscriberResource`, `SubscriptionResource`, `TicketResource`, `PackageChangeResource` | 4 / 11 | `Customer360ResourceTest`, `SubscriptionResourceTest`, `TicketResourceTest` | `Customer360Resource` has no `$model` / dedicated Policy (uses `Subscriber`/`TenantScope`). |
| 7 | **OLT / ONU** | **`[MOCKED]`** | `OltResource` *(sole canonical `/admin/{tenant}/olts`)*, `OnuResource` (incl. `provision`, `replacement`), `NasResource`, `NocCommandCenter` | 10 / 2 | `OltResourceTest`, `OltManagerServiceTest`, `OnuProvisioningResourceTest`, `TenStage5ResourcesIsolationTest`, `GuiRoutesAndFinancialPoliciesTest` | Duplicate `OltDeviceResource` retired (non-destructive; `olt_devices` table & `@deprecated` model retained); fixed missing `Olt::tenant()` relation (`500` under Filament tenancy); **dead route ref fixed** (`NocCommandCenter.php:233`). All 5 GPON drivers still have `real_transport=False`. |
| 8 | **Employee / Technician (FieldOps)** | **`[IMPLEMENTED & TESTED]`** | `EmployeeResource`, `AttendanceResource`, `WorkOrderResource` (`Operations`, sort `2`), **`FieldTechnicianResource`** (`Operations`, sort `3`) | — | `FieldMobileEndpointsTest`, `FieldTechnicianResourceTest`, `WorkOrderResourceTest`, `PolicyCoverageTest` (`49/49`), `FieldOpsAndCpeTest`, `NetworkAndFieldIntelligenceTest` | Admin GUI COMPLETE (`Employee`, `WorkOrder`, `FieldTechnician` — `49/49` Policies); all 3 `field-mobile/*` endpoints (`scan-qr` w/ ONU fallback, idempotent `sync-offline`, Haversine `nearest-technician`) real DB-backed, `permission:nas.view`, fail-closed tenant-scoped & tested (`30/30`). |
| 9 | **Payment Reconciliation** | **`[PARTIAL]`** | `BankStatementResource`, `BankStatementLineResource`, `PaymentResource`, **`BeftnBatchResource`** (`BeftnBatchPolicy`), `BankReconciliationPage`, `ImportBankStatementPage` | 14 / 13 | `BankReconciliationSecurityAndBeftnTest`, `P010/BankReconciliationTest`, `PaymentResourceTest`, `HaAndBankingTest` | Fail-closed `canAccess()` & zero `?? 1` tenant fallbacks on both reconciliation pages; `DirectDebitClearingService` (ISO 20022 XML/returns) + `BeftnBatchResource` implemented & tested. Live bank SFTP/API transport remains external **`[BLOCKED]` / `[MOCKED]`**. |
| 10 | **Customer / Reseller Mobile Workflows** | **`[PARTIAL]`** | `ResellerResource`, `AgentResource`, `AgentCommissionResource`, `mobile/` React Native app (`DashboardScreen.tsx`, 4 components) | 8 / 34 | `MobileSelfCareAndPushTest`, `ResellerResourceTest`, `AgentResourceTest`, `AgentCommissionResourceTest`, `TwoFactorTest` | Subscriber mobile self-care API + UI built; **no reseller mobile screen** (Filament web only); `mobile/package-lock.json` has `39` HIGH/CRITICAL `Trivy` findings (Expo SDK upgrade branch open). |

---

## 2. Live Filament Resources (49 Total)

| Resource | Model | Navigation Group (Sort) | Policy | Route (`/admin/{tenant}/...`) |
|---|---|---|---|---|
| `AgentCommissionResource` | `AgentCommission` | Human Resources (1) | Y | `agent-commissions` |
| `AgentResource` | `Agent` | Human Resources (0) | Y | `agents` |
| `AttendanceResource` | `Attendance` | Operations (1) | Y | `attendances` |
| `BankStatementLineResource` | `BankStatementLine` | Financial Accounting (2) | Y | `bank-statement-lines` |
| `BankStatementResource` | `BankStatement` | Financial Accounting (1) | Y | `bank-statements` |
| `BeftnBatchResource` | `BeftnBatch` | Financial Accounting (4) | Y | `beftn-batches` |
| `BranchResource` | `Branch` | Geographic Hierarchy (3) | Y | `branches` |
| `CgnatLogResource` | `CgnatBinding` | Configuration (3) | Y | `cgnat-logs` |
| `Customer360Resource` | *(composite / none)* | Customer (1) | Y *(SuperAdmin + `SubscriberPolicy`)* | `customer360s` |
| `DesignationResource` | `Designation` | Human Resources (6) | Y | `designations` |
| `DistributionBoxResource` | `DistributionBox` | Geographic Hierarchy (4) | Y | `distribution-boxes` |
| `EmployeeAdvanceResource` | `EmployeeAdvance` | Human Resources (10) | Y | `employee-advances` |
| `EmployeeDepartmentResource` | `EmployeeDepartment` | Human Resources (7) | Y | `employee-departments` |
| `EmployeeLoanResource` | `EmployeeLoan` | Human Resources (9) | Y | `employee-loans` |
| `EmployeeResource` | `Employee` | Human Resources (8) | Y | `employees` |
| `ExpenseCategoryResource` | `ExpenseCategory` | Financial Accounting (1) | Y | `expense-categories` |
| `ExpenseResource` | `Expense` | Financial Accounting (2) | Y | `expenses` |
| `FieldTechnicianResource` | `FieldTechnician` | Operations (3) | Y | `field-technicians` |
| `InventoryMovementResource` | `InventoryMovement` | Inventory & Procurement (3) | Y | `inventory-movements` |
| `InventoryResource` | `InventoryItem` | Inventory & Procurement (2) | Y | `inventories` |
| `InventoryWarehouseResource` | `InventoryWarehouse` | Inventory & Procurement (1) | Y | `inventory-warehouses` |
| `InvoiceResource` | `Invoice` | Billing (2) | Y | `invoices` |
| `IpAssignmentResource` | `IpAssignmentHistory` | Network & IPAM (2) | Y *(append-only)* | `ip-assignments` |
| `IpPoolResource` | `IpPool` | Network & IPAM (1) | Y | `ip-pools` |
| `JournalEntryResource` | `null` *(backed by `JournalEntry`)* | Financial Accounting (3) | Y *(append-only)* | `journal-entries` |
| `LeaveResource` | `Leave` | Human Resources (4) | Y | `leaves` |
| `LedgerAccountResource` | `LedgerAccount` | Financial Accounting (1) | Y | `ledger-accounts` |
| `LedgerEntryResource` | `LedgerEntry` | Financial Accounting (2) | Y | `ledger-entries` |
| `NasResource` | `Nas` | Network (1) | Y | `nas` |
| `OltResource` | `Olt` | Network (1) | Y | `olts` *(sole canonical OLT route; `OltDeviceResource` retired)* |
| `OnuResource` | `Onu` | Network (3) | Y | `onus` *(+ `/provision`, `/replacement`)* |
| `PackageChangeResource` | `PackageChange` | Configuration (9) | Y *(append-only)* | `package-changes` |
| `PackageResource` | `Package` | Configuration (2) | Y | `packages` |
| `PaymentResource` | `Payment` | Billing (3) | Y | `payments` |
| `PayrollResource` | `Payroll` | Human Resources (2) | Y | `payrolls` |
| `PurchaseOrderResource` | `PurchaseOrder` | Inventory & Procurement (1) | Y | `purchase-orders` |
| `ResellerResource` | `User` | Administration (2) | Y | `resellers` |
| `SalaryStructureResource` | `SalaryStructure` | Human Resources (3) | Y | `salary-structures` |
| `SubscriberResource` | `Subscriber` | Billing (1) | Y | `subscribers` |
| `SubscriptionResource` | `Subscriber` | Billing (1) | Y | `subscriptions` |
| `SubzoneResource` | `Subzone` | Geographic Hierarchy (2) | Y | `subzones` |
| `SupplierInvoiceResource` | `SupplierInvoice` | Financial Accounting (3) | Y | `supplier-invoices` |
| `TenantResource` | `Tenant` | Administration (1) | Y | `tenants` |
| `TicketResource` | `Ticket` | Billing (3) | Y | `tickets` |
| `VendorResource` | `Vendor` | Administration (3) | Y | `vendors` |
| `VoucherResource` | `HotspotVoucher` | Billing (3) | Y *(VoucherPolicy)* | `vouchers` |
| `WebhookSubscriptionResource` | `WebhookSubscription` | Webhooks (5) | Y | `webhook-subscriptions` |
| `WorkOrderResource` | `WorkOrder` | Operations (2) | Y | `work-orders` |
| `ZoneResource` | `Zone` | Geographic Hierarchy (1) | Y | `zones` |

### Additional Live Admin Pages, Resource Folders & Widgets

| Type | Class | Live Route / Mount |
|---|---|---|
| Page | `App\Filament\Pages\NocCommandCenter` | `GET /admin/{tenant}/noc` (`filament.admin.pages.noc`) — *fail-closed `canAccess()` (`SuperAdmin`, `TenantAdmin`, `NocEngineer`)* |
| Page | `App\Filament\BankReconciliation\BankReconciliationPage` | `GET /admin/{tenant}/bank-reconciliation-page` — *fail-closed `canAccess()` (`SuperAdmin`, `TenantAdmin`, `BillingAuditor`, `BillingClerk`), zero `?? 1`* |
| Page | `App\Filament\BankReconciliation\Pages\ImportBankStatementPage` | `GET /admin/{tenant}/import-bank-statement-page` — *fail-closed `canAccess()`, zero `?? 1`* |
| Resource Folder | `App\Filament\Resources\IpamDashboard` | `GET /admin/{tenant}/ipam-dashboard/ipam-dashboards` — *fail-closed `canAccess()` + `IpPoolPolicy` (`SuperAdmin`, `TenantAdmin`, `NocEngineer`)* |
| Widget | `App\Filament\Widgets\AiCopilotDrawerWidget` | Embedded widget |
| Widget | `App\Filament\Widgets\NocTelemetryStripWidget` | Embedded widget |
| Auth / Dashboard | Filament Core | `GET /admin/login`, `POST /admin/logout`, `GET /admin/{tenant}` |
| Web NOC | Blade/Controller | `GET /noc/carrier`, `GET /noc/dashboard`, `GET /noc/resources/{resource}` |

---

## 3. Remediated Dead Route References & Remaining Hygiene Findings

### Dead `route()` Calls — **All `4/4` Fixed** (`GuiRoutesAndFinancialPoliciesTest`)

| File & Line | Previous (Dead) Route Name | Remediation |
|---|---|---|
| `app/Filament/Resources/LedgerEntryResource.php:258` | `filament.admin.resources.ledger-entry-resource.index` | Replaced with `static::getUrl('index')` (tenant-aware) |
| `app/Filament/Resources/LedgerEntryResource.php:266` | `filament.admin.resources.ledger-entry-resource.index` | Replaced with `static::getUrl('index')` (tenant-aware) |
| `app/Filament/Resources/IpPoolResource/Pages/ListIpPools.php:24` | `filament.resources.ip-pools.create` | Replaced with `fn (): string => IpPoolResource::getUrl('create')` |
| `app/Filament/Pages/NocCommandCenter.php:233` | `filament.admin.resources.network-alarms.edit` | Replaced with safe in-place Filament `Notification` action |

### Policy Coverage — **`49/49 (100%)` Active Resources** (`PolicyCoverageTest`)
`0` missing Policies. `BeftnBatchPolicy` added with `BeftnBatchResource`; duplicate `OltDeviceResource` retired (keeping `OltDevice` `@deprecated` + `OltDevicePolicy` + migration `2026_12_13_000001` non-destructively; canonical OLT route is `/admin/{tenant}/olts`). Model-less `Customer360Resource` is locked to `SuperAdmin` and backed by `SubscriberPolicy`; `JournalEntryResource` (`$model = null`) is backed by `JournalEntryPolicy`.

### Stray Backup Files in `backend/app/Filament/Resources/` — **Removed (`3/3`)**
Deleted: `JournalEntryResource.php.bak`, `JournalEntryResource.php.fixed`, `WebhookSubscriptionResource.php.bak`.
