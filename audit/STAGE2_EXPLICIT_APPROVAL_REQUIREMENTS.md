# STAGE 2 — EXPLICIT APPROVAL REQUIREMENTS

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Authority:** Principal Enterprise Architect (this audit)
**Policy:** No source code modification without explicit human authorization for P0/P1 tickets requiring approval. P2/P3 proceed with code review only.

---

## Approval Matrix

| Ticket | Requires Explicit Approval | Approver | Approval Type | Rationale |
|--------|---------------------------|----------|---------------|-----------|
| **TICKET-001** CI/CD Consolidation | **YES** | Tech Lead / DevOps Lead | **Architecture Change** | Deletes workflow file, changes CI/CD pipeline structure — affects all developers |
| **TICKET-002** FreeRADIUS SSHA Auth | **YES** | Network Lead / Security Lead | **Protocol Change** | Changes authentication mechanism for ALL subscribers — zero-downtime migration required |
| **TICKET-003** Citus radacct Co-location | **YES** | Database Lead / Architect | **Schema Migration** | Alters distribution of largest table (radacct) — requires data migration, downtime window |
| **TICKET-004** radcheck/radreply PK Fix | **YES** | Database Lead | **Schema Migration** | Alters primary keys on authentication tables — coordination with FreeRADIUS deploy |
| **TICKET-005** nas Reference Table | **YES** | Network Lead / Database Lead | **Schema Migration** | Changes nas table type — affects FreeRADIUS dynamic client loading |
| **TICKET-006** SSLCOMMERZ Hardcoded Tenant | **NO** (Code Review) | Backend Lead | **Bug Fix** | Clear bug, no architecture change — but payment-critical, requires thorough review |
| **TICKET-007** Job Tenant Context | **YES** | Platform Lead / Architect | **Cross-Cutting Change** | Affects ALL background jobs — wide blast radius, feature flag required |
| **TICKET-008** Migration Rollback | **NO** (Code Review) | Database Lead | **Operational Improvement** | Adds safety net, no forward behavior change |
| **TICKET-009** Infra Authority | **YES** | DevOps Lead / Architect | **Deployment Config** | Designates production config — affects all environments |
| **TICKET-010** Raw SQL Audit | **NO** (Code Review per file) | Backend Lead | **Incremental Fixes** | File-by-file, each reviewable independently |
| **TICKET-011** Redis Cache Key | **NO** (Code Review) | Backend Lead | **Bug Fix** | Low risk, cache-only change |
| **TICKET-012** FreeRADIUS Multi-Tenant Auth | **YES** | Network Lead / Architect | **Auth Model Change** | Changes how tenants resolved in RADIUS — breaking for existing multi-tenant deployments |
| **TICKET-013** Citus CI Integration | **NO** (Code Review) | DevOps Lead | **CI Improvement** | Adds test coverage, no production change |
| **TICKET-014** Duplicate Timestamp | **NO** (Code Review) | Database Lead | **Trivial Fix** | Filename rename only |
| **TICKET-015** ClickHouse Tenant Isolation | **NO** (Code Review) | Analytics Lead | **Data Isolation** | Analytics-only, no billing impact |
| **TICKET-016** API Token Rotation | **YES** | Security Lead / Product Owner | **Security Policy** | Adds token expiry — affects all API consumers, requires communication |
| **TICKET-017** Concurrent Idempotency Test | **NO** (Code Review) | QA Lead | **Test Addition** | No production code change |
| **TICKET-018** Observability Alerts | **NO** (Code Review) | DevOps Lead | **Operational** | Config only |
| **TICKET-019** Documentation Sync | **NO** (Code Review) | Tech Writer / Leads | **Documentation** | No code change |
| **TICKET-020** Prototype Cleanup | **NO** (Code Review) | Architect | **Housekeeping** | Archive/delete unused code |

---

## Approval Workflow

### For Tickets Requiring Explicit Approval:

1. **Prepare Approval Request** (by implementing engineer):
   - Ticket ID + Title
   - Change Summary (what, why, how)
   - Risk Assessment (blast radius, rollback plan)
   - Test Plan (unit, integration, manual verification)
   - Deployment Plan (feature flag, canary, rollback)
   - Links: PR, test results, verification commands

