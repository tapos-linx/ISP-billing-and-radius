# STAGE 2 — UNVERIFIED FINDINGS

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Status:** Claims, configurations, or designs that lack implementation evidence, test validation, or runtime verification

---

## UNVERIFIED: CAPACITY & PERFORMANCE CLAIMS

| Claim | Source | Required Verification | Status |
|-------|--------|----------------------|--------|
| **1M–10M registered subscribers** | `CLAUDE.md:3`, `CAPACITY_BENCHMARK_PLAN.md` | Synthetic benchmark with 10M subscriber records, measuring query latency, memory, shard distribution | **NO BENCHMARK RUN** |
| **100K+ active PPPoE sessions** | `CLAUDE.md:3` | Load test with concurrent RADIUS auth/acct + CoA, measuring Access-Accept latency | **NO LOAD TEST** |
| **<0.4ms Redis Fast-Path lookup** | `CLAUDE.md:3`, `RadiusSyncService::CACHE_TTL_SECONDS` | `redis-cli --latency` or application-level timing under load | **NO MEASUREMENT** |
| **<10ms Access-Accept (P99)** | `stage1/docker-compose.yml:6` comment | `radtest` loop against FreeRADIUS + Citus, 10K iterations | **NO RADTEST IN CI** |
| **10K auth requests/second** | Architecture docs | Locust/k6 script against HAProxy + FreeRADIUS cluster | **NO SCRIPT** |
| **5K accounting packets/second** | Architecture docs | NetFlow/sFlow generator + ClickHouse ingest rate test | **NO TEST** |
| **500 payment callbacks/second** | Architecture docs | Webhook load test with HMAC verification + idempotency + ledger | **NO TEST** |
| **100 concurrent admin users** | Architecture docs | Filament panel load test with multi-tenant queries | **NO TEST** |
| **Analytics ingestion 1M events/min** | `ClickHouse` schema | ClickHouse insert benchmark with `radacct`/`netflow` schema | **NO TEST** |
| **Background job throughput** | `horizon.php`, queue config | Horizon metrics under load: job dispatch, retry, failure rates | **NO TEST** |

---

## UNVERIFIED: CITUS DEPLOYMENT SAFETY

| Claim | Source | Required Verification | Status |
|-------|--------|----------------------|--------|
| **Citus 12.1 on PostgreSQL 16** | `infra/docker-compose.yml:28` `citusdata/citus:12.1.3-alpine` | `SELECT citus_version();` + `pg_config` | **CONTAINER NOT STARTED** |
| **128 shards optimal for 1M–10M** | Migration `SHARD_COUNT = 128` | Shard rebalance test: add worker, measure data movement time | **NO WORKER ADD TEST** |
| **Composite PK allows Citus distribution** | Migration `2026_12_09_000003/000004` | `create_distributed_table` succeeds on all 7 tables with composite PK | **NOT TESTED ON REAL CITUS** |
| **Reference table replication** | `create_reference_table('tenants')`, `('tariffs')` | Verify `SELECT * FROM tenants` returns same rows on all workers | **NOT VERIFIED** |
| **Co-location on subscriber_id** | `colocate_with := 'subscribers'` | `EXPLAIN` shows co-located JOINs between subscribers/radcheck/radreply/invoices | **NO EXPLAIN ANALYZE** |
| **radacct 256 shards on tenant_id** | `init-citus-shards-complete.sql:204` | Shard count query: `SELECT count(*) FROM pg_dist_shard WHERE logicalrelid='radacct'::regclass` | **CONFLICTS WITH MIGRATION (128)** |
| **Migration down() safety** | Both Citus migrations `down()` = no-op | Rollback test: apply migration, run `down()`, verify schema restored | **NO ROLLBACK TEST** |
| **Existing data preservation** | Migration uses `IF NOT EXISTS` + idempotent checks | Seed 100K rows, run migration, verify data integrity + distribution | **NO DATA MIGRATION TEST** |
| **FK constraints on distributed tables** | `invoices.subscriber_id REFERENCES subscribers` | Citus 12.1 requires FK target to be co-located or reference table | **UNVERIFIED — invoices FK to subscribers (co-located OK)** |
| **Unique constraints with tenant_id** | Composite unique indexes | `INSERT` duplicate `(tenant_id, username)` → unique violation on correct shard | **NOT TESTED** |

