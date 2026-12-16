# GUI Route Catalog — Enterprise GUI (P0-1 through P0-16)

**Project:** ISP Billing & RADIUS — Carrier-Grade BSS/OSS Platform  
**Date:** 2026-12-16  
**Scope:** All Filament admin panel routes and API endpoints for P0-1 through P0-16  
**Navigation Groups:** Defined per module; all tenant-scoped via `BelongsToTenant` + `TenantScope`

---

## Navigation Structure

| Group | Sort | Resources | P0 Criteria |
|-------|------|-----------|-------------|
| **Billing & Invoicing** | 10 | InvoiceResource, CreditNoteResource, VoidResource, RefundResource | P0-1 |
| **Dunning & Collections** | 20 | DunningEventResource, DunningPipelineResource, WalledGardenPoolResource | P0-2 |
| **Plan Management** | 30 | PlanChangeResource, ProrataCalculationResource | P0-3 |
| **Enterprise Billing** | 40 | EnterpriseCircuitResource, PercentileBillingResource, SLAReporterResource | P0-4, P0-11 |
| **Cash Operations** | 50 | CashShiftResource, CashCollectionResource | P0-5 |
| **Banking & Reconciliation** | 60 | BankStatementResource, ReconciliationMatchResource, BeftnBatchResource | P0-6, P0-7 |
| **Compliance & Reporting** | 70 | VatMushakReportResource, ECaFSubmissionResource | P0-8 |
| **Reseller Management** | 80 | ResellerWalletResource, ResellerTransactionResource, CommissionResource | P0-9 |
| **Promotions** | 90 | PromotionResource, CouponResource | P0-10 |
| **Accounting & Ledger** | 100 | JournalEntryResource, LedgerLineResource, AccountingPeriodResource | P0-13 |
| **Payment Gateways** | 110 | PaymentWebhookResource, PaymentTokenResource | P0-14 |
| **RADIUS & Network** | 120 | CoAJobResource, RadAcctResource, NasResource | P0-15 |
| **Subscriber Management** | 130 | SubscriberResource, SubscriberStatusLogResource | P0-16 |
| **Inventory & Procurement** | 140 | InventoryWarehouseResource, InventoryItemResource, InventoryMovementResource | P0-1 (Inventory GUI) |
| **HRM & Payroll** | 150 | EmployeeResource, EmployeeDepartmentResource, DesignationResource, AttendanceResource, LeaveResource, SalaryStructureResource, PayrollResource | P0-11 (HRM) |

---

## Filament Resources by P0 Criterion

### P0-1: Invoice Lifecycle (Credit Notes, Voids, Refunds)

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `InvoiceResource` | `Invoice` | `invoices` | Billing & Invoicing | view, create, edit, delete, pdf, void, credit-note |
| `CreditNoteResource` | `CreditNote` | `credit-notes` | Billing & Invoicing | view, create, edit, pdf |
| `VoidResource` | `Void` | `voids` | Billing & Invoicing | view, create |
| `RefundResource` | `Refund` | `refunds` | Billing & Invoicing | view, create, process |

**API Endpoints:** `GET/POST /api/v1/invoices`, `POST /api/v1/invoices/{id}/void`, `POST /api/v1/invoices/{id}/credit-note`, `POST /api/v1/invoices/{id}/refund`

---

### P0-2: Dunning & Collections State Machine

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `DunningEventResource` | `DunningEvent` | `dunning-events` | Dunning & Collections | view, create, transition |
| `DunningPipelineResource` | `DunningPipelineState` | `dunning-pipeline` | Dunning & Collections | view, manual-override |
| `WalledGardenPoolResource` | `WalledGardenPool` | `walled-garden-pools` | Dunning & Collections | view, create, edit, assign |

**API Endpoints:** `GET/POST /api/v1/dunning/events`, `POST /api/v1/dunning/pipeline/{id}/transition`, `GET /api/v1/walled-garden/pools`

