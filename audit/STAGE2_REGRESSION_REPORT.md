# STAGE 2 — REGRESSION REPORT

**Baseline:** 009909ac05f71f56be0870ea9deb2107bce0270d (2026-12-05)
**Current:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1 (2026-12-09)
**Scope:** Regressions introduced in +3 commits since baseline

---

## P0 REGRESSIONS (Critical — Block Production)

### REG-001: CI/CD Pipeline Reliability Broken
**Introduced in:** 31aab67 (merged via 1a964d8)
**Root Cause:** Two workflows (`ci.yml`, `ci-quality-and-test.yml`) with identical triggers run in parallel, both spinning up PostgreSQL/Redis/ClickHouse services.
**Evidence:**
- `.github/workflows/ci.yml:3-8` and `.github/workflows/ci-quality-and-test.yml:3-8` — identical `on:` triggers
- `ci.yml:74` — `phpstan analyse ... || true` suppresses failures
- `ci.yml:103-137` — `unit-and-feature-tests` job needs `lint-and-static-analysis` + `a2ui-copilot-test` but `lint-and-static-analysis` never fails due to `|| true`
- `ci.yml:179-193` — artifact upload steps at **job level** (wrong indentation) — not part of any job
**Impact:** CI passes even with PHPStan errors; resource contention from duplicate service containers; artifacts not uploaded.
**Baseline Behavior:** Single workflow `ci.yml` with sequential jobs, PHPStan failures blocked merge.

### REG-002: FreeRADIUS SSHA Authentication Path Unverified
**Introduced in:** 31aab67 (RadiusSyncService SSHA hashing)
**Root Cause:** Laravel now writes `{SSHA}` to `radcheck`, but FreeRADIUS configuration lacks `rlm_pap` + `Auth-Type := System` to verify SSHA hashes.
**Evidence:**
- `infra/freeradius/radiusd.conf` — no `instantiate { pap }` or `Auth-Type System`
- `infra/freeradius/queries.conf` — `authorize_check_query` selects `SSHA-Password` but no `pap` module invoked
- `stage1/freeradius/mods-available/sql` — same gap
- No `sites-available/default` or `sites-available/coa` in any freeradius directory
- `infra/freeradius/entrypoint.sh:35` expects `sites-available/coa` to exist
**Impact:** FreeRADIUS will **fail to authenticate** subscribers — Access-Reject for all users.
**Baseline Behavior:** Baseline used `Cleartext-Password` which works with default `rlm_pap` config.

### REG-003: Citus Shard Count Mismatch (128 vs 256)
**Introduced in:** 31aab67 (migration 000003) vs existing `init-citus-shards-complete.sql`
**Root Cause:** Migration `2026_12_09_000003` defines `SHARD_COUNT = 128` for all distributed tables. `init-citus-shards-complete.sql:204` creates `radacct` with `shard_count := 256` on `tenant_id`.
**Evidence:**
- Migration: `create_distributed_table('radacct', 'tenant_id', shard_count => 128)`
- SQL init: `create_distributed_table('radacct', 'tenant_id', shard_count := 256)`
- Migration normalizes drift: detects current shard count, undistributes, re-creates at 128 — **but `radacct` has FKs/references that may block `undistribute_table`**
**Impact:** Deployment non-deterministic — whichever runs last wins. Co-location broken (see REG-004).
**Baseline Behavior:** No Citus migration — single PostgreSQL, no sharding conflict.

### REG-004: radacct Co-location Broken
**Introduced in:** 31aab67 (migration 000003)
**Root Cause:** All core tables (`subscribers`, `radcheck`, `radreply`, `invoices`, `payments`, `nas`) distributed by `subscriber_id` (128 shards, co-located). `radacct` distributed by `tenant_id` (256 shards in SQL init, 128 in migration but different distribution column).
**Evidence:**
- Migration: `DISTRIBUTED_TABLES['radacct'] = 'tenant_id'`
- Other tables: `DISTRIBUTED_TABLES['subscribers'] = 'tenant_id'` but co-located via `colocate_with := 'subscribers'` on `subscriber_id` PK
- `radacct` PK is `(radacctid, tenant_id)` — distribution on `tenant_id` means **JOINs with subscribers require cross-shard scatter-gather**
**Impact:** RADIUS accounting queries (session lookups, usage reports) will be **10-100x slower** due to lack of co-location.
**Baseline Behavior:** Single PostgreSQL — no sharding, JOINs local.

---

## P1 REGRESSIONS (High — Architecture Risk)

### REG-005: Migration Rollback Destroyed (down() = no-op)
**Introduced in:** 31aab67 (both Citus migrations)
**Root Cause:** `2026_12_09_000003_add_citus_extension_and_distributed_tables.php:122-125` and `2026_12_09_000004_composite_tenant_primary_keys.php:61-64` have empty `down()`.
**Evidence:**
```php
public function down(): void {
    // no-op
}
```
**Impact:** Failed deployment cannot be rolled back via `php artisan migrate:rollback` — requires manual SQL or backup restore.
**Baseline Behavior:** Previous migrations had functional `down()` methods.