2. **Review Meeting** (async or sync):
   - Approver reviews request + code changes
   - Question/clarification round (max 24h)
   - Approver posts decision: **APPROVED** / **CHANGES REQUESTED** / **REJECTED**

3. **Approval Record** (in PR description or dedicated issue):
   ```
   APPROVAL: TICKET-002
   Approver: @network-lead
   Date: 2026-12-XX
   Conditions: 
     - Feature flag 'freeradius_ssha_auth' required
     - Canary deploy to 1 NAS first
     - Rollback plan documented in RUNBOOK-002
   ```

4. **Merge Gate:** PR requires approval checkbox from designated approver

### For Tickets NOT Requiring Explicit Approval:
- Standard code review (2 reviewers minimum)
- CI must pass
- No additional gate

---

## Approval Request Templates

### Template: Schema Migration (TICKET-003, 004, 005)
```markdown
## APPROVAL REQUEST: TICKET-XXX

**Change Type:** Database Schema Migration
**Affected Tables:** `radacct` / `radcheck` / `radreply` / `nas`
**Migration Files:** `2026_12_09_000003...`, `2026_12_09_000004...`

### What
- Change distribution column / primary key / table type
- Run on production Citus cluster

### Why
- [Reference ticket: CITUS-001/002/003]

### Risk Assessment
- **Blast Radius:** All RADIUS authentication / accounting
- **Data Volume:** ~X million radacct rows, ~Y thousand radcheck rows
- **Downtime Required:** Estimated Z minutes (migration + verification)
- **Rollback:** `down()` implemented / Manual procedure documented at [link]

### Test Plan
- [ ] Fresh Citus cluster: migration applies clean
- [ ] 100K row dataset: migration completes in <5min
- [ ] `DistributedSchemaTest` passes post-migration
- [ ] `radtest` verification: auth + acct + CoA
- [ ] Rollback test: migrate → rollback → migrate

### Deployment Plan
1. Enable feature flag `citus_migration_XXX` (if applicable)
2. Maintenance window: [DATE/TIME UTC]
3. Run migration on coordinator
4. Verify `pg_dist_partition` + shard counts
5. Run `radtest` smoke test
6. Disable maintenance mode

### Approver: @database-lead
**Decision:** ☐ APPROVED ☐ CHANGES REQUESTED ☐ REJECTED
**Conditions:** ________________
**Date:** ________________
```

### Template: Protocol Change (TICKET-002, 012)
```markdown
## APPROVAL REQUEST: TICKET-XXX

**Change Type:** Authentication Protocol / Auth Model
**Affected Components:** FreeRADIUS, Laravel RadiusSyncService, NAS devices

### What
- Enable SSHA-Password verification via rlm_pap / Auth-Type System
- OR: Change tenant resolution in RADIUS queries

### Why
- [Reference: FREERADIUS-001 / TENANT-012]

### Risk Assessment
- **Blast Radius:** ALL subscriber authentication (1M-10M)
- **Failure Mode:** Access-Reject for all users if misconfigured
- **Rollback:** Revert FreeRADIUS config + restart (<2min)
- **NAS Impact:** CoA/PoD may need NAS firmware support

### Test Plan
- [ ] Lab: `radtest` with SSHA-Password → Access-Accept
- [ ] Lab: `radtest` wrong password → Access-Reject
- [ ] Lab: Accounting Start/Interim/Stop → radacct populated
- [ ] Lab: CoA Disconnect → NAS terminates session
- [ ] Staging: 1 NAS canary, 100 subscribers, 24h soak
- [ ] Load: 1000 auth/sec sustained, <10ms P99

### Deployment Plan
1. Feature flag `freeradius_ssha_auth` (default OFF)
2. Deploy FreeRADIUS config to staging
3. Enable flag for 1 NAS / 1 tenant
3. Monitor auth success rate (target >99.9%)
4. Gradual rollout: 10% → 50% → 100%
5. Full rollout: remove feature flag

### Approver: @network-lead + @security-lead
**Decision:** ☐ APPROVED ☐ CHANGES REQUESTED ☐ REJECTED
**Conditions:** ________________
**Date:** ________________
```

