# STAGE 2 — MULTI-TENANT SECURITY REPORT

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Scope:** Complete audit of tenant isolation across all access paths

---

## Executive Summary

**Multi-tenant isolation is STRONG at the Eloquent/RBAC layer but has CRITICAL GAPS in raw SQL, queue jobs, scheduled commands, Redis caching, and webhook processing.** The `TenantScope` global scope + `BelongsToTenant` write guard + `RbacService` cross-tenant blocking provide defense-in-depth for standard API access. However, background jobs, raw SQL queries, and infrastructure components bypass these controls.

---

## Tenant-Owned Models Inventory

| Model | Table | TenantScope | BelongsToTenant | Policy | Primary Key |
|-------|-------|-------------|-----------------|--------|-------------|
| `Subscriber` | `subscribers` | ✅ | ✅ | `SubscriberPolicy` | `(tenant_id, subscriber_id)` |
| `Invoice` | `invoices` | ✅ | ✅ | `InvoicePolicy` | `(tenant_id, invoice_id)` |
| `Payment` | `payments` | ✅ | ✅ | `PaymentPolicy` | `(tenant_id, payment_id)` |
| `Nas` | `nas` | ✅ | ✅ | `NasPolicy` | `(tenant_id, id)` |
| `Tariff` | `tariffs` | ✅ | ✅ | (via Subscriber) | Reference table |
| `IpPool` | `ip_pools` | ✅ | ✅ | (via Subscriber) | `(tenant_id, id)` |
| `User` | `users` | ✅ | ✅ | `UserPolicy` | `(tenant_id, id)` |
| `Ticket` | `tickets` | ✅ | ✅ | (via Subscriber) | `(tenant_id, id)` |
| `Package` | `packages` | ✅ | ✅ | (via Subscriber) | `(tenant_id, id)` |
| `HotspotVoucher` | `hotspot_vouchers` | ✅ | ✅ | — | `(tenant_id, id)` |
| `CgnatBinding` | `cgnat_bindings` | ✅ | ✅ | — | `(tenant_id, id)` |
| `NetworkDevice` | `network_devices` | ✅ | ✅ | — | `(tenant_id, id)` |
| `Olt` | `olts` | ✅ | ✅ | — | `(tenant_id, id)` |
| `Onu` | `onus` | ✅ | ✅ | — | `(tenant_id, id)` |

**Reference Tables (no tenant_id):** `tenants`, `tariffs` (also reference), `radgroupcheck`, `radgroupreply`, `radusergroup`, `radpostauth`

---

## Access Path Analysis

### 1. Eloquent ORM (Standard API) — ✅ SECURE

**Mechanism:** `TenantScope` global scope applied in `Model::booted()`:
```php
static::addGlobalScope(new TenantScope);
```

**TenantScope Logic:**
```php
public function apply(Builder $builder, Model $model): void {
    $context = app(TenantContext::class);
    if ($context->isSuperAdmin() && $context->getTenantId() === null) {
        return; // SuperAdmin global view
    }
    $tenantId = $context->getTenantId();
    if ($tenantId !== null) {
        $builder->where($model->qualifyColumn('tenant_id'), '=', $tenantId);
    }
}
```

**Context Resolution:** `AuthenticateApiToken` middleware → `TenantContext::setFromUser($user, $overrideTenantId)`

**Test Coverage:** `MultiTenancyAndRbacTest::test_eloquent_global_tenant_scope_direct_queries()` — **PASS**

---

### 2. RBAC Policy Enforcement — ✅ SECURE

**Mechanism:** `RbacService::can($user, $permission, $resource)` checks:
```php
if ($resource !== null && isset($resource->tenant_id)) {
    if ((int) $resource->tenant_id !== (int) $user->tenant_id) {
        return false; // Cross-tenant blocked
    }
}
```

**Applied At:**
- Filament Resources: `InvoicePolicy`, `NasPolicy`, `PaymentPolicy`, `SubscriberPolicy`, `TenantPolicy`, `UserPolicy`
- API Routes: `routes/api.php` uses `middleware(['permission:...', 'role:...'])`
- Controller Actions: Explicit `$this->authorize()` calls

**Test Coverage:** 
- `MultiTenancyAndRbacTest` — 4 cross-tenant access tests (403/404)
- `FilamentResourceAuthorizationTest` — 12 policy tests
- `UnauthenticatedDestructiveRoutesTest` — 15 auth tests

