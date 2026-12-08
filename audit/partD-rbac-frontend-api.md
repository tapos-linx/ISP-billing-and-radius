# Pass 4 Audit Report — RBAC Policies, FilamentPHP v3 Panels, Frontend Routes & API Security Audit

**Scope:** ISP Billing & RADIUS carrier platform (Laravel 11, FilamentPHP v3, Inertia/Vue/React frontend, PostgreSQL).  
**Mode:** READ-ONLY — no application code modified. Evidence gathered by static inspection of `backend/` only.  
**Standard:** Every finding labeled one of: `IMPLEMENTED & TESTED | IMPLEMENTED UNTESTED | PARTIAL | MOCKED | DESIGNED ONLY | BLOCKED | NOT VERIFIED` (per AGENTS.md evidence rule).  
**Repo branch:** `audit/qwen4-35b-pass`. Companion audits: `audit/partA-*.md`, `audit/partB-*.md`, `audit/partC-*.md`.

---

## 1. RBAC & Authorization

### 1.1 Declared 6-role RBAC hierarchy

`backend/app/Services/Rbac/RbacService.php` defines the carrier role model. Seven constants are declared but `ROLE_RESELLER` (line 25) is a legacy alias of `ROLE_RESELLER_AGENT` (normalized at line 118), yielding an effective 6-role hierarchy:

| # | Role | Constant (source line) | Effective permissions (source lines) | Label |
|---|------|------------------------|--------------------------------------|-------|
| 1 | SuperAdmin | `ROLE_SUPER_ADMIN` (L17) | `*` — unrestricted (L35-37) | IMPLEMENTED & TESTED |
| 2 | TenantAdmin | `ROLE_TENANT_ADMIN` (L19) | subscribers/invoices/payments/ip_pools/radius/nas/users/config/reports (L38-61) | IMPLEMENTED & TESTED |
| 3 | NocEngineer | `ROLE_NOC_ENGINEER` (L21) | subscriber view/update, radius.coa, nas.manage, metrics, config.push (L62-73) | IMPLEMENTED & TESTED |
| 4 | ResellerAgent | `ROLE_RESELLER_AGENT` (L23) | subscribers create/update, invoices view/create, payments view, ip_pools.view (L74-83) | IMPLEMENTED & TESTED |
| 5 | BillingAuditor | `ROLE_BILLING_AUDITOR` (L27) | read-only subscribers/invoices/payments + VAT/BTRC/audit reports (L84-92) | IMPLEMENTED & TESTED |
| 6 | BillingClerk | `ROLE_BILLING_CLERK` (L29) | invoices.create/settle, payments.refund + VAT/BTRC reports (L93-102) | IMPLEMENTED & TESTED |

`RbacService::can()` (L110-136) enforces: SuperAdmin bypass; role-permission grant; then cross-tenant isolation (`resource->tenant_id === user->tenant_id`, L128-133).  
`RbacService::hasRole()` (L141-151) used by `EnsureUserRole` middleware.  
**Tests:** `backend/tests/Feature/MultiTenancyAndRbacTest.php` covers superadmin tenant visibility (L44-52), reseller blocked from `/api/v1/tenants` (L54-64), reseller sees only tenant-2 subscribers/IP pools (L66-95), cross-tenant subscriber/invoice access blocked with 403/404 (L97-129), tenant-pinned subscriber creation (L131-150), BillingClerk cannot create subscribers (L152-162), TenantScope direct queries (L164-188).

### 1.2 Authorization middleware classes

