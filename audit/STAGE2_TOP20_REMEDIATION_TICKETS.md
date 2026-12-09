# STAGE 2 — TOP 20 REMEDIATION TICKETS

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Prioritization:** P0 (Critical) → P1 (High) → P2 (Medium) → P3 (Low)

---

## P0 — CRITICAL (Security, Data Integrity, System Reliability)

### TICKET-001: Consolidate CI/CD Workflows & Enable PHPStan Gate
- **Severity:** P0
- **Files:** `.github/workflows/ci.yml`, `.github/workflows/ci-quality-and-test.yml` (DELETE)
- **Root Cause:** Two workflows with identical triggers run in parallel; `ci.yml:74` suppresses PHPStan failures with `|| true`; artifact upload steps detached from jobs (YAML structure error at lines 179-193)
- **Proposed Fix:** 
  1. Delete `ci-quality-and-test.yml`
  2. Merge jobs into single `ci.yml` with sequential stages
  3. Remove `|| true` from PHPStan, add result parsing step
  4. Move artifact uploads inside respective jobs
  5. Use `${{ secrets.SECRET_NAME }}` syntax for all secrets
- **Dependencies:** None
- **Data Loss Risk:** None
- **Security Impact:** Type errors, unsafe code merges undetected
- **Regression Tests:** `yamllint`, local PHPStan run, artifact upload verification
- **Acceptance Criteria:** Single workflow, PHPStan failures block merge, artifacts uploaded, secrets interpolated correctly
- **Verification:** `cd backend && vendor/bin/phpstan analyse` fails on intentional error
- **Complexity:** Medium (2-3 days)

### TICKET-002: FreeRADIUS SSHA Authentication Path Implementation
- **Severity:** P0
- **Files:** `infra/freeradius/` (add `sites-available/default`, `sites-available/coa`, `mods-available/pap`); `infra/freeradius/entrypoint.sh` (enable pap + default site)
- **Root Cause:** Laravel writes `{SSHA}` to `radcheck` but FreeRADIUS lacks `rlm_pap` + `Auth-Type := System` to verify; no `default` or `coa` site configs exist
- **Proposed Fix:**
  1. Create `infra/freeradius/sites-available/default` with `Auth-Type System { pap }`
  2. Create `infra/freeradius/sites-available/coa` for RFC 5176 CoA/PoD
  3. Create `infra/freeradius/mods-available/pap` with `auto_escape = yes`
  4. Update `entrypoint.sh` to symlink `default`, `coa`, and `pap`
  5. Add `radtest` integration test to CI (or document manual verification)
- **Dependencies:** TICKET-005 (nas table reference)
- **Data Loss Risk:** None
- **Security Impact:** Complete authentication failure — all users Access-Reject
- **Regression Tests:** `radtest` against container with SSHA credentials
- **Acceptance Criteria:** `radtest user pass 127.0.0.1:1812 0 secret` → Access-Accept for SSHA-Password
- **Verification:** Manual `radtest` + `radclient` CoA test
- **Complexity:** High (3-5 days including test integration)

### TICKET-003: Citus radacct Co-location & Shard Count Alignment
- **Severity:** P0
- **Files:** `backend/database/migrations/2026_12_09_000003_add_citus_extension_and_distributed_tables.php`, `infra/init-citus-shards-complete.sql`
- **Root Cause:** Migration distributes all tables at 128 shards; SQL init creates `radacct` at 256 shards on `tenant_id`; `radacct` distributed by `tenant_id` while other tables co-located on `subscriber_id` — breaks JOIN performance
- **Proposed Fix:**
  1. Change migration `DISTRIBUTED_TABLES['radacct'] = 'subscriber_id'` with `colocate_with := 'subscribers'`
  2. Set `SHARD_COUNT = 128` for radacct (single source of truth)
  3. Remove 256-shard radacct from `infra/init-citus-shards-complete.sql`
  4. Add composite unique `(tenant_id, AcctUniqueId)` to radacct
