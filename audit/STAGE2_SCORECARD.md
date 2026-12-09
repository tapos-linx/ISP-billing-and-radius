# STAGE 2 — ENTERPRISE SCORECARD

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Baseline Commit:** 009909ac05f71f56be0870ea9deb2107bce0270d (NOT independently verified — scores marked NOT VERIFIED)
**Scoring:** 0-5 scale (0=Absent, 1=Designed, 2=Partial, 3=Implemented, 4=Tested, 5=Production-Hardened)
**Evidence Standard:** Source code + test files + config inspection only. NO runtime benchmarks.

---

## Scorecard Summary

| # | Category | Previous (Baseline) | Current (Verified) | Delta | Confidence |
|---|----------|---------------------|-------------------|-------|------------|
| 1 | Repository Structure | NOT VERIFIED | **4** | — | HIGH |
| 2 | Backend Implementation | NOT VERIFIED | **4** | — | HIGH |
| 3 | Frontend Functionality | NOT VERIFIED | **2** | — | MEDIUM |
| 4 | Android Application | NOT VERIFIED | **2** | — | MEDIUM |
| 5 | Database Integrity | NOT VERIFIED | **4** | — | HIGH |
| 6 | Citus Architecture | NOT VERIFIED | **2** | — | MEDIUM |
| 7 | RADIUS Integration | NOT VERIFIED | **2** | — | MEDIUM |
| 8 | Payment Security | NOT VERIFIED | **4** | — | HIGH |
| 9 | Multi-Tenant Isolation | NOT VERIFIED | **3** | — | HIGH |
| 10 | Vendor Interoperability | NOT VERIFIED | **2** | — | MEDIUM |
| 11 | Docker Architecture | NOT VERIFIED | **2** | — | HIGH |
| 12 | CI/CD | NOT VERIFIED | **1** | — | HIGH |
| 13 | Automated Testing | NOT VERIFIED | **3** | — | HIGH |
| 14 | Observability | NOT VERIFIED | **2** | — | MEDIUM |
| 15 | Backup & DR | NOT VERIFIED | **2** | — | MEDIUM |
| 16 | Performance | NOT VERIFIED | **1** | — | LOW |
| 17 | Deployment Readiness | NOT VERIFIED | **2** | — | MEDIUM |
| **TOTAL** | | **NOT VERIFIED** | **49/85 (58%)** | — | — |

---

## Detailed Category Scores

### 1. Repository Structure — **4/5** ✅
**Evidence:**
- Logical separation: `backend/`, `infra/`, `deploy/`, `mobile/`, `audit/`, `stage1/`, `docs/`
- Clear Laravel 11 structure in `backend/` (app/, config/, database/, routes/, tests/)
- Infrastructure as Code: Docker, Kubernetes, Terraform, Ansible, Helm
- Documentation in `docs/` + `audit/` + root markdown files
**Gaps:** Prototype directories (`stage2-5/`, `app/`, `src/`, `ai_agent/`) pollute root
**Baseline:** NOT VERIFIED

### 2. Backend Implementation — **4/5** ✅
**Evidence:**
- 100+ Service classes with clear contracts/interfaces
- 50+ Model classes with traits (BelongsToTenant, scopes)
- 6 Policies + RbacService (6 roles, 60+ permissions)
- 20+ Jobs with queue partitioning
- 15+ Console Commands for operations
- Events/Observers for audit trail
- Middleware: Auth, Tenant, Replay Protection, Rate Limiting
**Gaps:** Some services large (MfsWebhookController 339 lines), raw SQL in jobs
**Baseline:** NOT VERIFIED

### 3. Frontend Functionality — **2/5** ⚠️
**Evidence:**
- Filament v3 Admin Panel: 4 Resources (Invoice, Nas, Subscriber, Tenant) + Widgets
- Vue/Inertia pages: Portal, SelfCare, Hotspot, NOC Dashboard
- React Native mobile app in `mobile/` (separate from Kotlin `app/`)
- Tailwind + SB Networks cyber-glass theme
**Gaps:** No frontend test coverage visible, two mobile codebases (Kotlin + React Native), Vue/React mix
**Baseline:** NOT VERIFIED

### 4. Android Application — **2/5** ⚠️
**Evidence:**
- Kotlin app in `app/` with 15+ screens (NOC, CoA, Webhook Monitor, Subscriber Console)
- Jetpack Compose UI, ViewModels, Repository pattern
- API client with CloudRun/Gemini integration
- Build configs: Gradle KTS, ProGuard, signing
**Gaps:** No test evidence (only ExampleUnitTest/ExampleInstrumentedTest), separate React Native app in `mobile/`, no CI for Android
**Baseline:** NOT VERIFIED

### 5. Database Integrity — **4/5** ✅
**Evidence:**
- 24 Migrations covering billing, network, compliance, Citus
- Composite PKs with tenant_id for all distributed tables
- Composite UKs for business keys (username, trx_id, isp_bin_number)
- Append-only triggers on `billing_audit_logs`
- Double-entry ledger with DR/CR balance enforcement
- Partition maintenance commands for radacct
- Reference tables for dimension data (tenants, tariffs, nas)
**Gaps:** FK constraints on distributed tables unverified, migration down() missing for Citus
**Baseline:** NOT VERIFIED

