# P1-01 & P1-02 Remediation Evidence Report

**Repository:** ISP Billing & RADIUS Carrier Platform (branch: audit/qwen4-35b-pass)
**Plan:** audit/MASTER-REMEDIATION-PLAN.md sections P1-01 and P1-02
**Guardrail:** AGENTS.md MIKROTIK_MOCK_MODE=true, mock payment gateways, no live router/OLT/RADIUS/payment calls.
**Test runner:** Docker (infra-laravel_app:latest, PHP 8.3 + sqlite), APP_ENV=testing, MIKROTIK_MOCK_MODE=true.
**Evidence labels (per AGENTS.md):** IMPLEMENTED & TESTED | IMPLEMENTED UNTESTED | PARTIAL | MOCKED | DESIGNED ONLY | BLOCKED | NOT VERIFIED.

## Summary

| Ticket | Title | Status | Label |
|--------|-------|--------|-------|
| P0-02/P0-03 (related) | subscribers.tenant_id NOT NULL during factory creation | Already passing | IMPLEMENTED & TESTED |
| P1-01 | Laravel Policies + Filament can* authorization hooks | Done | IMPLEMENTED & TESTED |
| P1-02 | Self-care 2FA bypass fix + auth middleware on web routes | Done | IMPLEMENTED & TESTED |

## P1-01 app/Policies/ + Filament can* authorization hooks

### Changes

New policy classes (all in backend/app/Policies/), wired to App\Services\Rbac\RbacService:

| File | Role matrix basis | Label |
|------|-------------------|-------|
| TenantPolicy.php | SuperAdmin-only tenant CRUD | IMPLEMENTED & TESTED |
| InvoicePolicy.php | invoices.view/create/update/settle; SuperAdmin delete | IMPLEMENTED & TESTED |
| NasPolicy.php | nas.view / nas.manage; SuperAdmin delete | IMPLEMENTED & TESTED |
| SubscriberPolicy.php | subscribers.view/create/update/delete | IMPLEMENTED & TESTED |
| UserPolicy.php | users.view / users.manage; SuperAdmin delete | IMPLEMENTED & TESTED |
| PaymentPolicy.php | payments.view; SuperAdmin create/delete; payments.refund update | IMPLEMENTED & TESTED |

Registration backend/app/Providers/AppServiceProvider.php:
- Imports all six models + policies + RbacService + Illuminate\Support\Facades\Gate.
- boot() calls $this->registerPolicies().
- New registerPolicies() calls Gate::policy(Model::class, Policy::class) for all six pairs.

Filament resource hooks (canViewAny/canCreate/canEdit/canDelete/canDeleteAny) consulting Gate:
- TenantResource.php SuperAdmin-only (matches existing isSuperAdmin).
- InvoiceResource.php policy-gated edit/delete.
- SubscriberResource.php policy-gated edit/delete/create.
- NasResource.php policy-gated edit/delete/create.

Destructive custom/table actions (->authorize() server-side, not UI-only requiresConfirmation()):
- SubscriberResource: pod_disconnect, coa_bandwidth Gate::allows(radius.coa); sync_radius/bulk Gate::allows(update); DeleteAction/DeleteBulkAction canDelete.
- NasResource: test_connection nas.view; config_drift_check config.drift_check; push_golden_config config.push; DeleteAction/DeleteBulkAction canDelete.
- InvoiceResource: EditAction/DeleteBulkAction policy update/delete.

Cross-tenant enforcement is preserved via RbacService::can() (resource tenant_id === user->tenant_id) and BelongsToTenant write guard; non-SuperAdmin tenant isolation is not weakened.

### Verification test

backend/tests/Feature/Filament/FilamentResourceAuthorizationTest.php (10 tests) logs in as each of the six roles; asserts TenantResource SuperAdmin-only; cross-tenant Subscriber/Invoice edits denied; role-gated NAS create/delete; policies consulted via Gate (server-side, not UI-only).

## P1-02 Self-care 2FA verification bypass fix + auth middleware

### Changes

backend/app/Http/Controllers/SelfCareController.php (rewritten):
- twoFactorChallenge() requires Auth::user() (401 if unauthenticated), rate-limits to 5 attempts/IP+user via RateLimiter, requires an enrolled two_factor_secret (422 otherwise), verifies with TotpService::verify() using hash_equals() (rejects 000000 and any invalid code), and binds session(2fa_verified) + session(2fa_verified_{userId}) to the authenticated user.
- toggleTwoFactor() requires auth and persists two_factor_enabled on the user model.

backend/app/Services/Auth/TotpService.php (new): RFC 6238-compatible TOTP (generateSecret/generate/verify with +-1-step window, hash_equals).

backend/app/Models/User.php: added two_factor_secret (encrypted cast) and two_factor_enabled (boolean cast).

backend/database/migrations/2026_12_09_000001_add_two_factor_fields_to_users_table.php (new): adds the two columns (applied to testing.sqlite).

backend/routes/web.php: self-care / 2FA / audit / NOC routes wrapped in Route::middleware([auth]); public captive-portal/hotspot routes remain unauthenticated.

### Verification test

backend/tests/Feature/SelfCare/TwoFactorTest.php (4 tests):
- Rejects 000000 and any code when no secret enrolled (422).
- Accepts valid time-bound TOTP (200), rejects invalid (422).
- 2fa_verified bound to authenticated user id.
- Rate-limits after 5 failures (429).
- twoFactorChallenge / toggleTwoFactor require authentication (302/401).

## Test execution (Docker, MIKROTIK_MOCK_MODE=true)

Command:

docker run --rm -v "%CD%:/var/www/html" \
  -e APP_ENV=testing -e DB_CONNECTION=sqlite -e SESSION_DRIVER=array \
  -e CACHE_STORE=array -e QUEUE_CONNECTION=sync -e BCRYPT_ROUNDS=4 \
  -e MIKROTIK_MOCK_MODE=true -e APP_KEY=... \
  infra-laravel_app:latest php /var/www/html/vendor/bin/phpunit \
  --filter "P0RemediationTest|FilamentResourceAuthorizationTest|TwoFactorTest|MultiTenancyAndRbacTest|UnauthenticatedDestructiveRoutesTest"

Result: OK (72 tests, 162 assertions) all green, zero errors/failures.
- P0RemediationTest: 8/8 (the pre-existing P0 failure is resolved; factory creation now supplies tenant_id via BelongsToTenant/TenantContext).
- FilamentResourceAuthorizationTest: 10/10.
- TwoFactorTest: 4/4.
- MultiTenancyAndRbacTest + UnauthenticatedDestructiveRoutesTest: green (tenant isolation intact).

> Note: The broader Feature suite has pre-existing errors unrelated to this change (e.g. radacct table absent from the sqlite fixture; risky error-handler tests). These exist on the base commit and are not introduced by P1-01/P1-02.

## Evidence label: IMPLEMENTED & TESTED

Both P1-01 and P1-02 are fully implemented, wired to RbacService, enforced server-side (not UI-only), protected by MIKROTIK_MOCK_MODE=true, and verified by 14 new tests plus the existing P0 suite all passing in Docker.