- **Dependencies:** TICKET-004 (radcheck/radreply PK fix)
- **Data Loss Risk:** Medium — requires migration re-run on clean DB
- **Security Impact:** None directly, but query performance 10-100x degradation
- **Regression Tests:** `DistributedSchemaTest` + `EXPLAIN ANALYZE` JOIN verification
- **Acceptance Criteria:** `radacct` co-located with `subscribers`, 128 shards, local JOINs
- **Verification:** Citus `pg_dist_partition` query + `EXPLAIN ANALYZE`
- **Complexity:** High (3-4 days)

### TICKET-004: radcheck/radreply Composite PK Includes Distribution Column
- **Severity:** P0
- **Files:** `backend/database/migrations/2026_12_09_000004_composite_tenant_primary_keys.php`, `backend/database/migrations/2026_12_09_000003_add_citus_extension_and_distributed_tables.php`
- **Root Cause:** `radcheck`/`radreply` distributed by `subscriber_id` (co-located) but composite PK is `(tenant_id, id)` — Citus 12.1 requires distribution column in PK
- **Proposed Fix:**
  1. Change `COMPOSITE_PK_TABLES['radcheck'] = ['tenant_id', 'subscriber_id', 'id']`
  2. Change `COMPOSITE_PK_TABLES['radreply'] = ['tenant_id', 'subscriber_id', 'id']`
  3. Ensure `subscriber_id` NOT NULL on both tables
  4. Update `AUTOINCREMENT_UNIQUE_TABLES` accordingly
- **Dependencies:** None (but blocks TICKET-003)
- **Data Loss Risk:** Medium — PK change on populated tables
- **Security Impact:** Migration fails at `create_distributed_table`
- **Regression Tests:** `DistributedSchemaTest::test_composite_primary_key_contains_tenant_id()`
- **Acceptance Criteria:** `create_distributed_table` succeeds for radcheck/radreply
- **Verification:** Run migration against Citus 12.1
- **Complexity:** Medium (2 days)

### TICKET-005: nas Table as Reference Table (Not Distributed)
- **Severity:** P0
- **Files:** `backend/database/migrations/2026_12_09_000003_add_citus_extension_and_distributed_tables.php`
- **Root Cause:** Migration distributes `nas` by `tenant_id` but FreeRADIUS `read_clients = yes` needs all NAS entries replicated; SQL init correctly uses `create_reference_table('nas')`
- **Proposed Fix:**
  1. Remove `nas` from `DISTRIBUTED_TABLES`
  2. Add `nas` to `REFERENCE_TABLES`
  3. Remove `nas` from `COMPOSITE_PK_TABLES` (reference tables use simple PK)
  4. Ensure `nas.nasname` unique globally
- **Dependencies:** None
- **Data Loss Risk:** Low
- **Security Impact:** FreeRADIUS dynamic client loading broken
- **Regression Tests:** FreeRADIUS startup + `radtest` with NAS from DB
- **Acceptance Criteria:** FreeRADIUS loads all NAS clients from `nas` table
- **Verification:** FreeRADIUS log shows "Reading clients from SQL"
- **Complexity:** Low (1 day)

### TICKET-006: SSLCOMMERZ Webhook Hardcoded Tenant ID
- **Severity:** P0
- **Files:** `backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php:90`
- **Root Cause:** `$tenantId = 1` hardcoded — all payments attributed to Tenant 1
- **Proposed Fix:**
  1. Resolve tenant from invoice: `$invoice = Invoice::where('invoice_id', $invoiceId)->firstOrFail(); $tenantId = $invoice->tenant_id;`
  2. Or from subscriber: `$subscriber = Subscriber::where('subscriber_id', $subscriberId)->firstOrFail(); $tenantId = $subscriber->tenant_id;`
  3. Add validation: invoice/subscriber must exist and match
- **Dependencies:** None
- **Data Loss Risk:** High — payment misattribution
- **Security Impact:** Cross-tenant payment fraud
- **Regression Tests:** `SslCommerzIpnAndIdempotencyTest` with multi-tenant fixtures
- **Acceptance Criteria:** Payment recorded under correct tenant
- **Verification:** Multi-tenant webhook test
- **Complexity:** Low (0.5 day)

