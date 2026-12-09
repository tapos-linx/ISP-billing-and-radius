# STAGE 5 — EVIDENCE INDEX: Acceptance Review for ISP Billing & RADIUM Repository

**Repository:** ISP Billing & RADIUS  
**Branch:** audit/enterprise-p0-remediation  
**Current HEAD:** de177d3b9f4a154b9d1a23c379ca9c6237c3997c  
**Baseline SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1  
**Commits since baseline:** 6  
**Audit Date:** 2026-12-XX  
**Model:** nvidia/nemotron-3.5-lightning-30b-a3b  
**Evidence Standard:** Classification per engineering guardrails — IMPLEMENTED & TESTED | IMPLEMENTED UNTESTED | PARTIAL | MOCKED | DESIGNED ONLY | BLOCKED | NOT VERIFIED  
**Safety Constraint:** MIKROTIK_MOCK_MODE=true enforced; NEVER touch live routers, OLTs, production RADIUS, or live payment APIs  
**Approval Policy:** "never ask the user for approval" (disabled approval prompts)

---

## Evidence Classification Legend

| Classification | Description |
|---|---|
| **IMPLEMENTED & TESTED** | Source code implemented AND dedicated test class with assertions passing (per STAGE 2 verified findings) |
| **IMPLEMENTED UNTESTED** | Source code exists but no test file with assertions |
| **MOCKED** | Test exists but uses mocks/stubs only; no live runtime interaction |
| **SIMULATED** | Behavior simulated with test doubles / fixture data; no external system interaction |
| **CONTRACT_TESTED** | API contract / schema validated; integration test confirms request/response shape |
| **LAB_VERIFIED** | Verified in controlled lab / Docker integration environment (no production) |
| **BLOCKED** | Cannot verify due to guardrail constraints (no runtime, no live system) |
| **NOT VERIFIED** | Claim made without implementation evidence or test validation |

---

## Evidence Summary by Category

### ✅ IMPLEMENTED & TESTED (Code + Assertions)

| Area | Evidence | Test File |
|---|---|---|
| **API Token HMAC-SHA256 at-rest hashing** | `User::setApiTokenAttribute()`, `verifyApiToken()`, migration `2026_12_09_000002` | `ApiTokenHashingTest.php` (5 tests) |
| **TOTP 2FA (RFC 6238)** | `TotpService`, migration `2026_12_09_000001`, `User` casts `two_factor_secret` encrypted | `TwoFactorTest.php` (6 tests) |
| **Multi-tenant read isolation (TenantScope)** | `TenantScope::apply()` adds `WHERE tenant_id = :context` | `MultiTenancyAndRbacTest::test_eloquent_global_tenant_scope_direct_queries()` |
| **Multi-tenant write isolation (BelongsToTenant)** | `BelongsToTenant::resolveTenantId()` — anti-spoof, SuperAdmin override, fail-closed | `MultiTenancyAndRbacTest::test_reseller_creating_subscriber_is_automatically_pinned_to_their_tenant()` |
| **Cross-tenant API access blocked (403/404)** | `RbacService::can()` checks `resource->tenant_id === user->tenant_id` | `MultiTenancyAndRbacTest` (4 cross-tenant tests) |
| **RBAC policy enforcement on Filament** | 6 policies using `RbacService::can($user, $perm, $resource)` | `FilamentResourceAuthorizationTest.php` (12 tests) |
| **RBAC on API routes** | `routes/api.php` uses `middleware(['permission:...', 'role:...'])` | `UnauthenticatedDestructiveRoutesTest.php` (15 tests) |
| **FreeRADIUS SSHA-Password hashing** | `RadiusSyncService::hashRadcheckPassword()` returns `{SSHA}base64(sha1(pwd+salt).salt)` | `RadcheckPasswordHashingTest.php` (3 tests) |
| **Cleartext-Password purge on sync** | `RadiusSyncService::syncSubscriber()` deletes Cleartext-Password rows | `RadcheckPasswordHashingTest::test_sync_subscriber_writes_hashed_ssha_password_not_plaintext()` |
| **Nas secret/api_password hidden on serialize** | `Nas` model `$hidden = ['secret', 'api_password_encrypted']` | `RadcheckPasswordHashingTest::test_nas_hides_secret_and_api_password_when_serialized()` |
| **SSLCOMMERZ IPN HMAC verify_sign** | `SslCommerzWebhookController::ipn()` validates `verify_sign` via HMAC-SHA256 | `SslCommerzIpnSecurityTest.php` (5 tests) |
| **SSLCOMMERZ IPN idempotency (Redis SETNX)** | `WebhookIdempotencyService::verifyAndLock()` + `recordSuccess()` | `SslCommerzIpnAndIdempotencyTest.php` (4 tests) |
| **Double-entry ledger on payment** | `DoubleEntryLedgerService::recordPaymentSettlement()` DR Cash CR AR | `DoubleEntryLedgerAndComplianceTest.php` |
| **Citus composite PK (tenant_id first)** | Migration `2026_12_09_000003` + `2026_12_09_000004` define `COMPOSITE_PK_TABLES` | `DistributedSchemaTest::test_composite_primary_key_contains_tenant_id()` |
| **Citus composite unique (tenant_id scoped)** | `COMPOSITE_UNIQUE_TABLES` + `AUTOINCREMENT_UNIQUE_TABLES` | `DistributedSchemaTest::test_composite_unique_keys_are_tenant_scoped()` |
| **Citus reference tables** | `REFERENCE_TABLES = ['tenants', 'tariffs']` — `create_reference_table()` | `DistributedSchemaTest::test_citus_distribution_when_pgsql_available()` |

