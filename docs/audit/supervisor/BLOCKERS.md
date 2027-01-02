# Blockers, Pending Gates & Phase 2B Pre-Flight Catches

## Open Phase 2A Non-Blocking Items
| ID | Description | Status | Impact |
|---|---|---|---|
| **N-01** | Scope hashes partition KPI cache entries while underlying SQL remains tenant-wide. | Open (Non-blocking) | Must enforce SQL scope filters before introducing branch/location projections. |
| **N-03** | Pre-existing Customer 360 monetary float conversions remain outside the remediated KPI projection. | Open (Non-blocking) | Track for exact-money BCMath cleanup in future UI/billing WP. |
| **N-04** | Authenticated Playwright screenshots and browser rendering validation for `ExecutiveDashboard`. | `[PENDING SEPARATE VISUAL GATE]` | Required before visual acceptance (`mcr.microsoft.com/playwright:v1.52.0-noble` is present on server). |

## Phase 2B Pre-Flight Catches (Verified Read-Only @ `e4def9b7`)
These findings are **not** Phase 2A blockers (zero Phase 2A overlap) and must be scoped into **WP-2B-01**:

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

## Tooling / Environment Notes
- `orcarouter/*`, Google Gemini API, and NVIDIA NIM are referenced as policy targets in `PROJECT_SUPERVISOR_POLICY.md` but are not currently listed by `opencode models` on `billing-t-d`.
- All provider context window limits not returned by CLI are marked `UNVERIFIED` in `/home/codexdev/.config/ready-isp/model-registry.json`.
- Desktop-only tools (`Local Mistral`, `FreeLLMAPI / Claude Opus 5.2 IDE`) are unavailable on Ubuntu by design (`DESKTOP_ONLY_NOT_PROBED_ON_SERVER`).
