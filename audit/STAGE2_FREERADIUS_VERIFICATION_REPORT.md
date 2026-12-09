# STAGE 2 — FREERADIUS VERIFICATION REPORT

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**FreeRADIUS Version:** 3.2.3 (per `infra/docker-compose.yml:122` `freeradius/freeradius-server:3.2.3-alpine`)
**Target Protocol:** RFC 2865 (RADIUS), RFC 3576 (CoA), RFC 5176 (PoD)

---

## Executive Summary

**FreeRADIUS integration is PROTOCOL-INCOMPLETE.** Laravel correctly writes `{SSHA}` hashes to `radcheck` but FreeRADIUS configuration lacks the `rlm_pap` module and `Auth-Type := System` required to verify SSHA passwords. Critical site configurations (`default`, `coa`) are missing from the repository. No `radtest` validation exists in CI. The SQL authentication path is untested against live FreeRADIUS.

---

## Component Inventory

| Component | Location | Status |
|-----------|----------|--------|
| **Laravel SSHA Hashing** | `RadiusSyncService::hashRadcheckPassword()` | ✅ IMPLEMENTED & TESTED |
| **radcheck SSHA Storage** | Migration + `RadiusSyncService::syncSubscriber()` | ✅ IMPLEMENTED & TESTED |
| **Cleartext-Password Purge** | `syncSubscriber()` deletes legacy rows | ✅ IMPLEMENTED & TESTED |
| **FreeRADIUS SQL Config** | `infra/freeradius/sql.conf` | ✅ CONFIGURED |
| **FreeRADIUS Queries** | `infra/freeradius/queries.conf` | ⚠️ PARTIAL (tenant-scoped but no SSHA auth) |
| **FreeRADIUS Main Config** | `infra/freeradius/radiusd.conf` | ⚠️ PARTIAL (no pap instantiate) |
| **FreeRADIUS Clients** | `infra/freeradius/clients.conf` | ✅ CONFIGURED |
| **FreeRADIUS Entry Point** | `infra/freeradius/entrypoint.sh` | ✅ CONFIGURED |
| **Site: default** | `infra/freeradius/sites-available/default` | ❌ **MISSING** |
| **Site: coa** | `infra/freeradius/sites-available/coa` | ❌ **MISSING** (expected by entrypoint) |
| **Stage1 SQL Config** | `stage1/freeradius/mods-available/sql` | ⚠️ DUPLICATE (different) |
| **Stage1 Queries** | `stage1/freeradius/` | ❌ NO queries.conf |
| **Stage1 Radiusd** | `stage1/freeradius/radiusd.conf` | ⚠️ DUPLICATE |
| **Stage1 Clients** | `stage1/freeradius/clients.conf` | ⚠️ DUPLICATE |

---

## Critical Protocol Gaps

### FREERADIUS-001: Missing rlm_pap + Auth-Type System for SSHA — P0

**Problem:** FreeRADIUS 3.2 verifies `{SSHA}` hashes via `rlm_pap` module with `Auth-Type := System`. The `queries.conf` selects `SSHA-Password` from `radcheck` but **no authentication module processes it**.

**Required Configuration (missing from repo):**
```conf
# mods-enabled/pap (or mods-available/pap + symlink)
pap {
    auto_escape = yes
    normalise = yes
}

# sites-available/default (authorize section)
authorize {
    ...
    # After SQL authorize_check_query returns SSHA-Password
    if (control:Auth-Type == System) {
        pap
    }
}

# sites-available/default (authenticate section)
authenticate {
    Auth-Type System {
        pap
    }
    ...
}
```

**Current State:** 
- `infra/freeradius/radiusd.conf:71` — `$INCLUDE mods-enabled/` but no `pap` symlink created
- `infra/freeradius/entrypoint.sh` — only creates `sql` and `coa` symlinks (line 35)
- No `sites-available/default` file exists in any freeradius directory

**Impact:** **All authentication requests will fail** — FreeRADIUS has no `Auth-Type` handler for `SSHA-Password`.

**Laravel Test Gap:** `RadcheckPasswordHashingTest` only verifies Laravel writes correct hash — **does not test FreeRADIUS verification**.

---

### FREERADIUS-002: Missing sites-available/default — P0

