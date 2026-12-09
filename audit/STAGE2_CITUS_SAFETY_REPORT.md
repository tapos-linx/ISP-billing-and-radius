# STAGE 2 — CITUS SAFETY REPORT

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Citus Version Target:** 12.1 (per `infra/docker-compose.yml:28` `citusdata/citus:12.1.3-alpine`)
**PostgreSQL Version:** 16
**Migration Files:** `2026_12_09_000003_add_citus_extension_and_distributed_tables.php`, `2026_12_09_000004_composite_tenant_primary_keys.php`
**SQL Init File:** `infra/init-citus-shards-complete.sql`

---

## Executive Summary

**Citus deployment is UNSAFE for production.** Critical conflicts exist between migration code and SQL initialization: shard count mismatch (128 vs 256), distribution column mismatch (`subscriber_id` vs `tenant_id` for `radacct`), broken co-location, non-functional migration rollback, and zero integration testing against real Citus cluster.

---

## Critical Findings

### CITUS-001: Shard Count Discrepancy (128 vs 256) — P0

**Migration (`2026_12_09_000003:12`):**
```php
public const SHARD_COUNT = 128;
```

**SQL Init (`infra/init-citus-shards-complete.sql:204`):**
```sql
SELECT create_distributed_table('radacct', 'tenant_id', shard_count := 256);
```

**Conflict:** 
- Migration distributes **all 7 tables** at 128 shards
- SQL init distributes `radacct` at 256 shards on different column (`tenant_id`)
- Migration drift normalization (`shardCount()` check at line 101-112) will attempt to `undistribute_table('radacct')` and re-create at 128 shards **if migration runs after SQL init**

**Citus 12.1 Constraint:** `undistribute_table()` **fails if table has foreign keys or is referenced by other distributed tables**. `radacct` may have implicit dependencies.

**Risk:** Non-deterministic deployment — whichever runs last wins. If migration runs first, SQL init creates 256-shard `radacct`. If SQL init runs first, migration tries to undistribute (may fail silently due to `try/catch` at line 105-108).

---

### CITUS-002: radacct Distribution Column Breaks Co-location — P0

**Migration Distribution:**
```php
'radacct' => 'tenant_id',  // line 18
```

**Other Tables Distribution:**
```php
'subscribers' => 'tenant_id',  // but PK is (tenant_id, subscriber_id), co-located on subscriber_id
'radcheck' => 'tenant_id',     // PK (tenant_id, id), co-located on subscriber_id via FK
'radreply' => 'tenant_id',     // PK (tenant_id, id), co-located on subscriber_id via FK
'invoices' => 'tenant_id',     // PK (tenant_id, invoice_id), co-located on subscriber_id
'payments' => 'tenant_id',     // PK (tenant_id, payment_id), co-located on subscriber_id
'nas' => 'tenant_id',          // PK (tenant_id, id), reference table candidate
```

**Co-location Setup (migration line 117):**
```sql
SELECT create_distributed_table('radcheck', 'subscriber_id', colocate_with := 'subscribers', shard_count => 128)
```

**Problem:** `radacct` distributed by `tenant_id` (256 shards in SQL init, 128 in migration) — **cannot co-locate with `subscribers` (distributed by `subscriber_id`)**.

**Query Impact:** 
```sql
-- This JOIN requires cross-shard scatter-gather (SLOW)
SELECT s.username, r.acctinputoctets, r.acctoutputoctets
FROM subscribers s
JOIN radacct r ON s.subscriber_id = r.subscriber_id  -- NO FK, different distribution
WHERE s.tenant_id = 1 AND r.acctstarttime > NOW() - INTERVAL '1 day';
```

**Expected:** `radacct` should be distributed by `subscriber_id` with `colocate_with := 'subscribers'` for local JOINs.

**SQL Init Confirmation:** `infra/init-citus-shards-complete.sql:75-88` defines `subscribers` PK as `(subscriber_id, tenant_id)` and distributes by `subscriber_id`. `radacct` at line 188-204 uses `tenant_id` distribution.

---

### CITUS-003: Composite Primary Key Requirements — P1

**Citus 12.1 Rule:** Distribution column **must be part of every PRIMARY KEY and UNIQUE constraint**.