### TICKET-007: Queue Jobs & Scheduled Commands Tenant Context Propagation
- **Severity:** P0
- **Files:** All Jobs in `backend/app/Jobs/`, Commands in `backend/app/Console/Commands/`, `backend/app/Console/Kernel.php`
- **Root Cause:** `TenantScope` only applies to Eloquent; jobs/commands use raw SQL or lose context
- **Proposed Fix:**
  1. Create `InteractsWithTenant` trait for jobs: accepts `tenantId` in constructor, binds in `handle()`
  2. Update all Jobs to use trait and pass `tenantId` from dispatcher
  3. Update scheduled commands to iterate tenants or accept `--tenant` option
  4. Fix `SslCommerzWebhookController` dispatch: `RestoreSubscriberOnPaymentJob::dispatch(..., $tenantId)`
- **Dependencies:** TICKET-006 (webhook tenant resolution)
- **Data Loss Risk:** Medium — cross-tenant data processing
- **Security Impact:** Multi-tenant isolation bypass in background
- **Regression Tests:** Job tenant isolation test (see Tenant Security Report)
- **Acceptance Criteria:** All jobs/commands respect tenant boundary
- **Verification:** Integration test with multi-tenant fixtures
- **Complexity:** High (5-7 days)

---

## P1 — HIGH (Core Functionality & Architecture)

### TICKET-008: Migration Rollback Implementation (down() methods)
- **Severity:** P1
- **Files:** `2026_12_09_000003_add_citus_extension_and_distributed_tables.php`, `2026_12_09_000004_composite_tenant_primary_keys.php`
- **Root Cause:** Both Citus migrations have empty `down()` — no rollback possible
- **Proposed Fix:** Implement safe `down()` with `undistribute_table()` in reverse order, `drop_reference_table()`, PK reversion documented
- **Dependencies:** TICKET-003, TICKET-004 (must work first)
- **Data Loss Risk:** High — failed deployment unrecoverable via Laravel
- **Security Impact:** Operational — cannot rollback bad migration
- **Regression Tests:** `php artisan migrate:rollback` on test DB
- **Acceptance Criteria:** Rollback restores pre-migration schema
- **Verification:** Apply migration, rollback, verify schema
- **Complexity:** Medium (2 days)

### TICKET-009: Infrastructure Authority — Single Authoritative docker-compose
- **Severity:** P1
- **Files:** `docker-compose.yml`, `infra/docker-compose.yml`, `stage1/docker-compose.yml`
- **Root Cause:** Three docker-compose files with conflicting configs; CI uses stage1, deployment scripts reference infra, no documented production authority
- **Proposed Fix:**
  1. Designate `infra/docker-compose.yml` as production (Citus, Redis cluster, single FreeRADIUS)
  2. Rename `stage1/docker-compose.yml` → `stage1/docker-compose.dev.yml` (dev only)
  3. Archive root `docker-compose.yml` → `docker-compose.legacy.yml`
  4. Update CI to use authoritative config for E2E tests
  5. Document environment purpose in each file header
- **Dependencies:** TICKET-002 (FreeRADIUS config), TICKET-003 (Citus config)
- **Data Loss Risk:** None
- **Security Impact:** Deployment confusion, wrong config in prod
- **Regression Tests:** `docker compose -f infra/docker-compose.yml config --quiet`
- **Acceptance Criteria:** Single production config, CI validates it, docs clear
- **Verification:** Deploy staging with authoritative config
- **Complexity:** Medium (2-3 days)

### TICKET-010: Raw SQL Tenant Scoping Audit & Fix
- **Severity:** P1
- **Files:** All files identified in Tenant Security Report (12+ files)
- **Root Cause:** `DB::table()` and raw SQL bypass `TenantScope`
- **Proposed Fix:**
  1. Audit all `DB::table()`, `DB::select()`, `DB::statement()` calls
  2. Add `->where('tenant_id', $tenantId)` where tenant context available
  3. Convert to Eloquent where possible
  4. For jobs: use `InteractsWithTenant` trait (TICKET-007)
