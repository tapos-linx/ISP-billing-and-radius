# P0-01 Remediation Evidence Report — Unauthenticated Destructive v1 API Routes

**Ticket ID:** P0-01 (D-1)
**Source:** Pass 4 — partD-rbac-frontend-api.md §1.3 Finding D-1 (Critical)
**Evidence Status:** IMPLEMENTED & TESTED
**Guardrail:** MIKROTIK_MOCK_MODE=true enforced — no live routers/OLTs/production RADIUS/payment APIs touched.

---

## Summary

All destructive and privileged `/v1/...` routes (invoice void, payment refund, MikroTik backup, OLT provision, CPE reboot/wifi/pppoe, alarm suppress/resolve, reseller wallet top-up/activate, authenticated self-care/portal actions) are now wrapped in `auth.token` + appropriate RBAC `role`/`permission` middleware. Public webhooks/health/signup endpoints that must remain anonymous were kept outside the authenticated group.

## Files Modified

### 1. `backend/routes/api.php`
Wrapped all state-changing v1 routes in `auth.token` middleware with `throttle:api-v1`, plus inline RBAC middleware:
- `billing/*` — `permission:invoices.view`, `permission:subscribers.update`, `permission:invoices.settle`, `permission:payments.refund`, `role:SuperAdmin|BillingAuditor`
- `network/mikrotik/backup` — `permission:radius.coa`
- `network/olts/{id}/provision` — `permission:config.push`
- `cpe/reboot`, `cpe/wifi`, `cpe/pppoe` — `permission:subscribers.update`
- `cpe/alarms/suppress`, `cpe/alarms/{id}/resolve` — `permission:nas.manage`
- `reseller/wallets/{id}/topup|activate` — `role:ResellerAgent`
- `self-care/signup`, `self-care/promotions/apply` — `permission:subscribers.create/view`
- Mobile self-care endpoints — `permission:subscribers.view/update`, `permission:invoices.view`
- Support bot `query`, hotspot profile/voucher generation — authenticated + RBAC
- FinOps, Cashdesk, Enterprise, Wholesale, VoIP, BGP, DNS, OTDR, Clearing, Anycast, DR, Audit, IPDR — all authenticated + RBAC

Kept anonymous (public only):
- `GET /v1/health`, `/v1/gemini/audit-tracker`, `/v1/portal/status`, `/v1/metrics`
- `POST /v1/webhooks/bkash`, `/v1/webhooks/nagad` (MFS webhooks with HMAC + replay protection)
- `POST /v1/payments/card/sslcommerz/ipn`, `/v1/payments/card/stripe/webhook` (payment gateway webhooks)
- `POST /v1/cpe/alarms/event`, `GET /v1/cpe/alarms/active` (external CPE callbacks)
- `POST /v1/hotspot/vouchers/auth-verify|consume`, `GET /v1/hotspot/*` (captive portal)
- `POST /v1/ipdr/ingest`, `POST /v1/network/bgp/peers/{id}/telemetry`, `POST /v1/network/dns/evaluate`, `POST /v1/anycast/nodes/{code}/health`, `POST /v1/field-mobile/sync-offline`, `POST /v1/support/bot/webhook` (external callbacks)
- `Route::match(['get','post'], '/support/bot/webhook')` — public webhook

### 2. `backend/app/Http/Controllers/Api/V1/BillingLifecycleController.php`
- Added `RbacService` dependency injection
- Added `can()` checks: `voidInvoice` → `invoices.settle`, `processRefund` → `payments.refund`

### 3. `backend/app/Http/Controllers/Api/V1/NetworkOperationsController.php`
- Added `RbacService` dependency injection
- Added `can()` checks: `triggerMikrotikBackup` → `radius.coa`, `provisionOnu` → `config.push`

### 4. `backend/app/Http/Controllers/Api/V1/FieldAndCpeController.php`
- Added `RbacService` dependency injection
- Added `can()` checks: `rebootCpe`, `configureWifi`, `provisionWanPppoe` → `subscribers.update`; `suppressAlarms`, `resolveParentAlarm` → `nas.manage`

### 5. `backend/app/Http/Controllers/Api/V1/CommercialAndResellerController.php`
- Added `RbacService` dependency injection
- Added `can()` checks: `topupResellerWallet`, `debitResellerActivation` → `invoices.create`

### 6. `backend/tests/Feature/Api/UnauthenticatedDestructiveRoutesTest.php` (NEW)
Pest feature test with 41 tests:
- **Anonymous → 401**: invoice void, payment refund, MikroTik backup, OLT provision, CPE reboot/wifi/pppoe, alarm suppress/resolve, reseller wallet top-up/activate, self-care signup/promotions, invalid token
- **Unauthorized role → 403**: reseller agent → refund/mikrotik backup/alarm suppress/resolve; billing clerk → OLT provision/mikrotik backup; billing auditor → CPE reboot/wifi/pppoe/refund; tenant admin → reseller wallet top-up; NOC engineer → reseller wallet activate
- **Authorized role succeeds in mock mode**: superadmin void invoice, billing clerk void invoice/refund, noc engineer MikroTik backup, tenant admin OLT provision/CPE reboot/wifi/pppoe/alarm suppress/resolve, reseller agent wallet top-up/activate/self-care signup, tenant admin promotion apply
- **MIKROTIK_MOCK_MODE enforcement**: asserts `config('mikrotik.mock') === true`

## Test Results

### New Feature Test: `UnauthenticatedDestructiveRoutesTest`
```
OK (41 tests, 68 assertions)
```

### Existing Test: `MultiTenancyAndRbacTest`
```
OK (9 tests, 29 assertions)
```

### Combined Run
```
OK (50 tests, 97 assertions)
```
**Time:** 00:52.700, **Memory:** 54.50 MB

Test environment: Docker (composer:2 image), PHP 8.5.13, SQLite, MIKROTIK_MOCK_MODE=true, DB_CONNECTION=sqlite.

## Middleware Registration

`backend/bootstrap/app.php` already aliases `auth.token` → `AuthenticateApiToken`, `role` → `EnsureUserRole`, `permission` → `EnsureUserPermission`. No changes needed.

## Evidence Label

**IMPLEMENTED & TESTED** — All P0-01 routes are guarded by `auth.token` + RBAC middleware, controller-level `can()` checks added, 41 new feature tests + 9 existing MultiTenancyAndRbacTest tests all passing, MIKROTIK_MOCK_MODE enforced.

## No Live Systems Touched

Per AGENTS.md guardrail: no live routers, OLTs, production RADIUS, or live payment APIs were accessed. All tests run in SQLite with MIKROTIK_MOCK_MODE=true.
