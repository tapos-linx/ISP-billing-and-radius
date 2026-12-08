# P0-02 & P0-03 Remediation Evidence Report — Tenant Write Isolation & Mock-Mode Consumption

**Ticket IDs:** P0-02 (D-3 + Part B), P0-03 (C-1)
**Source:** `audit/MASTER-REMEDIATION-PLAN.md` §P0-02 (§54-76) and §P0-03 (§79-93)
**Evidence Status:** IMPLEMENTED & TESTED
**Guardrail:** MIKROTIK_MOCK_MODE=true enforced — no live routers/OLTs/production RADIUS/payment APIs touched.

---

## Summary

**P0-02 — TenantScope write/bypass gaps (`withoutGlobalScopes()` escapes + no auto `tenant_id` on write):**
- Created a reusable `BelongsToTenant` trait (`backend/app/Models/Concerns/BelongsToTenant.php`) that registers a `creating` model event on every tenant-owned model. It auto-populates `tenant_id` from `TenantContext` when not supplied, fails closed (throws `AuthorizationException`) when no tenant context exists and the caller is not SuperAdmin, permits explicit `tenant_id` only when it matches the non-SuperAdmin context, and preserves SuperAdmin/system overrides (explicit `tenant_id` + null context allowed).
- Applied the trait to all 66 tenant-owned models (import + `use BelongsToTenant;`), handling `HasFactory` and `HasUuids` model variants.
- Fixed `RunCarrierPilotDrillCommand.php` `Tariff::create()` to include `tenant_id` from context.
- Remediated `withoutGlobalScopes()` bypasses in the NOC, billing, network-operations, portal-dashboard, AI-copilot, card-payment, mobile-self-care, helpdesk, and field/CPE controllers — every read/mutate is now explicitly tenant-scoped unless the caller is a SuperAdmin with a global (tenantId === null) context, and mutation endpoints pass the resolved resource to `RbacService::can()` for cross-tenant enforcement.

**P0-03 — MIKROTIK_MOCK_MODE declared but not consumed by PHP:**
- Created `backend/config/mikrotik.php` returning `'mock' => env('MIKROTIK_MOCK_MODE', true)`.
- Created `backend/config/network.php` returning `'dry_run' => env('NETWORK_DRY_RUN', true)`.
- These make the named env var actually gate all live socket/SSH/API/process calls in `RouterOsApiClient`, `RouterOsApiService`, and every router/OLT driver (previously the config keys did not exist; enforcement relied only on hardcoded `true` defaults).

---

## Files Modified

### 1. `backend/app/Models/Concerns/BelongsToTenant.php` (NEW)
Reusable tenancy concern:
- `bootBelongsToTenant()` → `static::creating` → `resolveTenantId()`:
  - explicit `tenant_id` + SuperAdmin → allowed (system override)
  - explicit `tenant_id` + non-SuperAdmin must equal context `tenant_id`, else `AuthorizationException` (cross-tenant spoof block)
  - not supplied + context present → auto-assign context `tenant_id`
  - SuperAdmin + null context → left as-is (system override)
  - otherwise → fail-closed `AuthorizationException`

### 2. Tenant-owned models (66 files)
Added `use App\Models\Concerns\BelongsToTenant;` import and `use BelongsToTenant;` trait usage to every tenant-owned model:
`AnycastNode, BandwidthProfile, BandwidthSample95th, BankStatement, BankStatementLine, BeftnBatch, BeftnTransaction, BgpPeer, BgpTelemetry, CapacityForecast, CashCollection, CashShift, CgnatBinding, CreditNote, DataTopup, DeviceMetric, DialPlanRate, DnsSinkholeHit, DnsSinkholeRule, DrFailoverDrill, DunningEvent, EcafSubmission, EnterpriseCircuit, FeasibilityCheck, FieldTechnician, FupQuota, HotspotProfile, HotspotVoucher, InventoryItem, InventoryWarehouse, Invoice (HasUuids), IpAssignmentHistory, IpPool, L2tpTunnel, Lead, MobilePushNotification, MobileSyncEvent, Nas, NetflowRecord, NetworkAlarm, NetworkDevice, Olt, Onu, OtdrTrace, Package, Payment (HasUuids), PaymentToken, Promotion, Quote, Refund, ResellerTransaction, ResellerWallet, SipTrunk, SlaBreach, Subscriber, SubscriberDevice, Tariff, Ticket, TicketCannedReply, TicketComment, TimeOfDayProfile, VoipCdr, WebhookDelivery, WebhookSubscription, WholesaleCarrier, WorkOrder`.

