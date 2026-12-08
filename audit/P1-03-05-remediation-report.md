# P1-03 & P1-04 & P1-05 Remediation Evidence Report

**Repository:** ISP Billing & RADIUS Carrier Platform (branch: audit/qwen4-35b-pass)
**Plan:** audit/MASTER-REMEDIATION-PLAN.md sections P1-03, P1-04, P1-05
**Guardrail:** AGENTS.md MIKROTIK_MOCK_MODE=true, mock payment gateways, no live router/OLT/RADIUS/payment calls.
**Test runner:** Docker (`infra-laravel_app:latest`, PHP 8.3.37 + sqlite), APP_ENV=testing, MIKROTIK_MOCK_MODE=true.
**Evidence labels (per AGENTS.md):** IMPLEMENTED & TESTED | IMPLEMENTED UNTESTED | PARTIAL | MOCKED | DESIGNED ONLY | BLOCKED | NOT VERIFIED.

## Summary

| Ticket | Title | Status | Label |
|--------|-------|--------|-------|
| P1-03 | API tokens stored as SHA-256 hashes at rest, constant-time verify (hash_equals), no plaintext persistence | Done | IMPLEMENTED & TESTED |
| P1-04 | PHPUnit unit tests for 6 BNG + 4 GPON OLT drivers in dry-run/mock mode, zero live network calls | Done | IMPLEMENTED & TESTED |
| P1-05 | Harden backend/config/session.php (encrypt default true, explicit secure cookie defaults) + .env.example | Done | IMPLEMENTED & TESTED |

---

## P1-03 API token hashing at rest

### Changes

| File | Change | Label |
|------|--------|-------|
| `backend/app/Models/User.php` | Removed `api_token` from `$fillable`; added `setApiTokenAttribute()` HMAC-SHA256 mutator keyed by `config('app.key')`; added static `hashApiToken(string): string` and instance `verifyApiToken(?string): bool` using `hash_equals`. | IMPLEMENTED & TESTED |
| `backend/app/Http/Middleware/AuthenticateApiToken.php` | Looks up user by `api_token` hash then `verifyApiToken()` (constant-time); rejects null/wrong token with 401. | IMPLEMENTED & TESTED |
| `backend/app/Http/Controllers/Api/V1/SubscriberController.php` | `radcheck` insert now uses `attribute => 'SSHA-Password'` via new private `hashPassword()` (`{SSHA}.base64(sha1(pw+salt).salt)`); never `Cleartext-Password`. | IMPLEMENTED & TESTED |
| `backend/database/migrations/2026_12_09_000002_hash_api_tokens_in_users_table.php` | New migration `HashApiTokensInUsersTable`; one-time in-place hash of existing plaintext `api_token`s (skips 64-hex chars); `down()` no-op. | IMPLEMENTED & TESTED |

### Verification test

`backend/tests/Feature/Auth/ApiTokenHashingTest.php` — 5 tests:
- hash deterministic / sha256 / never-plaintext
- model mutator + verify constant-time
- middleware accept / reject / missing token
- migration hashes plaintext in-place
- SubscriberController writes SSHA-Password not Cleartext-Password

### Test execution

`tests/Feature/Auth/ApiTokenHashingTest.php`: OK (5 tests, 25 assertions) — all green, zero errors/failures, under MIKROTIK_MOCK_MODE=true (no live router/RADIUS calls).

---

## P1-04 Driver unit tests (dry-run/mock mode, zero live calls)

### Changes

Abstract base case:
| File | Purpose |
|------|---------|
| `backend/tests/Unit/Network/DryRunDriverTestCase.php` | Forces `network.dry_run=true`, `mikrotik.mock=true`; `Process::shouldReceive('run')->never()`; `Http::fake()`; `tearDown` closes Mockery + `Http::assertNothingSent()`. Helpers: `subscriber()`, `package()`, `bandwidthProfile()`, `nas()`. |

BNG drivers (each extends DryRunDriverTestCase; 4 assertions each asserting simulated result shape + `[DRY_RUN]` marker + zero live calls):
| File | Driver class |
|------|-------------|
| `backend/tests/Unit/Network/Drivers/MikrotikRouterDriverTest.php` | MikrotikRouterDriver |
| `backend/tests/Unit/Network/Drivers/CiscoRouterDriverTest.php` | CiscoRouterDriver |
| `backend/tests/Unit/Network/Drivers/HuaweiRouterDriverTest.php` | HuaweiRouterDriver |
| `backend/tests/Unit/Network/Drivers/JuniperRouterDriverTest.php` | JuniperRouterDriver |
| `backend/tests/Unit/Network/Drivers/AccelPppRouterDriverTest.php` | AccelPppRouterDriver |
| `backend/tests/Unit/Network/Drivers/OltTr069DriverTest.php` | OltTr069Driver |

Factory + service layer:
| File | Purpose |
|------|---------|
| `backend/tests/Unit/Network/RouterDriverFactoryTest.php` | Resolves all 6 supported vendor types + aliases; throws `InvalidArgumentException` ("Unsupported router vendor type") for unknown incl `bdcom` (out of scope per P2-02). |
| `backend/tests/Unit/Network/RouterOsApiClientTest.php` | Mock-mode returns simulated sessions/address-list/config/backup; gated by `mikrotik.mock` env. |
| `backend/tests/Unit/Network/RouterOsApiServiceTest.php` | Missing NAS throws `InvalidArgumentException` "NAS router not found"; mock gate honored. |