---

### 3. Write Guard (BelongsToTenant) — ✅ SECURE

**Mechanism:** `creating` event auto-assigns `tenant_id` from context, blocks spoofing:
```php
// Non-SuperAdmin: explicit tenant_id must match context
if ($explicitlySupplied && $suppliedValue !== null) {
    if (!$isSuperAdmin && (int)$contextTenantId !== $suppliedValue) {
        throw new AuthorizationException('Cross-tenant tenant_id assignment restricted');
    }
}
// Auto-assign from context if not supplied
if ($contextTenantId !== null) {
    $model->tenant_id = (int)$contextTenantId;
}
```

**Test Coverage:** `MultiTenancyAndRbacTest::test_reseller_creating_subscriber_is_automatically_pinned_to_their_tenant()` — **PASS**

---

### 4. Raw SQL (DB::table, DB::select, DB::statement) — ❌ VULNERABLE

**Locations with Raw SQL Missing Tenant Filter:**

| File | Method | Risk |
|------|--------|------|
| `IngestAccountingBatchToClickHouseJob.php` | `handle()` | Reads `radacct` without tenant filter |
| `ReconcileMfsPaymentsJob.php` | `handle()` | Updates payments/invoices without tenant context |
| `RestoreSubscriberOnPaymentJob.php` | `handle()` | Accepts `tenantId` param but not validated |
| `DispatchCoaDisconnectJob.php` | `handle()` | Reads `nas` without tenant filter |
| `SyncNasRouterStateJob.php` | `handle()` | Reads/writes `nas` without tenant filter |
| `PollNetworkDevicesJob.php` | `handle()` | Reads `network_devices` without tenant filter |
| `MaintainRadacctPartitionsCommand.php` | `handle()` | DDL on `radacct` partitions — no tenant |
| `PruneRadacctPartitions.php` | `handle()` | Deletes old partitions — no tenant |
| `ProbeAaaLatencyCommand.php` | `handle()` | Queries `radacct` — no tenant |
| `ReportBtrcComplianceCommand.php` | `handle()` | Queries `btrc_audit_logs` — no tenant |
| `ReportVatMushakCommand.php` | `handle()` | Queries invoices — no tenant |
| `MfsWebhookController.php` | `processWebhook()` | Uses `invoice->tenant_id` but webhook not scoped |
| `SslCommerzWebhookController.php` | `ipn()` | Hardcoded `$tenantId = 1` (line 90) |
| `WebhookIdempotencyService.php` | `verifyAndLock()` | Fallback DB query no tenant filter |

**Critical Example — SslCommerzWebhookController:**
```php
$tenantId = 1; // HARDCODED — line 90
DB::transaction(function () use ($tranId, $payload, $subscriberId, $invoiceId, $amount, $tenantId): void {
    // All operations use hardcoded tenantId = 1
});
```

**Impact:** **All webhook payments attributed to Tenant 1** regardless of actual subscriber tenant.

---

### 5. Queue Jobs — ❌ VULNERABLE

**Problem:** Jobs dispatched from authenticated requests lose tenant context unless explicitly passed.

**Jobs Missing Tenant Context Propagation:**
| Job | Dispatched From | Tenant Context Passed? |
|-----|-----------------|----------------------|
| `RestoreSubscriberOnPaymentJob` | `MfsWebhookController`, `SslCommerzWebhookController` | ✅ Passed as param |
| `DispatchCoaDisconnectJob` | `RadiusCoaService` | ❌ No |
| `ExpireOverdueSubscribersJob` | API `/jobs/expire-overdue` | ❌ No (scheduled) |
| `IngestAccountingBatchToClickHouseJob` | Scheduled | ❌ No |
| `ReconcileMfsPaymentsJob` | Scheduled | ❌ No |
| `SendTransactionalNotificationJob` | Various | ❌ No |
| `ForceDisconnectSessionJob` | API/CoA | ❌ No |

**Fix Pattern:** 
```php
// In controller with auth context
$tenantId = app(TenantContext::class)->getTenantId();
SomeJob::dispatch($data, $tenantId)->onQueue('critical');

// In job
public function handle(): void {
    $tenantContext = app(TenantContext::class);
    $tenantContext->setTenantId($this->tenantId);
    $tenantContext->setSuperAdmin(false);
    // Now Eloquent queries are scoped
}
```