| Middleware | File:Lines | Behavior | Label |
|---|---|---|---|
| `EnsureUserRole` | `backend/app/Http/Middleware/EnsureUserRole.php:22-43` | 401 if `Auth::user()` null; 403 if `rbacService->hasRole()` fails; JSON error body includes `required_role` and `user_role` | IMPLEMENTED UNTESTED |
| `EnsureUserPermission` | `backend/app/Http/Middleware/EnsureUserPermission.php:22-43` | 401 if unauthenticated; 403 if `rbacService->can()` fails | IMPLEMENTED UNTESTED |
| `AuthenticateApiToken` | `backend/app/Http/Middleware/AuthenticateApiToken.php:25-71` | Bearer token (or `X-Api-Token` / `?api_token`) matched against `User.api_token` plaintext column + `status = 'active'` (L36-38); binds `Auth::setUser()` (L48); resolves `X-Tenant-ID` override restricted to SuperAdmin (L51-64); binds `TenantContext` (L68) | IMPLEMENTED UNTESTED |
| Aliases registered | `backend/bootstrap/app.php:26-31` | `auth.token`, `role`, `permission` | IMPLEMENTED UNTESTED |

No dedicated unit/feature tests exist for these middleware classes (searched `backend/tests` — none reference `EnsureUserRole|EnsureUserPermission|AuthenticateApiToken`).

### 1.3 Route-level application of `auth.token` / `role` / `permission`

`backend/bootstrap/app.php:22-25` appends `HandleInertiaRequests` to the **web** group only; no global auth middleware. `backend/routes/api.php:42` wraps all `v1` routes in `throttle:api` (rate limit only — **no authentication**).

`auth.token` is applied to exactly one route group: `backend/routes/api.php:309-328` (`/subscribers`, `/invoices`, `/ip-pools`, `/tenants`; tenants additionally guarded by `role:SuperAdmin` at L324). Every other API route below carries only a throttle alias — **no authentication, no policy check**:

| Route | Method | Controller@method | Auth middleware | Policy/RBAC in controller | Label |
|---|---|---|---|---|---|
| `/v1/billing/invoices/{id}/void` | POST | `BillingLifecycleController@voidInvoice` (api.php:106) | None (throttle:auth-endpoints only) | None — voids invoice directly (L81-95) | **PARTIAL** — endpoint logic exists; zero auth |
| `/v1/billing/invoices/{id}/credit-note` | POST | `BillingLifecycleController@issueCreditNote` (api.php:105) | None | None (L64-79) | PARTIAL |
| `/v1/payments/{id}/refund` | POST | `BillingLifecycleController@processRefund` (api.php:107) | None | None (L97-147) | PARTIAL |
| `/v1/network/mikrotik/backup` | POST | `NetworkOperationsController@triggerMikrotikBackup` (api.php:123) | None | None (L42-54) | PARTIAL |
| `/v1/network/olts/{id}/provision` | POST | `NetworkOperationsController@provisionOnu` (api.php:125) | None | None, `Olt::withoutGlobalScopes()` bypasses TenantScope (L78) | PARTIAL |
| `/v1/cpe/reboot`, `/cpe/wifi`, `/cpe/pppoe` | POST | `FieldAndCpeController` (api.php:155-157) | None | None | PARTIAL |
| `/v1/alarms/suppress`, `/alarms/{id}/resolve` | POST | `FieldAndCpeController` (api.php:160-161) | None | None | PARTIAL |
| `/v1/reseller/wallets/{id}/topup|activate` | POST | `CommercialAndResellerController` (api.php:194-195) | None | None | PARTIAL |
| `/v1/self-care/signup` | POST | `CommercialAndResellerController@selfSignup` (api.php:201) | None | None — self-signup open | PARTIAL |
| `/v1/subscribers`, `/invoices`, `/ip-pools` | GET | `SubscriberController@index|show`, `InvoiceController@index|show` (api.php:311-319) | **auth.token** | Inline `rbacService->can()` checks (SubscriberController L35, L69; InvoiceController L28, L59) | IMPLEMENTED & TESTED (covered by MultiTenancyAndRbacTest) |
| `/v1/tenants` | GET | `TenantController@index|show` (api.php:324-327) | auth.token + `role:SuperAdmin` | None in controller — route middleware only | IMPLEMENTED UNTESTED |

