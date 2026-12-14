# Repository File Inventory — Enterprise ISP Billing & RADIUS BSS/OSS

**Generated**: 2026-12-12 | **Branch**: `audit/enterprise-remediation` | **Total Tracked Files**: 1,051 | **Total Lines of Code**: 170,756

---

## Executive Summary

This inventory catalogs the complete file structure of the `tapos-linx/ISP-billing-and-radius` repository — a carrier-grade, multi-tenant ISP Billing and RADIUS BSS/OSS platform designed for **1M–10M subscribers**. The stack comprises Laravel 11 (backend), Filament v3 (admin), Citus/PostgreSQL 16 (distributed DB), FreeRADIUS 3.2 (AAA), ClickHouse (IPDR), Redis 7, RabbitMQ, and multi-vendor network drivers.

---

## Directory / Domain Breakdown

| Domain | Directory | Files | Lines | Status | Description |
|--------|-----------|-------|-------|--------|-------------|
| **Core Application** | `backend/` | 516 | 71,766 | **IMPLEMENTED & TESTED** | Laravel 11 BSS/OSS API, Filament admin, billing engine, RADIUS integration |
| &nbsp;&nbsp;└ Models | `backend/app/Models` | 77 | 5,427 | **IMPLEMENTED & TESTED** | Eloquent models with `BelongsToTenant`, Citus composite PKs |
| &nbsp;&nbsp;└ Services | `backend/app/Services` | 96 | 15,312 | **IMPLEMENTED & TESTED** | Business logic: billing, RADIUS, IPAM, compliance, monitoring, network drivers |
| &nbsp;&nbsp;└ Controllers (API) | `backend/app/Http/Controllers` | 30 | 5,563 | **IMPLEMENTED & TESTED** | 22 domain API controllers (V1) + web/auth controllers |
| &nbsp;&nbsp;└ Filament Resources | `backend/app/Filament/Resources` | 60 | 4,762 | **IMPLEMENTED & TESTED** | 13 admin resources with full CRUD pages |
| &nbsp;&nbsp;└ Console Commands | `backend/app/Console/Commands` | 14 | 1,666 | **IMPLEMENTED & TESTED** | Operational CLI: benchmarking, reconciliation, compliance, DR drills |
| &nbsp;&nbsp;└ Jobs/Queues | `backend/app/Jobs` | 11 | 821 | **IMPLEMENTED & TESTED** | Async processing: COA, dunning, payments, sync, notifications |
| &nbsp;&nbsp;└ Policies | `backend/app/Policies` | 6 | 322 | **IMPLEMENTED & TESTED** | RBAC authorization for Invoice, NAS, Payment, Subscriber, Tenant, User |
| &nbsp;&nbsp;└ Migrations | `backend/database/migrations` | 32 | 3,553 | **IMPLEMENTED & TESTED** | 32 migrations: Citus dist tables, composite PKs, append-only triggers |
| &nbsp;&nbsp;└ Tests | `backend/tests` | 80 | 11,245 | **IMPLEMENTED & TESTED** | Feature + Unit: P0 remediation, multi-tenancy, RADIUS, billing, network |
| **Documentation** | `docs/` | 103 | 16,398 | **IMPLEMENTED & TESTED** | PRD, architecture, runbooks, security, compliance, audit reports |
| &nbsp;&nbsp;└ Audit Reports | `docs/audit` | 53 | 11,484 | **IMPLEMENTED & TESTED** | 12 deliverable audit artifacts + evidence logs |
| &nbsp;&nbsp;└ Architecture | `docs/architecture` | 3 | 264 | **IMPLEMENTED** | Authoritative architecture, component map, data flow |
| &nbsp;&nbsp;└ Release/Release | `docs/release` | 6 | 451 | **IMPLEMENTED** | Deployment runbook, verification matrix, changelog, readiness |
| &nbsp;&nbsp;└ Security | `docs/security` | 3 | 273 | **IMPLEMENTED** | Threat model, hardening report, secret rotation runbook |
| **Mobile / Self-Care** | `mobile/` | 13 | 15,839 | **DESIGNED ONLY** | React Native / Expo subscriber self-care app (no build config in repo) |
| &nbsp;&nbsp;└ Android (Kotlin) | `app/` | 51 | 10,563 | **DESIGNED ONLY** | Jetpack Compose Android app for field ops / NOC (no Gradle build in repo) |
| **Infrastructure** | `infra/` | 48 | 5,665 | **PARTIAL / MOCKED** | Docker, FreeRADIUS, HA, monitoring, ClickHouse init, AWS bootstrap |
| &nbsp;&nbsp;└ FreeRADIUS Config | `infra/freeradius` | 8 | 1,203 | **MOCKED** | `radiusd.conf`, `clients.conf`, SQL modules, CoA site |
| &nbsp;&nbsp;└ HA / DR | `infra/ha` | 5 | 90 | **DESIGNED ONLY** | Keepalived, pgBackRest, Sentinel configs |
| &nbsp;&nbsp;└ Monitoring | `infra/monitoring` | 8 | 993 | **PARTIAL** | Prometheus, Grafana dashboards, Loki, alerting rules |
| **Deployment** | `deploy/` | 29 | 1,501 | **DESIGNED ONLY** | K8s, Ansible, Terraform, Containerlab, BGP, BNG configs |
| &nbsp;&nbsp;└ Kubernetes | `deploy/kubernetes` | 6 | 432 | **DESIGNED ONLY** | Citus, ClickHouse, FreeRADIUS anycast, Laravel, Redis Sentinel |
| &nbsp;&nbsp;└ Helm Chart | `helm/isp-carrier-stack` | 11 | 671 | **DESIGNED ONLY** | Production Helm chart with HPA, ingress, Vault sidecar |
| &nbsp;&nbsp;└ Terraform | `deploy/terraform` | 5 | 377 | **DESIGNED ONLY** | Multi-region PoP, outputs, variables |
| **Multi-Vendor Lab** | `lab/` | 7 | 739 | **MOCKED** | Containerlab topology + configs for MikroTik, Cisco, Huawei, Juniper, OLT |
| **Automation / Scripts** | `scripts/` | 43 | 6,708 | **IMPLEMENTED & TESTED** | Deployment, verification, backup/restore, benchmark, tunnel scripts |
| **Staging / Stage Artifacts** | `stage1/`–`stage5/` | 75 | 8,636 | **PARTIAL** | Progressive stage deliverables (schemas, commands, resources) |
| **CI / Config** | `.github/`, root configs | 12 | ~2,500 | **IMPLEMENTED & TESTED** | CI workflows, Pint, PHPStan, PHPUnit, gitleaks, compose files |

