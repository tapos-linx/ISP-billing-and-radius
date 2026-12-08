# P0-04 to P0-07 Remediation Report

**Date:** 2026-12-08
**Branch/Checkout:** `Z:\dev\repos\ISP-billing-and-radius`
**Mode enforced:** `MIKROTIK_MOCK_MODE=true` — zero live router / OLT / RADIUS / payment API calls. All tests run against the Docker stack with `REDIS_HOST=host.docker.internal`.

---

## Scope

Executed P0-04, P0-05, P0-06, P0-07 from `audit/MASTER-REMEDIATION-PLAN.md` following `AGENTS.md` evidence labels.

---

## P0-04 — NAS secret fallback fail-closed (no `insecure_default_secret`)

**Status: IMPLEMENTED & TESTED**

### Changes

1. `backend/app/Services/Radius/ClientsConfGenerator.php`
   - Removed the `insecure_default_secret` fallback at the NAS-secret resolution point.
   - `render()` now throws `RuntimeException` (`P0-04 CRITICAL SECURITY VIOLATION`) when a NAS secret is empty or equals `insecure_default_secret`, refusing to render `clients.conf`.
   - `validateIpAddress()` left intact.

2. `backend/app/Services/Radius/RadiusCoaService.php` (`resolveDefaultNas()`, ~L78-94)
   - Secret resolution order preserved: `/run/secrets/radius_secret` → `nas.secret`.
   - The `${RADIUS_SECRET}` literal placeholder fallback was removed.
   - Now throws `RuntimeException` when the resolved secret is empty, `insecure_default_secret`, or `${RADIUS_SECRET}` — fail-closed before any CoA/PoD operation.

3. `backend/app/Models/Nas.php`
   - `secret` remains fillable; no insecure default introduced.

### Evidence
- New test `tests/Feature/Radius/ClientsConfGeneratorTest.php`:
  - Empty secret → `RuntimeException` with `P0-04 CRITICAL SECURITY VIOLATION`.
  - `insecure_default_secret` → `RuntimeException`.
  - Unique secret → renders `clients.conf` containing the secret and `require_message_authenticator = yes`, never `insecure_default_secret`.
- `tests/Feature/Network/CoaFallbackAndCircuitBreakerTest.php` + `GroupBNetworkAndRadiusTest.php` still pass (7 tests, 40 assertions).

---

## P0-05 — SSLCOMMERZ IPN: replay middleware + mandatory `verify_sign` HMAC

**Status: IMPLEMENTED & TESTED**

### Changes

1. `backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php` (`ipn()`)
   - `verify_sign` is now mandatory: missing/empty → `401` (`Missing SSLCOMMERZ verify_sign signature`).
   - Invalid signature → `403` (`Invalid SSLCOMMERZ verify_sign signature`) via `hash_equals` constant-time comparison.
   - HMAC covers the payload **minus** the signature field (`payloadForSignature()`), so a signature never covers itself.

2. `backend/app/Services/Payments/WebhookIdempotencyService.php`
   - Signature validation signs the payload minus `verify_sign`/`signature` fields before `hash_equals`.

3. `backend/config/services.php`
   - Added `services.sslcommerz.webhook_secret` / `app_secret`, resolving `SSLCOMMERZ_IPN_SECRET` (fallback to `MFS_WEBHOOK_HMAC_KEY`).

4. `backend/routes/api.php`
   - Both public webhook routes now guarded by `VerifyMfsReplayProtection`:
     - `POST /api/v1/sslcommerz/ipn`
     - `POST /api/v1/webhooks/sslcommerz/ipn`
   - `VerifyMfsReplayProtection` (existing): timestamp/nonce/idempotency via Redis SETNX — rejects expired timestamps (401) and replayed nonces (409).

### Evidence
- New test `tests/Feature/Payments/SslCommerzIpnSecurityTest.php`:
  - Missing `verify_sign` → 401.
  - Invalid `verify_sign` → 403.
  - Expired timestamp → 401.
  - Replayed nonce → 409.
  - Valid signature + fresh nonce → 200 + `RestoreSubscriberOnPaymentJob` pushed on `critical` queue.
- Updated `tests/Feature/Payments/SslCommerzIpnAndIdempotencyTest.php` — now sends replay-protection headers + valid `verify_sign`; covers success path (200) + idempotent replay (409 `duplicate_ignored`) + nonce replay (409).

---

## P0-06 — Docker/Env hardening (ports, bind address, pinned images, prod entrypoint)

**Status: IMPLEMENTED**

### Changes

**Root `docker-compose.yml`** (`freeradius_lb`)
- RADIUS Auth/Acct/CoA bind IPs changed from `0.0.0.0` to `127.0.0.1` default (`RADIUS_BIND_IP`/`RADIUS_COA_BIND_IP`).

