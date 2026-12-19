# GUI Route Catalog — Live Enterprise GUI Inventory

**Project:** ISP Billing & RADIUS — Carrier-Grade BSS/OSS Platform  
**Last Audited (UTC):** 2026-12-20  
**Branch / Verified SHA:** `feat/enterprise-gui-completion` @ `05b69c8d`  
**Source of Truth:** Live `docker exec laravel_bss_oss php artisan route:list --json` + `backend/app/Filament/`  
**Route Totals:** **`518` total routes** — **`157` Filament `/admin` routes**, **`339` `/api/` routes**, **`22` web/other routes**  
**Filament Surface:** **`47` Resources** (+ `IpamDashboard` resource directory), **`3` custom Pages**, **`2` Widgets**, **`36` dedicated Policies** covering **`37/47`** resources (`10/47` remaining)

> This document supersedes the stale `2026-12-16` catalog which referenced 22+ non-existent resource classes.

---

## 1. Part 5 — 10 P0 Core GUI Modules Reconciliation

| # | Part 5 P0 Module | Status | Filament Resources / Pages | Admin / API Routes | Key Tests | Verified Gaps / Caveats |
|---:|---|---|---|---:|---|---|
| 1 | **Inventory** | **`[IMPLEMENTED & TESTED]`** | `InventoryWarehouseResource`, `InventoryResource`, `InventoryMovementResource`, `PurchaseOrderResource`, `VendorResource`, `SupplierInvoiceResource` | 16 / 19 | `InventoryGuiFeatureTest`, `ExpenseVendorPurchaseManagementTest`, `FieldOpsAndCpeTest` | All 6 resources have dedicated Policies (`6/6`). |
| 2 | **Accounting** | **`[PARTIAL]`** | `LedgerAccountResource`, `LedgerEntryResource`, `JournalEntryResource`, `ExpenseCategoryResource`, `ExpenseResource`, `SupplierInvoiceResource` | 13 / 5 | `AccountingGuiTest`, `DoubleEntryLedgerAndComplianceTest`, `GuiRoutesAndFinancialPoliciesTest` | `LedgerAccountPolicy` & immutable `LedgerEntryPolicy` added; **2 dead route refs fixed** (`static::getUrl('index')`); `JournalEntryResource` still has `$model = null` / no dedicated Policy. |
| 3 | **IPAM** | **`[PARTIAL]`** | `IpPoolResource`, `IpAssignmentResource`, `CgnatLogResource`, `IpamDashboard` | 11 / 11 | `IpamTenantIsolationTest`, `NetworkOperationsAndIpamTest`, `CgnatLogResourceTest`, `GuiRoutesAndFinancialPoliciesTest` | `IpPoolResource` & `IpAssignmentResource` lack Policies; **dead route ref fixed** (`IpPoolResource::getUrl('create')`); `IpamDashboard` mounts at `/admin/{tenant}/ipam-dashboard/ipam-dashboards`. |
| 4 | **HRM / Payroll** | **`[IMPLEMENTED & TESTED]`** | `EmployeeResource`, `EmployeeDepartmentResource`, `DesignationResource`, `AttendanceResource`, `LeaveResource`, `SalaryStructureResource`, `PayrollResource`, `EmployeeLoanResource`, `EmployeeAdvanceResource` | 27 / 18 | `HrmResourceRbacTest`, `HrmFeatureTest`, `EmployeeAdvanceResourceTest`, `EmployeeLoanResourceTest` | All 9 resources have dedicated Policies (`9/9`). |
| 5 | **Branch / Zone / Subzone** | **`[PARTIAL]`** | `BranchResource`, `ZoneResource`, `SubzoneResource`, `DistributionBoxResource` | 12 / 6 | `GeographicHierarchyFeatureTest`, `Api/GeographicHierarchyTest`, `TenStage5ResourcesIsolationTest` | **All 4 lack dedicated Policy classes** (`0/4`). |
| 6 | **Customer 360** | **`[IMPLEMENTED & TESTED]`** | `Customer360Resource`, `SubscriberResource`, `SubscriptionResource`, `TicketResource`, `PackageChangeResource` | 4 / 11 | `Customer360ResourceTest`, `SubscriptionResourceTest`, `TicketResourceTest` | `Customer360Resource` has no `$model` / dedicated Policy (uses `Subscriber`/`TenantScope`). |
| 7 | **OLT / ONU** | **`[MOCKED]`** | `OltResource`, `OltDeviceResource`, `OnuResource` (incl. `provision`, `replacement`), `NasResource`, `NocCommandCenter` | 14 / 2 | `OltResourceTest`, `OltDeviceResourceTest`, `OnuProvisioningResourceTest`, `GuiRoutesAndFinancialPoliciesTest` | UI/CRUD tested & `4/4` Policies present, **dead route ref fixed** (`NocCommandCenter.php:233` safe in-place `Notification` action), **but** all 5 GPON drivers (`Bdcom`, `Cdata`, `Huawei`, `Vsol`, `Zte`) have `real_transport=False`. `OltResource`/`OltDeviceResource` duplicated. |
| 8 | **Employee / Technician (FieldOps)** | **`[PARTIAL]`** | `EmployeeResource`, `AttendanceResource` (no dedicated `WorkOrderResource`/`FieldTechnicianResource` GUI) | — | `FieldOpsAndCpeTest`, `NetworkAndFieldIntelligenceTest` | Employee GUI tested; no Filament WorkOrder UI; `field-mobile/*` (QR scan, offline sync, nearest tech) remain **`[MOCKED]`**. |
| 9 | **Payment Reconciliation** | **`[PARTIAL]`** | `BankStatementResource`, `BankStatementLineResource`, `PaymentResource`, `BankReconciliationPage`, `ImportBankStatementPage` | 11 / 13 | `P010/BankReconciliationTest`, `PaymentResourceTest`, `HaAndBankingTest`, `GuiRoutesAndFinancialPoliciesTest` | `BankStatementPolicy` & `BankStatementLinePolicy` added (fail-closed tenant-scoped); BEFTN clearing settlement remains **`[DESIGNED ONLY]`** / external bank dependency. |
| 10 | **Customer / Reseller Mobile Workflows** | **`[PARTIAL]`** | `ResellerResource`, `AgentResource`, `AgentCommissionResource`, `mobile/` React Native app (`DashboardScreen.tsx`, 4 components) | 8 / 34 | `MobileSelfCareAndPushTest`, `ResellerResourceTest`, `AgentResourceTest`, `AgentCommissionResourceTest`, `TwoFactorTest` | Subscriber mobile self-care API + UI built; **no reseller mobile screen** (Filament web only); `mobile/package-lock.json` has `39` HIGH/CRITICAL `Trivy` findings (Expo SDK upgrade branch open). |