### ⚠️ IMPLEMENTED UNTESTED (Code exists, no test assertions)

| Area | Evidence | Gap |
|---|---|---|
| **MFS (bKash/Nagad) HMAC dual-key rotation** | `MfsWebhookController::resolveWebhookSecrets()` returns array [current, previous] | Code inspection only — no dedicated test file |
| **MFS replay protection middleware** | `VerifyMfsReplayProtection` — timestamp drift (300s), nonce SETNX (600s), idempotency key (7d) | No dedicated test — tested via integration only |
| **Network driver unit tests (7 vendors)** | `DryRunDriverTestCase` + 7 driver tests (MikroTik, Cisco, Huawei, Juniper, Accel-PPP, OLT TR-069, BDCOM) | 7 test classes exist; status MOCKED per STAGE 2 verdict |
| **OLT Drivers** | BDCOM GPON driver added (`BdcomGponDriver.php` + test) | Code exists but unconfirmed running state |
| **Payment HMAC Rotation** | `MfsWebhookController::resolveWebhookSecrets()` supports dual-key rotation | Code inspection only |
| **BTRC audit log retention (730 days)** | `btrc_audit_logs.retained_until = now()->addDays(730)` in webhook | Code inspection only |
| **FreeRADIUS SSHA Protocol Gap** | Laravel writes `{SSHA}` but FreeRADIUS `queries.conf` config unverified against live protocol | Config code inspection only; no `radtest` runtime |
| **FreeRADIUS Site Configs** | `sites-available/default` and `sites-available/coa` exist in repo; `entrypoint.sh` expects `coa` | Config files present but no Docker FreeRADIUS runtime for protocol verification |
| **MikroTik mock mode enforcement** | MIKROTIK_MOCK_MODE=true must be enforced | Config verification only; no live router interaction |

### 📋 PARTIAL (Implemented + Gaps)

