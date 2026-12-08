# MASTER REMEDIATION PLAN — ISP Billing & RADIUS Carrier Platform

**Repository:** `Z:\dev\repos\ISP-billing-and-radius` (branch: `audit/qwen4-35b-pass`)
**Scope:** Pass 1B (Docker Compose & container security), Pass 2 (Multi-tenant Citus isolation), Pass 3 (RADIUS / BNG-OLT drivers / MFS webhooks), Pass 4 (RBAC / Filament / frontend / API security).
**Source audits:** `audit/partA-docker-compose-container-security.md`, `audit/partB-multi-tenant-citus-isolation.md`, `audit/partC-radius-bng-webhooks-audit.md`, `audit/partD-rbac-frontend-api.md`.
**Guardrail:** `AGENTS.md` — MIKROTIK_MOCK_MODE=true, mock payment gateways, never touch live routers/OLTs/production RADIUS/live payment APIs.
**Evidence labels (per AGENTS.md):** `IMPLEMENTED & TESTED | IMPLEMENTED UNTESTED | PARTIAL | MOCKED | DESIGNED ONLY | BLOCKED | NOT VERIFIED`. Never fabricate metrics; no 1M/10M capacity claims without synthetic benchmark proof.

> **Coverage note:** No `audit/part1A-*` file exists in this checkout; Pass 1A findings were not available to this plan. All tickets below cite Pass 1B (partA), Pass 2 (partB), Pass 3 (partC), or Pass 4 (partD) with exact file:line evidence from the audit reports. Pass 1B in this checkout is reported via `audit/partA-*.md`.
>
> **Read-only:** This plan proposes changes only. No source code, migration, test, or compose file was modified while producing it.

---

## Ticket ID Convention

| Prefix | Priority bucket | Owner / SLA (suggested) |
|--------|----------------|-------------------------|
| `P0-##` | P0 — Immediate Security & Safety Blockers | Fix before any deploy; deploy-blocking |
| `P1-##` | P1 — High-Priority Enterprise Hardening | Fix within current sprint cycle |
| `P2-##` | P2 — Architecture & Scale Alignment | Fix in next release cycle; design-review gated |

Each ticket contains: **Ticket ID**, **Source finding**, **Evidence Status**, **Target Files & Line Numbers**, **Exact Code Change Summary**, and **Required PHPUnit/Pest Verification Test**.

---

## P0 — Immediate Security & Safety Blockers

Deploy-blocking. Unauthenticated destructive APIs, tenant isolation bypasses, mock-mode not enforced, predictable RADIUS secrets, SSLCOMMERZ signature/replay gaps, Docker port collisions, and missing/unset cryptographic env keys.

---

### P0-01 — (D-1) Unauthenticated destructive v1 API routes reachable anonymously

**Source:** Pass 4 — partD-rbac-frontend-api.md §1.3 Finding D-1 (Critical).  
**Evidence Status:** `PARTIAL` (auth absent on ~90% of v1 routes).

**Target Files & Line Numbers:**
- `backend/routes/api.php:42` — all `v1` routes wrapped in `throttle:api` only, no authentication.
- `backend/routes/api.php:101-129` — destructive routes with no auth middleware: `POST /v1/billing/invoices/{id}/void` (L106), `POST /v1/billing/invoices/{id}/credit-note` (L105), `POST /v1/payments/{id}/refund` (L107), `POST /v1/network/mikrotik/backup` (L123), `POST /v1/network/olts/{id}/provision` (L125), `POST /v1/cpe/reboot`, `/cpe/wifi`, `/cpe/pppoe` (L155-157), `POST /v1/alarms/suppress`, `/alarms/{id}/resolve` (L160-161), `POST /v1/reseller/wallets/{id}/topup|activate` (L194-195), `POST /v1/self-care/signup` (L201).
- `backend/app/Providers/AppServiceProvider.php:67` — `auth-endpoints` limiter (10/min, IP-keyed for guests) is the only protection on these routes.

**Exact Code Change Summary:**
1. Move all state-changing `v1` routes into an authenticated route group guarded by `auth.token` (and `role`/`permission` where applicable), or apply `auth.token` + an explicit permission middleware inline to each destructive route listed above.
2. Add controller-level `rbacService->can()` checks (mirroring `SubscriberController@index`/`show` pattern at `SubscriberController.php:35,69` and `InvoiceController@index`/`show` at `InvoiceController.php:28,59`) to every destructive endpoint so authorization cannot be bypassed by route-middleware changes alone.
3. Keep `throttle:api`/`auth-endpoints` as secondary rate limiting, not as the primary access control.
4. Add explicit negative (401) tests before enabling auth so existing integrations are not silently broken (coordinate with callers; read-only audit made no changes).

**Required PHPUnit/Pest Verification Test:**
- Pest feature test `backend/tests/Feature/Api/UnauthenticatedDestructiveRoutesTest.php`: for each route in the table above, assert `POST` without `Authorization: Bearer`/`X-Api-Token` header returns `401 Unauthorized` (not `200/202`), and with a valid token but insufficient role returns `403`. Assert rate limiter still applies (`auth-endpoints`, 10/min/IP).

---

### P0-02 — (D-3 + Part B) TenantScope write/bypass gaps: `withoutGlobalScopes()` escapes + no auto `tenant_id` on write

**Source:** Pass 4 — partD-rbac-frontend-api.md §1.6 Finding D-3 (High); Pass 2 — partB-multi-tenant-citus-isolation.md §(a),(b) (`withoutGlobalScopes()` bypasses, no `creating` handler).  
**Evidence Status:** `PARTIAL` (read isolation tested; write-time isolation caller-dependent; bypasses largely unguarded).