**Problem:** FreeRADIUS requires `sites-enabled/default` for standard RADIUS auth/acct. Entry point expects `sites-available/coa` for CoA/PoD.

**Evidence:**
```bash
# infra/freeradius/entrypoint.sh:35
[ -f "${RADDB_DIR}/sites-available/coa" ] && ln -sf .../coa .../sites-enabled/coa
```

**Missing Files:**
- `infra/freeradius/sites-available/default` — main auth/acct site
- `infra/freeradius/sites-available/coa` — CoA/PoD site (RFC 5176)
- `stage1/freeradius/sites-available/` — directory doesn't exist

**Impact:** FreeRADIUS container **fails to start** or starts with no listeners.

---

### FREERADIUS-003: CoA/PoD Site Configuration Missing — P1

**Laravel CoA Service:** `RadiusCoaService::disconnectSession()` sends UDP PoD to NAS (port 3799).

**Required FreeRADIUS CoA Site:**
```conf
# sites-available/coa
listen {
    type = auth
    ipaddr = *
    port = 3799
}

server coa {
    authenticate {
        # Verify Message-Authenticator
    }
    authorize {
        # Validate NAS client
        suffix
        ntdomain
    }
    post-auth {
        # Log CoA result
    }
}
```

**Current:** Not in repository. `entrypoint.sh` symlinks it but file missing.

**Impact:** CoA/PoD packets **dropped silently** — subscriber disconnect/reconnect after payment fails.

---

### FREERADIUS-004: SQL Query Tenant Scoping vs FreeRADIUS Context — P1

**Queries.conf Tenant Scoping:** Every query uses:
```sql
WHERE tenant_id = COALESCE((SELECT tenant_id FROM subscribers WHERE username = '%{SQL-User-Name}' LIMIT 1), 1)
```

**Problem:** FreeRADIUS has **no tenant context** — it authenticates purely by `User-Name`. The subquery works **only if username is globally unique across tenants**.

**But:** `subscribers` has composite unique `(tenant_id, username)` — **same username allowed in different tenants**.

**Scenario:** Tenant A has `user1`, Tenant B has `user1`. FreeRADIUS receives `User-Name = user1` from NAS. Subquery returns **first match** (non-deterministic) → wrong `tenant_id` → wrong credentials → Access-Reject or cross-tenant auth.

**Fix Required:** 
1. **Username globally unique** (add global unique index) OR
2. **NAS sends realm** (`user@tenant`) → parse realm in FreeRADIUS → include in query OR
3. **NAS IP maps to tenant** → `nas` table includes `tenant_id` → join in query

**Current NAS Table:** `infra/init-citus-shards-complete.sql:24-35` — `nas` table has no `tenant_id` column. Migration `2026_12_03_000002/000003` adds vendor fields but not `tenant_id`.

---

### FREERADIUS-005: NAS Dynamic Client Loading — P1

**Config:** `infra/freeradius/sql.conf:26` `client_table = "nas"` with `read_clients = yes`.

**Problem:** FreeRADIUS loads NAS clients from SQL at startup. If `nas` table is distributed (by `tenant_id` in migration, reference table in SQL init), **query may not return all NAS entries** unless `tenant_id` in WHERE clause.

**SQL Init:** `create_reference_table('nas')` — replicated to all workers — **correct for FreeRADIUS**.

**Migration:** `DISTRIBUTED_TABLES['nas'] = 'tenant_id'` — **distributed, not reference** — **breaks FreeRADIUS client loading**.

**Conflict:** SQL init and migration disagree on `nas` table type.

---

### FREERADIUS-006: Accounting Queries — P2

**Queries.conf Accounting:** Uses `tenant_id` subquery for all accounting types (start, interim, stop).

**Issue:** `radacct` distributed by `tenant_id` (migration) or `tenant_id` 256 shards (SQL init) — queries route to single shard → **correct for tenant isolation**.

**But:** `radacct` PK is `(radacctid, tenant_id)` — `AcctUniqueId` not unique globally → **ON CONFLICT (AcctUniqueId)** in queries may match wrong tenant's session.

**Fix:** `radacct` needs composite unique `(tenant_id, AcctUniqueId)` — not in current schema.

---

## Configuration Drift: infra vs stage1

