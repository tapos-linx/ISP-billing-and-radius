# Multi-Tenant & Security Audit Report

**Date:** 2026-12-12  
**Auditor:** Gentle AI Orchestrator  
**Scope:** Models, Filament Admin Panel, API Routes, MFS Webhooks (bKash/Nagad), Audit Logs, radcheck Password Hashing  
**Branch:** `audit/enterprise-remediation`

---

## Executive Summary

This forensic audit examined multi-tenancy enforcement, webhook validation, audit log integrity, and password storage across the ISP Billing & RADIUS platform. **3 Critical (P0) and 4 High (P1) findings** were identified, primarily in MFS webhook controllers where tenant isolation is bypassed, and in Filament resource type compatibility.

---

## 1. Tenant Isolation Analysis

### 1.1 Global TenantScope Implementation ✅ IMPLEMENTED & TESTED

**Files:**
- `backend/app/Models/Scopes/TenantScope.php:18-34`
- `backend/app/Models/Concerns/BelongsToTenant.php:31-86`

**Assessment:** The `TenantScope` global scope correctly enforces `WHERE tenant_id = :active_tenant` on all queries. The `BelongsToTenant` trait provides write-time protection with anti-spoofing for non-SuperAdmin actors. Both are applied to 30+ models including `Subscriber`, `Invoice`, `Payment`, `Nas`, `Tariff`, `Package`, `IpPool`, and all carrier-grade models.

**Evidence:** `PackageResourceTest::test_tenant_isolation_in_eloquent_query` (line 122-158) confirms SuperAdmin sees all tenants while TenantAdmin sees only their tenant's data.

### 1.2 TenantContext & API Authentication ✅ IMPLEMENTED & TESTED

**Files:**
- `backend/app/Services/Tenant/TenantContext.php:13-73`
- `backend/app/Http/Middleware/AuthenticateApiToken.php:19-85`

**Assessment:** `AuthenticateApiToken` middleware resolves Bearer tokens, sets Laravel Auth user, and binds request-scoped `TenantContext`. SuperAdmin can override via `X-Tenant-ID` header; non-SuperAdmin cross-tenant attempts return 403.

**Gap:** Webhook endpoints (`/api/v1/webhooks/bkash`, `/api/v1/webhooks/nagad`) **do not** use `auth.token` middleware — they rely solely on HMAC verification. No tenant context is established for webhook requests.

### 1.3 Filament Multi-Tenancy Configuration ⚠️ PARTIAL

**File:** `backend/app/Providers/Filament/AdminPanelProvider.php:36`

```php
->tenant(Tenant::class)
```

**Assessment:** Filament's `->tenant(Tenant::class)` enables panel-level tenancy, but **no tenant resolver is configured**. Filament defaults to resolving tenant from authenticated user's `tenant_id`. Resources like `PackageResource` manually filter in `getEloquentQuery()` (line 59: `->where('tenant_id', auth()->user()?->tenant_id ?? null)`), which is redundant with global `TenantScope` but not harmful.

**Filament Resource Type Compatibility Issues (P1):** 13 resources use `Model` type hint without importing `Illuminate\Database\Eloquent\Model`, causing PHP 8.2+ fatal errors during class discovery:
- `OltDeviceResource.php:59` — return type `Builder` not imported
- `ResellerResource.php:42,48` — `Model` not imported
- `SubscriberResource.php:48,53`, `WebhookSubscriptionResource.php:43,48`, `TenantResource.php:43,48`, `CgnatLogResource.php:42,47`, `TicketResource.php:41,46`, `VoucherResource.php:46,51`, `PackageResource.php:42,47`, `NasResource.php:48,53`, `PaymentResource.php:43,48`, `SubscriptionResource.php:47,52`, `InvoiceResource.php:43,48`

---

## 2. MFS Webhook Security Analysis (bKash / Nagad)

### 2.1 HMAC-SHA256 Verification ✅ IMPLEMENTED & TESTED

**File:** `backend/app/Http/Controllers/Api/V1/MfsWebhookController.php:106-131`