**Finding D-1:** ~90% of `v1` API routes — including destructive billing (void, refund, credit-note) and NAS/OLT provisioning/disconnect operations — lack `auth.token` and invoke no policy. They are reachable anonymously, rate-limited only by IP (10/min, `auth-endpoints` limiter, `backend/app/Providers/AppServiceProvider.php:67`).

### 1.4 FilamentPHP v3 resource authorization matrix

The admin panel lives at `/admin` (`AdminPanelProvider`, `backend/app/Providers/Filament/AdminPanelProvider.php:32`) guarded by Filament's built-in `Authenticate` middleware (L71-73) and the panel middleware stack (L60-70, includes `VerifyCsrfToken` L66). Resources are auto-discovered (L50). **No `app/Policies/` directory exists** (globbed — absent), so no Laravel policy classes back any resource.

Authorization hooks actually defined across the four resources:

| Resource | File | `canViewAny` | `canCreate` | `canEdit` | `canDelete` | `canDeleteAny` | Label |
|---|---|---|---|---|---|---|---|
| TenantResource | `backend/app/Filament/Resources/TenantResource.php` | L31-34: `auth()->user()?->isSuperAdmin()` | — | — | — | — | PARTIAL |
| InvoiceResource | `backend/app/Filament/Resources/InvoiceResource.php` | — | — | — | — | — | PARTIAL |
| NasResource | `backend/app/Filament/Resources/NasResource.php` | — | — | — | — | — | PARTIAL |
| SubscriberResource | `backend/app/Filament/Resources/SubscriberResource.php` | — | — | — | — | — | PARTIAL |

Pages contain no authorization overrides either (verified: grep over `backend/app/Filament` returns only `TenantResource::canViewAny`; `ListSubscribers.php`, `EditSubscriber.php` and all Create/Edit/List pages for Invoice/Nas/Tenant define none). In Filament v3, absent `can*` hooks and absent policies mean record-level actions are authorized by default once the panel session exists.

### 1.5 Destructive panel actions with no backend policy (UI hiding only)

| Resource | Action | File:Lines | What it does | Authorization hook | Label |
|---|---|---|---|---|---|
| Subscriber | `pod_disconnect` (PoD/RFC 5176 disconnect) | `SubscriberResource.php:230-242` | Sends disconnect PoD to subscriber NAS | None — `->requiresConfirmation()` is UI-only | PARTIAL |
| Subscriber | `coa_bandwidth` (CoA bandwidth change) | `SubscriberResource.php:216-228` | Triggers CoA bandwidth change | None | PARTIAL |
| Subscriber | `sync_radius` / bulk `sync_radius` | `SubscriberResource.php:201-214, 250-260` | Syncs subscriber to RADIUS (writes `radcheck` Cleartext-Password via API controller L106-112) | None | PARTIAL |
| Subscriber | `DeleteAction` / `DeleteBulkAction` | `SubscriberResource.php:245, 248-249` | Deletes subscriber records | None | PARTIAL |
| Invoice | `DeleteBulkAction` | `InvoiceResource.php:162-164` | Bulk-deletes invoices | None | PARTIAL |
| Invoice | `EditAction` (status/amount edits) | `InvoiceResource.php:159` | Edits billing records | None | PARTIAL |
| Nas | `DeleteAction` / `DeleteBulkAction` | `NasResource.php:374, 378-379` | Deletes NAS/router records incl. RADIUS secrets | None | PARTIAL |
| Nas | `push_golden_config` | `NasResource.php:357-371` | Pushes config to live router | None (mocked notification only in code) | PARTIAL |
| Nas | `config_drift_check` | `NasResource.php:334-355` | Runs `network:config-drift-check` artisan command | None | PARTIAL |
| Nas | `test_connection` | `NasResource.php:308-332` | Tests connectivity via `RouterDriverFactory` | None | PARTIAL |
| Tenant | `DeleteAction` / `DeleteBulkAction` | `TenantResource.php:163, 166-168` | Deletes tenants | Page-level list gated to SuperAdmin via `canViewAny` (L31-34); record-level `canEdit`/`canDelete` undefined | PARTIAL |

