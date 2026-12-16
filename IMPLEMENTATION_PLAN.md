# Implementation Plan: P0-8 Package Change History & P0-13 Customer 360 Dashboard

## Overview

Two P0 features to implement:
- **P0-8**: Package Change History - Menu #9 in Filament, reusing PlanChangeService with immediate/scheduled/cancel/approval and prorated charge
- **P0-13**: Customer 360 Dashboard - Unified view + 9 quick actions using domain services & RADIUS sync

## P0-8 Package Change History

### Design

**Location**: New `PackageChangeResource` Filament resource
**Navigation**: Menu #9, under Configuration group (or Billing group)
**Key Features**:
- List package change history records
- Immediate plan change (with pro-rata calculation)
- Scheduled plan change (future-dated)
- Cancel pending change
- Approval workflow
- Prorated charge calculation using PlanChangeService

**Reuses**:
- `App\Services\Billing\PlanChangeService` - pro-rata calculation and application
- Existing `Package` model
- Existing `Subscriber` model

**Endpoints/Methods**:
- `GET /packages/{id}/changes` - list changes
- `POST /packages/{id}/change-immediate` - immediate change
- `POST /packages/{id}/change-scheduled` - schedule change
- `POST /packages/{id}/change-cancel` - cancel pending
- `POST /packages/{id}/change-approve` - approve pending

### Files to Create

1. `backend/app/Filament/Resources/PackageChangeResource.php` - Main resource
2. `backend/app/Filament/Resources/PackageChangeResource/Pages/ListPackageChanges.php` - List page
3. `backend/app/Filament/Resources/PackageChangeResource/Pages/CreatePackageChange.php` - Create page
4. `backend/app/Filament/Resources/PackageChangeResource/Pages/EditPackageChange.php` - Edit page
5. `backend/app/Filament/Resources/PackageChangeResource/Pages/ViewPackageChange.php` - View page

### Tests to Create

1. `backend/tests/Feature/Filament/PackageChangeResourceTest.php` - Resource tests

## P0-13 Customer 360 Dashboard

### Design

**Location**: New Filament page or resource
**Navigation**: Top-level menu or sidebar section
**Key Features**:
- Unified customer view with subscriber info
- 9 quick actions using domain services:
  1. Sync RADIUS
  2. CoA Bandwidth Change
  3. PoD Disconnect
  4. View Package Details
  5. Change Plan (pro-rata)
  6. Issue Credit Note
  7. Process Refund
  8. Set Vacation Mode
  9. View Billing History

**Domain Services Used**:
- `RadiusSyncService` - RADIUS sync
- `PlanChangeService` - pro-rata plan changes
- `InvoiceLifecycleService` - credit notes/refunds
- `DunningPipelineService` - vacation mode

### Files to Create

1. `backend/app/Filament/Resources/Customer360Resource.php` - New resource
2. `backend/app/Filament/Resources/Customer360Resource/Pages/ListCustomer360.php` - List page
3. Or as a standalone Page component

### Tests to Create

1. `backend/tests/Feature/Filament/Customer360ResourceTest.php` - Resource tests

## Execution Order

1. Implement P0-8 PackageChangeResource (resource + pages + tests)
2. Implement P0-13 Customer360Dashboard (resource/page + tests)
3. Run verification tests