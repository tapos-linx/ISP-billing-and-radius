# Project Memory — Verified Checkpoints & Lessons

## Ready ISP Development-First Directive
Ready ISP (`tapos-linx/ISP-billing-and-radius`) operates strictly **development-first**. Production deployment, ISP onboarding, live hardware access, and live payments remain **NOT AUTHORIZED** until development completes **AND** the owner gives explicit written approval.

## Current Checkpoint — Crimson Obsidian Phase 2A (`e4def9b7`)
- **Branch / Worktree:** `feat/crimson-obsidian-gui` at `/home/codexdev/worktrees/crimson-obsidian-gui`
- **Commit:** `e4def9b7f335510d053110e3beeaf51dae2cad50` (`feat(ui): Crimson Obsidian Phase 2A executive dashboard & Customer 360`)
- **Independent Codex V3 Audit Verdict:** **`PASS_WITH_NON_BLOCKING_NOTES`**
  - Blocking findings **B-01..B-05: CLOSED (5/5)**
  - Non-blocking finding **N-02: CLOSED** (RADIUS `freshSeconds()` included in cache key `:f{fresh_seconds}`)
  - Allowlist compliance: **PASS (13/13)**
  - Recorded quality gates: **PASS (5/5)** (`PHPSTAN_EC=0`, `VITE_EC=0`, `P2A_REDIS_EC=0`, `UNIT_EC=0`, `FEAT_EC=0`)
  - Sealed archive: `/home/codexdev/audit-runs/crimson-obsidian-phase2a-evidence-8495df64.tar.gz`
  - Sealed archive SHA-256: `9429c4981431d236498c616c04caaff622df2ddc0ea79b74cb90827bf7df3698`
  - Redis multiprocess lock replacement artifact SHA-256: `6fcc91434142cbe584f379d92e1f32ef740ef7d247d038c7fef4042715bf463a`
- **Remaining Non-Blocking Items:**
  - `N-01`: Scope hashes partition cache entries while underlying SQL remains tenant-wide.
  - `N-03`: Pre-existing Customer 360 monetary float conversions remain outside the remediated KPI implementation.
  - `N-04`: Authenticated Playwright screenshots and browser rendering validation — **`[PENDING SEPARATE VISUAL GATE]`**.

## Verified Phase 2B Pre-Flight Catches (read-only review @ `e4def9b7`)
Source: `/home/codexdev/audit-runs/PROJECT_SUPERVISOR_POLICY.md`
1. **8 unscoped `Tenant::pluck('name', 'id')` hits across 5 files (zero Phase 2A overlap):**
   - `LedgerAccountResource` (lines 114, 209)
   - `BankStatementResource` (line 65)
   - `LedgerEntryResource` (lines 72, 209)
   - `PaymentResource` (line 80)
   - `JournalEntryResource` (lines 109, 247; plus `$model = null` at line 32)
2. **Exact-money risk:** `InvoiceLifecycleService`, `PlanChangeService`, `ProrataCalculator`, and `PdfInvoiceService` use `float` / `round()` instead of BCMath.
3. **Tenant-isolation risk:** `ProrataCalculator::generateCreditNote(..., int $tenantId = 1)` has a hardcoded fallback value of `1` and reads `DB::table('invoices')` without a tenant filter.

## Earlier Verified Baseline (Preserved)
- P0-01..P0-14: **CLOSED** (commit `2376bd22`, 2026-12-23).
- PR #3 (`22104b93`): GitHub Actions `CI Quality and Test` #79 and `Carrier BSS/OSS CI/CD Pipeline` #125 GREEN.
- `scripts/` tree: 11 subdirs, `32/32` `.sh` PASS `bash -n` & `shellcheck -S error` (commit `2898fa86`).
- Crimson Obsidian Phase 1 closeout sealed under `/home/codexdev/audit-runs/crimson-obsidian-phase1-closeout/`.
