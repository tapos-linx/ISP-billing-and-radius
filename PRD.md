# ISP Billing & FreeRADIUS — Phase Execution PRD (Bangladesh Market)

## Global Rules for Antigravity Agents
- Enforce strict multi-tenant isolation (`tenant_id` scoping on every query/model).
- Use `Gemini 4 Hydrogen` for implementation; escalate to `Neon` only for schema/security reviews.
- Save `/swarm` for complex architectural decisions or full security audits; handle day-to-day tasks one checkbox at a time.
- After completing ONE task checkbox, run tests, update `progress.txt`, and start a fresh thread (`/clear`).

## Phase 1: Local Payment Gateways (bKash, Nagad, SSLCommerz, aamarPay)
- [x] Create unified `PaymentGatewayInterface` and tenant-scoped gateway config table.
- [x] Implement webhook/IPN signature verification and idempotency keys for bKash & Nagad.
- [x] Add SSLCommerz & aamarPay callback handlers with atomic invoice settlement.
- [x] Write automated tests covering duplicate IPN replay and mismatched tenant callbacks.

## Phase 2: Field Cash Collection
- [x] Build collector cash-in-hand ledger (`cash_collections` table with collector/zone/tenant IDs).
- [x] Implement daily reconciliation workflow (pending -> verified -> deposited) with audit trail.
- [x] Add printable thermal/receipt API payload and SMS confirmation hook.

## Phase 3: MikroTik Migration & FreeRADIUS Sync
- [x] Build safe read-only MikroTik RouterOS import preview (PPPoE secrets, profiles, pools).
- [x] Add dry-run diff report comparing imported MikroTik users against FreeRADIUS `radcheck`/`radreply`.
- [x] Implement idempotent queue-based RADIUS CoA/disconnect triggers on plan change or expiry.

## Phase 4: Staff & Collector Payroll
- [x] Add staff salary structures, commission rules (per collection / new connection), and advances.
- [x] Implement monthly payroll run generator with tenant-scoped expense ledger entries.

## Phase 5: Network Mapping
- [x] Define schema for POPs, OLTs, splitters, fiber paths, and customer geo-coordinates.
- [x] Build read-only JSON map endpoint with outage-impact lookup (POP/OLT -> affected subscribers).