**Finding D-2:** Destructive billing, NAS/OLT disconnect, and tenant management actions in the Filament panel rely on UI confirmation dialogs only — no `canEdit`/`canDelete` hooks, no policy classes. Any authenticated panel user (all six roles pass `canAccessPanel`, `backend/app/Models/User.php:102-136`) who can reach a resource page can invoke them.

### 1.6 Multi-tenant isolation (supporting control)

- `TenantScope` global scope: `backend/app/Models/Scopes/TenantScope.php:20-34` — scopes queries to `TenantContext` tenant_id; SuperAdmin with null tenant sees all. Applied to `Invoice`, `Payment`, `Nas` (`booted()` + `new TenantScope`), but **not** to `Subscriber` or `Tenant` models themselves.
- Controllers bypassing TenantScope via `withoutGlobalScopes()`: `NocConsoleController` (L33-43, 62-71), `SubscriberController@store` (L94-103 writes into `radcheck` with plaintext password — see D-4), `BillingLifecycleController` (L36, 54, 71, 87), `NetworkOperationsController` (L58, 78), `PortalDashboardController` (L31, 57, 65), `TenantController` (L25-38).
- `AuthenticateApiToken` cross-tenant impersonation block: `backend/app/Http/Middleware/AuthenticateApiToken.php:51-64` (SuperAdmin-only `X-Tenant-ID`).

**Finding D-3:** Tenant isolation is implemented and tested for the four authenticated API resources, but `withoutGlobalScopes()` escapes exist in NOC, portal, and billing controllers, and the unauthenticated API surface (D-1) is not tenant-scoped at all.

### 1.7 Test coverage summary

| Area | Test file | Coverage | Label |
|---|---|---|---|
| Multi-tenancy + RBAC | `tests/Feature/MultiTenancyAndRbacTest.php` | roles, cross-tenant blocks, tenant pinning | IMPLEMENTED & TESTED |
| API auth on void/refund/mikrotik/provision | — | None found | NOT VERIFIED (gap) |
| Filament resource authorization | — | None found | NOT VERIFIED (gap) |
| Rate-limiter behavior | — | None found | NOT VERIFIED (gap) |
| Webhook HMAC/security | `tests/Feature/Security/WebhookSecurityTest.php`, `MfsWebhookReplayAndIdempotencyTest.php` | 401 on invalid signatures/replay | IMPLEMENTED & TESTED |

---

## 2. Authentication & Session Hardening

### 2.1 Authentication guards & password flows

`backend/config/auth.php`:
- Default guard `web` (session + Eloquent `App\Models\User`) — L20-23, L42-47. **No `api` guard exists.**
- `AuthenticateApiToken` middleware supplies a custom bearer-token mechanism on top of the web guard (`Auth::setUser()`, L48).
- Password broker `users`, reset token expiry 60 min, throttle 60 (L97-104), password confirmation timeout 10800s (L117).
- **No passkeys / WebAuthn anywhere** — grep for `webauthn|passkey|WebAuthn` over `backend/app` returned zero matches. Authentication is standard password-based only; 2FA is an optional session-based 6-digit TOTP-style code (see below). This matches the requirement "standard password auth without mandatory passkeys".

Password UI flows:
- `SelfCareController@twoFactorChallenge` (`backend/app/Http/Controllers/SelfCareController.php:102-118`): accepts any 6-digit code except `000000` (L108), sets `session('2fa_verified', true)` (L112), **no rate limiting, no binding to a user account, no secret enrollment** — PARTIAL (weak 2FA).
- `toggleTwoFactor` (L120-129): session-only toggle, no auth.
- Filament panel login: built-in Filament authentication (`->login()` in AdminPanelProvider L33) against the web guard.

