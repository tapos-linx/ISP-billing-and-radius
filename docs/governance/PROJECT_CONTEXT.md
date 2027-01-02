# Project Context — ISP Billing & FreeRADIUS (Ready ISP)

- **Repository:** `tapos-linx/ISP-billing-and-radius`
- **Application Root:** `backend/` (Laravel + Filament v3 + Livewire + Citus/PostgreSQL 12.1 + Redis + FreeRADIUS 3.2.3)
- **Primary Development Branch / Worktree:** `feat/crimson-obsidian-gui` at `/home/codexdev/worktrees/crimson-obsidian-gui` (`HEAD` `e4def9b7f335510d053110e3beeaf51dae2cad50`)
- **Governance Docs Worktree:** `docs/persistent-governance` at `/home/codexdev/worktrees/gov-docs`
- **Server Host:** `billing-t-d` (Ubuntu Linux, operator user `codexdev`)
- **Supervisor Policy Source:** `/home/codexdev/audit-runs/PROJECT_SUPERVISOR_POLICY.md`

## Strategic Directive: Development-First
Ready ISP is strictly in **development-first** mode. It is authorized for ISP production use **only** after all development phases complete **AND** the owner gives explicit written approval.

## Architecture Highlights
- **Multi-tenancy:** Strict tenant scoping via `TenantScope`, `TenantContext`, `PostgresTenantGuc`, and PostgreSQL `FORCE RLS` (`161` tables recorded in Phase 2A evidence; `46/46` core baseline).
- **Distributed DB:** Citus 12.1 (`citusdata/citus:12.1`) with `SET LOCAL citus.propagate_set_commands = 'local'` inside transactions.
- **Caching & Single-Flight:** Redis (`noeviction`) with tenant+scope SHA-256-hashed cache keys (`co:p2a:v1:t{tenant_id}:s{scope_hash}:{kpi}[:f{fresh_seconds}]`) and companion bounded `:stale` keys.
- **Exact Money:** PostgreSQL `numeric(14,2)::text` and PHP BCMath (`bcadd`/`bcsub`/`bccomp`, scale 2). Zero PHP float math in new KPI/financial code.
- **UI / Theme:** Crimson Obsidian theme (`crimson-obsidian-theme.css`) layered cleanly alongside Filament v3 without mutating `sb-noc-theme.css` during Phase 2A.
- **RBAC:** `RbacService` permission checks (e.g., `radius.coa`) + Laravel Policies (`InvoicePolicy`, `PaymentPolicy`, `SubscriberPolicy`, etc.).

## Current Phase Status
- **P0-01..P0-14:** CLOSED.
- **Crimson Obsidian Phase 1:** Sealed under `/home/codexdev/audit-runs/crimson-obsidian-phase1-closeout/`.
- **Crimson Obsidian Phase 2A:** Committed at `e4def9b7f335510d053110e3beeaf51dae2cad50`, Codex V3 audit **`PASS_WITH_NON_BLOCKING_NOTES`** (B-01..B-05 CLOSED, N-02 CLOSED). Separate visual gate `N-04` pending.
- **Crimson Obsidian Phase 2B:** Not started. Pre-flight catches recorded in `docs/audit/supervisor/BLOCKERS.md`. Awaiting owner approval for `WP-2B-01`.