---

### 6. Scheduled Commands — ❌ VULNERABLE

**Commands Running Without Tenant Context:**
```php
// app/Console/Kernel.php schedule
$schedule->command('subscribers:expire-overdue')->dailyAt('00:01'); // No tenant
$schedule->command('radacct:maintain-partitions')->dailyAt('02:00'); // No tenant
$schedule->command('radacct:prune-partitions')->dailyAt('03:00'); // No tenant
$schedule->command('btrc:compliance-report')->monthly(); // No tenant
$schedule->command('vat:mushak-report')->monthly(); // No tenant
$schedule->command('mfs:rotate-secrets')->dailyAt('04:00'); // No tenant
```

**Impact:** Commands run as **SuperAdmin global** (no tenant filter) — may process cross-tenant data incorrectly or expose data in logs.

---

### 7. Redis Cache — ❌ VULNERABLE

**RadiusSyncService::refreshFastPathCache():**
```php
Redis::setex("radius:auth:{$username}", self::CACHE_TTL_SECONDS, json_encode($payload));
```

**Problem:** Cache key `radius:auth:{username}` — **no tenant prefix**. `username` is unique per tenant (composite unique `(tenant_id, username)`) but **not globally unique**.

**Scenario:** Tenant A: `user1`, Tenant B: `user1` → **same cache key** → Tenant A gets Tenant B's cached password/pool/rate-limit.

**Fix:** `radius:auth:{tenant_id}:{username}` or use globally unique identifier.

---

### 8. Webhook Processing — ❌ VULNERABLE

**MfsWebhookController:** Uses `invoice->tenant_id` (from validated invoice) — **partially protected** but webhook itself not tenant-scoped.

**SslCommerzWebhookController:** **HARDCODED `$tenantId = 1`** — all payments to Tenant 1.

**VerifyMfsReplayProtection Middleware:** No tenant context — validates nonce globally (correct for replay protection) but doesn't establish tenant boundary.

---

### 9. Filament Admin Panel — ✅ SECURE (with caveats)

**Access Control:** `User::canAccessPanel()` allows 6 roles including TenantAdmin.

**Resource Scoping:** Filament resources use `TenantScope` via Eloquent — **list views scoped**.

**Export/Report Risk:** Filament exports use `InvoiceResource::getEloquentQuery()` → scoped. **But** custom report actions may use raw SQL.

**Action Buttons:** `NasResource::getHeaderActions()` etc. — need explicit `$this->authorize()` checks.

---

### 10. ClickHouse Analytics — ❌ VULNERABLE

**IngestAccountingBatchToClickHouseJob:** Raw SQL reads `radacct` without tenant filter → **all tenants' accounting data ingested to ClickHouse**.

**ClickHouse Queries:** `IpdrController::search()` — no tenant filter shown.

**Fix:** ClickHouse tables must include `tenant_id` and all queries must filter.

---

### 11. API Token Authentication — ✅ SECURE

**Mechanism:** `AuthenticateApiToken` middleware:
1. Validates HMAC-SHA256 token hash
2. Sets `Auth::setUser($user)`
3. Resolves `X-Tenant-ID` header (SuperAdmin only)
4. Binds `TenantContext::setFromUser($user, $overrideTenantId)`

**Cross-Tenant Token Use Blocked:**
```php
if ($requestedId !== (int) $user->tenant_id) {
    return response()->json(['error' => 'Forbidden', 'message' => 'Cross-tenant impersonation restricted to SuperAdmin'], 403);
}
```

**Test Coverage:** `ApiTokenHashingTest`, `UnauthenticatedDestructiveRoutesTest` — **PASS**

---

### 12. Database-Level Constraints — ✅ SECURE

**Citus Composite Keys:** All distributed tables have `tenant_id` in PK/UK:
- `subscribers`: PK `(tenant_id, subscriber_id)`, UK `(tenant_id, username)`
- `invoices`: PK `(tenant_id, invoice_id)`, UK `(tenant_id, isp_bin_number)`
- `payments`: PK `(tenant_id, payment_id)`, UK `(tenant_id, trx_id)`
- `radcheck`: PK `(tenant_id, id)`, UK `(tenant_id, id)`
- `radreply`: PK `(tenant_id, id)`, UK `(tenant_id, id)`
- `nas`: PK `(tenant_id, id)`, UK `(tenant_id, nasname)`
- `radacct`: PK `(tenant_id, radacctid)`