| Config | infra/freeradius | stage1/freeradius | Drift |
|--------|------------------|-------------------|-------|
| **Image** | `freeradius/freeradius-server:3.2.3-alpine` | Same | OK |
| **Config Path** | `/opt/etc/raddb` (prefix=/opt) | `/etc/raddb` (standard) | **DIFFERENT** |
| **SQL Config** | `sql.conf` with `server = "citus_master"` | `mods-available/sql` with `server = "postgres"` | **DIFFERENT DB** |
| **Queries** | `queries.conf` (tenant-scoped, SSHA-ready) | **MISSING** | **CRITICAL** |
| **Radiusd.conf** | Thread pool 16/64, security config | Standard config | Different tuning |
| **Clients** | Loopback + VPN subnets | localhost only | Different scope |
| **Entrypoint** | `/tmp/custom_raddb/entrypoint.sh` (substitutes secrets) | Inline script in docker-compose | Different secret handling |

**Impact:** CI uses `stage1/docker-compose.yml` (validates at `ci.yml:60`) but production target is `infra/docker-compose.yml`. **Configurations are incompatible.**

---

## Laravel ↔ FreeRADIUS Integration Points

| Laravel Component | FreeRADIUS Dependency | Verified? |
|-------------------|----------------------|-----------|
| `RadiusSyncService::syncSubscriber()` | Writes `radcheck` (SSHA-Password), `radreply` (VSA) | ✅ Laravel side tested |
| `RadiusSyncService::refreshFastPathCache()` | Redis cache for auth — **bypasses FreeRADIUS** | ⚠️ Fallback untested |
| `RadiusCoaService::disconnectSession()` | Sends UDP 3799 PoD to NAS | ❌ FreeRADIUS CoA site missing |
| `MfsWebhookController` → `RadiusSyncService` | Payment → CoA disconnect → NAS session reset | ❌ E2E untested |
| `NetworkOperationsController::getMikrotikSessions()` | Reads MikroTik active sessions via API | ⚠️ Mocked only |
| FreeRADIUS `sql.conf` `read_clients = yes` | Reads `nas` table for dynamic clients | ❌ `nas` table type conflict |

---

## Test Coverage Analysis

| Test | Scope | FreeRADIUS Involvement |
|------|-------|------------------------|
| `RadcheckPasswordHashingTest` | Laravel service | **None** — only checks DB write |
| `SubscriberRadiusSyncTest` | Laravel sync | **None** — mocks RadiusSyncService |
| `ClientsConfGeneratorTest` | Config generation | **None** — file output only |
| `CoaFallbackAndCircuitBreakerTest` | CoA service | **None** — mocks UDP send |
| `GroupBNetworkAndRadiusTest` | Network + RADIUS | **None** — mocked |
| `P0RemediationTest` | Security | No FreeRADIUS |
| `EndToEndMfsSettlementAndRadiusCoaTest` | Payment → CoA | **Python script** — tests Laravel only |

**NO TEST** runs `radtest` against live FreeRADIUS container.

---

## Required FreeRADIUS Configuration (Minimum Viable)

### 1. mods-available/pap
```conf
pap {
    auto_escape = yes
    normalise = yes
}
```

### 2. sites-available/default
```conf
server default {
    listen {
        type = auth
        ipaddr = *
        port = 1812
    }
    listen {
        type = acct
        ipaddr = *
        port = 1813
    }

    authorize {
        filter_username
        preprocess
        suffix
        ntdomain
        sql
        # sql returns SSHA-Password in control:Auth-Type := System
        if (control:Auth-Type == System) {
            pap
        }
        expiration
        logintime
    }

    authenticate {
        Auth-Type PAP {
            pap
        }
        Auth-Type CHAP {
            chap
        }
        Auth-Type MS-CHAP {
            mschap
        }
        Auth-Type System {
            pap
        }
        eap
    }

    preacct {
        preprocess
        acct_unique
        suffix
        ntdomain
        sql
    }

    accounting {
        detail
        unix
        radutmp
        sql
    }

    session {
        radutmp
        sql
    }

    post-auth {
        sql
        attr_filter.access_reject
    }

    pre-proxy {
    }

    post-proxy {
        eap
    }
}
```