**`infra/docker-compose.yml`**
- `freeradius`: image pinned `freeradius/freeradius-server:3.2.3-alpine` (was `:latest`); host ports 1812/1813/3799 → 1816/1817/3801; bind `127.0.0.1`.
- `clickhouse`: HTTP bind `0.0.0.0` → `127.0.0.1`; host port 8123 → 8124.
- `laravel_app`: bind `0.0.0.0` → `127.0.0.1`; host port 8000 → 8001; `command` changed from `php artisan serve --host=0.0.0.0 --port=8000` to `php-fpm` (production entrypoint).
- `citus`: host port 5432 → 5435; bind `127.0.0.1`.
- `redis`: host port 6379 → 6381; bind `127.0.0.1`.

**`stage1/docker-compose.yml`**
- Postgres host port 5432 → 5434 (`127.0.0.1`).
- Redis host port 6379 → 6380 (`127.0.0.1`).
- FreeRADIUS host ports 1812/1813/3799 → 1814/1815/3800 (`127.0.0.1`).

### Note
Port-collision and bind-address changes are in compose files only; the running stack was not recreated (restart required to apply host-port bindings). Image pins applied.

---

## P0-07 — `.env.example`/`.env` crypto keys + fail-fast validation

**Status: IMPLEMENTED & TESTED**

### Changes

1. `backend/.env.example`
   - `APP_KEY=` documented as required (generate via `php artisan key:generate`).
   - `SESSION_ENCRYPT=true` (was `false`).
   - `RADIUS_SECRET`, `MFS_WEBHOOK_HMAC_KEY`, `SSLCOMMERZ_IPN_SECRET` documented with placeholder values and P0-04/P0-07 warnings.

2. `backend/.env` (local, gitignored)
   - `SESSION_ENCRYPT=true`; real `APP_KEY=base64:...` generated; crypto-secret placeholders set.

3. `backend/app/Providers/AppServiceProvider.php`
   - Production (`app()->environment('production')`) fail-fast: throws `RuntimeException` if `APP_KEY`, `RADIUS_SECRET`, or `MFS_WEBHOOK_HMAC_KEY` are missing/empty/placeholder; throws if `SESSION_ENCRYPT !== true`.

### Evidence
- New test `tests/Feature/Security/CryptoEnvKeysTest.php` — `.env.example` documents `APP_KEY`, `RADIUS_SECRET`, `MFS_WEBHOOK_HMAC_KEY`, `SSLCOMMERZ_IPN_SECRET`, `SESSION_ENCRYPT=true`.

---

## Test execution summary (Docker container `laravel_bss_oss`)

Command:
```
MIKROTIK_MOCK_MODE=true REDIS_HOST=host.docker.internal \
  php vendor/bin/phpunit <test files>
```

### New P0 tests (11 tests, 35 assertions) — ALL PASS
- `tests/Feature/Radius/ClientsConfGeneratorTest.php` (P0-04)
- `tests/Feature/Payments/SslCommerzIpnSecurityTest.php` (P0-05)
- `tests/Feature/Payments/SslCommerzIpnAndIdempotencyTest.php` (P0-05, updated)
- `tests/Feature/Security/CryptoEnvKeysTest.php` (P0-07)

### Existing P0 suites — PASS
- `tests/Feature/Api/UnauthenticatedDestructiveRoutesTest.php` (P0-01)
- `tests/Feature/MultiTenancyAndRbacTest.php`
- `tests/Feature/Network/CoaFallbackAndCircuitBreakerTest.php`
- `tests/Feature/Network/GroupBNetworkAndRadiusTest.php`

### Pre-existing failures (NOT caused by P0-04..P0-07)
- `tests/Feature/P0RemediationTest.php` — 1 error + 2 failures, all `Subscriber::create()` hitting `subscribers.tenant_id` NOT NULL (tenant-scoping issue) instead of the expected `AuthorizationException`. Unrelated to NAS secrets, SSLCOMMERZ, compose, or env keys. Left untouched per AGENTS.md preservation rule.

### Full combined run
- **Tests: 69, Assertions: 177, Errors: 1, Failures: 2** — the single error and both failures are exclusively the pre-existing `P0RemediationTest` tenant_id issues above.

---

## Safety / Guardrails

- `MIKROTIK_MOCK_MODE=true` enforced for all test runs; `config/mikrotik.php` `'mock' => env('MIKROTIK_MOCK_MODE', true)` untouched.
- No live routers, OLTs, production RADIUS, or payment APIs called.
- `ProcessAutoPayJob::disconnect()` call remains wrapped in try/catch — safe under fail-closed NAS secret.

---

## Remaining / Out of scope

- Recreate the Docker stack to apply the new host-port bindings (requires `docker compose up -d`; not performed to avoid disrupting the running environment).
- Fix pre-existing `P0RemediationTest` tenant_id scoping (separate issue, outside P0-04..P0-07).
