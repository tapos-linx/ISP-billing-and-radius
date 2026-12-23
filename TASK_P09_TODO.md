# P0-9 Expense, Vendor & Purchase Management - Implementation Checklist

## Critical Issues Found (MUST FIX)

- [ ] **Expense model**: Missing `BelongsToTenant` trait and `TenantScope` global scope
- [ ] **Vendor model**: Missing `BelongsToTenant` trait and `TenantScope` global scope
- [ ] **PurchaseOrder model**: Missing `BelongsToTenant` trait and `TenantScope` global scope
- [ ] **SupplierInvoice model**: Missing `BelongsToTenant` trait and `TenantScope` global scope
- [ ] **ExpenseCategory model**: Missing `BelongsToTenant` trait and `TenantScope` global scope

## Form Improvements

- [ ] **ExpenseResource**: Replace `Select::make()->date()` with `DatePicker::make()` for `expense_date` and `payment_date` fields

## Missing Factories

- [ ] Create `ExpenseFactory.php`
- [ ] Create `VendorFactory.php`
- [ ] Create `PurchaseOrderFactory.php`
- [ ] Create `SupplierInvoiceFactory.php`
- [ ] Create `ExpenseCategoryFactory.php`

## Missing Seeders

- [ ] Create `ExpenseCategorySeeder.php` for standard expense categories
- [ ] Create `VendorSeeder.php` for commercial vendors (separate from VendorProfile)

## Feature Tests (Additional)

- [ ] Add CRUD feature tests for ExpenseResource
- [ ] Add CRUD feature tests for VendorResource
- [ ] Add CRUD feature tests for PurchaseOrderResource
- [ ] Add CRUD feature tests for SupplierInvoiceResource
- [ ] Add CRUD feature tests for ExpenseCategoryResource
- [ ] Test tenant isolation in actual Filament resource operations
- [ ] Test role-based access in Filament UI

## Security Review

- [ ] Verify no hardcoded secrets
- [ ] Verify SQL injection prevention (parameterized queries used)
- [ ] Verify authorization policies enforced
- [ ] Verify tenant isolation on write operations
- [ ] Verify rate limiting on API endpoints