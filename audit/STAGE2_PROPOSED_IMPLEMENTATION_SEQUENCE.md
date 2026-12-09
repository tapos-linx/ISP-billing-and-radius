# STAGE 2 — PROPOSED IMPLEMENTATION SEQUENCE

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Strategy:** Critical path first (P0 blockers), then architecture hardening (P1), then operational improvements (P2/P3). Each phase gates the next.

---

## PHASE 0: PRE-WORK (Day 0) — Environment & Baseline

### 0.1 Freeze Feature Development
- **Action:** No new feature merges to `main` until P0 complete
- **Branch Strategy:** Create `fix/phase0-p0-blockers` from `main`
- **CI Gate:** Require all P0 tickets pass before merge

### 0.2 Provision Verification Environment
- **Action:** Spin up `infra/docker-compose.yml` stack locally/CI
- **Components:** Citus master + 2 workers, Redis cluster, FreeRADIUS, ClickHouse
- **Validation:** `docker compose -f infra/docker-compose.yml config --quiet` passes

### 0.3 Baseline Test Suite
- **Action:** Run full test suite on current HEAD
- **Command:** `cd backend && vendor/bin/phpunit --testdox`
- **Record:** Pass/fail count, skipped tests, duration

---

## PHASE 1: P0 CRITICAL BLOCKERS (Days 1-7) — **Must Complete Before Any Deploy**

### Sprint 1.1: CI/CD Foundation (Days 1-2) — TICKET-001
**Owner:** DevOps/Platform
**Dependencies:** None
**Tasks:**
1. Delete `.github/workflows/ci-quality-and-test.yml`
2. Consolidate all jobs into `.github/workflows/ci.yml`:
   - `secret-scan` (independent)
   - `lint-and-static-analysis` (independent)
   - `a2ui-copilot-test` (independent)
   - `unit-and-feature-tests` (needs: lint, a2ui)
   - `container-vulnerability-scan` (independent)
   - `e2e-integration-test` (needs: unit-and-feature-tests, manual dispatch)
3. Fix PHPStan: remove `|| true`, add JSON parsing + fail step
4. Move artifact uploads inside `lint-and-static-analysis` and `unit-and-feature-tests` jobs
5. Fix secret interpolation: `${{ secrets.DB_PASSWORD }}` etc.
6. Fix cleanup: remove `-v` flag from `docker compose down`
7. Validate: `yamllint .github/workflows/ci.yml`, push test PR

**Exit Criteria:** 
- Single workflow runs green on test PR
- PHPStan intentional error fails build
- Artifacts uploaded (coverage.xml, phpstan-report.json)

---

### Sprint 1.2: Citus Schema Fixes (Days 2-5) — TICKETS-003, 004, 005
**Owner:** Backend/Database
**Dependencies:** Sprint 1.1 (CI fixed for migration testing)
**Tasks:**

#### Day 2-3: TICKET-004 (radcheck/radreply PK)
1. Edit `2026_12_09_000004_composite_tenant_primary_keys.php`:
   ```php
   'radcheck' => ['tenant_id', 'subscriber_id', 'id'],
   'radreply' => ['tenant_id', 'subscriber_id', 'id'],
   ```
2. Update `AUTOINCREMENT_UNIQUE_TABLES` for both tables
3. Ensure `subscriber_id` column exists and NOT NULL (migration 000003 line 62-68 handles this)
4. Test: `php artisan migrate:fresh --seed` on SQLite (PK logic only)

#### Day 3-4: TICKET-005 (nas reference table)
1. Edit `2026_12_09_000003_add_citus_extension_and_distributed_tables.php`:
   - Remove `'nas' => 'tenant_id'` from `DISTRIBUTED_TABLES`
   - Add `'nas'` to `REFERENCE_TABLES`
   - Remove `nas` from `COMPOSITE_PK_TABLES`
   - Add simple PK handling for reference tables in `ensureCompositeConstraints()`
2. Update `infra/init-citus-shards-complete.sql` — ensure `create_reference_table('nas')` only

#### Day 4-5: TICKET-003 (radacct co-location + shard alignment)
1. Edit migration 000003:
   ```php
   'radacct' => 'subscriber_id',  // was 'tenant_id'
   ```