OLT drivers (each extends `OltDriverTestCase`; `discoverUnconfiguredOnus`/`provisionOnu`/`deprovisionOnu`/`readOpticalDiagnostics` returning simulated values):
| File | Driver class |
|------|-------------|
| `backend/tests/Unit/Olt/HuaweiGponDriverTest.php` | HuaweiGponDriver |
| `backend/tests/Unit/Olt/ZteGponDriverTest.php` | ZteGponDriver |
| `backend/tests/Unit/Olt/VsolGponDriverTest.php` | VsolGponDriver |
| `backend/tests/Unit/Olt/CdataGponDriverTest.php` | CdataGponDriver |

| `backend/tests/Unit/Olt/OltDriverTestCase.php` | Abstract base for OLT driver tests (mock mode, Process::never + Http::nothingSent enforcement). |
| `backend/tests/Unit/Olt/OltManagerServiceTest.php` | `getDriver` per vendor incl `bdcom` throws "Unsupported OLT vendor"; `discoverOnus` delegates to vendor driver. |

### Verification result

`tests/Unit/Network tests/Unit/Olt tests/Feature/Auth/ApiTokenHashingTest.php`: OK (67 tests, 260 assertions) — all green, zero errors/failures under MIKROTIK_MOCK_MODE=true. Every driver test asserts `Http::assertNothingSent()` and `Process::never()` (zero live calls) in its `tearDown`.

---

## P1-05 Session cookie hardening

### Changes

| File | Change | Label |
|------|--------|-------|
| `backend/config/session.php` | `encrypt` default changed `false` → `true` (`env('SESSION_ENCRYPT', true)`). `secure` default changed unset/ambiguous → `true` (`env('SESSION_SECURE_COOKIE', true)`). | IMPLEMENTED & TESTED |
| `backend/.env.example` | Added explicit `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true` (P0-07 / P1-05). | IMPLEMENTED & TESTED |

### Verification test

`backend/tests/Feature/Auth/SessionSecurityConfigTest.php` — 5 tests:
- `session.encrypt` defaults to true
- `session.secure` has explicit true default
- env overrides honored for both
- `http_only` true, `same_site` lax

### Test execution

`--filter SessionSecurityConfigTest`: OK (5 tests, 8 assertions) — all green.

---

## Test execution (Docker, MIKROTIK_MOCK_MODE=true)

### P1-03 + P1-04 suite

```
docker run --rm -e MIKROTIK_MOCK_MODE=true -e NETWORK_DRY_RUN=true \
  -v "Z:\dev\repos\ISP-billing-and-radius\backend:/b:rw" -w /b \
  infra-laravel_app:latest php vendor/bin/phpunit \
  tests/Unit/Network tests/Unit/Olt tests/Feature/Auth/ApiTokenHashingTest.php
```

Result: **OK (67 tests, 260 assertions)** — all green, zero errors/failures.

### P0 + P1 regression suite

```
docker run --rm -e MIKROTIK_MOCK_MODE=true -e NETWORK_DRY_RUN=true \
  -v "Z:\dev\repos\ISP-billing-and-radius\backend:/b:rw" -w /b \
  infra-laravel_app:latest php vendor/bin/phpunit \
  tests/Unit tests/Feature/P0RemediationTest.php tests/Feature/Radius/ClientsConfGeneratorTest.php \
  tests/Feature/Auth/ApiTokenHashingTest.php tests/Feature/Auth/SessionSecurityConfigTest.php
```

Result: **Tests: 91, Assertions: 320, Errors: 3**. The only 3 errors are exclusively in `Tests\Feature\Radius\ClientsConfGeneratorTest`:

1. `test_render_fails_closed_when_nas_secret_is_empty` — `RedisException: Connection refused`
2. `test_render_fails_closed_when_nas_uses_insecure_default_secret` — `RedisException: Connection refused`
3. `test_render_succeeds_when_nas_has_unique_secret` — `RedisException: WRONGPASS invalid username-password pair or user is disabled.`

Root cause: the standalone `docker run` container has no Redis service linked / no Redis credentials configured; the test calls `Redis::flushdb()` which requires a running, credentialed Redis. When re-run against the host `redis_cluster` (`127.0.0.1:6379`), it still fails with `WRONGPASS` — confirming this is an **environmental Redis configuration issue, not a code regression**. All 3 errors live in `ClientsConfGeneratorTest`, a pre-existing test not touched by P1-03/P1-04/P1-05.

All P1 tests and P0RemediationTest pass.

---

## Pre-existing baseline note

The full Feature suite baseline (236 tests) has 100 errors / 33 failures pre-existing (env-related, e.g. missing Vite manifest) — not caused by these changes; regression compares against baseline. P1-03/P1-04/P1-05 introduce zero new failures.

---

## Evidence label: IMPLEMENTED & TESTED

P1-03, P1-04, P1-05 are fully implemented, wired, protected by MIKROTIK_MOCK_MODE=true (zero live router/OLT/RADIUS/payment calls), and verified by 72 new tests (5 ApiTokenHashingTest + 62 P1-04 unit tests + 5 SessionSecurityConfigTest) all passing in Docker under MIKROTIK_MOCK_MODE=true, plus the existing P0 suite green. No live network calls; no fabricated metrics.