---

## UNVERIFIED: FREERADIUS PROTOCOL COMPATIBILITY

| Claim | Source | Required Verification | Status |
|-------|--------|----------------------|--------|
| **FreeRADIUS 3.2.3 verifies {SSHA}** | `RadiusSyncService` comment: "FreeRADIUS 3.2 verifies {SSHA} via rlm_pap / Auth-Type System" | `radtest` with SSHA-Password in radcheck → Access-Accept | **NO RADTEST** |
| **rlm_pap configured for SSHA** | `infra/freeradius/radiusd.conf`, `queries.conf` | `mods-enabled/pap` exists with `auto_escape = yes` | **NOT IN REPO** |
| **Auth-Type := System for SQL auth** | FreeRADIUS docs | `sites-available/default` has `Auth-Type System { pap }` | **SITE CONFIGS MISSING** |
| **CoA/PoD RFC 5176 works** | `RadiusCoaService::disconnectSession()` | `radclient -x disconnect ...` → NAS terminates session | **NO LIVE NAS TEST** |
| **Accounting interim-update** | `queries.conf` interim-update query | `radclient` sends Interim-Update → radacct updated | **NOT TESTED** |
| **Simultaneous-Use enforcement** | `simul_count_query`, `simul_verify_query` in `queries.conf` | Second `radtest` with same user → Access-Reject | **NOT TESTED** |
| **NAS dynamic client loading** | `sql.conf:26` `read_clients = yes`, `client_table = "nas"` | Add NAS to `nas` table → FreeRADIUS accepts without restart | **NOT TESTED** |
| **PostgreSQL connection pool** | `sql.conf` pool config (start=16, max=64) | `SHOW POOLS` in `radmin` or connection count under load | **NOT TESTED** |
| **Citus query routing** | FreeRADIUS SQL queries use `tenant_id` from subquery | `EXPLAIN` shows query routed to single shard | **NOT TESTED** |
| **TLS/radsec support** | Not configured | `radsec` listener + certificate validation | **NOT IMPLEMENTED** |

---

## UNVERIFIED: MULTI-TENANT ISOLATION (Edge Cases)

| Claim | Source | Required Verification | Status |
|-------|--------|----------------------|--------|
| **Raw SQL in jobs respects tenant** | `IngestAccountingBatchToClickHouseJob`, `ReconcileMfsPaymentsJob` | Execute job as Tenant A, verify no Tenant B data processed | **NOT TESTED** |
| **Scheduled commands tenant context** | `ExpireOverdueSubscribersJob` dispatched via API (has context) | Run `php artisan subscribers:expire-overdue` directly → fails or scoped? | **NOT TESTED** |
| **Redis cache tenant isolation** | `radius:auth:{username}` key — username unique per tenant? | Two tenants, same username → separate cache entries | **USERNAME NOT GUARANTEED UNIQUE GLOBALLY** |
| **ClickHouse tenant filtering** | `IngestAccountingBatchToClickHouseJob` raw SQL | Insert radacct for Tenant A, verify Tenant B query returns 0 rows | **NOT TESTED** |
| **Webhook tenant resolution** | `MfsWebhookController` uses `invoice->tenant_id` | Spoof webhook with Tenant B invoice ID → rejected or misattributed? | **NOT TESTED** |
| **Filament export/report cross-tenant** | `InvoiceResource`, `SubscriberResource` exports | TenantAdmin exports CSV → only own tenant rows? | **NOT TESTED** |
| **API token tenant binding** | `AuthenticateApiToken` sets context from user | Token issued for Tenant A used with `X-Tenant-ID: B` → 403? | **TESTED: 403 returned** ✓ |
| **Queue job tenant context propagation** | Jobs dispatched from authenticated request | Job executes, `TenantContext::getTenantId()` returns correct value? | **NOT TESTED** |
| **Broadcast/websockets tenant isolation** | Not implemented | N/A | **NOT IMPLEMENTED** |

---

## UNVERIFIED: PAYMENT INTEGRITY

