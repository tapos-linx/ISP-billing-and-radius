# Blockers, Pending Gates & Phase 2B Pre-Flight Catches

## Phase 2A Non-Blocking Items
| ID | Description | Status | Impact |
|---|---|---|---|
| **N-01** | Scope hashes partition KPI cache entries while underlying SQL remains tenant-wide. | Open (Non-blocking) | Must enforce SQL scope filters before introducing branch/location projections. |
| **N-03** | Pre-existing Customer 360 monetary float conversions remain outside the remediated KPI projection. | Open (Non-blocking) | Track for exact-money BCMath cleanup in future UI/billing WP. |
| **N-04** | Authenticated Playwright visual gate (`exec-dashboard` 4/4 HTTP 200 + `customer-360` TenantAdmin 4/4 expected HTTP 403 + `customer-360` SuperAdmin 8/8 HTTP 200 across 1440/900/390/320 dark & light). | **CLOSED** | Verified in `PHASE_02A_CODEX_FINAL_AUDIT.md`. |

## Permanent Filament Asset Delivery Follow-Up
- SuperAdmin Customer 360° visual lab used a diagnostic bind-mount of temp `public/` populated with `php artisan filament:assets` (repository `public/` untouched).
- Separate build/Docker remediation WP required if Filament assets are not permanently baked into the production image or Composer build lifecycle.

## Phase 2A Visual & Authorization Evidence Status
- `exec-dashboard`: **4/4 HTTP 200** (PASS, zero overflow/errors).
- `customer-360` under TenantAdmin: **4/4 HTTP 403** (expected authorization evidence per `Customer360Resource.php:29–32`, separate from SuperAdmin visual capture).
- `customer-360` under SuperAdmin: **8/8 HTTP 200** (PASS, zero page overflow, zero console/page/asset errors, cross-tenant `beta_sub_01` absent, 9 row action elements present).

## Phase 2B Status & Pre-Flight Catches (Verified Read-Only @ `e4def9b7`)
- **Phase 2B Planning:** **GO** (12/12 synced to `/home/codexdev/audit-runs/crimson-obsidian-phase2b-plan/`).
- **Phase 2B Implementation:** **HOLD** (awaiting owner approval).
- **Production:** **NO-GO**.

Pre-flight catches to scope into **WP-2B-01**:
1. **8 unscoped `Tenant::pluck('name', 'id')` hits across 5 files:**
   - `LedgerAccountResource` (lines 114, 209)
   - `BankStatementResource` (line 65)
   - `LedgerEntryResource` (lines 72, 209)
   - `PaymentResource` (line 80)
   - `JournalEntryResource` (lines 109, 247; plus `$model = null` at line 32)
2. **Exact-money risk:**
   - `InvoiceLifecycleService`, `PlanChangeService`, `ProrataCalculator`, and `PdfInvoiceService` use `float` / `round()` instead of BCMath.
3. **Tenant-isolation risk:**
   - `ProrataCalculator::generateCreditNote(..., int $tenantId = 1)` has a hardcoded fallback value of `1` and reads `DB::table('invoices')` without a tenant filter.