**Target Files & Line Numbers:**
- `backend/app/Models/Scopes/TenantScope.php:20-34` — read scope; SuperAdmin bypass at L25-27 when tenantId null.
- `backend/app/Models/Subscriber.php:70`, `CgnatBinding.php:51`, `CashShift.php:63`, `EnterpriseCircuit.php:61`, `PaymentToken.php:60` (+130+ models) — `addGlobalScope(new TenantScope)` in `booted()`.
- **Gap:** No `static::creating` / `->creating(` handler anywhere in `backend/app/Models` — `tenant_id` is never auto-populated from `TenantContext` on write (Part B §(a)).
- `withoutGlobalScopes()` bypasses (250 of 329 matches, Part B §(b)): `ExecutiveBiService.php:25,30,34,44,52,53,95`; `CapacityForecastingService.php:35,58`; `WholesaleCarrierService.php:33,55,58,81,90,96,110`; `OutboundWebhookService.php:29,50,109`; `MobileFieldOpsService.php:30,72`; `FieldWorkforceService.php:30,56,73,91,110,124,133,146,162,168`; `VoipCdrRatingService.php:27,83,112`; `EnterpriseSlaService.php:33,57,83,91,107,138`; `SipSignalingBridgeService.php:53,183`; drill commands `RunContainerlabDrillCommand.php:64,78`, `RunCarrierPilotDrillCommand.php:52,60`; test fixtures `BillingLifecycleTest.php:51,92,133,163`, `CommercialAndResellerTest.php:148,175,206,210`.
- Intentional guarded bypasses: `SubscriberController.php:55`, `InvoiceController.php:45` (403 guard — acceptable).
- NOC/all-tenant bypass lacking SuperAdmin guard: `NocConsoleController.php:33-42,54-70`.
- `AuthenticateApiToken.php:51-64` — SuperAdmin-only `X-Tenant-ID` override (control to preserve).

**Exact Code Change Summary:**
1. Register a `creating` model event (or a reusable `HasTenancy` trait) on every tenant-owned model that auto-sets `tenant_id` from `TenantContext::tenantId()` when not supplied, failing closed (403/exception) when context is missing and the model is not SuperAdmin-exempt. Do NOT alter existing seeders/migrations that default `tenant_id = 1` without explicit authorization (Preserve Work rule).
2. Audit each `withoutGlobalScopes()` usage: service-layer bypasses must either set `tenant_id` explicitly from `TenantContext` or be justified (NOC/all-tenant views require an explicit SuperAdmin guard at query/test level). Controller intentional bypasses (`SubscriberController:55`, `InvoiceController:45`) keep their 403 guards.
3. Add explicit `tenant_id` scope assertions to `NocConsoleController` queries or document as SuperAdmin-only NOC view with middleware enforcement.
4. Do not delete `withoutGlobalScopes()` calls used in tests for fixture setup without test-review approval.

**Required PHPUnit/Pest Verification Test:**
- Pest feature test extending `MultiTenancyAndRbacTest.php`: create subscriber/invoice as TenantAdmin of tenant A, then attempt cross-tenant read/update/delete of tenant B's records via API and assert `403/404`; assert a model created without explicit `tenant_id` inherits `TenantContext` tenant_id (auto-set) and that creation fails closed when no tenant context exists; assert service-layer `withoutGlobalScopes()` calls either filter by `TenantContext` tenant_id or are covered by an explicit SuperAdmin guard test.

---

### P0-03 — MIKROTIK_MOCK_MODE declared but not consumed by PHP (mock mode not enforced in code)

**Source:** Pass 3 — partC-radius-bng-webhooks-audit.md §1.5, Finding C-1.  
**Evidence Status:** `NOT ENFORCED` (named var); enforcement exists only via hardcoded defaults `config('mikrotik.mock', true)` / `config('network.dry_run', true)` because `config/mikrotik.php` and `config/network.php` do not exist.

**Target Files & Line Numbers:**
- `.env:93`, `.env.example:93` — `MIKROTIK_MOCK_MODE=true` declared only.
- `backend/systemd/isp-demo-tunnel.service:11` — `Environment=MIKROTIK_MOCK_MODE=true` declared only.
- `backend/app/Services/Network/RouterOsApiClient.php:39,69,99,141` — mock guard uses `config('mikrotik.mock', true)`.
- `backend/app/Services/Network/RouterOsApiService.php:43` — mock guard.
- All router/OLT drivers `isDryRun()` → `Config::get('network.dry_run', true)`: `MikrotikRouterDriver.php:23-26`, `CiscoRouterDriver.php:22-24`, `HuaweiRouterDriver.php:22-24`, `JuniperRouterDriver.php:22-24`, `AccelPppRouterDriver.php:22-24`, `OltTr069Driver.php:24-26`.