2. Add to distribution call (line 116-118):
   ```sql
   SELECT create_distributed_table('radacct', 'subscriber_id', 
       colocate_with := 'subscribers', shard_count => 128)
   ```
3. Add composite unique `(tenant_id, AcctUniqueId)` to `radacct` in migration 000004
4. Edit `infra/init-citus-shards-complete.sql`: remove 256-shard radacct, align to 128 shards on `subscriber_id`
5. Test: Deploy Citus stack, run migration, verify `pg_dist_partition`

**Exit Criteria:**
- All 3 migrations apply cleanly on fresh Citus
- `DistributedSchemaTest` passes (when run against Citus)
- `radcheck`/`radreply` PK includes `subscriber_id`
- `radacct` co-located with `subscribers` (same colocationid)
- `nas` is reference table (no shards)

---

### Sprint 1.3: FreeRADIUS Protocol Implementation (Days 3-6) — TICKET-002
**Owner:** Backend/Network
**Dependencies:** Sprint 1.2 (nas reference table), Sprint 1.1 (CI for testing)
**Tasks:**

#### Day 3-4: Create Missing Site Configs
1. Create `infra/freeradius/sites-available/default`:
   - Auth/acct listeners on 1812/1813
   - `authorize` → `sql` → `if (control:Auth-Type == System) { pap }`
   - `authenticate` → `Auth-Type System { pap }`
   - Accounting → `sql`
2. Create `infra/freeradius/sites-available/coa`:
   - Listener on 3799
   - `authorize` → NAS client validation
   - `post-auth` → `sql` logging
3. Create `infra/freeradius/mods-available/pap`:
   ```conf
   pap { auto_escape = yes; normalise = yes; }
   ```

#### Day 4-5: Update Entrypoint
1. Edit `infra/freeradius/entrypoint.sh`:
   - Add `ln -sf .../sites-available/default .../sites-enabled/default`
   - Add `ln -sf .../mods-available/pap .../mods-enabled/pap`
   - Keep existing `coa` symlink

#### Day 5-6: Test Integration
1. Start `infra/docker-compose.yml` stack
2. Insert test subscriber with `{SSHA}` password via Laravel seeder
3. Run `radtest` verification:
   ```bash
   radtest testuser 'correct_password' 127.0.0.1:1812 0 testing123
   # EXPECT: Access-Accept
   radtest testuser 'wrong_password' 127.0.0.1:1812 0 testing123
   # EXPECT: Access-Reject
   ```
4. Test CoA: `radclient` disconnect
5. Document manual verification steps for CI (until nested virt available)

**Exit Criteria:**
- FreeRADIUS starts without errors
- `radtest` with SSHA-Password → Access-Accept
- `radtest` with wrong password → Access-Reject
- CoA disconnect packet accepted

---

### Sprint 1.4: Payment & Cache Fixes (Days 4-5) — TICKETS-006, 011
**Owner:** Backend/Payments
**Dependencies:** Sprint 1.1 (CI)
**Tasks:**

#### TICKET-006 (SSLCOMMERZ hardcoded tenant) — Day 4
1. Edit `SslCommerzWebhookController.php:90`:
   ```php
   $invoice = Invoice::where('invoice_id', $invoiceId)->firstOrFail();
   $tenantId = $invoice->tenant_id;
   // Validate subscriber matches invoice
   ```
2. Add test: `SslCommerzIpnAndIdempotencyTest` with multi-tenant fixtures

#### TICKET-011 (Redis cache key) — Day 4-5
1. Edit `RadiusSyncService::refreshFastPathCache()` line 173:
   ```php
   $key = "radius:auth:{$tenantId}:{$username}";  // Need tenantId param
   ```
2. Update `syncSubscriber()` to pass `tenantId` to `refreshFastPathCache()`
3. Subscriber model has `tenant_id` — extract from model

**Exit Criteria:**
- SSLCOMMERZ webhook records payment under correct tenant
- Redis cache keys include tenant prefix
- Multi-tenant cache collision test passes

---

### Sprint 1.5: Job/Command Tenant Context (Days 5-7) — TICKET-007
**Owner:** Backend/Platform
**Dependencies:** Sprint 1.4 (tenant resolution pattern)
**Tasks:**