### 6. Citus Architecture — **2/5** ❌
**Evidence:**
- Migration 000003: 128-shard design, co-location groups, reference tables
- Migration 000004: Composite PK/UK enforcement
- SHARD_COUNT constant, drift normalization logic
**Critical Gaps:**
- radacct distribution column mismatch (tenant_id vs subscriber_id) → broken co-location
- Shard count conflict: 128 (migration) vs 256 (SQL init)
- radcheck/radreply PK missing distribution column (subscriber_id) → Citus 12.1 reject
- nas table distributed not reference → breaks FreeRADIUS client loading
- No migration rollback (down() = no-op)
- No CI integration test against real Citus
**Baseline:** NOT VERIFIED (Citus not in baseline)

### 7. RADIUS Integration — **2/5** ❌
**Evidence:**
- Laravel: RadiusSyncService writes {SSHA} to radcheck, purges Cleartext-Password
- RadiusCoaService sends RFC 5176 PoD
- RadcheckPasswordHashingTest verifies Laravel-side hashing
**Critical Gaps:**
- FreeRADIUS missing `rlm_pap` + `Auth-Type := System` for SSHA verification
- Missing `sites-available/default` and `sites-available/coa`
- No `radtest` in CI or verification scripts
- SQL queries tenant-scoped but username not globally unique → cross-tenant auth risk
- FreeRADIUS config drift: `infra/` vs `stage1/` (different paths, DBs, queries)
**Baseline:** NOT VERIFIED

### 8. Payment Security — **4/5** ✅
**Evidence:**
- SSLCOMMERZ: HMAC verify_sign, Redis SETNX idempotency, double-entry ledger
- MFS (bKash/Nagad): Dual-key rotation support, replay protection middleware
- WebhookIdempotencyService: Redis + DB fallback, HMAC verification
- DoubleEntryLedgerService: DR Cash/CR AR, audit trail
- BTRC audit logs with 730-day retention
**Gaps:** SSLCOMMERZ hardcoded tenant_id=1 (TICKET-006), concurrent idempotency untested
**Baseline:** NOT VERIFIED

### 9. Multi-Tenant Isolation — **3/5** ⚠️
**Evidence:**
- TenantScope global scope on all tenant models
- BelongsToTenant write guard with anti-spoof
- RbacService cross-tenant resource blocking
- 6 Filament policies using RbacService
- API middleware binds tenant context, blocks cross-tenant X-Tenant-ID
- Tests: MultiTenancyAndRbacTest (9 tests), FilamentResourceAuthorizationTest, UnauthenticatedDestructiveRoutesTest
**Critical Gaps:**
- Raw SQL in 12+ jobs/commands bypasses TenantScope
- Scheduled commands run without tenant context
- Redis cache key `radius:auth:{username}` no tenant prefix
- ClickHouse ingest no tenant filter
- Webhook processing (SSLCOMMERZ) hardcoded tenant
**Baseline:** NOT VERIFIED

### 10. Vendor Interoperability — **2/5** ⚠️
**Evidence:**
- 7 Router Drivers: MikroTik, Cisco, Huawei, Juniper, Accel-PPP, OLT TR-069, BDCOM
- 5 OLT Drivers: BDCOM, CData, Huawei, VSOL, ZTE
- Driver Factory + Interface + DryRunDriverTestCase for mock testing
- Unit tests for all 12 drivers (MOCKED only)
**Gaps:** 
- **ZERO PHYSICALLY_VERIFIED or LAB_VERIFIED** — all MOCKED
- No Containerlab CI integration (nested virt unavailable)
- No live NAS test evidence
**Baseline:** NOT VERIFIED

### 11. Docker Architecture — **2/5** ❌
**Evidence:**
- 3 docker-compose.yml files with different architectures
- `infra/docker-compose.yml`: Citus + Redis cluster + single FreeRADIUS (production candidate)
- `stage1/docker-compose.yml`: Single PG + Redis + FreeRADIUS (used in CI)
- Root `docker-compose.yml`: PG replication + Redis Sentinel + 2 FreeRADIUS + HAProxy (legacy)
- Secrets via Docker secrets (bind mount ./secrets)
- Healthchecks on all services
**Critical Gaps:**
- No authoritative production config designated
- Port collisions across environments (5432/5434/5435, 6379/6380/6381, 1812/1814/1816)
- CI validates all 3 but uses stage1 for tests
- No multi-stage Dockerfile optimization evidence
**Baseline:** NOT VERIFIED

### 12. CI/CD — **1/5** ❌
**Evidence:**
- Two workflows with identical triggers (ci.yml, ci-quality-and-test.yml)
- PHPStan suppressed with `|| true`
- Artifact upload steps detached from jobs (YAML structure error)
- Secret interpolation uses `${VAR}` not `${{ secrets.VAR }}`
- E2E uses wrong docker-compose (infra vs stage1)
- No Citus in CI, no radtest, no FreeRADIUS protocol test
- Cleanup uses `-v` (destroys volumes)
**Only Positive:** Secret scanning (Gitleaks), Pint, Trivy, A2UI tests defined
**Baseline:** NOT VERIFIED