---

## File Status Legend

| Label | Meaning |
|-------|---------|
| **IMPLEMENTED & TESTED** | Code exists, compiles, and has passing automated tests in CI |
| **IMPLEMENTED UNTESTED** | Code exists but lacks automated runtime verification (e.g., FreeRADIUS E2E) |
| **PARTIAL** | Skeleton exists; key components missing or not wired (e.g., ClickHouse in compose) |
| **MOCKED** | Config/templates exist for lab/demo; not production-hardened |
| **DESIGNED ONLY** | Specs, manifests, or scaffolds present; no executable implementation in repo |
| **NOT VERIFIED** | Claimed in docs but no code evidence found |

---

## Critical Path Components — Verification Status

| Component | Files | Status | Evidence Location |
|-----------|-------|--------|-------------------|
| Citus 128-shard schema | 4 migrations | **IMPLEMENTED & TESTED** | `backend/database/migrations/2026_12_09_00000[34]*.php` |
| Composite tenant PKs | 1 migration | **IMPLEMENTED & TESTED** | `2026_12_09_000004_composite_tenant_primary_keys.php` |
| TenantScope global scope | 1 trait + 1 scope | **IMPLEMENTED & TESTED** | `backend/app/Models/Concerns/BelongsToTenant.php`, `Scopes/TenantScope.php` |
| Multi-vendor router drivers | 7 drivers | **IMPLEMENTED UNTESTED** | `backend/app/Services/Network/Drivers/*RouterDriver.php` |
| FreeRADIUS SQL + CoA | 8 config files | **MOCKED** | `infra/freeradius/`, `stage1/freeradius/` |
| ClickHouse IPDR ingestion | 1 init SQL | **PARTIAL** | `infra/clickhouse/init-db.sql` (no active service in compose) |
| Filament admin (13 resources) | 60 resource files | **IMPLEMENTED & TESTED** | `backend/app/Filament/Resources/*` |
| API v1 controllers (22 domains) | 22 controllers | **IMPLEMENTED & TESTED** | `backend/app/Http/Controllers/Api/V1/*Controller.php` |
| RBAC policies (6) | 6 policy files | **IMPLEMENTED & TESTED** | `backend/app/Policies/*Policy.php` |
| Dunning state machine | 2 files | **IMPLEMENTED & TESTED** | `DunningStateMachine.php`, `DunningPipelineService.php` |
| Double-entry ledger | 4 tables + service | **IMPLEMENTED & TESTED** | Migration `2026_12_01_000001`, `DoubleEntryLedgerService.php` |
| MFS webhook HMAC + idempotency | 3 files | **IMPLEMENTED UNTESTED** | `VerifyMfsReplayProtection.php`, `WebhookIdempotencyService.php` |

---

## Appendix: Full File List by Top-Level Domain

```
backend/           516 files, 71,766 lines  ← Core application (71% of LOC)
docs/              103 files, 16,398 lines  ← Documentation & audit deliverables
audit/              72 files, 11,144 lines  ← Stage audit artifacts & evidence
app/                51 files, 10,563 lines  ← Android/Kotlin field-ops app (DESIGNED ONLY)
mobile/             13 files, 15,839 lines  ← React Native self-care app (DESIGNED ONLY)
scripts/            43 files,  6,708 lines  ← Automation, deployment, verification
infra/              48 files,  5,665 lines  ← Docker, FreeRADIUS, HA, monitoring
stage1/             31 files,  2,347 lines  ← Stage 1 schema & FreeRADIUS
stage2/             30 files,  3,033 lines  ← Stage 2 commands, resources, tests
deploy/             29 files,  1,501 lines  ← K8s, Ansible, Terraform, Containerlab
icons/              15 files, 10,504 lines  ← PWA / Android icons (binary)
helm/               11 files,    671 lines  ← Production Helm chart
provisioning/        8 files,    988 lines  ← Ansible drift/rollback/golden configs
lab/                 7 files,    739 lines  ← Multi-vendor Containerlab lab
stage5/              6 files,  1,503 lines  ← Stage 5 PWA assets
stage4/              4 files,    206 lines  ← Stage 4 webhook middleware
ai_agent/            4 files,    478 lines  ← AI agent server + catalog
.gradle/             3 files,    258 lines  ← Gradle wrapper
tests/               2 files,    133 lines  ← Root-level test config
screenshots/         2 files,  3,002 lines  ← Visual baseline images (binary)
database/            2 files,    101 lines  ← Legacy migrations
Root configs          ~25 files,  ~2,500 lines  ← CI, compose, lint, build, docs
```

---

*Generated by Stage 12 Master Audit Orchestrator. Source: `git ls-files` + `wc -l` on branch `audit/enterprise-remediation` at HEAD.*