#### Day 5-6: Create InteractsWithTenant Trait
1. New file: `backend/app/Traits/InteractsWithTenant.php`
   ```php
   trait InteractsWithTenant {
       protected int $tenantId;
       public function __construct(int $tenantId) { $this->tenantId = $tenantId; }
       protected function bindTenantContext(): void {
           $ctx = app(TenantContext::class);
           $ctx->setTenantId($this->tenantId);
           $ctx->setSuperAdmin(false);
       }
   }
   ```

#### Day 6-7: Apply to All Jobs
1. Jobs to update: `RestoreSubscriberOnPaymentJob`, `DispatchCoaDisconnectJob`, `ExpireOverdueSubscribersJob`, `IngestAccountingBatchToClickHouseJob`, `ReconcileMfsPaymentsJob`, `SendTransactionalNotificationJob`, `ForceDisconnectSessionJob`, `SyncNasRouterStateJob`, `PollNetworkDevicesJob`
2. Each job: use trait, accept `tenantId` in constructor, call `bindTenantContext()` in `handle()`
3. Update dispatchers: pass `app(TenantContext::class)->getTenantId()`

#### Day 7: Scheduled Commands
1. Update `Kernel.php` schedule:
   - Option A: Iterate tenants in command `handle()` 
   - Option B: Add `--tenant` option, schedule per-tenant
2. Commands: `MaintainRadacctPartitionsCommand`, `PruneRadacctPartitions`, `ProbeAaaLatencyCommand`, `ReportBtrcComplianceCommand`, `ReportVatMushakCommand`, `RotateMfsWebhookSecrets`

**Exit Criteria:**
- All jobs accept and bind tenant context
- Scheduled commands run per-tenant or iterate tenants
- Job tenant isolation test passes

---

## PHASE 2: P1 ARCHITECTURE HARDENING (Days 8-14)

### Sprint 2.1: Migration Safety (Days 8-9) — TICKET-008
**Owner:** Backend/Database
**Tasks:**
1. Implement `down()` for migration 000003:
   - Reverse undistribute tables (handle FK failures gracefully)
   - Drop reference tables
   - Document manual steps for PK reversion
2. Implement `down()` for migration 000004:
   - Revert composite PKs to original (requires original schema knowledge)
   - Drop composite unique indexes
3. Test: `php artisan migrate`, `php artisan migrate:rollback`, `php artisan migrate` on test DB

### Sprint 2.2: Infrastructure Authority (Days 8-10) — TICKET-009
**Owner:** DevOps/Platform
**Tasks:**
1. Rename `stage1/docker-compose.yml` → `stage1/docker-compose.dev.yml`
2. Archive root `docker-compose.yml` → `docker-compose.legacy.yml`
3. Update CI `ci.yml` to use `infra/docker-compose.yml` for E2E
4. Update deployment scripts (`infra/scripts/`) to reference authoritative config
5. Add header comment to each compose file stating purpose
6. Validate: `docker compose -f infra/docker-compose.yml up -d` works end-to-end

### Sprint 2.3: Raw SQL Audit (Days 9-13) — TICKET-010
**Owner:** Backend/All Teams
**Tasks:**
1. Automated scan: `grep -r "DB::table\|DB::select\|DB::statement" backend/app --include="*.php"`
2. Categorize each: tenant-scoped context available? raw SQL needed?
3. Fix pattern: Add `->where('tenant_id', $tenantId)` or convert to Eloquent
4. Priority files (from Tenant Security Report):
   - `IngestAccountingBatchToClickHouseJob`
   - `ReconcileMfsPaymentsJob`
   - `RestoreSubscriberOnPaymentJob`
   - `DispatchCoaDisconnectJob`
   - `SyncNasRouterStateJob`
   - `PollNetworkDevicesJob`
   - `MaintainRadacctPartitionsCommand`
   - `PruneRadacctPartitions`
   - `ProbeAaaLatencyCommand`
   - `ReportBtrcComplianceCommand`
   - `ReportVatMushakCommand`
   - `MfsWebhookController`
   - `WebhookIdempotencyService`