### 3. sites-available/coa
```conf
server coa {
    listen {
        type = auth
        ipaddr = *
        port = 3799
    }

    authorize {
        filter_username
        suffix
        ntdomain
        # Verify NAS client via clients.conf
        if (client:shortname) {
            ok
        } else {
            reject
        }
    }

    authenticate {
    }

    post-auth {
        # Log CoA result
        sql
    }
}
```

### 4. Entry Point Updates
```bash
# In entrypoint.sh, after line 35:
ln -sf /opt/etc/raddb/sites-available/default /opt/etc/raddb/sites-enabled/default
ln -sf /opt/etc/raddb/mods-available/pap /opt/etc/raddb/mods-enabled/pap
```

---

## Verification Protocol (Must Pass Before Deploy)

```bash
# 1. Start authoritative stack
docker compose -f infra/docker-compose.yml up -d citus_master redis_cluster freeradius

# 2. Wait for FreeRADIUS ready
until nc -z 127.0.0.1 1812; do sleep 1; done

# 3. Insert test subscriber with SSHA-Password
# (Use Laravel seeder or direct SQL)
psql -h 127.0.0.1 -p 5435 -U isp_admin -d isp_bss_oss -c "
INSERT INTO subscribers (subscriber_id, tenant_id, username, status) 
VALUES ('00000000-0000-0000-0000-000000000001', 1, 'testuser', 'active');
INSERT INTO radcheck (subscriber_id, username, attribute, op, value) 
VALUES ('00000000-0000-0000-0000-000000000001', 'testuser', 'SSHA-Password', ':=', '{SSHA}...');
INSERT INTO radreply (subscriber_id, username, attribute, op, value) 
VALUES ('00000000-0000-0000-0000-000000000001', 'testuser', 'Framed-Pool', ':=', 'pppoe_active_pool');
"

# 4. Test Access-Accept with correct password
radtest testuser 'correct_password' 127.0.0.1:1812 0 testing123
# EXPECT: Access-Accept

# 5. Test Access-Reject with wrong password
radtest testuser 'wrong_password' 127.0.0.1:1812 0 testing123
# EXPECT: Access-Reject

# 6. Test Accounting-Start
radclient -x 127.0.0.1:1813 acct testing123 <<EOF
Acct-Status-Type = Start
User-Name = testuser
Acct-Session-Id = test123
Acct-Unique-Session-Id = uniq123
NAS-IP-Address = 127.0.0.1
NAS-Port = 1
EOF
# EXPECT: Accounting-Response

# 7. Test CoA Disconnect
echo "User-Name = testuser, NAS-IP-Address = 127.0.0.1" | radclient -x 127.0.0.1:3799 disconnect testing123
# EXPECT: CoA ACK (if NAS responds) or timeout (if no NAS)
```

---

## Separation: Laravel Tests vs FreeRADIUS Protocol Tests

| Layer | Test Type | Current Coverage | Required |
|-------|-----------|------------------|----------|
| **Laravel Service** | Unit/Feature | `RadiusSyncService` writes correct SSHA | ✅ Done |
| **Laravel Service** | Unit/Feature | `RadiusCoaService` builds correct packet | ✅ Done |
| **FreeRADIUS Config** | Static Analysis | `freeradius -CX` config validation | ❌ Missing |
| **FreeRADIUS Auth** | Integration | `radtest` against container | ❌ Missing |
| **FreeRADIUS Acct** | Integration | `radclient` accounting flow | ❌ Missing |
| **FreeRADIUS CoA** | Integration | `radclient` CoA/PoD | ❌ Missing |
| **E2E Payment→Auth** | Integration | Webhook → Ledger → CoA → FreeRADIUS → NAS | ❌ Missing |

**VERDICT:** FreeRADIUS protocol verification is **0% complete**. Laravel tests only validate Laravel's DB writes, not FreeRADIUS's ability to read and verify them.

---

## Verdict

**DO NOT DEPLOY** until:
1. [ ] `sites-available/default` and `sites-available/coa` added to `infra/freeradius/`
2. [ ] `rlm_pap` enabled with `Auth-Type := System` for SSHA verification
3. [ ] `nas` table made reference table (not distributed) in migration
4. [ ] Username global uniqueness enforced OR realm-based tenant resolution implemented
5. [ ] `radtest` integration test added to CI (or at least documented manual verification)
6. [ ] Configuration drift between `infra/` and `stage1/` resolved — single authoritative FreeRADIUS config