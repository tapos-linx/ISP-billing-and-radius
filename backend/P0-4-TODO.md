# P0-4 Geographic Hierarchy — Implementation Plan (TDD)

## Status
Migration, models, controller, routes, API resources, Filament resources, and feature test already exist.

## Missing / Broken (blocks feature tests)
1. [ ] Create `database/factories/ZoneFactory.php` (tests call `Zone::factory()->create()`)
2. [ ] Create `database/factories/SubzoneFactory.php`
3. [ ] Create `database/factories/BranchFactory.php`
4. [ ] Create `database/factories/DistributionBoxFactory.php`
5. [ ] Fix API resources self-wrapping (`status`/`data`/`error` inside controller envelope) — tests expect `data[0].zone_id` directly
6. [ ] Add `GET /geography/subscribers/{id}` route + `showSubscriber()` controller method (test `user_can_get_subscriber_location_path`)

## Verification (not full suite — runner executes gates)
- Run `vendor/bin/phpunit tests/Feature/GeographicHierarchyFeatureTest.php` only if a test DB is available; otherwise rely on code analysis.
- Do NOT run full phpunit/phpstan suites per instructions.

## Files already present (no change needed unless noted)
- `database/migrations/..._create_geographic_hierarchy_tables.php`
- `app/Models/{Zone,Subzone,Branch,DistributionBox,SubscriberMoveHistory,Subscriber}.php`
- `app/Http/Controllers/Api/V1/GeographicHierarchyController.php`
- `app/Http/Resources/Api/V1/{Zone,Subzone,Branch,DistributionBox,SubscriberMoveHistory}Resource.php`
- `app/Filament/Resources/{Zone,Subzone,Branch,DistributionBox}Resource.php` (+ Pages)
- `routes/api.php` (geography group)
- `tests/Feature/GeographicHierarchyFeatureTest.php` (untracked)