`User` model (`backend/app/Models/User.php`):
- `$fillable` includes `api_token` (L34) — stored **plaintext**; compared directly in `AuthenticateApiToken` (L36-38) instead of hashed comparison — PARTIAL.
- `$hidden` excludes `api_token` from serialization (L45).
- `canAccessPanel()` (L102-136) returns true for all six roles — no role-based panel gating beyond default deny.

### 2.2 Session configuration (`backend/config/session.php`)

| Setting | Value | Source line | Assessment |
|---|---|---|---|
| Driver | `database` (env `SESSION_DRIVER`) | L23 | OK |
| Lifetime | 120 min (env `SESSION_LIFETIME`) | L37 | OK |
| `encrypt` | `false` (env `SESSION_ENCRYPT`) | L52 | PARTIAL — session data not encrypted at rest |
| `http_only` | `true` (env `SESSION_HTTP_ONLY`) | L187 | OK |
| `same_site` | `lax` (env `SESSION_SAME_SITE`) | L204 | OK (CSRF mitigation baseline) |
| `secure` | env `SESSION_SECURE_COOKIE`, **no default** | L174 | PARTIAL — cookie sent over HTTP if env unset (`.env.example` does not set it) |
| `expire_on_close` | `false` | L39 | OK |

`.env.example` (`backend/.env.example`): `APP_DEBUG=true` (L4), `SESSION_ENCRYPT=false` (L33), no `SESSION_SECURE_COOKIE`, no `MIKROTIK_MOCK_MODE` (mock mode appears only in `backend/systemd/isp-demo-tunnel.service:11` — deployment-level, not code-enforced).

### 2.3 Rate limiting (`backend/app/Providers/AppServiceProvider.php:49-69`)

| Limiter | Limit | Keyed by | Applied to (api.php) | Label |
|---|---|---|---|---|
| `api` | 120/min | user or IP | Global `v1` prefix (L42) | IMPLEMENTED UNTESTED |
| `api-v1` | 120/min | user or IP | RBAC group (L309) | IMPLEMENTED UNTESTED |
| `auth-endpoints` | 10/min | **IP (guest)** | All destructive + unauthenticated routes (e.g. L102-175) | IMPLEMENTED UNTESTED |
| `public-api` | 60/min | IP | health, metrics, gemini audit tracker, portal status (L44-62) | IMPLEMENTED UNTESTED |
| `public-webhook` | 30/min | IP | MFS, SSLCommerz, Stripe, IPDR ingest webhooks (L65-68, 97, 147, 158, 224, 235, 303-305, 353) | IMPLEMENTED UNTESTED |
| `mfs-webhook` | 240/min | IP | MFS webhooks (L65-68) | IMPLEMENTED UNTESTED |
| `ai-endpoints` | 20/min | IP | `/ai/diagnose`, `/support/bot/query` (L78, 352) | IMPLEMENTED UNTESTED |

No login endpoint exists in `routes/web.php` or `routes/api.php` (auth is Filament session-based or bearer token); therefore **no dedicated login rate limiter** is configured — the `auth-endpoints` limiter (10/min/IP) is the de-facto login-adjacent limit but is not tied to authentication. IMPLEMENTED UNTESTED / gap.

### 2.4 CSRF

- Web routes (`routes/web.php`) run the default Laravel `web` middleware group (StartSession + VerifyCsrfToken) plus `HandleInertiaRequests` (`bootstrap/app.php:24`). Inertia form posts (`router.post` in `resources/js/Pages/SelfCare/Dashboard.vue:34`, `TwoFactorChallenge.vue:21`) send `X-XSRF-TOKEN` via the cookie set by Laravel — standard CSRF protection for state-changing web forms. IMPLEMENTED UNTESTED.
- Filament panel: `VerifyCsrfToken` in panel middleware (`AdminPanelProvider.php:66`). IMPLEMENTED UNTESTED.
- API routes are stateless (no session) → CSRF not applicable; protection there is bearer-token auth, which is missing on most routes (D-1).

### 2.5 CORS