- **Dependencies:** TICKET-007 (job context)
- **Data Loss Risk:** Medium — cross-tenant data leaks
- **Security Impact:** Data isolation bypass
- **Regression Tests:** Raw SQL tenant isolation tests
- **Acceptance Criteria:** No raw SQL without tenant filter in tenant-scoped contexts
- **Verification:** Static analysis + integration tests
- **Complexity:** High (5-7 days)

### TICKET-011: Redis Fast-Path Cache Key Tenant Prefix
- **Severity:** P1
- **Files:** `backend/app/Services/Radius/RadiusSyncService.php:173`
- **Root Cause:** Cache key `radius:auth:{username}` — username not globally unique
- **Proposed Fix:** Change to `radius:auth:{tenant_id}:{username}` or use `subscriber_id` (globally unique UUID)
- **Dependencies:** TICKET-007 (job context for cache refresh)
- **Data Loss Risk:** Low
- **Security Impact:** Cross-tenant credential leakage in cache
- **Regression Tests:** Cache collision test (see Tenant Security Report)
- **Acceptance Criteria:** Two tenants with same username have separate cache entries
- **Verification:** Multi-tenant cache test
- **Complexity:** Low (0.5 day)

### TICKET-012: FreeRADIUS Username Global Uniqueness OR Realm-Based Resolution
- **Severity:** P1
- **Files:** `backend/database/migrations/` (subscribers unique constraint), `infra/freeradius/queries.conf`
- **Root Cause:** FreeRADIUS authenticates by `User-Name` only; subquery `SELECT tenant_id FROM subscribers WHERE username = ...` returns non-deterministic result for duplicate usernames across tenants
- **Proposed Fix (Option A):** Add global unique index on `subscribers.username` (breaking change for multi-tenant)
- **Proposed Fix (Option B):** Require realm `user@tenant` — parse in FreeRADIUS, include in query
- **Proposed Fix (Option C):** NAS IP → tenant mapping via `nas.tenant_id` (add column)
- **Recommended:** Option C — add `tenant_id` to `nas` table, join in queries
- **Dependencies:** TICKET-005 (nas reference table)
- **Data Loss Risk:** Medium (schema change)
- **Security Impact:** Cross-tenant authentication
- **Regression Tests:** Multi-tenant `radtest` with same username
- **Acceptance Criteria:** Tenant A `user1` ≠ Tenant B `user1` authentication
- **Verification:** FreeRADIUS auth test with duplicate usernames
- **Complexity:** High (3-4 days)

### TICKET-013: Citus Integration Test in CI
- **Severity:** P1
- **Files:** `.github/workflows/ci.yml` (new job), `backend/tests/Feature/Citus/DistributedSchemaTest.php`
- **Root Cause:** CI never provisions Citus; `DistributedSchemaTest` skips on SQLite
- **Proposed Fix:**
  1. Add `citus_master`, `citus_worker_1`, `citus_worker_2` services to `unit-and-feature-tests` job
  2. Run migrations `000003`, `000004` against Citus
  3. Run `DistributedSchemaTest` (will not skip)
  4. Verify distribution, co-location, shard counts
- **Dependencies:** TICKET-001 (CI consolidation), TICKET-003/004 (migration fixes)
- **Data Loss Risk:** None
- **Security Impact:** Deploy-time Citus failures undetected
- **Regression Tests:** CI job passes
- **Acceptance Criteria:** `DistributedSchemaTest` runs against real Citus in CI
- **Verification:** CI pipeline green
- **Complexity:** Medium (2 days)

### TICKET-014: Duplicate Migration Timestamp Resolution
- **Severity:** P1
- **Files:** `backend/database/migrations/2026_11_30_080000_add_missing_subscriber_and_nas_columns.php`, `backend/database/migrations/2026_11_30_080000_create_all_missing_carrier_tables.php`
- **Root Cause:** Two migrations with identical timestamp `2026_11_30_080000` — non-deterministic order
- **Proposed Fix:** Rename second to `2026_11_30_080001_create_all_missing_carrier_tables.php`
- **Dependencies:** None
- **Data Loss Risk:** Low
- **Security Impact:** Migration order uncertainty
- **Regression Tests:** `php artisan migrate:fresh` on clean DB
- **Acceptance Criteria:** Migrations run in deterministic order
- **Verification:** Fresh migration run
- **Complexity:** Trivial (0.1 day)

