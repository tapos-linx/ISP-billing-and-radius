# Prioritized Remediation Roadmap

## Overview

This roadmap consolidates all Stage 1 audit findings and CI/CD root causes into a single prioritized action plan. Remediation items are classified by **Priority (P0–P2)**, **Effort (E: Low/Medium/High)**, and **Dependency** on other fixes. The complete remediation must be executed in order since later items depend on earlier foundations.

**Scale Assumption**: 10,000,000 subscribers, 128 Citus shards, CRC32 distribution on `tenant_id`/`subscriber_id`.

---

## P0 — Critical (Must Fix Before Production)

| # | Remediation | Classification | Effort | Dependencies | Target Completion |
|---|-------------|----------------|--------|--------------|-------------------|
| P0-1 | **Consolidate Dual Workflows** — Delete `ci-quality-and-test.yml`, merge all jobs into single `ci.yml` workflow. RC-001 (dual workflow conflict), RC-010 (redundant workflow). | **REJECTED** (CI runs in parallel, port contention, 2x cost) | Medium | RC-002, RC-003 (must be inside consolidated workflow) | **Sprint 1** |
| P0-2 | **Fix PHPStan Failure Suppression** — Remove `|| true` from `ci.yml:74`, add `Check PHPStan Results` step that fails build on errors. RC-002. | **CONFIRMED BROKEN** (type errors never block merge) | Low | P0-1 (workflow consolidation) | **Sprint 1** |
| P0-3 | **Fix Artifact Upload Steps** — Move orphan artifact upload steps into their parent jobs (`phpunit-test-evidence` into `unit-and-feature-tests`, `phpstan-evidence` into `lint-and-static-analysis`). RC-003. | **CONFIRMED BROKEN** (zero artifacts uploaded) | Low | P0-1 (workflow consolidation) | **Sprint 1** |
| P0-4 | **Fix Secret Interpolation Syntax** — Replace all `${DB_PASSWORD}`, `${RADIUS_SECRET}` with `${{ secrets.DB_PASSWORD }`, `${{ secrets.RADIUS_SECRET }}` in all workflows. RC-008. | **CONFIRMED BROKEN** (containers start with empty passwords) | Low | None (can fix immediately) | **Sprint 1** |
| P0-5 | **Add Citus Cluster to CI** — Add `citus_master`/`citus_worker_1`/`citus_worker_2` services to `unit-and-feature-tests` job. Run migrations `2026_12_09_000003` and `2026_12_09_000004`. Verify `create_distributed_table`. RC-006. | **CRITICAL GAP** (Citus never provisioned, distributed schema tests always skip) | High | P0-1 (workflow consolidation), P0-4 (secrets) | **Sprint 2** |
| P0-6 | **Add FreeRADIUS Auth Test to E2E** — Add `radtest` SSHA authentication test to `e2e-integration-test` job. Wait for FreeRADIUS port 1812, insert test user, validate Access-Accept/Reject. RC-007. | **CRITICAL GAP** (no radtest in any workflow) | Medium | P0-1 (workflow consolidation), P0-5 (Citus must be running) | **Sprint 2** |

---

## P1 — High (Should Fix Before First Production Deploy)

| # | Remediation | Classification | Effort | Dependencies | Target Completion |
|---|-------------|----------------|--------|--------------|-------------------|
| P1-1 | **Fix E2E Stack — Authoritative Docker Compose** — Ensure `infra/docker-compose.yml` Laravel service port matches healthcheck (port 8000 container / 8001 host mapping). Fix healthcheck wait loop timeout. RC-004. | **CONFIRMED BROKEN** (E2E never passes in CI due to port mismatch) | Medium | P0-1 (workflow consolidation, since E2E needs Citus + Laravel) | **Sprint 2** |
| P1-2 | **Fix Database Initialization** — `unit-and-feature-tests` should run Laravel migrations *after* Citus extensions, not stage1 SQL only. Remove stage1 SQL loop or make it Citus-compatible. RC-005. | **CONFIRMED BROKEN** (schema mismatch, Citus distr never tested) | Medium | P0-5 (Citus cluster provisioning) | **Sprint 2** |
| P1-3 | **Add BTRC Audit Log Validation** — Ensure `btrc_audit_logs` table inserts are tested in unit tests. Verify `retained_until => now+730d` policy. RC-007 (related to audit coverage). | **PARTIAL** (audit logging implemented but not tested in CI) | Medium | P0-6 (FreeRADIUS auth test adds coverage) | **Sprint 3** |

---

## P2 — Medium (Fix in Next CI/CD Iteration)

| # | Remediation | Classification | Effort | Dependencies | Target Completion |
|---|-------------|----------------|--------|--------------|-------------------|
| P2-1 | **Fix Cleanup Safety** — Remove `-v` flag from docker compose down steps in CI. Use only `--remove-orphans`. Document volume preservation policy. RC-009. | **CONFIRMED RISK** (`-v` destroys Citus/Redis/ClickHouse data) | Low | P0-1 (workflow consolidation) | **Sprint 3** |
| P2-2 | **Add Prometheus Alerting Rules** — Verify `bss_payments_processed_total{status="rejected"}` > 0 in 5m alerts, `bss_webhook_processing_duration_seconds` p99 > 2s alerts. RC-010 (related monitoring gap). | **DESIGNED ONLY** (metrics configured, alerts not validated in CI) | Medium | P0-2 (PHPStan fix enables metric schema changes) | **Sprint 4** |
| P2-3 | **Add DistributedSchemaTest Execution** — Ensure `DistributedSchemaTest::test_citus_distribution_when_pgsql_available()` runs against real Citus (not skipped). Add `@runInPlace` or tagged selector. RC-006. | **IMPLEMENTED UNTESTED** (test exists but Citus not provisioned) | Medium | P0-5 (Citus cluster provisioning) | **Sprint 3** |