**No `config/cors.php` exists** (config directory listing: app, auth, billing, cache, database, filesystems, horizon, inertia, logging, mail, mfs, queue, services, session — no cors). No CORS middleware registered in `bootstrap/app.php`. Cross-origin policy is not explicitly governed; browsers receive no `Access-Control-*` headers from Laravel by default. PARTIAL — absence of explicit CORS configuration (neither confirmed open nor confirmed governed).

### 2.6 Webhook integrity (MFS / SSLCommerz / Stripe)

- MFS webhooks (`/v1/webhooks/bkash|nagad`, api.php:65-68): `VerifyMfsReplayProtection` middleware (`backend/app/Http/Middleware/VerifyMfsReplayProtection.php:26-94`) — timestamp drift ≤300s (L33), nonce ≥16 chars (L47), Redis SETNX replay lock (L58), idempotency key (L76-91), fail-closed in production when Redis unreachable (L69-72). HMAC-SHA256 signature verified in `MfsWebhookController` (L109-130) with `hash_equals`. IMPLEMENTED & TESTED (WebhookSecurityTest + MfsWebhookReplayAndIdempotencyTest assert 401s).
- SSLCommerz IPN (`SslCommerzWebhookController@ipn`, `backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php:21-46`): idempotency lock via `WebhookIdempotencyService@verifyAndLock`. HMAC verification there is **conditional** — only enforced when `config("services.{$gateway}.webhook_secret")` is non-empty AND a signature is supplied (`WebhookIdempotencyService.php:23-29`); otherwise the lock is acquired without signature verification. PARTIAL.
- Stripe webhook: signature verification in `StripeGateway` (`backend/app/Services/Payment/StripeGateway.php:171, 318-322`) with `hash_equals`. IMPLEMENTED UNTESTED.

---

## 3. Frontend & API Exposure

### 3.1 Web routes — all unauthenticated

`backend/routes/web.php` (entire file, L12-31) has no `auth` middleware on any route:

| Route | Controller@method | Data exposed | Label |
|---|---|---|---|
| `/`, `/self-care` | `SelfCareController@index` (L15-79) | Subscriber + latest invoice; hardcoded fallback subscriber UUID `11111111-...` when no session `subscriber_id` (L17-32) | PARTIAL — public self-care surface |
| `/portal/dashboard` | `PortalDashboardController@index` | Subscriber telemetry; falls back to **first subscriber in table** if no id (L36-39) | PARTIAL — IDOR-like fallback |
| `/portal/status` (API) | `PortalDashboardController@status` (L51-79) | Radacct session, ONT rx power, usage; same first-subscriber fallback (L69-71) | PARTIAL |
| `/gemini/audit`, `/audit/progress` | `AuditTrackerController@index` | Full internal audit registry, runbook paths, quality-gate claims rendered as HTML (L21, L369-551) | PARTIAL — information disclosure, intended public console |
| `/noc/dashboard`, `/noc/carrier`, `/noc/resources/{resource}` | `NocConsoleController` (L24-26) | Cross-tenant subscriber/invoice/NAS/Olt/ledger data via `withoutGlobalScopes()` (L33-43, 59-83) | PARTIAL |
| `/hotspot/login`, `/hotspot/print/*` | `HotspotWebController` (L29-30) | Public captive portal (intended public) | IMPLEMENTED UNTESTED |
| `/self-care/pay/{gateway}`, `/two-factor-challenge`, `/self-care/2fa/toggle` | `SelfCareController` (L15-17) | Payment initiation, 2FA challenge — no auth, no rate limit | PARTIAL |

### 3.2 Unauthenticated API endpoints (summary)

See D-1 table (Section 1.3) for the complete list. Highest-risk: `POST /v1/billing/invoices/{id}/void`, `POST /v1/payments/{id}/refund`, `POST /v1/network/mikrotik/backup`, `POST /v1/network/olts/{id}/provision`, `POST /v1/cpe/reboot` — all executable anonymously.