---

## P2 — MEDIUM (Scalability & Operational Improvements)

### TICKET-015: ClickHouse Tenant Isolation & Ingest Filtering
- **Severity:** P2
- **Files:** `backend/app/Jobs/IngestAccountingBatchToClickHouseJob.php`, `backend/app/Http/Controllers/Api/V1/IpdrController.php`, `infra/clickhouse/init-db.sql`
- **Root Cause:** ClickHouse ingest job reads all `radacct` without tenant filter; ClickHouse queries lack tenant scoping
- **Proposed Fix:**
  1. Add `tenant_id` to ClickHouse tables
  2. Filter ingest job by tenant (iterate tenants or use context)
  3. Add tenant filter to `IpdrController::search()`
- **Dependencies:** TICKET-007 (job context), TICKET-010 (raw SQL audit)
- **Data Loss Risk:** Low
- **Security Impact:** Cross-tenant analytics data leak
- **Regression Tests:** ClickHouse multi-tenant query test
- **Acceptance Criteria:** ClickHouse queries return only tenant's data
- **Verification:** Multi-tenant ClickHouse test
- **Complexity:** Medium (3 days)

### TICKET-016: API Token Rotation & Expiry
- **Severity:** P2
- **Files:** `backend/app/Models/User.php`, `backend/app/Http/Middleware/AuthenticateApiToken.php`, new migration
- **Root Cause:** API tokens never expire or rotate; `api_token` column stores hash but no `expires_at`
- **Proposed Fix:**
  1. Add `api_token_expires_at` to users table
  2. Add `api_token_rotated_at` for rotation tracking
  3. Middleware checks expiry, rejects expired tokens
  4. Add `RotateApiTokensCommand` for scheduled rotation
- **Dependencies:** None
- **Data Loss Risk:** Low
- **Security Impact:** Long-lived token compromise
- **Regression Tests:** Token expiry test
- **Acceptance Criteria:** Expired tokens rejected, rotation command works
- **Verification:** Unit + feature tests
- **Complexity:** Medium (2 days)

### TICKET-017: Payment Webhook Idempotency Concurrent Test
- **Severity:** P2
- **Files:** `backend/tests/Feature/Payments/SslCommerzIpnAndIdempotencyTest.php`, `backend/app/Services/Payments/WebhookIdempotencyService.php`
- **Root Cause:** Idempotency tested sequentially; concurrent duplicate IPNs not tested
- **Proposed Fix:**
  1. Add concurrent test: spawn multiple requests with same `tran_id`
  2. Verify only one succeeds (Redis SETNX atomic)
  3. Test Redis failure fallback to DB uniqueness
- **Dependencies:** None
- **Data Loss Risk:** Medium — duplicate payment processing
- **Security Impact:** Financial integrity
- **Regression Tests:** Concurrent idempotency test
- **Acceptance Criteria:** 10 concurrent duplicates → exactly 1 processed
- **Verification:** Stress test script
- **Complexity:** Low (1 day)

### TICKET-018: Observability — Alert Rules & Distributed Tracing
- **Severity:** P2
- **Files:** `infra/monitoring/prometheus.yml`, `infra/monitoring/isp_sla_alerts.yml`, `infra/monitoring/grafana/dashboards/`
- **Root Cause:** Monitoring configs exist but no alert validation in CI; no distributed tracing
- **Proposed Fix:**
  1. Add `promtool check rules` to CI
  2. Add alert firing test (Alertmanager test receiver)
  3. Evaluate OpenTelemetry/ADOT for Laravel + FreeRADIUS tracing