| Claim | Source | Required Verification | Status |
|-------|--------|----------------------|--------|
| **bKash callback HMAC verification** | `MfsWebhookController::handleBkash()` uses `resolveWebhookSecrets()` | bKash sandbox callback → HMAC verified → payment recorded | **SANDBOX ONLY — NO LIVE** |
| **Nagad callback HMAC verification** | Same as bKash | Nagad sandbox callback → HMAC verified | **SANDBOX ONLY — NO LIVE** |
| **SSLCOMMERZ IPN replay protection** | `VerifyMfsReplayProtection` middleware | Replay same payload → 409 duplicate | **TESTED IN UNIT** ✓ |
| **SSLCOMMERZ duplicate callback handling** | `WebhookIdempotencyService::verifyAndLock()` Redis SETNX | Simultaneous duplicate IPNs → only one processed | **NOT TESTED CONCURRENTLY** |
| **Idempotency key 7-day retention** | `IDEMPOTENCY_TTL_SECONDS = 604800` | Redis key TTL verification | **NOT TESTED** |
| **Double-entry ledger balance** | `DoubleEntryLedgerService` | Sum DR = Sum CR for all accounts after payment batch | **TESTED IN UNIT** ✓ |
| **Reconnection job on payment** | `RestoreSubscriberOnPaymentJob` dispatched to `critical` queue | Payment → job runs → `RadiusSyncService.syncSubscriber()` called → NAS CoA sent | **NOT TESTED END-TO-END** |
| **Payment webhook idempotency DB fallback** | `WebhookIdempotencyService` catch block | Redis down → duplicate detected via `payment_webhook_logs` | **NOT TESTED** |
| **Refund double-entry reversal** | `BillingLifecycleController::processRefund()` | Refund → DR AR, CR Cash → balance restored | **NOT TESTED** |

---

## UNVERIFIED: VENDOR INTEROPERABILITY

| Vendor | Driver | Test Status | Live Verification |
|--------|--------|-------------|-------------------|
| **MikroTik** | `MikrotikRouterDriver` | `MikrotikRouterDriverTest` (MOCKED) | **CONTAINERLAB CHR — NOT RUN IN CI** |
| **Cisco IOS-XE** | `CiscoRouterDriver` | `CiscoRouterDriverTest` (MOCKED) | **NO HARDWARE** |
| **Huawei VRP/ME60** | `HuaweiRouterDriver` | `HuaweiRouterDriverTest` (MOCKED) | **NO HARDWARE** |
| **Juniper JunOS** | `JuniperRouterDriver` | `JuniperRouterDriverTest` (MOCKED) | **NO HARDWARE** |
| **Accel-PPP** | `AccelPppRouterDriver` | `AccelPppRouterDriverTest` (MOCKED) | **NO HARDWARE** |
| **BDCOM GPON** | `BdcomGponDriver` | `BdcomGponDriverTest` (MOCKED) | **NO HARDWARE** |
| **CData GPON** | `CdataGponDriver` | `CdataGponDriverTest` (MOCKED) | **NO HARDWARE** |
| **Huawei GPON** | `HuaweiGponDriver` | `HuaweiGponDriverTest` (MOCKED) | **NO HARDWARE** |
| **VSOL GPON** | `VsolGponDriver` | `VsolGponDriverTest` (MOCKED) | **NO HARDWARE** |
| **ZTE GPON** | `ZteGponDriver` | `ZteGponDriverTest` (MOCKED) | **NO HARDWARE** |
| **OLT TR-069** | `OltTr069Driver` | `OltTr069DriverTest` (MOCKED) | **NO HARDWARE** |

**NO VENDOR CLAIMS PHYSICALLY_VERIFIED OR LAB_VERIFIED** — All MOCKED only.

---

## UNVERIFIED: INFRASTRUCTURE DEPLOYMENT