**Exact Code Change Summary:**
1. Create `backend/config/mikrotik.php` returning `'mock' => env('MIKROTIK_MOCK_MODE', true)` and `backend/config/network.php` returning `'dry_run' => env('MIKROTIK_MOCK_MODE', true)` (or consume `env('MIKROTIK_MOCK_MODE', true)` directly), so the named env var actually gates all live socket/SSH/API/process calls in `RouterOsApiClient`, `RouterOsApiService`, and every `RouterDriverInterface`/`OltDriverInterface` driver.
2. Assert in CI that `config('mikrotik.mock')` and `config('network.dry_run')` resolve to `true` when `MIKROTIK_MOCK_MODE=true` and `false` when set to anything else, so misconfiguration is caught before deploy.
3. Never point drivers at live routers/OLTs in any environment without explicit, recorded authorization (AGENTS.md safety rule).

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/Network/MikrotikMockModeEnforcementTest.php`: with `MIKROTIK_MOCK_MODE=true` in env, assert `RouterOsApiClient`/`RouterOsApiService` and all six BNG drivers return simulated results and execute zero `Http::`, `Process::run`, `Process::input`, or SSH calls (mock/spy the facades and assert not called); with `MIKROTIK_MOCK_MODE=false`, assert the config resolves to `false` (live path optionally reachable — do not actually call live devices).

---

### P0-04 — Empty NAS secret falls back to predictable `insecure_default_secret` in rendered `clients.conf`

**Source:** Pass 3 — partC-radius-bng-webhooks-audit.md §1.3, Finding C-2.  
**Evidence Status:** `PARTIAL` (validation/wildcard rejection IMPLEMENTED & TESTED; default-secret fallback is the gap).

**Target Files & Line Numbers:**
- `backend/app/Services/Radius/ClientsConfGenerator.php:34` — `clients.conf` secret from `nas.secret`; fallback `insecure_default_secret` when empty.
- `backend/app/Models/Nas.php:85-148` — `secret` column/config resolution (`driver_config`).
- `backend/app/Services/Radius/RadiusCoaService.php:83-89` — secret resolution order (`/run/secrets/radius_secret` → `nas.secret` → `config('radius.secret')` → env `RADIUS_SECRET`).
- `infra/freeradius/clients.conf:12-27`, `stage1/freeradius/clients.conf:11` — static fallback clients (lab subnets, `require_message_authenticator = no` on localhost).

**Exact Code Change Summary:**
1. Change `ClientsConfGenerator.php:34` to fail closed: reject/skip NAS records with an empty `secret` instead of substituting `insecure_default_secret`; render a hard error in the generated `clients.conf` or skip the client with a logged violation.
2. Add a NOT NULL + non-empty validation rule on `Nas.secret` at model creation/update time so no NAS can be provisioned without a RADIUS shared secret.
3. Rotate any existing `insecure_default_secret` clients; restrict static lab clients to `/32` where possible and enable `require_message_authenticator = yes` on test clients (see P0-04 static template hardening, linked to C-3).
4. Keep `RadiusCoaService.php:83-89` resolution order but treat missing secret as a hard failure (no silent fallback to env `RADIUS_SECRET` for per-NAS clients).

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/Radius/ClientsConfGeneratorTest.php`: assert rendering a `nas` row with empty `secret` does NOT emit `insecure_default_secret` (assert string absent; assert client skipped or exception thrown); assert `validateIpAddress('0.0.0.0/0')` throws `InvalidArgumentException` 'CRITICAL SECURITY VIOLATION' (existing test at `GroupBNetworkAndRadiusTest.php:167-170` — keep green); assert every rendered client has `require_message_authenticator = yes`.

---

### P0-05 — SSLCOMMERZ IPN lacks replay-protection middleware; HMAC verification conditional/skippable

**Source:** Pass 3 — partC-radius-bng-webhooks-audit.md §3.1-3.3, Finding C-7; Pass 4 — partD-rbac-frontend-api.md Finding D-10.  
**Evidence Status:** `PARTIAL`.

**Target Files & Line Numbers:**
- `backend/routes/api.php:115` (`POST /payments/card/sslcommerz/ipn`) and `:118` (`POST /api/v1/webhooks/sslcommerz/ipn`) — `SslCommerzWebhookController@ipn` guarded only by `throttle:public-webhook`; no `VerifyMfsReplayProtection`.
- `backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php:21-46` — idempotency lock via `WebhookIdempotencyService@verifyAndLock`.
- `backend/app/Services/Payments/WebhookIdempotencyService.php:23-29` — HMAC verified only when `services.{$gateway}.webhook_secret` non-empty AND `verify_sign` present in payload; otherwise lock acquired without signature verification.
- `backend/app/Http/Middleware/VerifyMfsReplayProtection.php:20-94` — timestamp drift ≤300s (L33), nonce ≥16 chars (L47), Redis SETNX replay lock (L56-66), idempotency key (L76-91), fail-closed on Redis failure for nonce (L67-73) but idempotency path degrades open (L88-91).
- bKash/Nagad comparison (implemented & tested): `routes/api.php:65-68`, `MfsWebhookController.php:109-120`, `MfsWebhookReplayAndIdempotencyTest.php`.

**Exact Code Change Summary:**
1. Register `VerifyMfsReplayProtection` middleware (and `throttle:mfs-webhook`) on both SSLCOMMERZ IPN routes at `routes/api.php:115,118`, matching the bKash/Nagad registration pattern (`api.php:65-68`).
2. Make HMAC verification mandatory in `WebhookIdempotencyService.php:23-29` when `services.sslcommerz.webhook_secret` is configured: reject the request (401) when no signature is supplied or `verify_sign` is absent/missing — do not acquire the idempotency lock without signature verification.
3. Change the idempotency-key Redis-failure path at `VerifyMfsReplayProtection.php:88-91` to fail closed (503) in production, matching nonce behavior, so idempotency checks cannot be bypassed by a Redis outage.
4. Keep MIKROTIK_MOCK_MODE/mock payment gateway guardrails: tests must use mocked/secrets-from-`/run/secrets` fixtures, never live SSLCOMMERZ endpoints.

**Required PHPUnit/Pest Verification Test:**
- Pest feature test `backend/tests/Feature/Payments/SslCommerzIpnSecurityTest.php`: assert SSLCOMMERZ IPN without `VerifyMfsReplayProtection` middleware now returns `401` on missing/invalid timestamp, short nonce, replayed nonce (Redis `mfs:nonce:{nonce}` duplicate → 409), and missing HMAC when `webhook_secret` configured; assert valid HMAC + nonce returns `200/202`; assert idempotency-key duplicate returns 409; assert Redis-down scenario returns 503 (fail closed) for both nonce and idempotency paths. Use `WebhookIdempotencyService` unit test for `verifyHmacSignature()` `hash_equals` coverage (`WebhookIdempotencyService.php:78-83`).

---

### P0-06 — Docker Compose port collisions across 4 compose files + all-interfaces exposure + `:latest` images

**Source:** Pass 1B — partA-docker-compose-container-security.md §(a),(b).  
**Evidence Status:** `IMPLEMENTED UNTESTED` / `PARTIAL` (services defined; conflicts real; no orchestration convergence test).