### Template: Cross-Cutting Platform Change (TICKET-007, 009)
```markdown
## APPROVAL REQUEST: TICKET-XXX

**Change Type:** Platform / Infrastructure Configuration
**Affected:** All background jobs / All deployment environments

### What
- Add tenant context propagation to all queue jobs
- OR: Designate authoritative docker-compose.yml

### Why
- [Reference: REG-007 / REG-006]

### Risk Assessment
- **Blast Radius:** All async processing / All deployments
- **Failure Mode:** Jobs fail silently / Wrong environment deployed
- **Rollback:** Revert trait / Revert compose file reference
- **Feature Flag:** `job_tenant_context` / `infra_authoritative_compose`

### Test Plan
- [ ] Unit: Job trait binds context correctly
- [ ] Integration: Multi-tenant job dispatch test passes
- [ ] Integration: Scheduled commands run per-tenant
- [ ] Staging: Full job queue processing 1h soak
- [ ] Deploy: `docker compose -f infra/docker-compose.yml` staging deploy

### Deployment Plan
1. Feature flag OFF by default
2. Enable per job (one PR per job) with canary
3. Monitor job success rate, tenant isolation
4. Full enable after all jobs migrated
5. Remove flag

### Approver: @platform-lead + @architect
**Decision:** ☐ APPROVED ☐ CHANGES REQUESTED ☐ REJECTED
**Conditions:** ________________
**Date:** ________________
```

### Template: Security Policy (TICKET-016)
```markdown
## APPROVAL REQUEST: TICKET-016

**Change Type:** Security Policy / API Contract
**Affected:** All API consumers (mobile apps, partners, internal tools)

### What
- Add API token expiry (default 90 days)
- Add token rotation command

### Why
- [Reference: Security best practice, compliance]

### Risk Assessment
- **Blast Radius:** All API integrations
- **Failure Mode:** Expired tokens → 401 Unauthorized
- **Migration:** Existing tokens get expiry date + rotation schedule
- **Communication:** 30-day notice to all API consumers required

### Test Plan
- [ ] Unit: Token expiry check returns 401
- [ ] Unit: Rotation command generates new token, invalidates old
- [ ] Integration: Mobile app handles 401 → re-auth flow
- [ ] Load: Rotation command processes 10K users <5min

### Deployment Plan
1. Add expiry column with default NULL (no immediate expiry)
2. Deploy middleware with expiry check (NULL = no expiry)
3. Backfill expiry dates for existing tokens (90 days from now)
4. Enable expiry enforcement (feature flag)
5. Notify API consumers (email, dashboard banner)
6. Run rotation command on schedule

### Approver: @security-lead + @product-owner
**Decision:** ☐ APPROVED ☐ CHANGES REQUESTED ☐ REJECTED
**Conditions:** ________________
**Date:** ________________
```

---

## Emergency Override

**For critical production incidents only:**

If a P0 ticket fix is needed **immediately** and approver unavailable:
1. Two senior engineers (Lead + one other) can jointly authorize
2. Must document: "EMERGENCY OVERRIDE - Approver unavailable, incident #[NUMBER]"
3. Full approval review within 24 hours
4. If review rejects: immediate rollback

**Emergency Contacts:**
- Architect: [Name/Contact]
- Database Lead: [Name/Contact]
- Network Lead: [Name/Contact]
- Security Lead: [Name/Contact]
- DevOps Lead: [Name/Contact]

---

## Approval Tracking Dashboard

| Ticket | Status | Requested | Approver | Decision | Date | Conditions |
|--------|--------|-----------|----------|----------|------|------------|
| TICKET-001 | PENDING | — | @devops-lead | — | — | — |
| TICKET-002 | PENDING | — | @network-lead @security-lead | — | — | — |
| TICKET-003 | PENDING | — | @database-lead @architect | — | — | — |
| TICKET-004 | PENDING | — | @database-lead | — | — | — |
| TICKET-005 | PENDING | — | @network-lead @database-lead | — | — | — |
| TICKET-007 | PENDING | — | @platform-lead @architect | — | — | — |
| TICKET-009 | PENDING | — | @devops-lead @architect | — | — | — |
| TICKET-012 | PENDING | — | @network-lead @architect | — | — | — |
| TICKET-016 | PENDING | — | @security-lead @product-owner | — | — | — |

**All approvals must be recorded before merge.** No exceptions for P0/P1 approval-required tickets.