| Component | Config Exists | CI Validated | Production Ready |
|-----------|---------------|--------------|------------------|
| **Root docker-compose.yml** | ✓ | ✗ (not used in CI) | UNKNOWN |
| **infra/docker-compose.yml** | ✓ | ✗ (not used in CI) | CANDIDATE |
| **stage1/docker-compose.yml** | ✓ | ✓ (used in CI `ci.yml:60`) | DEV ONLY |
| **Kubernetes manifests** | ✓ (`deploy/kubernetes/`) | ✗ | UNKNOWN |
| **Terraform/GCP** | ✓ (`deploy/terraform/`, `infra/scripts/`) | ✗ | UNKNOWN |
| **Ansible playbooks** | ✓ (`deploy/ansible/`, `provisioning/ansible/`) | ✗ | UNKNOWN |
| **Containerlab** | ✓ (`deploy/containerlab/`) | ✗ (CI job defined but needs nested virt) | LAB ONLY |
| **Helm chart** | ✓ (`helm/isp-carrier-stack/`) | ✗ | UNKNOWN |
| **Monitoring stack** | ✓ (`infra/monitoring/`) | ✗ | UNKNOWN |
| **Backup/restore scripts** | ✓ (`scripts/backup_database_encrypted.sh`) | ✗ | UNKNOWN |

---

## UNVERIFIED: SECURITY HARDENING

| Control | Implementation | Tested | Gap |
|---------|---------------|--------|-----|
| **API rate limiting** | `throttle:` middleware tiers | Config only | No load test proving limits |
| **API token rotation** | Not implemented | — | Tokens never expire/rotate |
| **Secret rotation (DB, RADIUS, Redis)** | `RotateMfsWebhookSecrets` command only | Command exists | No automated rotation for infra secrets |
| **TLS termination** | Nginx config in `infra/nginx-local.conf` | Not in CI | Cert management undefined |
| **WAF/DDoS protection** | Not implemented | — | CloudFlare/AWS Shield not configured |
| **Audit log tamper-proof** | `BillingAuditService` hash chain | `AuditChainVerificationService` test | Chain verification not continuous |
| **PII encryption at rest** | `two_factor_secret` encrypted cast | Only 2FA secret | Subscriber PII (name, MAC, IP) not encrypted |
| **Database column encryption** | Not implemented | — | Sensitive columns (password, secret) not encrypted |
| **SQL injection prevention** | Eloquent + parameterized raw SQL | Code review | Raw SQL in jobs uses bindings — OK |
| **XSS/CSRF in Filament** | Filament v3 defaults | Not tested | Custom components may bypass |

---

## UNVERIFIED: OBSERVABILITY

| Component | Config | Integration Test | Gap |
|-----------|--------|-----------------|-----|
| **Prometheus metrics** | `PrometheusMetricsService`, `infra/monitoring/prometheus.yml` | Not in CI | No alert rules validated |
| **Grafana dashboards** | `infra/monitoring/grafana/dashboards/isp_noc_sla_dashboard.json` | Not in CI | No dashboard provisioning test |
| **Loki log aggregation** | `infra/monitoring/loki/loki-config.yml` | Not in CI | No log query test |
| **Distributed tracing** | Not implemented | — | No OpenTelemetry/ADOT |
| **Health endpoints** | `/api/v1/health`, `/api/v1/portal/status`, `/api/v1/metrics` | CI `ci.yml:248` checks health | No dependency health (DB, Redis, CH) |
| **SLA alerting** | `infra/monitoring/isp_sla_alerts.yml` | Not in CI | No alert firing test |

---

## Summary: Unverified Risk Exposure

| Risk Category | Unverified Claims | Production Blockers |
|---------------|-------------------|---------------------|
| **Capacity** | 10/10 claims unproven | Cannot claim 1M–10M without benchmarks |
| **Citus** | 8/10 deployment safety items | Migration rollback, shard mismatch, data migration |
| **FreeRADIUS** | 9/10 protocol items | SSHA auth, CoA, CoA site configs missing |
| **Multi-tenant** | 7/9 edge cases | Raw SQL jobs, scheduled commands, Redis cache |
| **Payments** | 5/9 integrity items | Concurrent idempotency, refund reversal, E2E reconnection |
| **Vendors** | 11/11 vendors mocked | Zero physical verification |
| **Infrastructure** | 8/10 configs unvalidated | No authoritative deployment config |
| **Security** | 7/10 controls untested | Token rotation, TLS, PII encryption, WAF |
| **Observability** | 5/6 components untested | No alert validation, no tracing |

**VERDICT:** The system is **architecturally complete but operationally unverified**. Every production claim requires synthetic benchmark or live integration test before deployment authorization.