**Target Files & Line Numbers:**
- `docker-compose.yml:33` (`postgres_primary` 127.0.0.1:5432), `:73` (replica 5433), `:105` (redis_master 6379), `:148` (redis_replica 6380), `:184` (sentinel 26379), `:309-311` (freeradius_lb 0.0.0.0:1812/1813/3799), `:333-334` (minio 9000/9001).
- `stage1/docker-compose.yml:22` (postgres 127.0.0.1:5432 — **CONFLICT**), `:63` (redis 6379 — **CONFLICT**), `:93-95` (freeradius 1812/1813/3799 default-all — **CONFLICT**).
- `infra/docker-compose.yml:37` (citus_master 127.0.0.1:5432 — **CONFLICT**), `:98` (redis_cluster 6379 — **CONFLICT**), `:128-130` (freeradius 0.0.0.0:1812/1813/3799 `:latest`, all-interfaces — **CONFLICT**), `:168-169` (clickhouse 0.0.0.0:8123 + 127.0.0.1:9000), `:192` (laravel_app 0.0.0.0:8000 all-interfaces), `:204` (`php artisan serve` dev command in prod).
- `infra/monitoring/docker-compose.monitoring.yml:93` (`oliver006/redis_exporter:latest`), `:109` (`esutwo/freeradius-exporter:latest`), `:122` (`freeradius/freeradius-server:latest`).

**Exact Code Change Summary:**
1. Rebase all non-root compose files (`stage1/`, `infra/`, `infra/monitoring/`) to distinct host ports or remove host bindings entirely for internal services (e.g. citus_master → 5434, redis_cluster → 6381, infra freeradius → 1814/1814/3799 UDP or unpublished with internal Docker network), eliminating 5432/6379/1812-3799 collisions.
2. Bind all externally published ports to `127.0.0.1` except services that must be reachable from outside the host; change `infra` freeradius `0.0.0.0` → `127.0.0.1` and clickhouse 8123 `0.0.0.0` → `127.0.0.1` unless an explicit edge requirement exists.
3. Pin `:latest` images to digest or fixed tags (`freeradius/freeradius-server:3.2.3-alpine`, `oliver006/redis_exporter:<fixed>`, `esutwo/freeradius-exporter:<fixed>`).
4. Replace `php artisan serve --host=0.0.0.0 --port=8000` (`infra/docker-compose.yml:204`) with the production `php-fpm` + nginx CMD from `infra/Dockerfile.laravel`/`infra/Dockerfile.prod` (EXPOSE 8080), or override CMD accordingly.
5. Add a compose validation step (e.g. `docker compose config` + custom port-collision check) to CI so new compose files cannot re-introduce collisions.

**Required PHPUnit/Pest Verification Test:**
- This is an infrastructure/SRE ticket; verification is a shell/CI check rather than PHPUnit: `docker compose -f docker-compose.yml -f stage1/docker-compose.yml -f infra/docker-compose.yml config` must succeed, and a port-collision script must assert no duplicate host:container port bindings across all compose files and no `0.0.0.0` binds except explicitly allow-listed services. Add as a CI job (non-PHPUnit); optionally a Pest test that parses compose YAML and asserts uniqueness (kept lightweight, no container startup).

---

### P0-07 — Missing/unset cryptographic env keys: APP_KEY, RADIUS_SECRET, MFS_WEBHOOK_HMAC_KEY

**Source:** Verified against `backend/.env.example` (APP_KEY= L3 empty, RADIUS_SECRET= L69 empty, MFS_WEBHOOK_HMAC_KEY= L70 empty); referenced in Pass 3 §1.3 (RADIUS secret resolution `RadiusCoaService.php:83-89`) and Pass 3 §3.2 (SSLCOMMERZ/Nagad secrets). Listed as P0 blocker in the remediation charter.

**Target Files & Line Numbers:**
- `backend/.env.example:3` — `APP_KEY=` empty (Laravel session/cookie encryption and secure cookie generation depend on this).
- `backend/.env.example:69` — `RADIUS_SECRET=` empty (FreeRADIUS NAS secret fallback for `RadiusCoaService.php:83-89`, `ClientsConfGenerator.php` fallback chain).
- `backend/.env.example:70` — `MFS_WEBHOOK_HMAC_KEY=` empty (MFS/SSLCOMMERZ webhook HMAC secret).
- `backend/config/services.php:9-63` — secret storage reads `/run/secrets/{gateway}_secret` with env fallback.