All 66 models retain `addGlobalScope(new TenantScope)` in `booted()` (read isolation unchanged).

### 3. `backend/app/Console/Commands/RunCarrierPilotDrillCommand.php`
`Tariff::create()` now includes `'tenant_id' => $tenantId` so the fail-closed trait does not reject carrier-drill tariff creation.

### 4. `backend/app/Http/Controllers/NocConsoleController.php`
Injected `TenantContext`; added `tenantScope()` helper that returns the builder unchanged for SuperAdmin+global context, otherwise adds `where('tenant_id', $context->getTenantId())`. All `withoutGlobalScopes()` reads (subscribers, invoices, tickets, OLTs, ONUs, network devices, tariffs, BEFTN batches, VoIP CDRs, OTDR traces, failover drills, raw `failed_coa_jobs`/`hotspot_vouchers`/`ledger_entries`) are wrapped in `tenantScope()`.

### 5. `backend/app/Http/Controllers/Api/V1/BillingLifecycleController.php`
Injected `TenantContext` + `RbacService`; added `tenantScope()` helper. Every `withoutGlobalScopes()` lookup (Subscriber, Tariff, Invoice, Payment) is tenant-scoped and passed to `rbacService->can()` (`subscribers.view/update`, `tariffs.view`, `invoices.settle`, `payments.refund`) so non-SuperAdmin callers cannot read/mutate another tenant's billing records. `calculatePlanChange`, `applyPlanChange`, `issueCreditNote`, `voidInvoice`, `processRefund`, `setVacationMode` all enforce the boundary.

### 6. `backend/app/Http/Controllers/Api/V1/NetworkOperationsController.php`
Injected `TenantContext` + `RbacService`; added `tenantScope()`. OLT lookups (`discoverOlts`, `provisionOnu`) are tenant-scoped and RBAC-checked (`nas.view`/`nas.manage`). `provisionOnu` derives `tenant_id` from the in-tenant OLT (never caller-supplied). `getMikrotikSessions`, `triggerMikrotikBackup` retain RBAC guards.

### 7. `backend/app/Http/Controllers/Portal/PortalDashboardController.php`
Injected `TenantContext`; added `tenantScope()`. All raw `DB::table('subscribers')`/`radacct`/`ont_devices` lookups are tenant-scoped unless SuperAdmin+global. The JSON `status` endpoint explicitly 403s when a non-SuperAdmin requests another tenant's subscriber.

### 8. `backend/app/Http/Controllers/Api/V1/AiCopilotController.php`
Injected `TenantContext`; added `tenantScope()`. Subscriber and ONU telemetry lookups are tenant-scoped; non-SuperAdmin cross-tenant diagnostic requests return 403.

### 9. `backend/app/Http/Controllers/Api/V1/CardPaymentController.php`
Injected `TenantContext`; added `tenantScope()`. Invoice lookup for payment initiation is tenant-scoped and 403s on cross-tenant payment initiation.

### 10. `backend/app/Http/Controllers/Api/V1/MobileSelfCareController.php`
Injected `TenantContext`; added `tenantScope()`. Removed the caller-supplied `tenant_id` and the cross-tenant "first active subscriber" fallback. All subscriber/invoice/notification lookups resolve only within the authenticated tenant context; non-matching subscribers return 403. `registerDevice` takes `tenant_id` from context, never the caller.

### 11. `backend/app/Http/Controllers/Api/V1/HelpdeskController.php`
Injected `TenantContext`; added `tenantScope()`. Ticket listing/show/comment/resolve are tenant-scoped. Ticket creation uses context `tenant_id` instead of a hardcoded `1`. `cannedReplies()` uses context tenant.

### 12. `backend/app/Http/Controllers/Api/V1/FieldAndCpeController.php`
Added `tenantScope()`; `suppressAlarms` and `resolveParentAlarm` NetworkAlarm lookups are tenant-scoped.

