# STAGE 2 — REPOSITORY IMPROVEMENT COMPARISON

**Baseline Commit:** 009909ac05f71f56be0870ea9deb2107bce0270d (2026-12-05)
**Current HEAD:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1 (2026-12-09)
**Delta:** +3 commits, 192 files, +9,029/-417 lines

---

## Commit-by-Commit Analysis

### 3cc9be4 — fix(citus-deploy): nas composite constraint, port 8000 alignment, and deployment report
- **Files:** 8 changed
- **Key Changes:**
  - `backend/database/migrations/2026_12_03_000002_add_multivendor_fields_to_nas_table.php` — nas composite PK fix
  - `backend/database/migrations/2026_12_03_000003_add_vendor_fields_to_nas_table.php` — vendor fields alignment
  - `infra/scripts/complete-billing-td-deployment.sh` — port 8000 alignment
  - `infra/scripts/complete-billing-td-deployment-oneliner.txt` — deployment helper
- **Assessment:** Deployment hardening; nas table PK now includes tenant_id for Citus compatibility

### da58527 — fix(deploy): use host openssl/docker compose in billing-t-d script and add deployment report
- **Files:** 5 changed
- **Key Changes:** Deployment script hardening for cross-platform (Windows/Linux) OpenSSL and docker compose v2

### 67a2e92 — fix(infra): use relative ./secrets bind mount for Windows and Linux compatibility
- **Files:** 4 changed (docker-compose.yml, infra/docker-compose.yml, stage1/docker-compose.yml)
- **Key Changes:** Secrets bind mount path normalization — critical for Windows CI/local dev

### fc4230e — chore(deploy): add billing-t-d deployment completion script
- **Files:** 3 changed
- **Key Changes:** New deployment verification script

### b707103 — fix(infra): align Citus migration order, FreeRADIUS /opt paths, and Nginx+PHP-FPM port 8000 listener
- **Files:** 12 changed
- **Key Changes:**
  - Migration order fixes for Citus extension + composite keys
  - FreeRADIUS config paths aligned to `/opt/etc/raddb`
  - Nginx/PHP-FPM port alignment to 8000
- **Assessment:** Infrastructure alignment commit — addresses deployment-time failures

### 1a964d8 — merge: apply Phase 2 scale and architecture remediation (P2-01 to P2-03)
- **Files:** 1 changed (merge commit)
- **Key Changes:** Merges P2 branch `31aab67`

### 31aab67 — feat(scale): add Citus 128-shard migrations, BDCOM GPON driver, and radcheck hashing alignment (P2-01 to P2-03)
- **Files:** 47 changed
- **Key Changes:**
  - `2026_12_09_000003_add_citus_extension_and_distributed_tables.php` — primary Citus migration
  - `2026_12_09_000004_composite_tenant_primary_keys.php` — composite PK/UK constraints
  - `BdcomGponDriver.php` + test — new OLT vendor
  - `RadiusSyncService::hashRadcheckPassword()` — SSHA hashing
  - `RadcheckPasswordHashingTest.php` — verifies SSHA + purges Cleartext-Password
  - `DistributedSchemaTest.php` — Citus schema validation
  - Network driver unit tests (7 vendors)
- **Assessment:** **Major architectural commit** — establishes Citus 128-shard baseline, SSHA alignment, multi-vendor test coverage

### c110c04 — merge: apply Phase 1 security audit and P0/P1 remediation
- **Files:** 1 changed (merge commit)
- **Key Changes:** Merges P1 branch `467ce54`

### 467ce54 — fix(security): hash API tokens at rest, add BNG/OLT driver unit tests, and enforce session encryption (P1-03 to P1-05)
- **Files:** 28 changed
- **Key Changes:**
  - `User::setApiTokenAttribute()` + `verifyApiToken()` — HMAC-SHA256 at-rest
  - `2026_12_09_000002_hash_api_tokens_in_users_table.php` — migration
  - `ApiTokenHashingTest.php` — verifies token hashing
  - Network driver test infrastructure (`DryRunDriverTestCase`)
  - Session encryption config