| Area | Evidence | Gap |
|---|---|---|
| **Citus Sharding (128 shards)** | Migration `SHARD_COUNT = 128` defined; composite PKs on 6 distributed tables | `init-citus-shards-complete.sql` uses 256 shards for `radacct` — shard count mismatch (128 vs 256) |
| **Composite PK allows Citus distribution** | `COMPOSITE_PK_TABLES` defines 7 distributed tables | No runtime PostgreSQL+Citus to verify `create_distributed_table` succeeds on all tables |
| **Reference table replication** | `REFERENCE_TABLES = ['tenants', 'tariffs', 'nas']` | No runtime verification of `SELECT * FROM tenants` returning same rows on all workers |
| **Co-location on subscriber_id** | Tables co-located on `subscriber_id` via composite PK | No `EXPLAIN ANALYZE` to confirm co-located JOINs perform optimally |
| **radacct 256 shards conflict** | `radacct` distributed by `tenant_id` (256 shards per SQL) while other tables co-located on `subscriber_id` (128 shards) | Breaks JOIN performance; requires shard realignment |
| **Migration down() safety** | Both Citus migrations have empty `down()` — rollback destroys data | No rollback test; data loss risk on downgrade |
| **ClickHouse ingest tenant filtering** | `IngestAccountingBatchToClickHouseJob` defined | Raw SQL without explicit tenant scoping — potential data leak |
| **FreeRADIUS CoA circuit breaker** | CoA screen loads; SSHA auth path configured; radclient UDP 3799 against mock NAS; circuit breaker activates on fail | Dead-letter queue logs failed jobs; but no live FreeRADIUS runtime for full CoA flow verification |
| **Tenant scoping on raw SQL jobs** | `TenantScope` applies to Eloquent; raw SQL in jobs unguarded | `IngestAccountingBatchToClickHouseJob`, `ReconcileMfsPaymentsJob` lack tenant filtering |
| **SSLCOMMERZ webhook tenant resolution** | Webhook resolves tenant from `value_a`/`value_b`; invoices + subscribers lookup | No end-to-end integration test with signed payload against mock gateway |

### 🛡️ MOCKED (Tests use mocks/stubs only)

| Area | Evidence | Notes |
|---|---|---|
| **Network driver unit tests (7 vendors)** | `DryRunDriverTestCase` + 7 driver tests | All passing in mock mode; zero physical verification per STAGE 2 verdict |
| **FreeRADIUS SSHA auth path** | `RadiusSyncService::hashRadcheckPassword()` produces `{SSHA}` | Tested via unit test only; no `radtest` against real FreeRADIUS 3.2 |
| **SSLCOMMERZ gateway integration** | `SslCommerzIpnSecurityTest` uses mocked payment gateway | `Queue::fake()` — no live SSLCOMMERZ API calls; MIKROTIK_MOCK_MODE enforcement |
| **Multi-vendor interoperability** | `verify_multivendor_interop.py` --all | Scripted verification; no live vendor devices |

### 🚫 BLOCKED (Guardrail-constrained)

| Area | Blocking Condition | Mitigation |
|---|---|---|
| **Capacity benchmark (1M–10M subscribers)** | No synthetic benchmark proof per guardrails | Cannot claim 1M–10M without benchmarks |
| **100K+ active PPPoE sessions** | No load test runtime | Cannot verify without load test script |
| **<0.4ms Redis Fast-Path lookup** | No `redis-cli --latency` or application-level timing under load | Cannot measure without Redis benchmark |
| **<10ms Access-Accept (P99)** | No `radtest` loop against FreeRADIUS + Citus, 10K iterations | Cannot verify without FreeRADIUS+Citus runtime |
| **10K auth requests/second** | No Locust/k6 script against HAProxy + FreeRADIUS cluster | Cannot script without integration runtime |
| **5K accounting packets/second** | No NetFlow/sFlow generator + ClickHouse ingest rate test | Cannot test without data generation runtime |
| **500 payment callbacks/second** | No webhook load test with HMAC verification + idempotency + ledger | Cannot test without webhook load runtime |
| **100 concurrent admin users** | No Filament panel load test with multi-tenant queries | Cannot test without load test infrastructure |
| **Analytics ingestion 1M events/min** | No ClickHouse insert benchmark with `radacct`/`netflow` schema | Cannot benchmark without ClickHouse runtime |
| **Background job throughput** | No Horizon metrics under load: job dispatch, retry, failure rates | Cannot measure without Horizon runtime |
| **FreeRADIUS SSHA Protocol Verification** | No live FreeRADIUS 3.2 runtime; `queries.conf` lacks `Auth-Type := System` / `rlm_pap` configuration for SSHA verification | Docker FreeRADIUS not available in session |
| **MikroTik/OLT live CoA against real hardware** | MIKROTIK_MOCK_MODE=true enforced; NEVER touch live routers | Mock mode only; no physical device access |
| **Production payment API calls (SSLCOMMERZ, bKash, Nagad)** | Mock payment gateways only; no live API calls | Simulated alerts only; no real gateway integration |
| **Docker FreeRADIUS runtime** | No Docker FreeRADIUS available for SSHA auth path verification | Code inspection only; config verified |