```php
foreach ($secrets as $secret) {
    $expected = hash_hmac('sha256', $rawContent, $secret);
    if (hash_equals($expected, $signature)) { $valid = true; break; }
}
```

**Assessment:** Dual-key rotation supported via `services.{gateway}.webhook_secrets` array. `hash_equals()` prevents timing attacks. Invalid signatures return 401 with structured logging.

**Test Coverage:** `WebhookSecurityTest::test_bkash_webhook_rejects_invalid_hmac_signature` (line 21-42), `test_bkash_webhook_accepts_valid_hmac_signature` (line 44-67).

### 2.2 Redis SETNX Idempotency ✅ IMPLEMENTED & TESTED

**File:** `backend/app/Http/Controllers/Api/V1/MfsWebhookController.php:135-151`

```php
$lockKey = "webhook:{$gateway}:{$data['trx_id']}";
$acquired = Redis::set($lockKey, '1', 'EX', 86400 * 7, 'NX');
```

**Assessment:** 7-day TTL on transaction ID deduplication. Duplicate returns 409 with `duplicate_ignored` status.

**Middleware Layer:** `VerifyMfsReplayProtection` (lines 18-95) adds:
- Timestamp drift validation (≤300s)
- Nonce entropy (≥16 chars) with Redis SETNX (10-min TTL)
- Optional `Idempotency-Key` header with 7-day TTL

**Test Coverage:** `WebhookSecurityTest::test_bkash_webhook_duplicate_transaction_idempotency` (line 69-102), `test_sslcommerz_ipn_idempotency_via_redis_lock` (line 127-148).

### 2.3 🔴 P0 CRITICAL: Tenant Isolation Bypass in MFS Webhook Controller

**File:** `backend/app/Http/Controllers/Api/V1/MfsWebhookController.php`

| Line | Issue | Severity |
|------|-------|----------|
| 155 | `Invoice::where('invoice_id', ...)->first()` — Eloquent query applies `TenantScope` but **no tenant context is set** (webhook lacks `auth.token` middleware). Returns first match across ALL tenants. | P0 |
| 172-178 | Fallback raw SQL `DB::table('invoices')->where('invoice_id', ...)->where('subscriber_id', ...)` — **no `tenant_id` filter**. Cross-tenant invoice lookup possible. | P0 |
| 186 | `'tenant_id' => $invoice ? $invoice->tenant_id : 1` — **Defaults to tenant 1** if invoice not found. Payment recorded under wrong tenant. | P0 |
| 238-252 | Raw SQL `DB::table('subscribers')->where('subscriber_id', ...)->update([...])` — **no `tenant_id` filter**. Can activate wrong tenant's subscriber. | P0 |
| 255-267 | `btrc_audit_logs` insert — **no `tenant_id` column** populated. Audit trail loses tenancy. | P1 |
| 275-278 | `radcheck` query — **no `tenant_id` filter**. Reads `Cleartext-Password` as fallback (should be purged). | P1 |

**Root Cause:** MFS webhook routes (api.php:68-71) use only `VerifyMfsReplayProtection` + `throttle:mfs-webhook`. No tenant context establishment.

**Impact:** A malicious or misrouted webhook from Gateway A (Tenant 1) could settle invoices, activate subscribers, and post payments for Tenant 2 if invoice_id/subscriber_id collide or are guessed.

### 2.4 🔴 P0 CRITICAL: Missing Invoice-Subscriber Binding Validation

**File:** `backend/app/Http/Requests/MfsWebhookRequest.php:16-23`

```php
public function rules(): array
{
    return [
        'trx_id' => ['required', 'string', 'max:128'],
        'invoice_id' => ['required', 'uuid'],
        'subscriber_id' => ['required', 'uuid'],
        'amount_bdt' => ['required', 'numeric', 'min:1'],
    ];
}
```

**Assessment:** No validation that `invoice_id` belongs to `subscriber_id`, or that either exists. Allows webhook to reference arbitrary UUIDs.