### 2444048 — fix(security): add Filament resource policies, RFC 6238 TOTP 2FA, and P0RemediationTest fixes (P1-01, P1-02)
- **Files:** 22 changed
- **Key Changes:**
  - 6 Filament resource policies (Invoice, Nas, Payment, Subscriber, Tenant, User)
  - `TotpService.php` + `TwoFactorTest.php` — RFC 6238 TOTP
  - `2026_12_09_000001_add_two_factor_fields_to_users_table.php` — migration
  - `P0RemediationTest.php` — comprehensive security regression tests
  - `FilamentResourceAuthorizationTest.php` — policy enforcement tests

### a384515 — fix(security): harden NAS secrets, SSLCOMMERZ IPN replay/HMAC, and Docker/env configs (P0-04 to P0-07)
- **Files:** 18 changed
- **Key Changes:**
  - `Nas` model hides `secret`/`api_password_encrypted` on serialization
  - `VerifyMfsReplayProtection` middleware — timestamp drift, nonce SETNX, idempotency key
  - `SslCommerzWebhookController` — HMAC verify_sign, idempotency, double-entry ledger
  - Docker configs: loopback-only binds, distinct ports per environment
  - `SslCommerzIpnAndIdempotencyTest.php`, `SslCommerzIpnSecurityTest.php`

### 093f234 — fix(security): enforce BelongsToTenant creating hook, guard withoutGlobalScopes, and wire mock-mode config (P0-02, P0-03)
- **Files:** 14 changed
- **Key Changes:**
  - `BelongsToTenant` trait — write isolation with anti-spoof
  - `TenantScope` global scope — read isolation
  - `MIKROTIK_MOCK_MODE` config wired
  - `MultiTenancyAndRbacTest.php` — 9 test methods proving isolation

### b9230cf — fix(security): enforce auth.token and RBAC on destructive v1 API routes (P0-01)
- **Files:** 11 changed
- **Key Changes:**
  - `AuthenticateApiToken` middleware — Bearer token + tenant context
  - `RbacService` — 6 roles, granular permissions, cross-tenant blocking
  - API routes protected with `auth.token` + `permission:` / `role:` middleware
  - `UnauthenticatedDestructiveRoutesTest.php` — 15 test methods

### 3435ad4 — docs(audit): add master remediation plan
- **Files:** 1 changed — documentation only

### 009909a — BASELINE: feat: address HIGH audit findings + cross-platform deployment + rate limiting + secret rotation
- **Files:** 13 changed — the previously reviewed baseline

---

## Feature-Level Delta Summary

| Feature Area | Baseline (009909a) | Current (3cc9be4) | Delta |
|--------------|-------------------|-------------------|-------|
| **API Auth** | Rate limiting only | HMAC token hashing + 2FA + tenant context | +3 layers |
| **Multi-Tenancy** | Scope only (read) | Scope + write guard (BelongsToTenant) + policies | Write isolation added |
| **RBAC** | Basic roles | 6 roles, 60+ permissions, cross-tenant block | Granular + enforced |
| **Citus** | Not present | 128-shard migration + composite PKs + reference tables | New architecture |
| **FreeRADIUS** | Plaintext passwords | SSHA hashing + purge Cleartext | Protocol alignment |
| **Network Drivers** | MikroTik only | 7 vendors with unit tests | Multi-vendor ready |
| **OLT Drivers** | None | BDCOM + existing (Huawei, ZTE, VSOL, CData) | 5 vendors |
| **Payment Security** | Basic IPN | HMAC rotation + replay protection + idempotency + double-entry | Enterprise-grade |
| **Filament Admin** | Basic resources | 4 resources + 6 policies + auth | Production-ready |
| **Testing** | Sparse | 50+ test classes covering auth, tenancy, Citus, RADIUS, payments, drivers | Comprehensive |

---

## Removed / Deprecated (Baseline → Current)