### REG-006: Infrastructure Authority Ambiguity (3 docker-compose.yml)
**Introduced in:** 67a2e92 (secrets bind mount fix touched all 3)
**Root Cause:** Three docker-compose files with conflicting configurations:
| File | PostgreSQL | Redis | FreeRADIUS | Laravel Port | Purpose |
|------|-----------|-------|------------|--------------|---------|
| `docker-compose.yml` (root) | postgres:16 primary+replica | master+replica+sentinel | 2 nodes + HAProxy | Not defined | Legacy Stage 1? |
| `infra/docker-compose.yml` | citus_master + 2 workers | redis_cluster (single) | 1 node (freeradius) | 8001 | **Candidate production** |
| `stage1/docker-compose.yml` | postgres:16 (single) | redis (single) | 1 node (freeradius) | Not defined | **Used in CI** (`ci.yml:60`) |
**Evidence:** `ci.yml:60-62` validates all three; `infra/docker-compose.yml` has Citus, root has replication, stage1 has single PG.
**Impact:** No documented "production" stack; CI uses stage1 (non-Citus); deployment scripts reference `infra/`.
**Baseline Behavior:** Single `docker-compose.yml` at root.

### REG-007: Raw SQL in Queue Jobs Bypasses TenantScope
**Introduced in:** 467ce54 / a384515 (jobs exist since earlier but tenant isolation added later)
**Root Cause:** `TenantScope` global scope only applies to Eloquent queries. Jobs using `DB::table()` or raw SQL lack tenant filtering.
**Evidence:**
- `IngestAccountingBatchToClickHouseJob.php` — uses `DB::table('radacct')` with no `tenant_id` filter
- `ReconcileMfsPaymentsJob.php` — raw SQL updates without tenant context
- `RestoreSubscriberOnPaymentJob.php` — accepts `tenantId` parameter but not enforced
- Scheduled commands (`MaintainRadacctPartitionsCommand`, `ProbeAaaLatencyCommand`) — no tenant context
**Impact:** Multi-tenant data leak in background processing.
**Baseline Behavior:** No multi-tenant isolation — single tenant assumed.

### REG-008: PHPStan Level 6 Enforcement Suppressed
**Introduced in:** 31aab67 (ci.yml modification)
**Root Cause:** `ci.yml:74` runs `vendor/bin/phpstan analyse ... || true` — exit code always 0.
**Evidence:** `ci-quality-and-test.yml:42` runs `./vendor/bin/phpstan analyse --memory-limit=1G` **without** `|| true` — but this workflow is redundant (see REG-001).
**Impact:** Static analysis gate provides zero protection; type errors, unsafe casts, undefined properties merge freely.
**Baseline Behavior:** Not applicable — PHPStan not in baseline CI.

---

## P2 REGRESSIONS (Medium — Operational Debt)

### REG-009: FreeRADIUS Site Configs Missing from Repository
**Introduced in:** b707103 (infra alignment) / 31aab67
**Root Cause:** `infra/freeradius/entrypoint.sh:35` expects `sites-available/coa` to exist and symlinks it to `sites-enabled/coa`. No `sites-available/` directory in `infra/freeradius/` or `stage1/freeradius/`.
**Evidence:** `ls infra/freeradius/` → `clients.conf`, `entrypoint.sh`, `queries.conf`, `radiusd.conf`, `sql.conf` — no `sites-available/`
**Impact:** FreeRADIUS container fails to start (missing CoA site) or CoA/PoD non-functional.
**Baseline Behavior:** Stage1 used inline config in `radiusd.conf` or minimal sites.

### REG-010: Redis Fast-Path Cache Key Collision Risk
**Introduced in:** 31aab67 (RadiusSyncService refreshFastPathCache)
**Root Cause:** Cache key `radius:auth:{username}` — `username` is unique per tenant (composite unique `(tenant_id, username)`) but **not globally unique**. Two tenants with same username share cache entry.
**Evidence:** `DistributedSchemaTest` verifies `subscribers_tenant_id_username_unique` — tenant-scoped. Redis key has no tenant prefix.
**Impact:** Tenant A subscriber "john" gets Tenant B's cached credentials (password, pool, rate-limit).
**Baseline Behavior:** No Redis Fast-Path cache in baseline.

### REG-011: Artifact Upload Steps Detached from Jobs
**Introduced in:** 31aab67 (ci.yml)
**Root Cause:** `ci.yml:179-193` — `Upload PHPUnit Test Evidence` and `Upload PHPStan Analysis Evidence` steps are at **top level** of YAML (same indentation as `jobs:`), not inside any job.
**Evidence:** YAML structure shows these steps as siblings of `jobs:`, not children of a job.
**Impact:** Artifacts never uploaded; test evidence lost.
**Baseline Behavior:** Not applicable.