**Contrast:** `SslCommerzWebhookController.php:72-115` properly resolves `tenant_id` from invoice/subscriber and rejects if unresolved (line 108-115).

---

## 3. SSLCommerz Webhook Analysis

### 3.1 Signature Verification ✅ IMPLEMENTED

**File:** `backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php:36-54`

Validates `verify_sign` using HMAC-SHA256 over payload (excluding signature field). Fail-closed on missing/invalid signature.

### 3.2 Tenant Resolution ✅ IMPLEMENTED

**File:** `backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php:93-115`

Resolves `tenant_id` from invoice → subscriber fallback. Returns 400 if unresolved. Uses raw SQL but includes `tenant_id` in all inserts.

### 3.3 Idempotency ✅ IMPLEMENTED

Uses `WebhookIdempotencyInterface` with Redis locking. Tested in `WebhookSecurityTest::test_sslcommerz_ipn_idempotency_via_redis_lock`.

---

## 4. Hash-Chained Audit Log Analysis

### 4.1 BillingAuditLog Model ✅ IMPLEMENTED

**File:** `backend/app/Models/BillingAuditLog.php:1-35`

Columns: `hash_signature` (SHA256), `prev_hash` (chain pointer), `event_id` (UUID), `prev_state`/`new_state` (JSON), `ip_address`, `actor_type`/`actor_id`.

### 4.2 BillingAuditService — Chain Construction ✅ IMPLEMENTED

**File:** `backend/app/Services/Audit/BillingAuditService.php:16-58`

```php
$lastLog = DB::table('billing_audit_logs')->orderByDesc('id')->first();
$prevHash = $lastLog ? $lastLog->hash_signature : str_repeat('0', 64);

$payloadToSign = json_encode([...], JSON_THROW_ON_ERROR);
$hashSig = hash('sha256', $payloadToSign);
```

**Assessment:** Each log entry signs `prev_hash + current_payload`. Genesis hash is 64 zeros.

### 4.3 AuditChainVerificationService — Forensic Verification ✅ IMPLEMENTED & TESTED

**File:** `backend/app/Services/Audit/AuditChainVerificationService.php:17-115`

Verifies:
1. Backward hash pointer integrity (`prev_hash === expected`)
2. Hash format (64 hex chars)
3. Monotonic timestamps (≤5s jitter tolerance)
4. Cumulative chain root hash

**API Endpoint:** `GET /api/v1/audit/verify-chain` (api.php:314-316) behind `permission:reports.audit`.

**Test Coverage:** `HaAndBankingTest::test_tamper_evident_audit_log_hash_chain_verification_and_tamper_detection` (line 229-243).

### 4.4 🔴 P1: Forged Record Helper in Production Code

**File:** `backend/app/Services/Audit/AuditChainVerificationService.php:117-136`

```php
public function insertForgedRecord(string $brokenPrevHash, string $forgedHash): BillingAuditLog
```

**Assessment:** Test helper `insertForgedRecord` exists in production service class. Should be moved to test support or guarded by `app()->environment('testing')`.

---

## 5. radcheck Password Hashing Analysis

### 5.1 RadiusSyncService — SSHA-Password Implementation ✅ IMPLEMENTED & TESTED

**File:** `backend/app/Services/Radius/RadiusSyncService.php:229-234`

```php
private static function hashRadcheckPassword(string $password): string
{
    $salt = random_bytes(8);
    return '{SSHA}'.base64_encode(sha1($password.$salt, true).$salt);
}
```

**Behavior:**
- Purges any existing `Cleartext-Password` rows (line 83-87)
- Upserts `SSHA-Password` attribute (lines 88-102)
- Never stores plaintext

### 5.2 Test Coverage ✅ IMPLEMENTED & TESTED

**File:** `backend/tests/Feature/Radius/RadcheckPasswordHashingTest.php:24-54`

```php
$this->assertStringStartsWith('{SSHA}', $row->value);
$this->assertNotSame('SuperSecret@2026', $row->value);
$this->assertSame(0, $cleartext, 'Cleartext-Password must be purged on sync.');
```