### Sprint 2.4: FreeRADIUS Multi-Tenant Auth (Days 10-13) — TICKET-012
**Owner:** Backend/Network
**Tasks:**
1. Add `tenant_id` to `nas` table (migration)
2. Update `queries.conf` NAS query to include `tenant_id` join
3. Update FreeRADIUS authorize queries to join `nas` for tenant resolution
4. Test: Two tenants, same username, different NAS → correct auth

### Sprint 2.5: Citus CI Integration (Days 12-13) — TICKET-013
**Owner:** DevOps/Platform
**Tasks:**
1. Add Citus services to `unit-and-feature-tests` job in `ci.yml`
2. Run migrations 000003, 000004 against Citus
3. Run `DistributedSchemaTest` (will not skip)
4. Verify distribution, co-location, shard counts in CI logs

### Sprint 2.6: Duplicate Timestamp (Day 13) — TICKET-014
**Owner:** Backend/Database
**Tasks:**
1. Rename `2026_11_30_080000_create_all_missing_carrier_tables.php` → `2026_11_30_080001_create_all_missing_carrier_tables.php`
2. Test: `php artisan migrate:fresh`

---

## PHASE 3: P2 OPERATIONAL IMPROVEMENTS (Days 15-21)

### Sprint 3.1: ClickHouse Tenant Isolation (Days 15-17) — TICKET-015
**Owner:** Backend/Analytics
**Tasks:**
1. Add `tenant_id` to ClickHouse tables (`init-db.sql`)
2. Update `IngestAccountingBatchToClickHouseJob` to filter by tenant
3. Update `IpdrController::search()` tenant filter
4. Test: Multi-tenant ClickHouse queries

### Sprint 3.2: API Token Rotation (Days 15-16) — TICKET-016
**Owner:** Backend/Auth
**Tasks:**
1. Migration: add `api_token_expires_at`, `api_token_rotated_at` to users
2. Middleware: check expiry, reject expired
3. Command: `RotateApiTokensCommand` for scheduled rotation
4. Test: Token expiry + rotation

### Sprint 3.3: Concurrent Idempotency Test (Day 17) — TICKET-017
**Owner:** Backend/Payments
**Tasks:**
1. Add test: 10 concurrent requests same `tran_id`
2. Verify exactly 1 processed (Redis SETNX)
3. Test Redis failure fallback

### Sprint 3.4: Observability (Days 18-19) — TICKET-018
**Owner:** DevOps/Platform
**Tasks:**
1. Add `promtool check rules` to CI
2. Add Alertmanager test receiver config
3. Evaluate OpenTelemetry for Laravel + FreeRADIUS tracing POC

### Sprint 3.5: Documentation Sync (Days 19-20) — TICKET-019
**Owner:** All/Tech Writer
**Tasks:**
1. Update `README.md` with current architecture
2. Update `DEPLOY_QUICKSTART.md` with authoritative deployment path
3. Add Citus deployment guide
4. Add FreeRADIUS SSHA configuration guide
5. Add Multi-tenant developer guide

### Sprint 3.6: Prototype Cleanup (Day 21) — TICKET-020
**Owner:** All
**Tasks:**
1. Move `stage2/`, `stage3/`, `stage4/`, `stage5/` → `archive/prototypes/`
2. Clarify `app/` (Kotlin) vs `mobile/` (React Native) in README
3. Archive `src/`, `ai_agent/` if obsolete
4. Clean repo root

---

## PHASE 4: VALIDATION & SIGN-OFF (Days 22-24)

### 4.1 Full Regression Suite
- Run all tests on `infra/docker-compose.yml` stack
- `radtest` verification (SSHA auth, accounting, CoA)
- Multi-tenant isolation tests (API, jobs, cache, ClickHouse)
- Payment webhook E2E (bKash, Nagad, SSLCOMMERZ)
- Citus distribution + co-location verification
- Migration rollback test

### 4.2 Performance Baseline
- Synthetic benchmark: 100K subscribers, measure:
  - RADIUS auth latency (P50, P99)
  - RADIUS acct throughput
  - API response times
  - Background job throughput
- Document baselines for capacity planning

### 4.3 Security Review
- Dependency audit: `composer audit`, `npm audit`
- Secret scan: `gitleaks` on full history
- Penetration test scope: auth, multi-tenant, payments