---

## P3 — Low (Ongoing Enhancement)

| # | Remediation | Classification | Effort | Dependencies | Target Completion |
|---|-------------|----------------|--------|--------------|-------------------|
| P3-1 | **Add Integration Test for MFS Webhook HMAC Rotation** — End-to-end test that rotates secrets via `php artisan mfs:rotate-secrets both` and verifies webhook processing continues with dual-key overlap. RC-010 (related workflow enhancement). | **DESIGNED ONLY** (rotation procedure documented, not tested) | High | P0-2 (PHPStan), P1-2 (DB init) | **Sprint 5** |
| P3-2 | **Add Containerlab Carrier Drill** — Replace Containerlab drill with available GitHub Actions alternatives, or document self-hosted runner requirement. RC-007 (related to Carrier Pilot Drill). | **MOCKED** (requires nested virtualization, not available in GitHub Actions) | High | None | **Sprint 5** |
| P3-3 | **Add Cross-Workflow Artifact Passing** — Pass PHPStan report, coverage.xml, and Citus test results between jobs via artifacts or uploads. | **DESIGNED ONLY** | Medium | P0-3 (artifact upload fix) | **Sprint 4** |

---

## Summary Classification Table

| Priority | Count | Classification Range |
|----------|-------|----------------------|
| **P0** | 6 | Critical — blocks production deployment |
| **P1** | 3 | High — must fix before first deploy |
| **P2** | 3 | Medium — fix in next CI/CD iteration |
| **P3** | 3 | Low — ongoing enhancement |

**Total Remediation Items**: 15

---

## Execution Timeline

| Sprint | Duration | Focus |
|--------|----------|-------|
| **Sprint 1** (Weeks 1–2) | P0-1 through P0-5 | Workflow consolidation, PHPStan fix, artifact uploads, secret syntax cleanup |
| **Sprint 2** (Weeks 3–4) | P0-6, P1-1, P1-2, P1-3 | Citus cluster, FreeRADIUS auth test, E2E stack fixes, DB initialization |
| **Sprint 3** (Weeks 5–6) | P2-1, P2-3, P3-2 | Cleanup safety, DistributedSchemaTest validation, Carrier Drill alternative |
| **Sprint 4** (Weeks 7–8) | P2-2, P3-3 | Prometheus alerting, cross-workflow artifact passing |
| **Sprint 5** (Weeks 9–10) | P3-1, P3-2 | MFS rotation integration test, Containerlab drill alternative |

---

## Verification Checklist (Post-Remediation)

- [ ] Single workflow file: `.github/workflows/ci.yml` only (deleted `ci-quality-and-test.yml`)
- [ ] PHPStan failures block merge (no `|| true`, Check PHPStan Results step passes on errors)
- [ ] All artifact upload steps nested inside their parent jobs
- [ ] All secret references use `${{ secrets.NAME }}` syntax (grep confirms zero `${DB_PASSWORD}` patterns)
- [ ] Citus cluster provisioned in `unit-and-feature-tests` (3 services: master + 2 workers)
- [ ] `create_distributed_table` verified in migration step
- [ ] `DistributedSchemaTest` runs against real Citus (no skip on PostgreSQL with Citus)
- [ ] `radtest` SSHA authentication test in `e2e-integration-test` job
- [ ] `infra/docker-compose.yml` Laravel port 8000 matches healthcheck `http://127.0.0.1:8000/api/v1/health`
- [ ] Docker cleanup removes `--v` flag, only `--remove-orphans`
- [ ] Required secrets documented: `DB_PASSWORD`, `RADIUS_SECRET`, `BKASH_SECRET`, `NAGAD_SECRET`, `SSLCOMMERZ_SECRET`
- [ ] E2E job uses `github.event_name == 'workflow_dispatch'` (manual only until stable)
- [ ] `btrc_audit_logs` table schema and 2-year retention validated in unit tests

---

*Roadmap generated from baseline HEAD SHA: `3cc9be4e309406b370d4df72cf8c58182c7ba8b1`. All findings cross-referenced against `.github/workflows/ci.yml`, `audit/STAGE2_CICD_ROOT_CAUSE_REPORT.md`, `audit/PAYMENT_SECURITY_AUDIT.md`, `audit/MULTI_TENANT_SECURITY_AUDIT.md`, `audit/DATABASE_ARCHITECTURE_AUDIT.md`, `audit/MASTER_ENTERPRISE_AUDIT.md`, and Stage 1 SQL/migrations repository state.*

---
*Next review: After Sprint 1 completion (Week 2), reassess P0 items before proceeding to Sprint 2.*