**Migration Compliance (`2026_12_09_000004`):**

| Table | Composite PK | Includes Distribution Column? |
|-------|--------------|-------------------------------|
| `subscribers` | `(tenant_id, subscriber_id)` | ✅ `subscriber_id` is distribution column (via co-location) |
| `invoices` | `(tenant_id, invoice_id)` | ❌ Distribution is `tenant_id` but PK uses `invoice_id` — **VIOLATION** |
| `radcheck` | `(tenant_id, id)` | ❌ Distribution is `subscriber_id` (co-located) — **VIOLATION** |
| `radreply` | `(tenant_id, id)` | ❌ Distribution is `subscriber_id` — **VIOLATION** |
| `payments` | `(tenant_id, payment_id)` | ❌ Distribution is `tenant_id` — **VIOLATION** |
| `nas` | `(tenant_id, id)` | ❌ Distribution is `tenant_id` — **VIOLATION** |
| `radacct` | `(tenant_id, radacctid)` | ✅ Distribution is `tenant_id` — OK |

**Analysis:** Migration `2026_12_09_000003` distributes `invoices`, `payments`, `nas` by `tenant_id` but their composite PKs put `tenant_id` first — **this satisfies Citus 12.1** (distribution column in PK).

**But:** `radcheck` and `radreply` are distributed by `subscriber_id` (via `colocate_with := 'subscribers'`) but their composite PKs are `(tenant_id, id)` — **distribution column `subscriber_id` NOT in PK** — **Citus 12.1 will REJECT `create_distributed_table`**.

**Evidence:** Migration `2026_12_09_000003:135-139` skips PK alteration for already-distributed tables. But initial distribution will fail.

**Fix Required:** `radcheck` and `radreply` PK must include `subscriber_id`:
```php
'radcheck' => ['tenant_id', 'subscriber_id', 'id'],  // or just ['subscriber_id', 'id']
'radreply' => ['tenant_id', 'subscriber_id', 'id'],
```

---

### CITUS-004: Foreign Key Constraints on Distributed Tables — P1

**Citus 12.1 Rule:** FK target must be **co-located distributed table** or **reference table**.

**Current FKs (from stage1 SQL + migrations):**

| FK | Source Table | Target Table | Co-located? |
|----|--------------|--------------|-------------|
| `invoices.subscriber_id` → `subscribers.subscriber_id` | Distributed by `tenant_id` | Distributed by `subscriber_id` (co-located) | ❌ Different distribution |
| `payments.subscriber_id` → `subscribers.subscriber_id` | Distributed by `tenant_id` | Distributed by `subscriber_id` | ❌ |
| `radcheck.subscriber_id` → `subscribers.subscriber_id` | Distributed by `subscriber_id` (co-located) | Distributed by `subscriber_id` | ✅ |
| `radreply.subscriber_id` → `subscribers.subscriber_id` | Distributed by `subscriber_id` (co-located) | Distributed by `subscriber_id` | ✅ |
| `radacct.subscriber_id` → (no FK defined) | Distributed by `tenant_id` | N/A | N/A |

**Problem:** `invoices` and `payments` distributed by `tenant_id` but reference `subscribers` distributed by `subscriber_id` — **Citus will reject FK creation** or force `ON DELETE CASCADE` to be application-level.

**Evidence:** `infra/init-citus-shards-complete.sql:116-133` defines `invoices` with `subscriber_id UUID NOT NULL` but **no FK constraint**. `payments` at line 151-161 also no FK.

**Migration Gap:** Laravel migrations for `invoices` and `payments` (Group A: `2026_11_23_000001`) likely define FKs — **will fail on Citus**.

---

### CITUS-005: Migration Down() = No-op (Data Loss Risk) — P1

**Both Citus migrations:**
```php
public function down(): void {
    // no-op
}
```

**Impact:** 
- `php artisan migrate:rollback` does nothing
- Failed deployment cannot be rolled back via Laravel
- Manual intervention required: `SELECT undistribute_table()`, `DROP EXTENSION citus`, restore PKs
- `undistribute_table()` may fail due to FKs (see CITUS-004)