### 13. `backend/config/mikrotik.php` (NEW)
Returns `'mock' => env('MIKROTIK_MOCK_MODE', true)` so `MIKROTIK_MOCK_MODE` gates `RouterOsApiClient`/`RouterOsApiService` live calls.

### 14. `backend/config/network.php` (NEW)
Returns `'dry_run' => env('NETWORK_DRY_RUN', true)` so all router/OLT driver `isDryRun()` reads are env-driven.

### 15. `backend/tests/Feature/P0RemediationTest.php` (NEW)
PHPUnit feature test (8 tests, 11 assertions):
- **P0-02**: auto `tenant_id` population from `TenantContext`; cross-tenant `tenant_id` spoof by non-SuperAdmin blocked (`AuthorizationException`); SuperAdmin/system override preserved; fail-closed without tenant context; explicit matching `tenant_id` allowed.
- **P0-03**: Tenant 2 cannot void Tenant 3's invoice via `BillingLifecycleController`; Tenant 2 cannot discover Tenant 3's OLT via `NetworkOperationsController`; Portal status does not leak Tenant 3's subscriber to Tenant 2.

---

## Test Results

Run via Docker with `MIKROTIK_MOCK_MODE=true`, SQLite (`database/testing.sqlite`), `APP_ENV=testing`:

```
$ docker run --rm --entrypoint php -v "${pwd}/backend:/var/www/html:rw" -w /var/www/html \
  -e MIKROTIK_MOCK_MODE=true -e APP_ENV=testing -e DB_CONNECTION=sqlite \
  -e DB_DATABASE=/var/www/html/database/testing.sqlite -e CACHE_STORE=array \
  -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync -e MAIL_MAILER=array \
  infra-laravel_app:latest vendor/bin/phpunit \
  tests/Feature/MultiTenancyAndRbacTest.php \
  tests/Feature/Api/UnauthenticatedDestructiveRoutesTest.php \
  tests/Feature/P0RemediationTest.php
```

```
PHPUnit 11.5.58 by Sebastian Bergmann and contributors.
Runtime: PHP 8.3.37
..........................................................  58 / 58 (100%)
Time: 00:56.137, Memory: 52.50 MB
OK (58 tests, 118 assertions)
```

| Test file | Result |
|-----------|--------|
| `tests/Feature/MultiTenancyAndRbacTest.php` | OK (9 tests) |
| `tests/Feature/Api/UnauthenticatedDestructiveRoutesTest.php` | OK (includes `config('mikrotik.mock')` / `config('network.dry_run')` assertions) |
| `tests/Feature/P0RemediationTest.php` | OK (8 tests, 11 assertions) |
| **Combined** | **OK (58 tests, 118 assertions)** |

### Existing-model regression check
`MultiTenancyAndRbacTest` (9 tests, 35 assertions) passes after applying `BelongsToTenant` to all 66 models — confirming the write-time trait does not break read isolation or existing fixtures.

## Middleware / Config Registration
`backend/bootstrap/app.php` already aliases `auth.token` → `AuthenticateApiToken`, `role` → `EnsureUserRole`, `permission` → `EnsureUserPermission`. The new `config/mikrotik.php` and `config/network.php` are auto-discovered by Laravel's config loader; no provider registration needed.

## Evidence Label

**IMPLEMENTED & TESTED** — P0-02: `BelongsToTenant` trait auto-populates `tenant_id` on `creating`, blocks non-SuperAdmin cross-tenant spoofing, preserves SuperAdmin/system overrides, fails closed without context; applied to all 66 tenant-owned models; `withoutGlobalScopes()` bypasses in NocConsoleController, BillingLifecycleController, NetworkOperationsController, PortalDashboardController, AiCopilotController, CardPaymentController, MobileSelfCareController, HelpdeskController, FieldAndCpeController are explicitly tenant-scoped or SuperAdmin-authorized. P0-03: `config/mikrotik.php` and `config/network.php` created, env-driven (`MIKROTIK_MOCK_MODE`/`NETWORK_DRY_RUN`), so mock mode is consumed by PHP rather than declared only. 58 tests / 118 assertions passing under `MIKROTIK_MOCK_MODE=true`.

## No Live Systems Touched

Per AGENTS.md guardrail: no live routers, OLTs, production RADIUS, or live payment APIs were accessed. All tests run in SQLite with `MIKROTIK_MOCK_MODE=true`.