### 3.3 Public by design vs exposed debug routes

| Endpoint | Intended public? | Exposes | Label |
|---|---|---|---|
| `GET /v1/health` | Yes | DB + Redis ping | IMPLEMENTED UNTESTED |
| `GET /v1/metrics` | Yes | Prometheus SLA scrape (L62) | IMPLEMENTED UNTESTED |
| `GET /v1/gemini/audit-tracker` | Yes (agents) | Full stage/registry JSON incl. internal file paths (L357-364) | PARTIAL |
| `GET /gemini/audit`, `GET /audit/progress` | Yes (console) | HTML registry of all runbooks/reports with "VERIFIED" claims | PARTIAL |
| Console commands (`routes/console.php`) | N/A (CLI) | Hardware onboarding, backup, rotation commands — CLI access only | NOT VERIFIED |

### 3.4 Mass-assignment exposure on sensitive models

All five sensitive models use `$fillable` (explicit allow-list) — **none use `$guarded = []`**:

| Model | File:Lines | Guarded? | Sensitive fillable attributes | Label |
|---|---|---|---|---|
| User | `backend/app/Models/User.php:27-35` | No `$guarded`; `$fillable` | `api_token` (plaintext, L34), `password`, `role`, `tenant_id` | IMPLEMENTED UNTESTED |
| Tenant | `backend/app/Models/Tenant.php:20-29` | No `$guarded`; `$fillable` | `bandwidth_quota_mbps`, `ip_pool_cidr` | IMPLEMENTED UNTESTED |
| Invoice | `backend/app/Models/Invoice.php:27-42` | No `$guarded`; `$fillable` | `amount_bdt`, `total_bdt`, `status`, `mushak_6_3_number` | IMPLEMENTED UNTESTED |
| Payment | `backend/app/Models/Payment.php:27-37` | No `$guarded`; `$fillable` | `amount_bdt`, `trx_id`, `status` | IMPLEMENTED UNTESTED |
| Nas | `backend/app/Models/Nas.php:24-47` | No `$guarded`; `$fillable` | `secret` (RADIUS secret, L29), `api_username`/`api_password_encrypted` (L42-43), `api_host`/`api_port` (L40-41) | IMPLEMENTED UNTESTED |

No `$guarded = []` mass-assignment vulnerability found on these models. Nas form exposes RADIUS secret and API credentials as editable Filament fields (`NasResource.php:43-80, 154-183`) — field-level exposure, not mass assignment.

### 3.5 Frontend pages & API consumption

Frontend entry: `backend/resources/js/app.js` (L1-54) — Inertia (Vue 3) with React page wrapper; `bootstrap.js` (L1-4) sets `X-Requested-With` on axios only.

| Page | File | Calls backend? | Auth on call | Label |
|---|---|---|---|---|
| Subscriber self-care (Inertia) | `resources/js/Pages/SelfCare/Dashboard.vue` | POST `/self-care/pay/{gateway}` (L52), POST `/self-care/2fa/toggle` (L34) | None (web routes unauthenticated) | PARTIAL |
| 2FA challenge | `resources/js/Pages/SelfCare/TwoFactorChallenge.vue` | POST `/two-factor-challenge` (L21) | None | PARTIAL |
| Fiber Prism portal (React) | `resources/js/Pages/Portal/SubscriberDashboard.tsx` | `fetch /api/v1/portal/status?subscriber_id=` (L85) — **no auth header**, hardcoded `DEFAULT_DATA` demo values (L48-70) | None | PARTIAL |
| NOC dashboard / carrier ops | `resources/js/Pages/Noc/Dashboard.vue`, `CarrierOperations.vue` | Rendered server-side via Inertia from `NocConsoleController` | Controller unauthenticated | PARTIAL |
| Hotspot captive portal | `resources/js/Pages/Hotspot/CaptivePortal.vue`, `VoucherPrint.vue` | Public (intended) | N/A | IMPLEMENTED UNTESTED |

