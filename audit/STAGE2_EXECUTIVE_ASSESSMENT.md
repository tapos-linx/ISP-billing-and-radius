# STAGE 2 — EXECUTIVE ASSESSMENT

**Repository:** https://github.com/tapos-linx/ISP-billing-and-radius
**Audit Date:** 2026-12-09
**Auditor:** Principal Enterprise Architect (Nemotron 3 Ultra)
**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1 (main branch)
**Previously Reviewed Baseline:** 009909ac05f71f56be0870ea9deb2107bce0270d

---

## Executive Summary

The repository has advanced **3 commits beyond the previously reviewed baseline** with significant security hardening, Citus sharding implementation, FreeRADIUS SSHA password alignment, and multi-tenant isolation enforcement. The codebase demonstrates **architectural maturity** for a 1M–10M subscriber carrier-grade BSS/OSS but contains **critical gaps** in CI/CD reliability, Citus deployment safety, FreeRADIUS protocol compatibility, and infrastructure authority that must be remediated before production deployment.

### Key Metrics

| Metric | Value | Confidence |
|--------|-------|------------|
| Commits since baseline | +3 | HIGH |
| Files changed | 192 files (+9,029/-417 lines) | HIGH |
| Test files added | 28 new test classes | HIGH |
| Citus migrations | 2 new (000003, 000004) | HIGH |
| Security policies | 6 new (Invoice, Nas, Payment, Subscriber, Tenant, User) | HIGH |

---

## Improvement vs Regression Analysis

### ✅ IMPROVEMENTS (vs 009909a baseline)

| Area | Evidence | Status |
|------|----------|--------|
| **API Token Security** | HMAC-SHA256 at-rest hashing (`User::setApiTokenAttribute`, `verifyApiToken`) + migration `2026_12_09_000002` | IMPLEMENTED & TESTED |
| **2FA/TOTP** | `TotpService`, `TwoFactorTest`, migration `2026_12_09_000001` | IMPLEMENTED & TESTED |
| **Multi-Tenant Write Guard** | `BelongsToTenant` trait with anti-spoof logic + `TenantScope` global scope | IMPLEMENTED & TESTED |
| **RBAC Policies** | 6 new policies using `RbacService` with cross-tenant blocking | IMPLEMENTED & TESTED |
| **Citus Sharding** | Migration `2026_12_09_000003` (128 shards, composite PKs, reference tables) + `2026_12_09_000004` (composite constraints) | IMPLEMENTED UNTESTED |
| **FreeRADIUS SSHA Alignment** | `RadiusSyncService::hashRadcheckPassword()` writes `{SSHA}` + `RadcheckPasswordHashingTest` | IMPLEMENTED & TESTED |
| **Network Driver Tests** | 7 vendor unit tests (MikroTik, Cisco, Huawei, Juniper, Accel-PPP, OLT TR-069, BDCOM) using `DryRunDriverTestCase` | MOCKED |
| **OLT Drivers** | BDCOM GPON driver added (`BdcomGponDriver.php` + test) | IMPLEMENTED UNTESTED |
| **Payment HMAC Rotation** | `MfsWebhookController::resolveWebhookSecrets()` supports dual-key rotation | IMPLEMENTED UNTESTED |
| **Filament Resources** | Invoice, Nas, Subscriber, Tenant resources with policies | IMPLEMENTED & TESTED |

### ❌ REGRESSIONS / NEW RISKS (vs 009909a baseline)

| Area | Root Cause | Severity |
|------|------------|----------|
| **CI/CD Workflow Overlap** | Two workflows (`ci.yml`, `ci-quality-and-test.yml`) run on identical triggers; both spin up PostgreSQL/Redis/ClickHouse services | P0 |
| **PHPStan Failure Suppression** | `ci.yml:74` runs `phpstan analyse ... \|\| true` — failures never fail the build | P0 |
| **Citus Shard Count Mismatch** | Migration uses 128 shards; `init-citus-shards-complete.sql` uses 256 for `radacct` | P1 |
| **radacct Co-location Broken** | `radacct` distributed by `tenant_id` (256 shards) while other tables co-located on `subscriber_id` (128 shards) — breaks JOIN performance | P1 |
| **FreeRADIUS SSHA Protocol Gap** | Laravel writes `{SSHA}` but FreeRADIUS `queries.conf` lacks `Auth-Type := System` / `rlm_pap` configuration for SSHA verification | P0 |
| **Missing FreeRADIUS Site Configs** | No `sites-available/default` or `sites-available/coa` in repo; entrypoint.sh expects `coa` | P1 |
| **Infrastructure Authority Ambiguity** | 3 docker-compose.yml files (root, `infra/`, `stage1/`) with different images, ports, configs — no documented production authority | P1 |
| **Migration Down = No-op** | Both Citus migrations have empty `down()` — rollback destroys data | P1 |
| **Raw SQL / Queue Job Tenant Scoping** | `TenantScope` only applies to Eloquent; raw SQL in jobs (`IngestAccountingBatchToClickHouseJob`, `ReconcileMfsPaymentsJob`) and scheduled commands unguarded | P1 |
| **ClickHouse Ingest Tenant Leak** | `IngestAccountingBatchToClickHouseJob` uses raw SQL without tenant filtering | P1 |

---

## Verification Status Summary

| Category | Verified State | Confidence |
|----------|----------------|------------|
| Repository Structure | CLEAN — logical separation of backend, infra, deploy, mobile, audit | HIGH |
| Laravel Backend | MATURE — services, policies, middleware, jobs, events well-organized | HIGH |
| Database Migrations | COMPREHENSIVE — 24 migrations covering billing, network, compliance, Citus | HIGH |
| Citus Architecture | PARTIAL — schema defined but shard/co-location mismatch; no benchmark proof | MEDIUM |
| FreeRADIUS Integration | PARTIAL — SSHA hashing implemented but SQL auth path unverified against live protocol | MEDIUM |
| Multi-Tenant Isolation | STRONG — global scope + write guard + RBAC policies; gaps in raw SQL/queues | HIGH |
| Payment Security | GOOD — HMAC, idempotency, double-entry ledger; replay protection middleware | HIGH |
| CI/CD | BROKEN — overlapping workflows, suppressed static analysis, untested E2E stack | LOW |
| Automated Testing | GOOD — 50+ test classes; gaps: Citus integration, FreeRADIUS protocol, E2E | MEDIUM |
| Observability | PARTIAL — Prometheus metrics, Grafana dashboards defined; no distributed tracing | MEDIUM |
| Backup/DR | DEFINED — pgBackRest, encrypted backup scripts; no restore verification tests | MEDIUM |

---

## Top 5 Critical Blockers for Production

1. **CI/CD Pipeline Unreliable** — Fix workflow overlap, enable PHPStan failures, validate E2E test stack
2. **Citus Deployment Unsafe** — Resolve 128 vs 256 shard conflict, fix radacct co-location, add migration down logic
3. **FreeRADIUS SSHA Auth Unverified** — Configure `rlm_pap` + `Auth-Type := System`, add missing site configs, run `radtest` against real FreeRADIUS
4. **Infrastructure Authority Undefined** — Designate single production docker-compose, deprecate others with clear migration path
5. **Raw SQL Tenant Leaks** — Audit all jobs/commands/scripts for explicit tenant scoping

---

## Recommendation

**DO NOT DEPLOY TO PRODUCTION** until P0 blockers (1, 3) are resolved and P1 blockers (2, 4, 5) have approved remediation plans with verification tests. The codebase is **architecturally sound** but **operationally incomplete** for carrier-grade SLA requirements.