| Item | Baseline | Current | Note |
|------|----------|---------|------|
| Plaintext API tokens | Stored in `users.api_token` | HMAC-SHA256 hash only | Migration 000002 |
| Cleartext-Password in radcheck | Written by sync | Purged on every sync | RadiusSyncService |
| 0.0.0.0/0 RADIUS binds | Allowed in docker-compose | Loopback only (127.0.0.1) | P0-06 compliance |
| Single webhook secret | Static config | Dual-key rotation support | MfsWebhookController |
| No tenant write guard | — | BelongsToTenant trait | P0-02 |
| No Filament policies | — | 6 resource policies | P1-01 |

---

## Incomplete / Stalled Changes

| Item | Status | Blocking |
|------|--------|----------|
| Citus `radacct` co-location | 256 shards on `tenant_id` vs 128 on `subscriber_id` | Shard strategy decision |
| FreeRADIUS site configs | Missing `default`/`coa` sites | Protocol verification blocked |
| Migration rollback | Both Citus migrations `down()` = no-op | Data loss risk |
| Raw SQL tenant scoping | Jobs/commands unguarded | Multi-tenant leak risk |
| PHPStan enforcement | Suppressed with `\|\| true` | Code quality gate broken |
| E2E test infrastructure | Defined in CI but untested | Deployment confidence low |

---

## Conflicting Implementations

| Conflict | Locations | Resolution Needed |
|----------|-----------|-------------------|
| **Docker Compose Authority** | `docker-compose.yml`, `infra/docker-compose.yml`, `stage1/docker-compose.yml` | Designate production config; document dev vs prod |
| **FreeRADIUS Config** | `stage1/freeradius/` vs `infra/freeradius/` | Different images, paths, entrypoints |
| **Citus Shard Count** | Migration: 128; SQL init: 256 (radacct) | Single source of truth |
| **Port Allocation** | Root: 8000/5432/6379; Infra: 8001/5435/6381; Stage1: 8000/5434/6380 | Document environment purpose |

---

## Stale Documentation (Baseline → Current)

| Document | Baseline State | Current State | Gap |
|----------|----------------|---------------|-----|
| `README.md` | References old stack | Unupdated for Citus/SSHA/2FA | Architecture drift |
| `DEPLOY_QUICKSTART.md` | Created at baseline | New scripts added (`billing-t-d`) | Missing new deployment path |
| `MFS_WEBHOOK_SECRET_ROTATION.md` | Created at baseline | Dual-key rotation implemented | Doc matches impl |
| `backend/README.md` | Minimal | Unupdated for new services/tests | Out of sync |

---

## Orphaned Files (Present in repo, no clear owner)

| File | Suspected Purpose | Recommendation |
|------|-------------------|----------------|
| `stage1/` entire directory | Stage 1 prototype | Archive or document as legacy |
| `stage2/`, `stage3/`, `stage4/`, `stage5/` | Incremental prototypes | Consolidate or remove |
| `app/` (root) | Android app prototype? | Conflicts with `mobile/` — clarify |
| `mobile/` | React Native app | Separate from `app/` (Kotlin) |
| `src/NocAndPortalApp.tsx` | React frontend prototype? | Conflicts with `backend/resources/js/` |
| `ai_agent/` | Experimental AI copilot | Document or isolate |

---

## Summary

**Net Improvement:** **Significant** — The codebase has evolved from a basic billing prototype to a **carrier-grade architecture** with Citus sharding, multi-tenant isolation, SSHA RADIUS alignment, enterprise payment security, and comprehensive test coverage.

**Net Risk:** **Elevated** — The 3 commits since baseline introduced critical infrastructure conflicts (3 docker-composes), Citus deployment unsafety (shard mismatch, no rollback), FreeRADIUS protocol gaps (missing site configs), and CI/CD reliability regression (suppressed static analysis, overlapping workflows).

**Verdict:** **Architecture ready, operations not ready.** Remediate P0/P1 blockers before any production deployment.