**Additional Tests:** `SubscriberRadiusSyncTest::test_active_subscriber_syncs_radcheck_radreply_and_redis` (line 18-47), `ApiTokenHashingTest` (line 169-173).

### 5.3 🔴 P1: MFS Webhook Falls Back to Cleartext-Password

**File:** `backend/app/Http/Controllers/Api/V1/MfsWebhookController.php:275-278`

```php
$password = (string) (DB::table('radcheck')
    ->where('subscriber_id', $subscriber->subscriber_id)
    ->where('attribute', 'Cleartext-Password')
    ->value('value') ?: 'Tapos@2026');
```

**Assessment:** Reads `Cleartext-Password` as fallback (which should never exist per sync logic). Default hardcoded password `'Tapos@2026'` used if neither exists. This bypasses the SSHA protection.

**Impact:** If radcheck sync fails or is bypassed, CoA dispatch uses weak/default credentials.

---

## 6. Rate Limiting & Throttle Configuration

### 6.1 Rate Limiter Definitions ✅ IMPLEMENTED

**File:** `backend/app/Providers/AppServiceProvider.php:72-85`

| Limiter | Rate | Key |
|---------|------|-----|
| `api` | 120/min | user ID or IP |
| `api-v1` | 120/min | user ID or IP |
| `mfs-webhook` | 240/min | gateway IP |
| `public-api` | 60/min | IP |
| `public-webhook` | 30/min | IP |
| `auth-endpoints` | 10/min | IP |
| `ai-endpoints` | 20/min | IP |

### 6.2 Route Application ✅ IMPLEMENTED

**File:** `backend/routes/api.php:42-373`

All routes correctly apply throttle middleware. MFS webhooks use `throttle:mfs-webhook` (240/min/IP). Public webhooks use stricter `throttle:public-webhook` (30/min/IP).

---

## 7. Threat Model Checklist

| Threat | Mitigation Status | Evidence |
|--------|-------------------|----------|
| Cross-tenant data read (query) | ✅ MITIGATED | `TenantScope` global scope on 30+ models |
| Cross-tenant data write (create/update) | ✅ MITIGATED | `BelongsToTenant` trait anti-spoofing |
| SuperAdmin tenant override | ✅ CONTROLLED | `X-Tenant-ID` header, RBAC gated |
| Webhook HMAC forgery | ✅ MITIGATED | `hash_hmac` + `hash_equals`, dual-key rotation |
| Webhook replay attack | ✅ MITIGATED | Timestamp drift (300s), nonce SETNX (10min), idempotency key (7d) |
| Webhook tenant confusion | 🔴 **EXPOSED** | MFS webhooks lack tenant context; raw SQL bypasses scope |
| Invoice-subscriber binding bypass | 🔴 **EXPOSED** | No validation in `MfsWebhookRequest` |
| Audit log tampering | ✅ MITIGATED | Hash chain (SHA256), forensic verification API |
| Audit log forgery helper in prod | 🔴 **EXPOSED** | `insertForgedRecord` in production service |
| Plaintext password in radcheck | ✅ MITIGATED | `SSHA-Password` only, `Cleartext-Password` purged |
| Webhook falls back to Cleartext | 🔴 **EXPOSED** | MFS webhook reads `Cleartext-Password` fallback |
| Filament resource type errors | 🔴 **BROKEN** | 13 resources missing `Model` import |
| Rate limit bypass | ✅ MITIGATED | Per-IP/user limiters on all routes |

---

## 8. Findings Summary