---

### P0-3: Pro-Rata Calculator & Plan Changes

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `PlanChangeResource` | `PlanChange` | `plan-changes` | Plan Management | view, create, calculate, apply |
| `ProrataCalculationResource` | `ProrataCalculation` | `prorata-calculations` | Plan Management | view |

**API Endpoints:** `POST /api/v1/billing/plan-change/calculate`, `POST /api/v1/billing/plan-change/apply`

---

### P0-4: Percentile Billing (95th)

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `PercentileBillingResource` | `BandwidthSample95th` | `percentile-billing` | Enterprise Billing | view, calculate, run |
| `SLAReporterResource` | `EnterpriseSlaAudit` | `sla-reports` | Enterprise Billing | view, generate |

**API Endpoints:** `POST /api/v1/enterprise/circuits/95th-percentile`, `GET /api/v1/enterprise/sla/report`

---

### P0-5: Cashdesk POS (Shifts, Collections)

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `CashShiftResource` | `CashShift` | `cash-shifts` | Cash Operations | view, open, collect, close |
| `CashCollectionResource` | `CashCollection` | `cash-collections` | Cash Operations | view, create |

**API Endpoints:** `POST /api/v1/cashdesk/shifts/open`, `POST /api/v1/cashdesk/collections`, `POST /api/v1/cashdesk/shifts/close`

---

### P0-6: Bank Reconciliation (Auto-Match)

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `BankStatementResource` | `BankStatement` | `bank-statements` | Banking & Reconciliation | view, upload, reconcile |
| `ReconciliationMatchResource` | `ReconciliationMatch` | `reconciliation-matches` | Banking & Reconciliation | view, match, unmatch |

**API Endpoints:** `POST /api/v1/banking/statements`, `POST /api/v1/banking/reconcile/auto`, `POST /api/v1/banking/reconcile/manual`

---

### P0-7: BEFTN Clearing Batches

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `BeftnBatchResource` | `BeftnBatch` | `beftn-batches` | Banking & Reconciliation | view, generate, export, process |
| `BeftnTransactionResource` | `BeftnTransaction` | `beftn-transactions` | Banking & Reconciliation | view |
| `BeftnReturnResource` | `BeftnReturn` | `beftn-returns` | Banking & Reconciliation | view, process |

**API Endpoints:** `POST /api/v1/banking/beftn/generate`, `POST /api/v1/banking/beftn/export`, `POST /api/v1/banking/beftn/returns`

---

### P0-8: VAT & Mushak 6.3 Reporting

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `VatMushakReportResource` | `VatMushakReport` | `vat-mushak-reports` | Compliance & Reporting | view, generate, export |
| `ECaFSubmissionResource` | `ECaFSubmission` | `ecaf-submissions` | Compliance & Reporting | view, submit, audit |

**API Endpoints:** `POST /api/v1/compliance/vat-mushak/generate`, `POST /api/v1/compliance/ecaf/submit`

---

### P0-9: Reseller Wallet & Commission

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `ResellerWalletResource` | `ResellerWallet` | `reseller-wallets` | Reseller Management | view, topup, debit |
| `ResellerTransactionResource` | `ResellerTransaction` | `reseller-transactions` | Reseller Management | view |
| `CommissionResource` | `ResellerCommission` | `commissions` | Reseller Management | view, calculate |

**API Endpoints:** `GET/POST /api/v1/reseller/wallet`, `POST /api/v1/reseller/wallet/topup`, `POST /api/v1/reseller/wallet/debit`

---

### P0-10: Promotions & Coupons

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `PromotionResource` | `Promotion` | `promotions` | Promotions | view, create, edit, delete |
| `CouponResource` | `Coupon` | `coupons` | Promotions | view, create, validate |

**API Endpoints:** `POST /api/v1/promotions/apply`, `POST /api/v1/coupons/validate`

---