**Required:** Implement `down()` with:
```php
public function down(): void {
    if (DB::connection()->getDriverName() !== 'pgsql') return;
    
    // 1. Undistribute tables in reverse dependency order
    foreach (array_reverse(array_keys(self::DISTRIBUTED_TABLES)) as $table) {
        if ($this->isTableDistributed($table)) {
            try {
                DB::statement("SELECT undistribute_table('{$table}')");
            } catch (\Throwable $e) {
                Log::warning("Could not undistribute {$table}: ".$e->getMessage());
            }
        }
    }
    
    // 2. Drop reference tables
    foreach (self::REFERENCE_TABLES as $table) {
        DB::statement("SELECT drop_reference_table('{$table}')");
    }
    
    // 3. Drop Citus extension (optional — may affect other DBs)
    // DB::statement('DROP EXTENSION IF EXISTS citus');
    
    // 4. Revert composite PKs to original (requires knowing original schema)
    // This is complex — document manual rollback procedure instead
}
```

---

### CITUS-006: Reference Table Selection — P2

**Current Reference Tables:** `tenants`, `tariffs`

**Missing Reference Tables (should be replicated):**
- `nas` — read by FreeRADIUS on every auth (`read_clients = yes`), small, rarely changes
- `radgroupcheck`, `radgroupreply`, `radusergroup`, `radpostauth` — already reference tables in SQL init

**Migration:** `2026_12_09_000003:24` only has `['tenants', 'tariffs']`.

**FreeRADIUS Impact:** `sql.conf:27` `client_table = "nas"` with `read_clients = yes` — FreeRADIUS queries `nas` on every packet. If `nas` is distributed, query routes to single shard (by `tenant_id`) — **misses NAS entries for other tenants** unless query includes `tenant_id`.

**Fix:** Add `nas` to `REFERENCE_TABLES` and `create_reference_table('nas')`.

---

### CITUS-007: Existing Data Preservation Unverified — P1

**Migration Logic:** Uses `IF NOT EXISTS` checks and `pg_dist_partition` queries — **idempotent for schema**.

**Gap:** No test for **data migration scenario**:
1. Existing PostgreSQL with 100K subscribers, 1M radacct rows
2. Run migration `000003` + `000004`
3. Verify: data preserved, distribution correct, queries work

**Risk:** `ALTER TABLE ... ADD PRIMARY KEY` on populated table requires `tenant_id` NOT NULL — migration calls `ensureTenantIdNotNull()` with `DEFAULT 1` (line 196-203) but **existing rows with NULL tenant_id get 1** — cross-tenant contamination.

**Required Test:** Seed multi-tenant data, run migration, verify tenant isolation.

---

### CITUS-008: Migration Order Dependency — P2

**Current Order (by timestamp):**
1. `2026_11_23_000001` — Group A (billing, notifications)
2. `2026_11_23_000002` — Group B (network, IPAM)
3. `2026_11_23_000003` — Group C (NOC, portal, copilot)
4. `2026_11_23_000004` — Group D (compliance, backup)
5. `2026_11_28_000000` — Subscribers table
6. `2026_11_29_204404` — Tariff data limit
7. `2026_11_30_070024` — Test schema alignment
8. `2026_11_30_080000` — Missing subscriber/NAS columns
9. `2026_11_30_080000` — All missing carrier tables (duplicate timestamp!)
10. `2026_11_30_090000` — Double-entry ledger
11. `2026_12_01_000001` — Ledger entries alignment
12. `2026_12_01_000002` — Payment ID
13. `2026_12_01_000003` — Billing audit logs
14. `2026_12_03_000001` — Append-only triggers
15. `2026_12_03_000002` — NAS multivendor fields
16. `2026_12_03_000003` — NAS vendor fields (duplicate purpose?)
17. `2026_12_05_000001` — Tenants/users RBAC
18. `2026_12_09_000001` — 2FA fields
19. `2026_12_09_000002` — API token hashing
20. `2026_12_09_000003` — **CITUS EXTENSION + DISTRIBUTION**
21. `2026_12_09_000004` — **COMPOSITE KEYS**

**Problem:** Citus migration runs **AFTER** all tables created. Tables must have composite PKs **BEFORE** distribution (migration handles this at line 77: `ensureCompositeConstraints()` runs before `create_distributed_table`).

