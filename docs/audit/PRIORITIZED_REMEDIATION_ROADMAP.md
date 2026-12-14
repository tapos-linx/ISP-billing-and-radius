# PRIORITIZED REMEDIATION ROADMAP — STAGE 11 CI VERIFICATION GATE

**Generated:** Sat Dec 12 2026  
**Status:** Assessment complete — remediation required  
**Scope:** backend/ code quality, static analysis, and test suite integrity

---

## P0 (Must Fix Before CI Pass) — 1 item

### P0-1: Trait Composition Conflict — IngestAccountingBatchToClickHouseJob.php
- **Owner:** Architecture/Backend team
- **Effort:** ~30 minutes
- **Acceptance criteria:** Job class composes without `define same property` error for `$tenantId`
- **Root cause:** `App\Jobs\IngestAccountingBatchToClickHouseJob` and `App\Traits\InteractsWithTenant` both define `$tenantId` property — Laravel trait composition conflict
- **Hardware/lab dependencies:** None
- **Verification:** `./vendor/bin/phpunit --testsuite Unit` must pass with 0 errors
- **Depends on:** None
- **Risk if delayed:** Feature tests (295 test methods) cannot execute; CI job `lint-and-test` fails at `php artisan test` step

### P0 Remediation Checklist
- [ ] Open `backend/app/Jobs/IngestAccountingBatchToClickHouseJob.php`
- [ ] Remove `$tenantId` property from job class or from `InteractsWithTenant` trait (choose one source of truth)
- [ ] Ensure remaining `$tenantId` usage goes through the kept definition
- [ ] Run `./vendor/bin/phpunit --testsuite Unit` — 77 tests, 0 errors
- [ ] Run full suite: `./vendor/bin/phpunit` — all 372 test methods run without composition errors

---

## P1 (Should Fix — High Impact) — 3 items

### P1-1: PHPStan Static Analysis — 161 errors across backend/
- **Owner:** Backend development team
- **Effort:** ~2-3 hours (spread across fix batches)
- **Acceptance criteria:** `./vendor/bin/phpstan analyse` reports 0 errors (or acceptable baseline)
- **Key error categories:**
  - Return type nullability (multiple migrations — `nullCoalesce.expr`, `return.type`)
  - Closure unused use (`closure.unusedUse`)
  - Boolean expression always true (`booleanNot.alwaysTrue`)
  - Generic: 161 total errors
- **Hardware/lab dependencies:** None
- **Verification:** `./vendor/bin/phpstan analyse --memory-limit=1G` returns no errors
- **Depends on:** P0-1 (trait conflict must be resolved first)

### P1-2: Code Style — Pint Formatting — 44 files need fixing
- **Owner:** Backend development team
- **Effort:** ~1-2 hours (automated fix + manual review)
- **Acceptance criteria:** `./vendor/bin/pint --test` passes (0 files need formatting)
- **Note:** Many fixes are automated (`pint`) but require commit review
- **Hardware/lab dependencies:** None
- **Verification:** `./vendor/bin/pint --test` returns exit code 0
- **Depends on:** None (can run inline, but P0-1 should be resolved first)

### P1-3: Unit Test Errors — 4 errors, 1 failure in Unit suite
- **Owner:** Backend development team
- **Effort:** ~1 hour
- **Acceptance criteria:** Unit test suite passes: 77 tests, 0 errors, 0 failures
- **Current state:** 77 tests, 4 errors, 1 failure
- **Hardware/lab dependencies:** None
- **Verification:** `./vendor/bin/phpunit --testsuite Unit` — all green
- **Depends on:** P0-1 (trait conflict may resolve some errors)

---

## P2 (Nice to Fix) — 4 items

### P2-1: Feature Test Full Suite — 295 test methods currently blocked
- **Owner:** Backend development team
- **Effort:** ~1 day (after P0-1 resolution)
- **Acceptance criteria:** `./vendor/bin/phpunit --testsuite Feature` runs all 295 test methods
- **Blocker:** P0-1 trait conflict prevents Feature suite from running
- **Hardware/lab dependencies:** PostgreSQL 16 + Redis 7 required for full feature tests
- **Verification:** All 295 Feature test methods pass
- **Depends on:** P0-1

### P2-2: Database Migration Quality — PHPStan flags on migrations/
- **Owner:** Backend development team
- **Effort:** ~2 hours
- **Acceptance criteria:** No PHPStan errors in `database/migrations/`
- **Current state:** Multiple migration errors (null coalesce, unused use, always true)
- **Hardware/lab dependencies:** None
- **Verification:** `./vendor/bin/phpstan analyse database/migrations/`
- **Depends on:** None

### P2-3: Filament Resource Code Style — Multiple Feature test files need Pint fixes
- **Owner:** Backend development team
- **Effort:** ~30 minutes
- **Acceptance criteria:** `./vendor/bin/pint --test` passes for all Filament resource test files
- **Current state:** 8 Filament test files need fixes (declare_strict_types, blank_line_after_opening_tag, etc.)
- **Hardware/lab dependencies:** None
- **Verification:** `./vendor/bin/pint --test` passes

### P2-4: Model/Service Code Style — Ordered traits and strict types across models
- **Owner:** Backend development team
- **Effort:** ~1 hour
- **Acceptance criteria:** All `ordered_traits` fixer applications complete cleanly across models
- **Current state:** 43+ models have `ordered_traits` fixer pending
- **Hardware/lab dependencies:** None
- **Verification:** `./vendor/bin/pint --test` passes

---

## SUMMARY

| Priority | Count | Effort | Key Blockers |
|----------|-------|--------|--------------|
| P0       | 1     | ~30 min | Trait conflict (P0-1) |
| P1       | 3     | ~4-5 hrs | PHPStan (P1-1), Pint (P1-2), Unit errors (P1-3) |
| P2       | 4     | ~1 day   | Feature suite (P2-1), migration quality (P2-2) |

**Next immediate action:** Resolve P0-1 (trait conflict in IngestAccountingBatchToClickHouseJob.php) to unblock the full test suite and enable P1-P2 remediation.

**Hardware/lab dependencies summary:** Full CI (`lint-and-test` job) requires PostgreSQL 16, Redis 7 (noeviction), and ClickHouse 24.3 services. Current shell environment lacks running DB/Redis services — local checks limited to syntax, pint, and phpstan.