**Exact Code Change Summary:**
1. Populate `APP_KEY` with a generated `php artisan key:show`/`key:generate --show` value in every environment file (never commit real production values; use `/run/secrets` or vault injection in production, `.env.example` documents the key as required with a placeholder).
2. Require `RADIUS_SECRET` (non-empty) in `.env.example` and `.env` so `RadiusCoaService` and `ClientsConfGenerator` have a non-predictable fallback instead of an empty secret (ties to P0-04).
3. Require `MFS_WEBHOOK_HMAC_KEY` in `.env.example`/`.env` so `WebhookIdempotencyService` can enforce mandatory HMAC for SSLCOMMERZ (ties to P0-05).
4. Add startup validation (e.g. in `AppServiceProvider::boot()` or a config `boot` hook) that fails fast when `APP_KEY`, `RADIUS_SECRET`, `MFS_WEBHOOK_HMAC_KEY` are missing in non-test/CI environments, with clear error messages.

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/Environment/CryptoEnvKeysTest.php`: assert `env('APP_KEY')` is set and base64-valid; assert `env('RADIUS_SECRET')` and `env('MFS_WEBHOOK_HMAC_KEY')` are non-empty in test/CI; assert app boots without throwing the new startup-validation exception in test environment (with keys present) and fails fast with a clear message when keys are removed (negative test in a dedicated isolated test case).

---

## P1 — High-Priority Enterprise Hardening

Significant risk reduction but not immediate unauthenticated exploitation: authorization layer, 2FA, token storage, driver test coverage, session defaults.

---

### P1-01 — Create `app/Policies/` and add Filament `can*` authorization hooks to all resources

**Source:** Pass 4 — partD-rbac-frontend-api.md §1.4-1.5, Finding D-2 (High).  
**Evidence Status:** `PARTIAL` (no `app/Policies/` directory exists; no `canViewAny/canCreate/canEdit/canDelete/canDeleteAny` hooks on Tenant/Invoice/Nas/Subscriber resources; panel actions authorized by default once session exists).

**Target Files & Line Numbers:**
- `backend/app/Filament/Resources/TenantResource.php` — `canViewAny` at L31-34 (`isSuperAdmin()`); no other hooks.
- `backend/app/Filament/Resources/InvoiceResource.php:159,162-164` — `EditAction`, `DeleteBulkAction` with no hooks.
- `backend/app/Filament/Resources/NasResource.php:308-379` — `test_connection` (L308-332), `config_drift_check` (L334-355), `push_golden_config` (L357-371), `DeleteAction`/`DeleteBulkAction` (L374,378-379) — no hooks.
- `backend/app/Filament/Resources/SubscriberResource.php:201-260` — `sync_radius`/bulk (L201-214,250-260), `coa_bandwidth` (L216-228), `pod_disconnect` (L230-242), `DeleteAction`/`DeleteBulkAction` (L245,248-249) — no hooks; `->requiresConfirmation()` is UI-only.
- `backend/app/Providers/Filament/AdminPanelProvider.php:32,60-73` — panel `Authenticate` + middleware stack; `AuthenticateApiToken` not part of panel stack.
- `backend/app/Models/User.php:102-136` — `canAccessPanel()` returns true for all six roles.
- **Missing:** `backend/app/Policies/` directory (globbed, absent) — no Laravel policy classes back any resource.

**Exact Code Change Summary:**
1. Create `backend/app/Policies/` with Laravel policy classes: `TenantPolicy`, `InvoicePolicy`, `NasPolicy`, `SubscriberPolicy`, `UserPolicy`, `PaymentPolicy`; register in `AuthServiceProvider` (`$policies` map) or via model-based discovery.
2. Implement `canViewAny`/`canCreate`/`canEdit`/`canDelete`/`canDeleteAny` per the RbacService role matrix (`RbacService.php:35-102`): SuperAdmin unrestricted; TenantAdmin scoped to `tenant_id`; NOC read/CoA scoped; Reseller/Billing roles scoped per declared permissions; enforce cross-tenant `resource->tenant_id === user->tenant_id` (`RbacService::can()` L128-133).
3. Wire policy hooks into each Filament resource (`canViewAny`, `canCreate`, `canEdit`, `canDelete`, `canDeleteAny`) and into each destructive action (`pod_disconnect`, `coa_bandwidth`, `sync_radius`, `push_golden_config`, `config_drift_check`, bulk deletes, invoice edits) so actions are denied server-side, not merely hidden by `->requiresConfirmation()`.
4. Add role-based gating to `canAccessPanel()` (`User.php:102-136`) if certain roles should not reach `/admin` at all (decision pending product review; default: keep all six roles but scope actions via policies).

**Required PHPUnit/Pest Verification Test:**
- Pest feature test `backend/tests/Feature/Filament/FilamentResourceAuthorizationTest.php`: log in as each of the six roles; assert TenantResource view/create/delete restricted to SuperAdmin; assert Subscriber `pod_disconnect`/`coa_bandwidth`/`sync_radius` and Nas `push_golden_config`/`DeleteAction` return 403 for non-authorized roles and 200/202 for authorized roles; assert cross-tenant record edits return 403/404; assert policies are actually consulted (not UI-only).

---

### P1-02 — Self-care 2FA bypass: any 6-digit code except `000000` accepted, no rate limit, no user binding

**Source:** Pass 4 — partD-rbac-frontend-api.md §2.1, Finding D-5 (Medium).  
**Evidence Status:** `PARTIAL` (weak 2FA).

**Target Files & Line Numbers:**
- `backend/app/Http/Controllers/SelfCareController.php:102-118` — `twoFactorChallenge` accepts any code except `000000` (L108), sets `session('2fa_verified', true)` (L112), no rate limiting, no binding to a user account, no secret enrollment.
- `backend/app/Http/Controllers/SelfCareController.php:120-129` — `toggleTwoFactor` session-only toggle, no auth.
- `backend/routes/web.php:12-31` — self-care / two-factor routes unauthenticated (entire file).
- `backend/app/Http/Middleware/AuthenticateApiToken.php` — API bearer path (not applied to web self-care routes).

**Exact Code Change Summary:**
1. Replace the accept-any-code check with real TOTP verification: enroll a per-user TOTP secret (encrypted at rest), verify with `hash_equals` against the user's enrolled secret during `twoFactorChallenge`, and bind `session('2fa_verified', true)` to the authenticated user's ID.
2. Apply `auth` middleware to `/self-care/pay/{gateway}`, `/two-factor-challenge`, `/self-care/2fa/toggle` web routes (or move them into an authenticated web group).
3. Add a dedicated rate limiter for 2FA challenge attempts (e.g. 5/min per IP + per user) and lockout after failures; apply login-adjacent limiting to self-care entry.
4. Keep mock-mode guardrails: no live SMS/OTP gateways; TOTP is local/time-based only.

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/SelfCare/TwoFactorTest.php`: assert `000000` and any random 6-digit code are rejected when no TOTP secret enrolled; assert valid TOTP token (generated from enrolled secret) is accepted; assert `session('2fa_verified')` is bound to `auth()->id()`; assert rate limiting triggers after threshold (429); assert unauthenticated access to 2FA endpoints returns 401/redirect.

---

### P1-03 — Plaintext `api_token` storage/comparison; hash `api_token` (and avoid plaintext `radcheck` password writes)

**Source:** Pass 4 — partD-rbac-frontend-api.md §2.1, Finding D-4 (Medium); §3.4 mass-assignment table.  
**Evidence Status:** `PARTIAL`.

**Target Files & Line Numbers:**
- `backend/app/Models/User.php:27-35` — `$fillable` includes `api_token` (L34), stored plaintext; `$hidden` excludes `api_token` from serialization (L45).
- `backend/app/Http/Middleware/AuthenticateApiToken.php:25-71` — Bearer/`X-Api-Token`/`?api_token` matched against `User.api_token` plaintext column (L36-38) with direct comparison; `Auth::setUser()` at L48.
- `backend/app/Http/Controllers/Api/V1/SubscriberController.php:94-103` — `store()` writes into `radcheck` with `Cleartext-Password` via API controller L106-112 (plaintext RADIUS password write — see P2-03 for hashing alignment).
- `backend/database/migrations` — `api_token` column on users (plaintext, nullable typically).