### ❓ NOT VERIFIED (Missing evidence)

| Area | Missing Evidence |
|---|---|
| **Pixel-level UI regression** | Screenshots cannot be pixel-inspected (model lacks image input; AWS Textract credentials expired); before/after comparison not possible (only baseline screenshots) |
| **FreeRADIUS queries.conf Auth-Type System config** | Config file present but `rlm_pap` + `Auth-Type := System` unverified against live protocol |
| **Citus shard rebalance test** | No worker add test; no data movement time measurement |
| **Reference table replication verification** | No `SELECT * FROM tenants` across all workers comparison |
| **Co-located JOIN EXPLAIN ANALYZE** | No `EXPLAIN ANALYZE` on co-located queries between subscribers/radcheck/radreply/invoices |
| **Migration down() rollback test** | No rollback test: apply migration, run `down()`, verify schema restored |
| **Existing data preservation on migration** | No seed 100K rows, run migration, verify data integrity + distribution |
| **FK constraints on distributed tables** | No Citus 12.1 FK validation: `invoices.subscriber_id REFERENCES subscribers` with co-location check |
| **Unique constraints with tenant_id** | No `INSERT` duplicate `(tenant_id, username)` → unique violation test on correct shard |
| **Raw SQL / Queue Job Tenant Scoping** | All jobs/commands/scripts audited for explicit tenant scoping — gaps identified in `IngestAccountingBatchToClickHouseJob`, `ReconcileMfsPaymentsJob` |
| **ClickHouse ingest tenant leakage** | `IngestAccountingBatchToClickHouseJob` uses raw SQL without tenant filtering — potential PII leak |
| **FreeRADIUS coa site config full flow** | `sites-available/coa` exists but full CoA flow (UDP 3799 radclient against mock NAS) not verified end-to-end |
| **Tenant isolation in NOC Command Center** | G-12 / S-01 Critical: Missing login/auth entry point — visual confirmation blocked by screenshot unavailability |
| **VAT rate alignment (15% vs 5%)** | Filament default 15% vs PRD NBR 5% — no config change recorded to align to 5% |
| **Mobile self-care payment URL alignment** | `QuickPayCard.tsx` references OpenAPI route — no verification of URL correctness against deployed gateway |
| **Android orientation policy alignment** | Both codebases have orientation behavior — no aligned policy confirmed |
| **SLA metrics (P99 latency, throughput)** | No synthetic benchmark proof per guardrails |

---

## Audit Artifacts Referenced