---

## 2. Live Filament Resources (47 Total)

| Resource | Model | Navigation Group (Sort) | Policy | Route (`/admin/{tenant}/...`) |
|---|---|---|---|---|
| `AgentCommissionResource` | `AgentCommission` | Human Resources (1) | Y | `agent-commissions` |
| `AgentResource` | `Agent` | Human Resources (0) | Y | `agents` |
| `AttendanceResource` | `Attendance` | Operations (1) | Y | `attendances` |
| `BankStatementLineResource` | `BankStatementLine` | Financial Accounting (2) | Y | `bank-statement-lines` |
| `BankStatementResource` | `BankStatement` | Financial Accounting (1) | Y | `bank-statements` |
| `BranchResource` | `Branch` | Geographic Hierarchy (3) | **N** | `branches` |
| `CgnatLogResource` | `CgnatBinding` | Configuration (3) | Y | `cgnat-logs` |
| `Customer360Resource` | *(composite / none)* | Customer (1) | **N** | `customer360s` |
| `DesignationResource` | `Designation` | Human Resources (6) | Y | `designations` |
| `DistributionBoxResource` | `DistributionBox` | Geographic Hierarchy (4) | **N** | `distribution-boxes` |
| `EmployeeAdvanceResource` | `EmployeeAdvance` | Human Resources (10) | Y | `employee-advances` |
| `EmployeeDepartmentResource` | `EmployeeDepartment` | Human Resources (7) | Y | `employee-departments` |
| `EmployeeLoanResource` | `EmployeeLoan` | Human Resources (9) | Y | `employee-loans` |
| `EmployeeResource` | `Employee` | Human Resources (8) | Y | `employees` |
| `ExpenseCategoryResource` | `ExpenseCategory` | Financial Accounting (1) | Y | `expense-categories` |
| `ExpenseResource` | `Expense` | Financial Accounting (2) | Y | `expenses` |
| `InventoryMovementResource` | `InventoryMovement` | Inventory & Procurement (3) | Y | `inventory-movements` |
| `InventoryResource` | `InventoryItem` | Inventory & Procurement (2) | Y | `inventories` |
| `InventoryWarehouseResource` | `InventoryWarehouse` | Inventory & Procurement (1) | Y | `inventory-warehouses` |
| `InvoiceResource` | `Invoice` | Billing (2) | Y | `invoices` |
| `IpAssignmentResource` | `IpAssignmentHistory` | Network & IPAM (2) | **N** | `ip-assignments` |
| `IpPoolResource` | `IpPool` | Network & IPAM (1) | **N** | `ip-pools` |
| `JournalEntryResource` | `null` | Financial Accounting (3) | **N** | `journal-entries` |
| `LeaveResource` | `Leave` | Human Resources (4) | Y | `leaves` |
| `LedgerAccountResource` | `LedgerAccount` | Financial Accounting (1) | Y | `ledger-accounts` |
| `LedgerEntryResource` | `LedgerEntry` | Financial Accounting (2) | Y | `ledger-entries` |
| `NasResource` | `Nas` | Network (1) | Y | `nas` |
| `OltDeviceResource` | `OltDevice` | Network (1) | Y | `olt-devices` *(dup of `OltResource`)* |
| `OltResource` | `Olt` | Network (1) | Y | `olts` |
| `OnuResource` | `Onu` | Network (3) | Y | `onus` *(+ `/provision`, `/replacement`)* |
| `PackageChangeResource` | `PackageChange` | Configuration (9) | **N** | `package-changes` |
| `PackageResource` | `Package` | Configuration (2) | **N** | `packages` |
| `PaymentResource` | `Payment` | Billing (3) | Y | `payments` |
| `PayrollResource` | `Payroll` | Human Resources (2) | Y | `payrolls` |
| `PurchaseOrderResource` | `PurchaseOrder` | Inventory & Procurement (1) | Y | `purchase-orders` |
| `ResellerResource` | `User` | Administration (2) | Y | `resellers` |
| `SalaryStructureResource` | `SalaryStructure` | Human Resources (3) | Y | `salary-structures` |
| `SubscriberResource` | `Subscriber` | Billing (1) | Y | `subscribers` |
| `SubscriptionResource` | `Subscriber` | Billing (1) | Y | `subscriptions` |
| `SubzoneResource` | `Subzone` | Geographic Hierarchy (2) | **N** | `subzones` |
| `SupplierInvoiceResource` | `SupplierInvoice` | Financial Accounting (3) | Y | `supplier-invoices` |
| `TenantResource` | `Tenant` | Administration (1) | Y | `tenants` |
| `TicketResource` | `Ticket` | Billing (3) | Y | `tickets` |
| `VendorResource` | `Vendor` | Administration (3) | Y | `vendors` |
| `VoucherResource` | `HotspotVoucher` | Billing (3) | Y *(VoucherPolicy)* | `vouchers` |
| `WebhookSubscriptionResource` | `WebhookSubscription` | Webhooks (5) | Y | `webhook-subscriptions` |
| `ZoneResource` | `Zone` | Geographic Hierarchy (1) | **N** | `zones` |

