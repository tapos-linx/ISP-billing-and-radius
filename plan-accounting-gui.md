# P0-2 Accounting GUI Implementation Plan

## Overview
Implement comprehensive Accounting GUI in the Financial Accounting navigation group, reusing the existing DoubleEntryLedgerService. Features include: Chart of Accounts (CoA), balanced/reversing journals, fixed-precision decimals, trial balance, P&L, balance sheet, cash flow, AR/AP, and period closing. All tenant-scoped.

## Existing State
- **LedgerAccountResource**: Already in 'Financial Accounting' group (sort 1), has form/table with account type/code/name/balance
- **LedgerEntryResource**: Already in 'Financial Accounting' group (sort 2), has form/table with debit/credit/description/tenant
- **JournalEntryResource**: Already in 'Financial Accounting' group (sort 3), has form for creating entries and reconcile action
- **DoubleEntryLedgerService**: Core ledger service with invoice issuance, journal entries, payment settlement, reconcile, trial balance

## Implementation Requirements

### 1. Enhance LedgerAccountResource
- Add tenant filtering to form and table
- Add account status and type-ahead search
- Add opening balance field
- Enhance table with CoA grouping and account hierarchy

### 2. Enhance LedgerEntryResource
- Add tenant filtering
- Add reversing journal entry action
- Add opening balance entries
- Enhanced column formatting for BDT amounts

### 3. Enhance JournalEntryResource
- Add period closing action
- Add P&L statement generation
- Add Balance Sheet generation
- Add Cash Flow statement generation
- AR/AP aging reports
- Enhanced form with tenant scoping and reference types

### 4. Add Tenant-Scoped Feature Tests
- Test accounting features per tenant
- Test period closing with tenant isolation
- Test P&L, Balance Sheet, Cash Flow per tenant
- Test AR/AP aging per tenant
- Test reversing journal entries

## Technical Decisions
- Reuse existing DoubleEntryLedgerService (no changes to service layer needed)
- Add tenant_id to ledger_entries via form scoping (already in model)
- Use existing decimal(14,2) precision
- Leverage existing reconcileLedger() for balance verification
- Add new service methods for P&L, Balance Sheet, Cash Flow as needed

## Files to Modify/Create
1. `backend/app/Filament/Resources/LedgerAccountResource.php` - Enhance with tenant scoping
2. `backend/app/Filament/Resources/LedgerEntryResource.php` - Enhance with tenant filtering and reversing entries
3. `backend/app/Filament/Resources/JournalEntryResource.php` - Enhance with P&L, Balance Sheet, Cash Flow, period closing
4. `backend/tests/Feature/AccountingGuiTest.php` - Add/extend tenant-scoped tests
5. `backend/tests/Feature/DoubleEntryLedgerAndComplianceTest.php` - Add tenant-scoped tests
6. Optionally: New service methods in DoubleEntryLedgerService for P&L, Balance Sheet, Cash Flow

## Acceptance Criteria
- [ ] LedgerAccountResource works in 'Financial Accounting' group with tenant filtering
- [ ] LedgerEntryResource shows tenant-scoped entries with reverse action
- [ ] JournalEntryResource creates balanced entries with tenant scoping
- [ ] Trial balance available per tenant
- [ ] P&L statement generated per tenant
- [ ] Balance Sheet generated per tenant
- [ ] Cash Flow generated per tenant
- [ ] AR/AP aging reports available
- [ ] Period closing maintains ledger integrity per tenant
- [ ] All tests pass with 80%+ coverage