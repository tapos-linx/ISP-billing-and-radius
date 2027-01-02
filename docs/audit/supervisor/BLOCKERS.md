# Blockers & Open Non-Blocking Items (Checkpoint 3)

## Closed in Phase 2B Tenant-Hardening Chain (`WP-2B-01a` → `HF1` → `01b`)
- **Closed:** `JournalEntryResource::$model = null` → concrete `JournalEntry::class`.
- **Closed:** `ProrataCalculator` & `ProrataCalculatorInterface` hardcoded `int $tenantId = 1` default removed; `MissingTenantContextException` fails closed on missing/untrusted context even with caller-supplied positive `$tenantId`; PostgreSQL GUC restored in `finally`.
- **Closed:** All **8 unscoped `Tenant::pluck('name', 'id')`** calls across `BankStatementResource`, `JournalEntryResource`, `LedgerAccountResource`, `LedgerEntryResource`, and `PaymentResource` replaced by fail-closed `ScopesTenantOptions` trait.

## Remaining Non-Blocking / Pending Items
| ID | Description | Status |
|---|---|---|
| **N-01** | `$scope` hashed into KPI cache key without SQL predicate (`N01_DISCLOSURE_RISK=NO` on current role surface). | Open (Non-blocking; see `N01_SCOPE_REVIEW_NOTES.md`) |
| **N-03** | Pre-existing Customer 360 `(float)` casts / display formatting. | Open (Scoped into `WP-2B-02` plan) |
| **WP-2B-02** | Hardcoded `/ 1.05`, float/round() VAT math across billing/PDF services. | **HOLD** — awaiting owner answers in `WP_2B_02_READ_ONLY_PLAN.md` |
| **WP-ASSET-01** | Permanent `php artisan filament:assets` baking into Docker/Composer build. | **HOLD** — plan ready in `WP_ASSET_01_READ_ONLY_PLAN.md` |
| **Full Regression** | WP-2B-01b ran targeted Citus 12.1 RLS suite (`8/8`), NOT full CI regression certification. | `[NOT VERIFIED]` pending PR/CI run |