- **Dependencies:** None
- **Data Loss Risk:** None
- **Security Impact:** Operational blindness
- **Regression Tests:** Prometheus config validation in CI
- **Acceptance Criteria:** Alert rules valid, dashboards load, tracing POC
- **Verification:** CI check + manual dashboard review
- **Complexity:** Medium (3 days)

---

## P3 — LOW (Enhancements & Optimization)

### TICKET-019: Documentation Synchronization
- **Severity:** P3
- **Files:** `README.md`, `DEPLOY_QUICKSTART.md`, `backend/README.md`, `docs/architecture/`
- **Root Cause:** Documentation references old architecture (no Citus, no SSHA, no 2FA, no multi-tenant policies)
- **Proposed Fix:** Update all docs to reflect current architecture; add Citus deployment guide, FreeRADIUS SSHA config guide, multi-tenant developer guide
- **Dependencies:** TICKET-009 (infra authority)
- **Data Loss Risk:** None
- **Security Impact:** Onboarding errors
- **Regression Tests:** Documentation review checklist
- **Acceptance Criteria:** Docs match implementation
- **Verification:** Manual review
- **Complexity:** Low (2 days)

### TICKET-020: Orphaned Prototype Cleanup
- **Severity:** P3
- **Files:** `stage2/`, `stage3/`, `stage4/`, `stage5/`, `app/` (root), `src/`, `ai_agent/`
- **Root Cause:** Prototype directories from incremental development remain in repo
- **Proposed Fix:** 
  1. Archive to `archive/prototypes/` with README explaining history
  2. Or delete if truly obsolete
  3. Clarify `mobile/` (React Native) vs `app/` (Kotlin) — keep both documented
- **Dependencies:** None
- **Data Loss Risk:** None
- **Security Impact:** Repo confusion, attack surface
- **Regression Tests:** None
- **Acceptance Criteria:** Clean repo root, only active projects
- **Verification:** `ls -la` clean
- **Complexity:** Low (1 day)

---

## Implementation Sequence (Critical Path)

```
WEEK 1 (P0 Blockers):
├── Day 1-2: TICKET-001 (CI/CD Consolidation) 
├── Day 2-3: TICKET-004 (radcheck/radreply PK) → enables TICKET-003
├── Day 3-5: TICKET-003 (radacct co-location + shard alignment)
├── Day 3-4: TICKET-005 (nas reference table)
├── Day 4-5: TICKET-002 (FreeRADIUS SSHA auth + sites) → depends on 005
├── Day 4: TICKET-006 (SSLCOMMERZ hardcoded tenant)
└── Day 5-7: TICKET-007 (Job/Command tenant context) → enables 010, 011

WEEK 2 (P1 Architecture):
├── Day 1-2: TICKET-008 (Migration rollback)
├── Day 1-3: TICKET-009 (Infra authority)
├── Day 2-5: TICKET-010 (Raw SQL audit) → parallel with 009
├── Day 3: TICKET-011 (Redis cache key)
├── Day 3-5: TICKET-012 (FreeRADIUS username uniqueness)
├── Day 4-5: TICKET-013 (Citus CI integration) → after 001, 003
└── Day 5: TICKET-014 (Duplicate timestamp)

WEEK 3 (P2/P3):
├── TICKET-015 (ClickHouse tenant isolation)
├── TICKET-016 (API token rotation)
├── TICKET-017 (Concurrent idempotency test)
├── TICKET-018 (Observability alerts)
├── TICKET-019 (Documentation sync)
└── TICKET-020 (Prototype cleanup)
```

---

## Approval Requirements

| Ticket | Requires Human Approval | Reason |
|--------|------------------------|--------|
| TICKET-002 | YES | FreeRADIUS protocol change — affects all authentication |
| TICKET-003 | YES | Citus schema change — data migration required |
| TICKET-007 | YES | Cross-cutting job/command change — wide impact |
| TICKET-009 | YES | Deployment config authority — production impact |
| TICKET-012 | YES | Multi-tenant auth model change — breaking for existing tenants |
| TICKET-016 | YES | Token expiry — affects all API consumers |

**All other tickets:** Can proceed with code review only (no production deployment until P0/P1 complete).