### 4.4 Production Readiness Sign-Off
- All P0/P1 tickets: VERIFIED
- All P2 tickets: VERIFIED or DOCUMENTED WITH MITIGATION
- P3 tickets: COMPLETE or DEFERRED WITH DATE
- Deployment runbook validated
- Rollback procedures documented and tested
- Monitoring alerts validated
- Backup/restore drill completed

---

## Gantt-Style Summary

```
WEEK 1 (Days 1-7):     ████████████████████ P0 BLOCKERS
  Day 1-2:             ████ CI/CD Consolidation
  Day 2-5:             ████████ Citus Schema Fixes (004,005,003)
  Day 3-6:             ██████████ FreeRADIUS Protocol
  Day 4-5:             ████ Payment/Cache Fixes
  Day 5-7:             ██████ Job/Command Tenant Context

WEEK 2 (Days 8-14):    ████████████████████ P1 ARCHITECTURE
  Day 8-9:             ████ Migration Rollback
  Day 8-10:            ██████ Infra Authority
  Day 9-13:            ██████████ Raw SQL Audit
  Day 10-13:           ████████ FreeRADIUS Multi-Tenant
  Day 12-13:           ████ Citus CI Integration
  Day 13:              ██ Duplicate Timestamp

WEEK 3 (Days 15-21):   ████████████████ P2 OPERATIONAL
  Day 15-17:           █████ ClickHouse Isolation
  Day 15-16:           ████ API Token Rotation
  Day 17:              ██ Concurrent Idempotency
  Day 18-19:           ████ Observability
  Day 19-20:           ████ Documentation
  Day 21:              ██ Prototype Cleanup

WEEK 4 (Days 22-24):   ██████ VALIDATION
  Day 22-23:           ██████ Full Regression
  Day 22:              ████ Performance Baseline
  Day 23:              ████ Security Review
  Day 24:              ████ Production Sign-Off
```

---

## Resource Allocation

| Role | Week 1 | Week 2 | Week 3 | Week 4 |
|------|--------|--------|--------|--------|
| **Backend Lead** | 100% | 100% | 50% | 50% |
| **DevOps/Platform** | 100% | 100% | 100% | 100% |
| **Database/Backend** | 100% | 100% | 50% | 50% |
| **Network/FreeRADIUS** | 50% | 100% | 25% | 25% |
| **Payments/Backend** | 50% | 25% | 50% | 25% |
| **Analytics/Backend** | 0% | 0% | 100% | 25% |
| **QA/Test** | 25% | 50% | 100% | 100% |

---

## Risk Mitigation

| Risk | Probability | Impact | Mitigation |
|------|-------------|--------|------------|
| Citus migration fails on existing data | Medium | High | Test on 100K row dataset before prod |
| FreeRADIUS SSHA auth doesn't work | Low | Critical | Prototype test Day 3, fallback to Cleartext-Password if blocked |
| CI/CD consolidation breaks existing PRs | Low | Medium | Test on feature branch first, feature flag |
| Job tenant context breaks dispatchers | Medium | Medium | Incremental rollout per job, feature flag |
| Raw SQL audit misses files | Medium | High | Automated grep + manual review, pair programming |

---

## Go/No-Go Decision Points

| Gate | Criteria | Decision |
|------|----------|----------|
| **End of Week 1** | All P0 tickets VERIFIED (tests pass, manual verification complete) | GO to Phase 2 / EXTEND Week 1 |
| **End of Week 2** | All P1 tickets VERIFIED, Citus CI green, migration rollback works | GO to Phase 3 / EXTEND Week 2 |
| **End of Week 3** | All P2 tickets VERIFIED, documentation current | GO to Phase 4 / EXTEND Week 3 |
| **End of Week 4** | Full regression green, performance baseline documented, security review clean | **PRODUCTION DEPLOYMENT AUTHORIZED** |

---

## Communication Plan

- **Daily Standup:** 15min, focus on blockers
- **Weekly Demo:** Friday 30min, show working verification
- **Stakeholder Update:** End of each phase, written summary
- **Incident Channel:** `#isp-billing-p0` for real-time blocker escalation