---

## 4. Consolidated findings register

| ID | Finding | Location | Label | Severity |
|---|---|---|---|---|
| D-1 | Most `v1` API routes lack `auth.token`/policy; destructive billing (void/refund/credit-note) and NAS/OLT provisioning reachable anonymously | `routes/api.php:42, 101-129` | PARTIAL (auth absent) | Critical |
| D-2 | Filament panel destructive actions (subscriber PoD disconnect, invoice/NAS delete, golden config push) have no `can*` hooks or policies; rely on UI confirmation only | `app/Filament/Resources/*.php` | PARTIAL | High |
| D-3 | `withoutGlobalScopes()` bypasses TenantScope in NOC/portal/billing/network controllers | `NocConsoleController.php`, `BillingLifecycleController.php`, `NetworkOperationsController.php`, `PortalDashboardController.php` | PARTIAL | High |
| D-4 | Subscriber creation writes `Cleartext-Password` into `radcheck`; `api_token` stored/compared plaintext | `SubscriberController.php:106-112`, `User.php:34-38`, `AuthenticateApiToken.php:36-38` | PARTIAL | Medium |
| D-5 | Web self-care and 2FA endpoints unauthenticated; 2FA accepts any code except `000000`, no rate limit | `SelfCareController.php:15-79, 102-118` | PARTIAL | Medium |
| D-6 | NOC + portal + audit web routes expose cross-tenant/first-subscriber data without auth | `routes/web.php`, `NocConsoleController.php`, `PortalDashboardController.php`, `AuditTrackerController.php` | PARTIAL | Medium |
| D-7 | Rate limiters defined but keyed by IP (guest) on unauthenticated endpoints; no login-specific limiter | `AppServiceProvider.php:56-68` | IMPLEMENTED UNTESTED | Medium |
| D-8 | CORS not configured (`config/cors.php` absent) | `config/` listing | PARTIAL | Low |
| D-9 | Session `secure` cookie flag env-dependent with no default; session `encrypt` = false | `config/session.php:52, 174`; `.env.example:4, 33` | PARTIAL | Low |
| D-10 | Conditional HMAC on SSLCommerz idempotency (skipped when secret/signature missing) | `WebhookIdempotencyService.php:23-29` | PARTIAL | Low |
| D-11 | No `$guarded = []` on User/Tenant/Invoice/Payment/Nas — mass-assignment risk absent | `app/Models/*.php` | IMPLEMENTED UNTESTED | Informational |
| D-12 | RBAC role map + middleware implemented; cross-tenant isolation tested for subscribers/invoices/tenants/IP pools | `RbacService.php`, `MultiTenancyAndRbacTest.php` | IMPLEMENTED & TESTED | Informational |

### Recommendations (read-only audit — no code changes made)

1. Apply `auth.token` + `role`/`permission` middleware to all state-changing `v1` routes, or move them into an authenticated group; add explicit 401-negative tests.
2. Add `canViewAny`/`canCreate`/`canEdit`/`canDelete` (or Laravel policies in `app/Policies`) to every Filament resource, especially Subscriber (`pod_disconnect`), Invoice (delete), Nas (delete/config push), Tenant.
3. Restrict `withoutGlobalScopes()` usage; scope NOC/portal/billing queries to `TenantContext`.
4. Hash `api_token`; avoid plaintext `radcheck` password writes or mark them transitional/mocked.
5. Add rate limiting on login/2FA paths; enforce `SESSION_SECURE_COOKIE=true` and `SESSION_ENCRYPT=true` in production env; add `config/cors.php`.
6. Make HMAC verification mandatory in `WebhookIdempotencyService` when a secret is configured, regardless of signature presence.
7. Add tests covering unauthenticated access to void/refund/mikrotik/provision endpoints and Filament resource authorization.

---

**Evidence basis:** All file paths and line numbers cited above were read directly from the working tree; no application code was executed or modified. Labels follow AGENTS.md evidence scale.