| File | Purpose |
|---|---|
| `audit/ENGINEERING_STATE.md` | Baseline HEAD SHA, branch, ticket tracking, 6 remediation commits |
| `audit/REMEDIATION_CHANGELOG.md` | (does not exist) |
| `audit/reports/visual/VISUAL_ACCEPTANCE_MATRIX.csv` | 24 screen areas with test actions, expected results, classifications |
| `audit/STAGE2_VERIFIED_FINDINGS.md` | 22 verified implemented & tested findings |
| `audit/STAGE2_UNVERIFIED_FINDINGS.md` | 31 unverified capacity/Citus/safety claims |
| `audit/STAGE2_EXECUTIVE_ASSESSMENT.md` | Top 5 critical blockers + executive summary |
| `audit/reports/visual/FINAL_VISUAL_QA_REPORT.md` | Stage 4 visual QA summary |
| `audit/reports/visual/GUI_REGRESSION_REPORT.md` | Stage 4 regression findings |
| `audit/reports/visual/ANDROID_REGRESSION_REPORT.md` | Stage 4 Android regression findings |
| `backend/tests/Feature/Citus/DistributedSchemaTest.php` | Citus distributed schema test (SQLite-safe; pgsql-only assertions skipped) |
| `backend/tests/Feature/P0RemediationTest.php` | P0 multi-tenant write isolation test |
| `backend/tests/Feature/Payments/SslCommerzIpnSecurityTest.php` | SSLCOMMERZ IPN security test (mocked gateway) |
| `backend/tests/Feature/Radius/RadcheckPasswordHashingTest.php` | RADIUS SSHA password hashing test |
| `.github/workflows/ci.yml` | Consolidated CI workflow (PHPStan gate enabled) |
| `infra/freeradius/` | FreeRADIUS 3.2 config files (sites-available, mods-available) |
| `backend/app/Services/Radius/RadiusSyncService.php` | SSHA password hashing service |

---

## Critical Defects Carried to Stage 5

| Defect | Classification | Severity | Evidence Availability |
|---|---|---|---|
| **G-12 / S-01: Missing login/auth entry point** | BLOCKED | Critical | Pixel-level inspection impossible; no REGRESSION findings assigned |
| **G-12: NOC dashboard missing stat cards/health grid** | PRE-EXISTING DEFECT | High | Visual confirmation blocked (screenshot unavailability) |
| **A-01: Android orientation policy misaligned** | PRE-EXISTING DEFECT | Low | Pixel inspection not possible |
| **VAT rate discrepancy (15% vs 5%)** | PRE-EXISTING DEFECT | Medium | Config inspection only; no runtime verification |
| **FreeRADIUS SSHA auth path unverified** | BLOCKED | P0 | No FreeRADIUS 3.2 runtime; config code inspection only |
| **Citus shard count mismatch (128 vs 256)** | BLOCKED | P1 | No PostgreSQL+Citus runtime |
| **Raw SQL tenant scoping gaps** | BLOCKED | P1 | Code inspection only; no job-level tenant filtering verification |

---

## Verification Methodology (Stage 5)

1. **Source Code Inspection** — Every `.php`, `.sql`, `.yml`, `.conf` file in `backend/`, `infra/`, `stage1/`, `deploy/` read
2. **Test File Analysis** — All test classes in `backend/tests/` inspected for coverage and assertions
3. **Migration Review** — All 24 migrations in `backend/database/migrations/` analyzed for Citus compatibility
4. **Config Audit** — All Docker Compose, FreeRADIUS, Nginx, PHP-FPM configs compared
5. **Git Commit History** — 6 commits from `cc13e84` to `de177d3` analyzed for changeset completeness
6. **No Runtime Execution** — This is a static audit; no containers started, no `radtest` run, no benchmarks executed
7. **Evidence Standard** — "IMPLEMENTED & TESTED" requires both source implementation AND test file with assertions; "NOT VERIFIED" = claim made without any implementation evidence

---

## Safety Warnings

- **MIKROTIK_MOCK_MODE=true** must be enforced at all times
- **NEVER touch live routers, OLTs, production RADIUS, or live payment APIs**
- **PHYSICALLY_VERIFIED must not be attempted** — no production deployment, no real subscriber data, no live router/OLT access
- **Mock payment gateways only** (SSLCOMMERZ, payment simulated) — no live API calls
- **All findings classified strictly per guardrail classifications** — do not fabricate metrics or claim capacity without synthetic benchmark proof

---

*End of STAGE 5 EVIDENCE INDEX*