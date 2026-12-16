# P0-9: Expense, Vendor & Purchase Management Implementation

## Overview
Implementing P0-9 Expense, Vendor & Purchase Management (Menus #1 & #3) with the following resources:
- ExpenseResource
- VendorResource  
- PurchaseOrderResource
- SupplierInvoiceResource
- ExpenseCategoryResource (update to separate commercial suppliers from network VendorProfile)

## Existing Foundation
- **Models**: Expense, ExpenseCategory, PurchaseOrder, SupplierInvoice, Vendor, VendorProfile
- **Migrations**: All tables already created (2026_12_16_074013-074017)
- **Filament**: ExpenseCategoryResource already exists in Financial Accounting group
- **API**: Models have fillable fields, casts, and relationships defined

## Implementation Plan

### 1. ExpenseCategoryResource
- [x] Already exists at `app/Filament/Resources/ExpenseCategoryResource.php`
- Ensure it separates commercial supplier categorization from RADIUS VendorProfile
- No fundamental changes needed - expense categories are for financial accounting, VendorProfile is for RADIUS

### 2. ExpenseResource (NEW)
- Filament resource for managing expenses
- Belongs to Financial Accounting group
- Fields: expense_category_id, tenant_id, reference_number, amount_bdt, vat_amount_bdt, total_bdt, description, paid_by, payment_method, expense_date, payment_date, is_reimbursable, is_tax_deductible
- Table view with filtering and actions

### 3. VendorResource (NEW)
- Filament resource for managing commercial vendors
- Separate from VendorProfile (which is for RADIUS multi-vendor settings)
- Belongs to Administration group
- Fields: vendor_code, vendor_name, contact_person, email, phone, address, tax_id, currency, is_active
- Table view with vendor status filtering

### 4. PurchaseOrderResource (NEW)
- Filament resource for managing purchase orders
- Belongs to Inventory & Procurement group (like InventoryResource)
- Fields: po_number, vendor_id, tenant_id, reference_number, subtotal_bdt, discount_amount_bdt, vat_amount_bdt, total_bdt, description, status, order_date, expected_delivery_date, received_date
- Table view with status filtering

### 5. SupplierInvoiceResource (NEW)
- Filament resource for managing supplier invoices
- Belongs to Financial Accounting group
- Fields: invoice_id, vendor_id, tenant_id, expense_category_id, reference_number, subtotal_bdt, discount_amount_bdt, vat_amount_bdt, total_bdt, description, status, invoice_date, due_date, paid_date, payment_method
- Table view with status and payment filtering

### 6. Feature Tests
- Add feature tests for each new resource
- Tests should cover CRUD operations and validation