**Exact Code Change Summary:**
1. Change `User.api_token` storage to hashed (SHA-256/`password_hash`/`hash_hmac` with app key) at write time (`User::setApiTokenAttribute` mutator or controller create/update path); comparison in `AuthenticateApiToken.php:36-38` must compare against the stored hash using `hash_equals`, never plaintext equality.
2. Add a migration to hash existing plaintext `api_token` values in-place (one-time, backward-compatible: hash on write, verify against hash on read; rotate tokens after migration).
3. For `radcheck` writes (`SubscriberController.php:106-112`), stop writing `Cleartext-Password`: use FreeRADIUS-supported hashed attributes (e.g. `SSHA-Password`/`CRYPT-Password` per `radcheck` password hashing alignment — see P2-03) or mark the path transitional/mocked until the NAS driver supports hashed secrets. Do not write plaintext passwords to `radcheck` in production.
4. Remove `api_token` from `$fillable` (protect against mass assignment) and set it only via an explicit setter.

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/Auth/ApiTokenHashingTest.php`: assert creating/updating a user stores a hashed `api_token` (not equal to plaintext, verifiable with `password_verify`/`hash_equals` as implemented); assert `AuthenticateApiToken` authenticates with the plaintext token presented by client and rejects a wrong token; assert old plaintext tokens are migrated to hashes (migration test); assert `SubscriberController@store` no longer writes `Cleartext-Password` to `radcheck` (assert attribute absent or hashed attribute present).

---

### P1-04 — BNG/OLT driver unit tests in mock mode (zero live calls coverage gap)

**Source:** Pass 3 — partC-radius-bng-webhooks-audit.md §2.1-2.2, Finding C-5.  
**Evidence Status:** `IMPLEMENTED UNTESTED` (all drivers mock-guarded, no unit/feature tests).

**Target Files & Line Numbers:**
- `backend/app/Services/Network/Drivers/MikrotikRouterDriver.php:19-299`; `CiscoRouterDriver.php:17-315`; `HuaweiRouterDriver.php:17-317`; `JuniperRouterDriver.php:17-311`; `AccelPppRouterDriver.php:18-326`; `OltTr069Driver.php:19-401`; deprecated `OltDriver.php:13-59`.
- `backend/app/Services/Olt/Drivers/HuaweiGponDriver.php:15-81`; `ZteGponDriver.php:15-69`; `VsolGponDriver.php:15-65`; `CdataGponDriver.php:15-65`.
- `backend/app/Contracts/Network/RouterDriverInterface.php:17-46`; `backend/app/Services/Network/RouterDriverFactory.php:22-35`.
- `backend/app/Services/Network/RouterOsApiClient.php:39`; `RouterOsApiService.php:43`.

**Exact Code Change Summary:**
1. Add unit tests for every BNG driver asserting `pushProfile`, `disconnectSession`, `updateBandwidth`, `testConnection` return simulated results in dry-run mode and that no `Http::`, `Process::run`, `Process::input`, or SSH call is executed (spy/mock the facades and assert zero invocations).
2. Add unit tests for every OLT driver asserting all commands are simulated/log-only (`Log::info` sequences) and no sockets/SSH/TR-069 are opened.
3. Add tests for `RouterDriverFactory` resolution (valid driver per vendor, exception for unknown vendor — including BDCOM absence decision) and `RouterOsApiClient`/`RouterOsApiService` mock-path behavior (`config('mikrotik.mock', true)` returns mock sessions, no live REST call to port 8728).
4. All tests must run with `network.dry_run = true` / `mikrotik.mock = true`; CI must fail if any live call is attempted.

**Required PHPUnit/Pest Verification Test:**
- Pest unit tests `backend/tests/Unit/Network/Drivers/*DriverTest.php` (one per driver) + `RouterDriverFactoryTest.php` + `RouterOsApiClientTest.php`: use `Mockery` spies on `Http::fake()`, `Process::shouldReceive(...)->never()`, `Log::shouldReceive(...)`; assert dry-run returns expected simulated shapes; assert `isDryRun() === false` path is gated behind config and not accidentally reachable in test env.

---

### P1-05 — Session cookie `secure` flag and `encrypt` defaults are not production-safe

**Source:** Pass 4 — partD-rbac-frontend-api.md §2.2, Finding D-9 (Low); `.env.example` references.  
**Evidence Status:** `PARTIAL`.

**Target Files & Line Numbers:**
- `backend/config/session.php:52` — `'encrypt' => env('SESSION_ENCRYPT', false)` (session data not encrypted at rest).
- `backend/config/session.php:174` — `'secure' => env('SESSION_SECURE_COOKIE')` with no default (cookie sent over HTTP if env unset).
- `backend/.env.example:4` — `APP_DEBUG=true`; `:33` — `SESSION_ENCRYPT=false`; no `SESSION_SECURE_COOKIE` defined.
- `backend/.env.example:93` — `MIKROTIK_MOCK_MODE=true` present in example (deployment-level only, not code-enforced — see P0-03).

**Exact Code Change Summary:**
1. Set `'secure' => true` by default in `config/session.php` (or `env('SESSION_SECURE_COOKIE', true)`) so session cookies are never sent over plaintext HTTP; document that HTTP-only local dev must opt out explicitly.
2. Set `'encrypt' => true` by default (`env('SESSION_ENCRYPT', true)`) so session payloads are encrypted at rest in the database driver.
3. Set `SESSION_SECURE_COOKIE=true` and `SESSION_ENCRYPT=true` in production `.env`; keep `.env.example` documenting both as required production values (dev may override to false with a warning comment).
4. Keep `http_only = true` (L187) and `same_site = lax` (L204) as-is.

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/Session/SessionSecurityConfigTest.php`: assert `config('session.secure') === true` and `config('session.encrypt') === true` with production-like env; assert session cookie generated in a feature test carries `Secure` and `HttpOnly` attributes; assert `APP_DEBUG=true` does not leak session contents in error responses (negative test).

---

## P2 — Architecture & Scale Alignment

Structural changes requiring schema migrations, Citus DDL, driver implementation decisions, and password-hashing alignment; design-review and benchmark gates apply (no unsupported scale claims).

---

### P2-01 — Citus `create_distributed_table` migrations + composite `tenant_id` primary/unique keys

**Source:** Pass 2 — partB-multi-tenant-citus-isolation.md §(c).  
**Evidence Status:** `DESIGNED ONLY` (distribution documented in comments only; zero `create_distributed_table` DDL; PKs single-column; `tenant_id` not in PK; shard-count comments inconsistent 128 vs 256).

**Target Files & Line Numbers:**
- `backend/database/migrations/2026_11_28_000000_create_subscribers_table.php:L16` (comment: "Citus 128-shard distributed table"), `:L19` (`subscriber_id->primary()` single-column), `:L84/L99` (radcheck/radreply "distributed, co-located with subscribers"), `:L160` (radacct "distributed by tenant_id (256 shards)").
- `backend/database/migrations/2026_11_30_080000_create_all_missing_carrier_tables.php:L15` (`invoice_id->primary()` single-column).
- `backend/database/migrations/0001_01_01_000000_create_users_table.php:L27,L33`; `create_cache_table.php:L17,L23`; `create_jobs_table.php:L27` — all single-column PKs.
- `tenant_id` migrations with `->default(1)->index()` (no unique/composite PK): `2026_11_23_000001_*` L20/29/37/49/50/85/101; `2026_11_23_000002_*` L57/75/87/95/104; `2026_11_23_000003_*` L20/30/54/64; `2026_11_23_000004_*` L20/40/51; `2026_11_28_000000_*` L20/41/42/43/51/72/188/192; `2026_11_30_070024_*` L22-137; `2026_11_30_080000_*` L16-221; `2026_11_30_090000_*` L33; `2026_12_01_000001_*` L33-34; `2026_12_05_000001_*` L65-83.
- `backend/app/Http/Controllers/Api/V1/TenantController.php:L24` — Citus optimization comment only.

**Exact Code Change Summary:**
1. Add Citus extension migrations: `CREATE EXTENSION IF NOT EXISTS citus;` and `SELECT create_distributed_table('subscribers', 'tenant_id')` (and co-located tables: `radcheck`, `radreply`, `radacct`, `invoices`, `payments`, `nas`, etc.) with the target shard count (reconcile comment discrepancy: CLAUDE.md target 128 shards vs migration comment 256 for radacct — decide one value and document CRC32 distribution key).
2. Convert single-column PKs to composite PKs including `tenant_id` (e.g. `primary(['tenant_id', 'subscriber_id'])`, `primary(['tenant_id', 'invoice_id'])`) so Citus can enforce uniqueness per shard and co-locate by tenant; add `unique(['tenant_id', <natural-key>])` where business uniqueness is tenant-scoped.
3. Keep `tenant_id` indexes but upgrade to composite unique/PK constraints; ensure `tenant_id` is NOT NULL on all distributed tables.
4. Add migration tests that run against a real Citus/PostgreSQL instance (or Docker Compose citus_master) and assert `create_distributed_table` executed and `\`tenant_id\`` is part of the distribution key; do NOT run Citus DDL against production without a staging rehearsal.
5. Do not delete existing migrations (Preserve Work rule); add new migrations only.

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/Citus/DistributedSchemaTest.php` (requires Citus-capable Postgres in CI/test container): assert `citus` extension available; assert `get_distributed_table()` returns each expected table with distribution column `tenant_id`; assert shard count matches the reconciled target; assert inserting a row with a duplicate `(tenant_id, subscriber_id)` violates the composite unique constraint; assert cross-shard uniqueness not assumed (insert with different tenant_id but same subscriber_id is allowed only if business rule permits — document the rule).

---

### P2-02 — BDCOM OLT driver: implement or formally exclude from scope

**Source:** Pass 3 — partC-radius-bng-webhooks-audit.md §2.2, Finding C-6.  
**Evidence Status:** `NOT IMPLEMENTED` (design only; BDCOM appears only in docs/mobile UI strings).

**Target Files & Line Numbers:**
- `backend/app/Services/Network/RouterDriverFactory.php:27-33` — supports `mikrotik, cisco, huawei, juniper, accel_ppp, olt_tr069`; no BDCOM case.
- `backend/app/Services/Olt/OltManagerService.php:20-28` — OLT driver management; no BDCOM.
- `backend/app/Services/Olt/OltDriverInterface.php:13-63` — interface to implement.
- `backend/app/Services/Olt/Drivers/HuaweiGponDriver.php:15-81`, `ZteGponDriver.php:15-69`, `VsolGponDriver.php:15-65`, `CdataGponDriver.php:15-65` — reference implementations (simulated/log-only).
- References: `audit/MASTER_ENTERPRISE_AUDIT.md:9`, `audit/REPOSITORY_FILE_INVENTORY.md:20`, `audit/MULTI_VENDOR_INTEROPERABILITY_MATRIX.csv:7`, mobile/Kotlin UI strings (`app/src/main/java/...`).

**Exact Code Change Summary:**
1. Product/architecture decision: either (a) implement `BdcomGponDriver` implementing `OltDriverInterface` (simulated/log-only, mock-guarded by `isDryRun()` default `true`, matching Huawei/ZTE/Vsol/Cdata pattern) and register it in `OltManagerService`; or (b) document BDCOM as out of scope in `audit/` and remove BDCOM from `MULTI_VENDOR_INTEROPERABILITY_MATRIX.csv`/mobile UI strings to avoid false capability claims.
2. If implemented: add `OltManagerService` registration, `isDryRun()` guard, `Log::info` simulated command sequences, zero socket/SSH/TR-069 calls; add unit tests (P1-04 pattern).
3. Record the decision (implement vs exclude) in this remediation plan's appendix and in `audit/` decision log; do not leave an implied unsupported driver in the factory.

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Unit/Olt/BdcomGponDriverTest.php` (if implemented): assert simulated `activateOnu`/`deactivateOnu`/`testConnection` return expected shapes and `Log::info` records command sequence; assert zero live calls via `Http::fake()`/`Process::shouldReceive(...)->never()`; assert driver resolves through `OltManagerService`. If excluded: add a test asserting BDCOM is NOT in the supported driver list and that requesting it throws a clear "out of scope" exception.

---

### P2-03 — `radcheck` password hashing alignment (stop plaintext `Cleartext-Password` writes)

**Source:** Pass 4 — partD-rbac-frontend-api.md §2.1 Finding D-4 (Medium) (`SubscriberController.php:106-112` writes `Cleartext-Password`); §3.4 Nas model `secret`/`api_password_encrypted` fields.  
**Evidence Status:** `PARTIAL`.

**Target Files & Line Numbers:**
- `backend/app/Http/Controllers/Api/V1/SubscriberController.php:94-103,106-112` — subscriber store writes `radcheck` with `Cleartext-Password`.
- `backend/app/Models/Nas.php:24-47` — `$fillable` includes `secret` (RADIUS secret L29), `api_password_encrypted` (L42-43), `api_host`/`api_port` (L40-41).
- `backend/app/Services/Radius/RadiusSyncService.php` — subscriber sync to `radcheck`/`radreply` + Redis fast-path (`IMPLEMENTED & TESTED` per partC §1.1).
- `infra/freeradius/sql.conf:26-27` — `rlm_sql read_clients = yes`, `client_table = nas`.
- FreeRADIUS 3.2 supports `SSHA-Password`, `CRYPT-Password`, `MD5-Password` in `radcheck` instead of `Cleartext-Password`.

**Exact Code Change Summary:**
1. In `SubscriberController.php:106-112` (and `RadiusSyncService` equivalent paths), replace `Cleartext-Password := <plaintext>` with a FreeRADIUS-supported hashed attribute (e.g. `SSHA-Password` / `{SSHA}`) generated from the subscriber password at provisioning time; store only the hash in `radcheck`.
2. Audit `Nas.secret` and `api_password_encrypted` handling: ensure NAS RADIUS secrets and API credentials are never logged/returned plaintext (NasResource exposes them as editable Filament fields `NasResource.php:43-80,154-183` — field-level exposure; restrict to authorized roles via P1-01 policies and mask in responses).
3. Document the FreeRADIUS `rlm_sql` / `radcheck` hash format requirement so `Auth-Type` and `Authenticate` modules can verify the chosen hash; align `infra/freeradius/` config if needed (read-only audit: no config changes made here).
4. Add migration/data fix for existing `Cleartext-Password` rows in `radcheck` (hash and replace, or flag for rotation) — requires explicit authorization before touching production data.

**Required PHPUnit/Pest Verification Test:**
- Pest test `backend/tests/Feature/Radius/RadcheckPasswordHashingTest.php`: assert subscriber creation writes a hashed attribute (not `Cleartext-Password` plaintext) to `radcheck`; assert FreeRADIUS-compatible verification (hash matches when verified with the selected algorithm); assert `Nas` model never returns `secret`/`api_password_encrypted` in serialized arrays (`$hidden`/API resources); assert NOC/TenantAdmin policy gates on viewing Nas secrets (from P1-01).

---

## Appendix — Traceability Register

| Audit | Pass | Finding | Severity | Ticket | Evidence Status |
|-------|------|---------|----------|--------|-----------------|
| partA | 1B | Port collisions 5432/6379/1812-3799 across 4 compose files | Critical | P0-06 | PARTIAL |
| partA | 1B | `:latest` images (freeradius, redis_exporter, freeradius_exporter) | High | P0-06 | PARTIAL |
| partA | 1B | `artisan serve` dev command in prod compose (`infra/docker-compose.yml:204`) | High | P0-06 | PARTIAL |
| partB | 2 | No `create_distributed_table` DDL; PKs single-column; `tenant_id` not in PK | High | P2-01 | DESIGNED ONLY |
| partB | 2 | No auto `tenant_id` on `creating`; `withoutGlobalScopes()` bypasses | Critical | P0-02 | DESIGNED ONLY / PARTIAL |
| partC | 3 | `MIKROTIK_MOCK_MODE` declared, never consumed by PHP | Critical | P0-03 | NOT ENFORCED |
| partC | 3 | `insecure_default_secret` fallback for empty NAS secret | Critical | P0-04 | PARTIAL |
| partC | 3 | SSLCOMMERZ IPN lacks replay middleware; HMAC conditional | Critical | P0-05 | PARTIAL |
| partC | 3 | No BDCOM driver; absent from RouterDriverFactory | High | P2-02 | NOT IMPLEMENTED |
| partC | 3 | Driver unit tests missing (mock mode untested) | High | P1-04 | IMPLEMENTED UNTESTED |
| partC | 3 | CoA/PoD timeout/retry + circuit breaker untested | High | P1-04 (extend) | IMPLEMENTED UNTESTED |
| partD | 4 | ~90% of v1 routes unauthenticated incl. destructive billing/NAS | Critical | P0-01 | PARTIAL |
| partD | 4 | Filament destructive actions UI-only, no policies | High | P1-01 | PARTIAL |
| partD | 4 | Self-care 2FA accepts any code ≠ 000000, no rate limit | Medium | P1-02 | PARTIAL |
| partD | 4 | `api_token` plaintext; `radcheck` Cleartext-Password writes | Medium | P1-03 / P2-03 | PARTIAL |
| partD | 4 | Session `secure` env-dependent/no default; `encrypt=false` | Low | P1-05 | PARTIAL |
| partD | 4 | Missing APP_KEY / RADIUS_SECRET / MFS_WEBHOOK_HMAC_KEY values | Critical | P0-07 | Verified empty in .env.example |

**Open item:** Pass 1A findings were not present in `audit/` at the time this plan was written; if a Pass 1A report exists elsewhere, map its findings into the appropriate P0/P1/P2 bucket above.

**Definition of done per ticket:** code change applied (none made yet — plan only), PHPUnit/Pest test added and passing in CI, evidence label updated in the relevant audit file, no live routers/OLTs/production RADIUS/payment APIs touched (mock mode enforced per P0-03).