**Citus Enforcement:** Distribution column in PK/UK ensures **per-shard uniqueness** — duplicate `(tenant_id, username)` rejected at shard level.

---

## Cross-Tenant Attack Vectors

| Vector | Mitigation | Status |
|--------|------------|--------|
| **API: Direct ID access** | `RbacService::can($user, $perm, $resource)` checks `resource->tenant_id` | ✅ BLOCKED (403/404) |
| **API: Bulk operations** | `TenantScope` on `Subscriber::whereIn()` etc. | ✅ SCOPED |
| **Webhook: Spoofed invoice_id** | `MfsWebhookController` resolves invoice → gets tenant from invoice | ⚠️ PARTIAL (webhook not scoped) |
| **Webhook: SSLCOMMERZ hardcoded** | `SslCommerzWebhookController::$tenantId = 1` | ❌ **BYPASS** |
| **Job: Queue payload tampering** | Jobs accept `tenantId` param but don't validate | ❌ **BYPASS** |
| **Job: Scheduled command** | No tenant context — runs global | ❌ **BYPASS** |
| **Redis: Cache collision** | Key `radius:auth:{username}` no tenant | ❌ **BYPASS** |
| **ClickHouse: Analytics query** | No tenant filter in queries | ❌ **BYPASS** |
| **Raw SQL: Direct DB access** | No TenantScope on `DB::table()` | ❌ **BYPASS** |
| **Filament: Export all** | Uses Eloquent → scoped | ✅ SCOPED |

---

## Remediation Priority

### P0 — Critical (Production Blockers)
1. **Fix SslCommerzWebhookController hardcoded tenant** — resolve tenant from invoice/subscriber
2. **Add tenant context to all queue jobs** — pass `tenantId` from dispatcher, bind in job `handle()`
3. **Add tenant context to scheduled commands** — iterate tenants or run per-tenant
4. **Fix Redis cache key** — prefix with `tenant_id`

### P1 — High
5. **Audit all raw SQL** — add `->where('tenant_id', $tenantId)` or use Eloquent
6. **Fix ClickHouse ingest** — filter by tenant, include tenant_id in ClickHouse schema
7. **Add tenant_id to nas table** — fix FreeRADIUS client loading + migration conflict
8. **Validate job tenantId parameter** — ensure matches dispatcher's context

### P2 — Medium
9. **Add tenant scope to Filament custom actions/reports**
10. **Document tenant context propagation pattern** for developers
11. **Add integration test** for cross-tenant job isolation

---

## Verification Tests Required

```php
// 1. Job tenant isolation
public function test_job_respects_tenant_context(): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $subA = Subscriber::factory()->for($tenantA)->create();
    $subB = Subscriber::factory()->for($tenantB)->create();
    
    // Dispatch job as Tenant A
    $this->actingAs($tenantA->adminUser)
         ->postJson('/api/v1/some-action', ['subscriber_id' => $subB->id]);
    
    // Job should fail or be scoped to Tenant A
    $this->assertEquals(403, $response->status());
}

// 2. Redis cache collision
public function test_redis_cache_tenant_isolation(): void {
    $tenantA = Tenant::factory()->create();
    $tenantB = Tenant::factory()->create();
    $subA = Subscriber::factory()->for($tenantA)->create(['username' => 'sameuser']);
    $subB = Subscriber::factory()->for($tenantB)->create(['username' => 'sameuser']);
    
    RadiusSyncService::syncSubscriber([...$subA...]);
    RadiusSyncService::syncSubscriber([...$subB...]);
    
    $cacheA = Redis::get("radius:auth:{$tenantA->id}:sameuser");
    $cacheB = Redis::get("radius:auth:{$tenantB->id}:sameuser");
    
    $this->assertNotEquals($cacheA, $cacheB);
}

// 3. Scheduled command per-tenant
public function test_scheduled_command_scopes_per_tenant(): void {
    // Verify command iterates tenants or accepts tenant filter
}
```

---

## Verdict

**Application-layer multi-tenancy (Eloquent + RBAC + Policies) is PRODUCTION-READY.** 

**Infrastructure-layer multi-tenancy (Jobs, Commands, Raw SQL, Redis, ClickHouse, Webhooks) is NOT PRODUCTION-READY.** 

**P0 fixes required before any multi-tenant deployment.**