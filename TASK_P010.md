# P0-10 Bank & Payment Reconciliation - Implementation Tasks

## Current State Analysis
- ✅ BankStatement model & migration exist
- ✅ BankStatementLine model & migration exist
- ✅ BankReconciliationService with core reconciliation logic exists
- ✅ FinOpsAndBiController with API endpoints (upload, reconcile, auto-reconcile)
- ✅ BankReconciliationController with CSV import, manual match, duplicate check
- ✅ Filament BankReconciliationPage (needs fixing)
- ✅ Filament ImportBankStatementPage (needs fixing)
- ✅ Feature tests in BankReconciliationTest.php

## Issues to Fix
1. **Filament Pages Registration** - Pages not discovered (in `app/Filament/BankReconciliation/` not `app/Filament/Pages/`)
2. **BankReconciliationPage Model Issue** - Uses `ImportBankStatementPage` as model (incorrect)
3. **Reconciliation Status Tracking** - Statement model needs proper statuses (uploaded, partially_reconciled, fully_reconciled)
4. **Partial Match with Approval Workflow** - Not implemented
5. **BankReconciliationPage Table** - Shows dummy data, needs real BankStatement data
6. **ImportBankStatementPage** - Needs better integration with actual models

## Implementation Plan

### 1. Fix Filament Page Registration
- Register BankReconciliationPage and ImportBankStatementPage in AdminPanelProvider
- Ensure proper navigation grouping

### 2. Update BankStatement Model
- Add `reconciliation_status` field with proper enum/status values
- Update casts and fillable

### 3. Fix BankReconciliationPage
- Use BankStatement model instead of ImportBankStatementPage
- Implement real table with actual data
- Add proper actions for reconcile, manual match, view details

### 4. Fix ImportBankStatementPage
- Proper integration with BankStatement model
- Better CSV import feedback
- Duplicate detection UI

### 5. Add Partial Match with Approval
- New status: `partial` for BankStatementLine
- Approval workflow for partial matches
- UI for reviewing partial matches

### 6. Run Tests
- Ensure all existing tests pass
- Add any missing test coverage