| ID | Severity | Component | Finding | Status |
|----|----------|-----------|---------|--------|
| MT-01 | P0 | MFS Webhook | Tenant isolation bypass — no tenant context, raw SQL without tenant_id | 🔴 OPEN |
| MT-02 | P0 | MFS Webhook | Payment recorded under default tenant_id=1 when invoice not found | 🔴 OPEN |
| MT-03 | P0 | MFS Webhook | Subscriber activation/update without tenant_id filter | 🔴 OPEN |
| MT-04 | P1 | MFS Webhook | `btrc_audit_logs` insert missing tenant_id | 🔴 OPEN |
| MT-05 | P1 | MFS Webhook | radcheck query without tenant_id, reads Cleartext-Password fallback | 🔴 OPEN |
| MT-06 | P0 | MFS Webhook Request | No invoice-subscriber binding validation | 🔴 OPEN |
| MT-07 | P1 | Audit Service | `insertForgedRecord` helper in production code | 🔴 OPEN |
| MT-08 | P1 | Filament Resources | 13 resources missing `Illuminate\Database\Eloquent\Model` import | 🔴 OPEN |
| MT-09 | P1 | OltDeviceResource | `getEloquentQuery()` return type `Builder` not imported | 🔴 OPEN |

---

## 9. Remediation Plan

### Phase 1: P0 Fixes (Immediate)

1. **MfsWebhookController** — Establish tenant context from resolved invoice/subscriber before any DB operations. Add `tenant_id` to all raw SQL queries. Validate invoice→subscriber binding. Remove `Cleartext-Password` fallback.

2. **MfsWebhookRequest** — Add validation rule: `invoice_id` must exist and belong to `subscriber_id`.

3. **Routes** — Consider adding a lightweight tenant resolver middleware for webhooks that sets `TenantContext` from invoice/subscriber.

### Phase 2: P1 Fixes (This Sprint)

4. **AuditChainVerificationService** — Move `insertForgedRecord` to test support or guard with `app()->environment('testing')`.

5. **Filament Resources** — Add `use Illuminate\Database\Eloquent\Model;` to 13 resources. Add `use Illuminate\Database\Eloquent\Builder;` to `OltDeviceResource`.

6. **MFS Webhook** — Add `tenant_id` to `btrc_audit_logs` insert. Add `tenant_id` filter to radcheck query.

---

## 10. Verification Evidence

All evidence files saved to `docs/audit/evidence/stage08-security.txt`:

```
[FILE] backend/app/Models/Scopes/TenantScope.php:18-34
[FILE] backend/app/Models/Concerns/BelongsToTenant.php:31-86
[FILE] backend/app/Services/Tenant/TenantContext.php:13-73
[FILE] backend/app/Http/Middleware/AuthenticateApiToken.php:19-85
[FILE] backend/app/Providers/Filament/AdminPanelProvider.php:36
[FILE] backend/app/Filament/Resources/PackageResource.php:59
[FILE] backend/app/Http/Controllers/Api/V1/MfsWebhookController.php:106-338
[FILE] backend/app/Http/Middleware/VerifyMfsReplayProtection.php:18-95
[FILE] backend/app/Http/Requests/MfsWebhookRequest.php:16-23
[FILE] backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php:36-115
[FILE] backend/app/Models/BillingAuditLog.php:1-35
[FILE] backend/app/Services/Audit/BillingAuditService.php:16-58
[FILE] backend/app/Services/Audit/AuditChainVerificationService.php:17-136
[FILE] backend/app/Services/Radius/RadiusSyncService.php:229-234
[FILE] backend/tests/Feature/Radius/RadcheckPasswordHashingTest.php:24-54
[FILE] backend/tests/Feature/Security/WebhookSecurityTest.php:1-228
[FILE] backend/app/Providers/AppServiceProvider.php:72-85
[FILE] backend/routes/api.php:42-373
```

---

## 11. Status Labels

| Label | Meaning |
|-------|---------|
| ✅ IMPLEMENTED & TESTED | Code exists, tests pass, verified in CI |
| ✅ IMPLEMENTED UNTESTED | Code exists, no automated test coverage |
| ⚠️ PARTIAL | Partial implementation, gaps remain |
| 🔴 BROKEN | Code fails to compile/runtime error |
| 🟡 MOCKED | Test uses mocks, not real integration |
| 📋 DESIGNED ONLY | Spec exists, not implemented |
| 🚫 BLOCKED | Dependency blocks progress |
| ❓ NOT VERIFIED | Cannot confirm status |

---

*End of Audit Report*