### P0-11: Enterprise Circuit Provisioning

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `EnterpriseCircuitResource` | `EnterpriseCircuit` | `enterprise-circuits` | Enterprise Billing | view, create, edit, sla-audit |
| `EnterpriseSlaResource` | `EnterpriseSlaAudit` | `enterprise-sla-audits` | Enterprise Billing | view, generate |

**API Endpoints:** `GET/POST /api/v1/enterprise/circuits`, `GET /api/v1/enterprise/circuits/{id}/sla-audit`

---

### P0-12: Multi-Tenancy RLS Enforcement

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| *No dedicated resource* | — | — | — | RLS is transparent; verified via `PostgresRlsIsolationTest.php` |

**API Endpoints:** None — RLS enforced at PostgreSQL engine level via `app.current_tenant_id` GUC

---

### P0-13: Double-Entry Ledger (Immutable)

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `JournalEntryResource` | `JournalEntry` | `journal-entries` | Accounting & Ledger | view, create (immutable), reverse |
| `LedgerLineResource` | `LedgerLine` | `ledger-lines` | Accounting & Ledger | view (immutable) |
| `AccountingPeriodResource` | `AccountingPeriod` | `accounting-periods` | Accounting & Ledger | view, close, reopen |

**API Endpoints:** `POST /api/v1/accounting/journal-entries`, `POST /api/v1/accounting/journal-entries/{id}/reverse`, `POST /api/v1/accounting/periods/{id}/close`

---

### P0-14: Payment Gateway Integration

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `PaymentWebhookResource` | `PaymentWebhook` | `payment-webhooks` | Payment Gateways | view, retry |
| `PaymentTokenResource` | `PaymentToken` | `payment-tokens` | Payment Gateways | view, revoke |

**API Endpoints:** `POST /api/v1/payments/mfs/webhook`, `POST /api/v1/payments/sslcommerz/ipn`, `POST /api/v1/payments/card/intent`

---

### P0-15: RADIUS Accounting & CoA

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `CoAJobResource` | `CoAJob` | `coa-jobs` | RADIUS & Network | view, retry, trigger |
| `RadAcctResource` | `RadAcct` | `radacct` | RADIUS & Network | view |
| `NasResource` | `Nas` | `nas` | RADIUS & Network | view, create, edit, test |

**API Endpoints:** `POST /api/v1/radius/coa/disconnect`, `POST /api/v1/radius/coa/change-speed`, `POST /api/v1/radius/coa/walled-garden`

---

### P0-16: Subscriber Lifecycle

| Resource | Model | Route Prefix | Navigation Group | Key Actions |
|----------|-------|--------------|------------------|-------------|
| `SubscriberResource` | `Subscriber` | `subscribers` | Subscriber Management | view, create, edit, provision, suspend, terminate, reactivate |
| `SubscriberStatusLogResource` | `SubscriberStatusLog` | `subscriber-status-logs` | Subscriber Management | view |

**API Endpoints:** `POST /api/v1/subscribers/{id}/provision`, `POST /api/v1/subscribers/{id}/suspend`, `POST /api/v1/subscribers/{id}/terminate`, `POST /api/v1/subscribers/{id}/reactivate`

---

## P0-1 Inventory GUI (Detailed)

| Resource | Model | Route Prefix | Navigation Group | Sort | Key Features |
|----------|-------|--------------|------------------|------|--------------|
| `InventoryWarehouseResource` | `InventoryWarehouse` | `inventory/warehouses` | Inventory & Procurement | 1 | CRUD, View Items action |
| `InventoryItemResource` | `InventoryItem` | `inventory/items` | Inventory & Procurement | 2 | CRUD, Assign/Return actions, Serial tracking |
| `InventoryMovementResource` | `InventoryMovement` | `inventory/movements` | Inventory & Procurement | 3 | Immutable (read-only), Replacement history |