---

## P3 REGRESSIONS (Low — Documentation/Config Drift)

### REG-012: README.md Out of Sync with Architecture
**Introduced in:** Multiple commits
**Root Cause:** `README.md` references old stack (single PostgreSQL, no Citus, no SSHA, no 2FA).
**Evidence:** No mention of Citus, 128 shards, SSHA-Password, TOTP, multi-tenant policies.
**Impact:** Onboarding misleading; architecture decisions not documented.
**Baseline Behavior:** README created at baseline but not updated since.

### REG-013: DEPLOY_QUICKSTART.md Missing New Deployment Path
**Introduced in:** fc4230e / da58527 (billing-t-d scripts)
**Root Cause:** New deployment scripts `infra/scripts/complete-billing-td-deployment.sh` and `.ps1` not documented.
**Evidence:** `DEPLOY_QUICKSTART.md` references `vibe-deploy.sh/.ps1` only.
**Impact:** New cross-platform deployment path undiscoverable.
**Baseline Behavior:** DEPLOY_QUICKSTART created at baseline for vibe-deploy.

### REG-014: Port Allocation Drift Across Environments
**Introduced in:** 67a2e92 / b707103
**Root Cause:** Three environments use overlapping ports:
| Service | Root docker-compose | infra docker-compose | stage1 docker-compose |
|---------|---------------------|----------------------|----------------------|
| PostgreSQL | 5432 | 5435 | 5434 |
| Redis | 6379 | 6381 | 6380 |
| FreeRADIUS Auth | 1812 (HAProxy) | 1816 | 1814 |
| FreeRADIUS Acct | 1813 (HAProxy) | 1817 | 1815 |
| FreeRADIUS CoA | 3799 (HAProxy) | 3801 | 3800 |
| Laravel | Not defined | 8001 | Not defined |
**Impact:** Cannot run multiple environments simultaneously; CI uses stage1 ports.
**Baseline Behavior:** Single environment, standard ports.

---

## Regression Summary Matrix

| ID | Severity | Component | Introduced By | Verified Fix Exists? |
|----|----------|-----------|---------------|---------------------|
| REG-001 | P0 | CI/CD | 31aab67 | No |
| REG-002 | P0 | FreeRADIUS | 31aab67 | No |
| REG-003 | P0 | Citus | 31aab67 | No |
| REG-004 | P0 | Citus | 31aab67 | No |
| REG-005 | P1 | Migrations | 31aab67 | No |
| REG-006 | P1 | Infrastructure | 67a2e92 | No |
| REG-007 | P1 | Multi-tenant | 467ce54/a384515 | No |
| REG-008 | P1 | CI/CD | 31aab67 | No |
| REG-009 | P2 | FreeRADIUS | b707103/31aab67 | No |
| REG-010 | P2 | Redis/Cache | 31aab67 | No |
| REG-011 | P2 | CI/CD | 31aab67 | Yes (fix indentation) |
| REG-012 | P3 | Documentation | Multiple | No |
| REG-013 | P3 | Documentation | fc4230e | No |
| REG-014 | P3 | Infrastructure | 67a2e92/b707103 | No |

---

## Regression Root Cause Analysis

**Primary Driver:** The **P2 scale/architecture merge (31aab67 → 1a964d8)** introduced 47 file changes including Citus migrations, SSHA hashing, and network driver tests — but **without updating dependent configurations** (FreeRADIUS site configs, CI workflow consolidation, infrastructure authority).

**Secondary Driver:** **Security hardening merges (c110c04 → 467ce54/2444048/a384515/093f234/b9230cf)** added multi-tenant isolation (TenantScope, BelongsToTenant, RBAC) but **did not audit existing raw SQL in jobs/commands** for tenant compliance.

**Process Gap:** No **integration test gate** in CI that validates:
1. FreeRADIUS starts and authenticates SSHA passwords
2. Citus migration applies cleanly on fresh cluster
3. Multi-tenant isolation holds across Eloquent + raw SQL + queues + scheduled commands
4. Single authoritative docker-compose deploys successfully

---

## Recommendation

**Freeze feature merges.** Prioritize fixing REG-001 through REG-004 (P0) and REG-005 through REG-008 (P1) before any further development. Establish a **mandatory integration test pipeline** that spins up the authoritative `infra/docker-compose.yml` stack and runs:
- `radtest` against FreeRADIUS with SSHA credentials
- Citus migration + distribution verification
- Multi-tenant isolation test across all access paths
- Payment webhook E2E flow (HMAC → idempotency → ledger → CoA → Redis cache)