### 13. Automated Testing — **3/5** ⚠️
**Evidence:**
- 50+ Test classes in `backend/tests/`
- Coverage: Auth (token hashing, 2FA), Multi-tenancy (9 tests), Citus schema, RADIUS (SSHA, CoA), Payments (SSLCOMMERZ, MFS), Network drivers (12 mock tests), Filament policies, Security (P0RemediationTest)
- DryRunDriverTestCase for vendor mock testing
- PHPUnit + PCOV coverage configured
**Gaps:**
- No Citus integration test (skips on SQLite)
- No FreeRADIUS protocol test (radtest)
- No E2E payment→auth→CoA flow test
- No multi-tenant job/cache/ClickHouse isolation tests
- No concurrent idempotency test
**Baseline:** NOT VERIFIED

### 14. Observability — **2/5** ⚠️
**Evidence:**
- PrometheusMetricsService with counters/histograms
- Grafana dashboard JSON (isp_noc_sla_dashboard.json)
- Prometheus config + alert rules (isp_sla_alerts.yml)
- Loki + Promtail config for logs
- Health endpoints: `/api/v1/health`, `/api/v1/portal/status`, `/api/v1/metrics`
**Gaps:**
- No CI validation of Prometheus/Grafana configs
- No distributed tracing (OpenTelemetry/ADOT)
- No alert firing tests
- Health endpoint doesn't check dependencies (DB, Redis, CH)
**Baseline:** NOT VERIFIED

### 15. Backup & Disaster Recovery — **2/5** ⚠️
**Evidence:**
- pgBackRest config (infra/ha/pgbackrest.conf)
- Encrypted backup/restore scripts (scripts/backup_database_encrypted.sh)
- MinIO S3 for backup storage (docker-compose.yml)
- DR drill commands: RunCarrierPilotDrillCommand, RunContainerlabDrillCommand
- Geo-redundancy docs: GEO_REDUNDANCY_DR_RUNBOOK.md
**Gaps:**
- No restore verification test
- No RTO/RPO measurement
- Backup scripts not in CI
- pgBackRest not in docker-compose (only in Ansible/K8s)
**Baseline:** NOT VERIFIED

### 16. Performance — **1/5** ❌
**Evidence:**
- Capacity claims in CLAUDE.md (1M-10M, <0.4ms Redis, <10ms auth)
- CAPACITY_BENCHMARK_PLAN.md exists
**Gaps:**
- **ZERO BENCHMARKS RUN** — all claims NOT VERIFIED
- No synthetic load tests
- No radtest latency measurements
- No Citus shard performance data
- No queue throughput metrics
**Baseline:** NOT VERIFIED

### 17. Deployment Readiness — **2/5** ⚠️
**Evidence:**
- Multiple deployment paths: Docker Compose, Kubernetes, Terraform/GCP, Ansible, Helm
- Deployment scripts: vibe-deploy.sh/.ps1, billing-t-d scripts
- DEPLOY_QUICKSTART.md (3-step guide)
- Monitoring stack defined
- Secrets management via Docker secrets
**Critical Gaps:**
- No authoritative deployment config (3 docker-composes)
- CI/CD broken (cannot validate deploy)
- FreeRADIUS protocol unverified
- Citus migration unsafe (no rollback, shard conflicts)
- Multi-tenant gaps in jobs/cache/webhooks
- No production deployment validated
**Baseline:** NOT VERIFIED

---

## Scorecard Methodology Notes

1. **Previous Baseline Scores:** Marked **NOT VERIFIED** because the baseline commit (009909a) was not independently audited in this session. The Stage 1 review by Nemotron 3.5 Super VL was not verified against source.

2. **Current Scores:** Based on **static source code inspection only** — no containers started, no benchmarks run, no live integration tests executed.

3. **Evidence Standard:** 
   - Score 5: Production-hardened with incident history, chaos engineering, verified failover
   - Score 4: Implemented + automated tests passing + config validated
   - Score 3: Implemented + unit tests + some gaps
   - Score 2: Designed/Partial + significant gaps
   - Score 1: Designed only or broken
   - Score 0: Absent

4. **Confidence Levels:**
   - HIGH: Direct source evidence, multiple test files
   - MEDIUM: Source evidence but gaps in test/integration
   - LOW: Claims without implementation evidence

---

## Critical Path to Production Readiness

| Category | Current | Target | Blockers |
|----------|---------|--------|----------|
| Citus Architecture | 2 | 4 | TICKET-003, 004, 005, 008, 013 |
| RADIUS Integration | 2 | 4 | TICKET-002, 012 |
| CI/CD | 1 | 4 | TICKET-001 |
| Multi-Tenant Isolation | 3 | 4 | TICKET-006, 007, 010, 011 |
| Docker Architecture | 2 | 4 | TICKET-009 |
| Performance | 1 | 3 | Benchmarks required |
| Deployment Readiness | 2 | 4 | All above + validation |

**Estimated Weeks to Production-Ready (Score ≥4 all categories):** 4-6 weeks with dedicated team