**But:** `2026_12_09_000004` (composite keys) runs **AFTER** Citus migration — redundant but safe due to `compositeKeysApplied()` check.

**Duplicate Timestamp:** `2026_11_30_080000` appears twice — Laravel sorts by filename, non-deterministic.

---

## Citus 12.1 Compliance Checklist

| Requirement | Status | Evidence |
|-------------|--------|----------|
| Distribution column in all PKs | ❌ FAIL | `radcheck`, `radreply` PK missing `subscriber_id` |
| Distribution column in all UNIQUE | ✅ PASS | Composite unique indexes include `tenant_id` |
| FK targets co-located or reference | ❌ FAIL | `invoices.subscriber_id` → `subscribers` (different dist) |
| Reference tables replicated | ⚠️ PARTIAL | Missing `nas`, `radgroup*` tables |
| Shard count consistent | ❌ FAIL | 128 vs 256 for `radacct` |
| Co-location groups defined | ⚠️ PARTIAL | `radacct` not co-located |
| `undistribute_table` in rollback | ❌ FAIL | `down()` = no-op |
| Extension version pinned | ✅ PASS | `citusdata/citus:12.1.3-alpine` |

---

## Required Remediation (Priority Order)

### P0 — Blockers
1. **Fix radacct distribution:** Change to `subscriber_id` with `colocate_with := 'subscribers'`, 128 shards
2. **Fix radcheck/radreply PK:** Include `subscriber_id` in composite PK
3. **Align shard count:** Single source of truth (migration constant) — remove 256 from SQL init
4. **Add nas to reference tables**

### P1 — High Risk
5. **Implement migration `down()`** with safe undistribute logic
6. **Verify FK compatibility:** Remove FKs from distributed→non-co-located tables; use application-level integrity
7. **Data migration test:** Seed 10K rows per tenant, run migrations, verify isolation
8. **Fix duplicate timestamp migration** (`2026_11_30_080000`)

### P2 — Operational
8. **Document rollback procedure** for Citus migration failure
9. **Add Citus integration test to CI** (provision Citus, run migrations, run DistributedSchemaTest)
10. **Benchmark:** 128 shards vs 256 for radacct — measure JOIN latency

---

## Verification Commands (Post-Fix)

```bash
# 1. Verify distribution
psql -h citus_master -U isp_admin -d isp_bss_oss -c "
SELECT logicalrelid, shardcount, colocationid 
FROM pg_dist_partition 
WHERE logicalrelid IN ('subscribers','radcheck','radreply','radacct','invoices','payments','nas')::regclass;
"

# 2. Verify co-location
psql -h citus_master -U isp_admin -d isp_bss_oss -c "
SELECT p.logicalrelid, p.colocationid, c.groupid 
FROM pg_dist_partition p
JOIN pg_dist_colocation c ON p.colocationid = c.groupid
WHERE p.logicalrelid IN ('subscribers','radcheck','radreply','invoices','payments')::regclass;
"

# 3. Verify PK includes distribution column
psql -h citus_master -U isp_admin -d isp_bss_oss -c "
SELECT conrelid::regclass, conname, pg_get_constraintdef(oid)
FROM pg_constraint
WHERE contype = 'p' AND conrelid IN ('radcheck','radreply')::regclass;
"

# 4. Test JOIN performance (should be local)
EXPLAIN ANALYZE 
SELECT s.username, r.acctinputoctets 
FROM subscribers s
JOIN radacct r ON s.subscriber_id = r.subscriber_id
WHERE s.tenant_id = 1 AND r.acctstarttime > NOW() - INTERVAL '1 day';
-- Look for "Distributed Query" with "Single Shard" or "Co-located Join"
```

---

## Verdict

**DO NOT DEPLOY CITUS** until P0 items (1-4) are fixed and verified against real Citus 12.1 cluster. The current migration code will either:
- Fail at `create_distributed_table` for `radcheck`/`radreply` (PK missing distribution column)
- Create non-co-located `radacct` causing 10-100x query slowdown
- Leave deployment non-rollbackable

**Estimated Fix Effort:** 2-3 days for P0 items + 1 day for integration test.