### Additional Live Admin Pages, Resource Folders & Widgets

| Type | Class | Live Route / Mount |
|---|---|---|
| Page | `App\Filament\Pages\NocCommandCenter` | `GET /admin/{tenant}/noc` (`filament.admin.pages.noc`) |
| Page | `App\Filament\BankReconciliation\BankReconciliationPage` | `GET /admin/{tenant}/bank-reconciliation-page` |
| Page | `App\Filament\BankReconciliation\Pages\ImportBankStatementPage` | `GET /admin/{tenant}/import-bank-statement-page` |
| Resource Folder | `App\Filament\Resources\IpamDashboard` | `GET /admin/{tenant}/ipam-dashboard/ipam-dashboards` |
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

### Remaining Missing Dedicated Policy Classes (`10/47`)
`BranchResource`, `Customer360Resource`, `DistributionBoxResource`, `IpAssignmentResource`, `IpPoolResource`, `JournalEntryResource`, `PackageChangeResource`, `PackageResource`, `SubzoneResource`, `ZoneResource`.

*(Note: `VoucherResource` uses already-registered `VoucherPolicy` on `HotspotVoucher`, and `BankStatementPolicy`, `BankStatementLinePolicy`, `LedgerAccountPolicy`, `LedgerEntryPolicy` were added in this batch.)*

### Stray Backup Files in `backend/app/Filament/Resources/` — **Removed (`3/3`)**
Deleted: `JournalEntryResource.php.bak`, `JournalEntryResource.php.fixed`, `WebhookSubscriptionResource.php.bak`.