**API Endpoints:**
- `GET/POST /api/v1/inventory/warehouses`
- `GET/POST /api/v1/inventory/items`
- `POST /api/v1/inventory/items/{id}/assign`
- `POST /api/v1/inventory/items/{id}/return`
- `GET /api/v1/inventory/movements`

**Test Coverage:** `backend/tests/Feature/InventoryGuiFeatureTest.php` — 5 tests, 69 assertions

---

## RBAC Enforcement (All Resources)

All resources implement three-layer RBAC:

1. **Filament Navigation** (`canViewAny()`): Hides resource from sidebar for unauthorized roles
2. **Policy Layer** (`*Policy.php`): Gate checks on view, create, edit, delete
3. **API Layer** (`Gate::allows()`): Controller actions gated by permissions

**Role Matrix (Billing Roles):**

| Role | Billing Resources | Accounting | Banking | Reseller | Compliance |
|------|-------------------|------------|---------|----------|------------|
| SuperAdmin | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ✅ Full |
| TenantAdmin | ✅ Own tenant | ✅ Own tenant | ✅ Own tenant | ❌ | ✅ Own tenant |
| BillingAuditor | ✅ View only | ✅ View only | ✅ View only | ✅ View only | ✅ View only |
| BillingClerk | ✅ Create/Edit | ✅ Create/Edit | ✅ Create/Edit | ❌ | ❌ |
| NocEngineer | ❌ | ❌ | ❌ | ❌ | ❌ |
| ResellerAgent | ❌ | ❌ | ❌ | ✅ Wallet | ❌ |

**Strict Confidentiality:** Salary/payroll resources (P0-11 HRM) visible ONLY to SuperAdmin, BillingAuditor, BillingClerk — hidden from all technicians via `canViewAny()` and policy gates.

---

## Tenant Scoping Architecture

```
┌─────────────────────────────────────────────────────────────┐
│                    Filament Admin Panel                     │
├─────────────────────────────────────────────────────────────┤
│  Resource::canViewAny()  →  Sidebar visibility per role    │
│  Resource::authorize()   →  Gate::allows() per action      │
├─────────────────────────────────────────────────────────────┤
│                    Policy Layer                             │
│  *Policy::view()    →  Tenant scope + role check           │
│  *Policy::create()  →  Permission + tenant boundary        │
│  *Policy::update()  →  Permission + tenant boundary        │
│  *Policy::delete()  →  SuperAdmin or permission + tenant   │
├─────────────────────────────────────────────────────────────┤
│                    Model Layer                              │
│  BelongsToTenant      →  tenant_id column + relationship   │
│  TenantScope          →  Global WHERE tenant_id = :active  │
├─────────────────────────────────────────────────────────────┤
│                    PostgreSQL Engine                        │
│  RLS Policy (tenant_rls) → current_setting('app.current_tenant_id') │
│  Citus Sharding       →  tenant_id distribution key        │
└─────────────────────────────────────────────────────────────┘
```

---

## Route Registration

All API routes registered in `backend/routes/api.php` under `/api/v1/` prefix with:
- `auth:sanctum` middleware
- `permission:{resource}.{action}` middleware
- `tenant.bind` middleware (binds `app.current_tenant_id` GUC)

Filament resources auto-register admin routes under `/admin/` prefix with:
- `auth` middleware
- `EnsureUserRole/Permission` middleware
- `TenantScope` global scope applied automatically

---

## Verification Commands

```bash
# List all Filament resources
cd backend && php artisan filament:resources

# Check route catalog
php artisan route:list --path=api/v1 --columns=Method,URI,Action,Middleware

# Verify tenant scoping on all models
php artisan tinker --execute="
    \$models = ['App\\Models\\Invoice', 'App\\Models\\Subscriber', 'App\\Models\\Ticket'];
    foreach (\$models as \$m) {
        echo \$m . ' scopes: ' . implode(', ', array_keys((new \$m)->getGlobalScopes())) . PHP_EOL;
    }
"
```