# Implementation TODO: P0-8 & P0-13

## P0-8 Package Change History
- [ ] Create migration for `package_changes` table
- [ ] Create `PackageChange` model
- [ ] Update `PackageChangeResource` to use `PackageChange` model
- [ ] Update `ListPackageChanges` to query actual table
- [ ] Update `CreatePackageChange` to work with new model
- [ ] Update tests in `PackageChangeResourceTest.php`

## P0-13 Customer 360 Dashboard
- [ ] Add 9 quick action handlers to `ListCustomer360` page
- [ ] Add action buttons to table for each subscriber
- [ ] Implement action handlers:
  1. Sync RADIUS (RadiusSyncService)
  2. CoA Bandwidth Change (RadiusCoaService)
  3. PoD Disconnect (RadiusCoaService)
  4. View Package Details
  5. Change Plan (pro-rata) (PlanChangeService)
  6. Issue Credit Note (InvoiceLifecycleService)
  7. Process Refund (InvoiceLifecycleService)
  8. Set Vacation Mode (DunningPipelineService)
  9. View Billing History
- [ ] Update tests in `Customer360ResourceTest.php`

## Verification
- [ ] Run feature tests for both resources
- [ ] Run PHPStan analysis
- [ ] Run Pint linting