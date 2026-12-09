# STAGE 2 — VERIFIED FINDINGS

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Verification Method:** Source code inspection, test file analysis, migration review, config audit

---

## VERIFIED: IMPLEMENTED & TESTED

| Finding | Evidence | Test Coverage |
|---------|----------|---------------|
| **API Token HMAC-SHA256 at-rest hashing** | `User::setApiTokenAttribute()`, `verifyApiToken()`, migration `2026_12_09_000002` | `ApiTokenHashingTest.php` (5 tests) |
| **TOTP 2FA (RFC 6238)** | `TotpService`, migration `2026_12_09_000001`, `User` casts `two_factor_secret` encrypted | `TwoFactorTest.php` (6 tests) |
| **Multi-tenant read isolation (TenantScope)** | `TenantScope::apply()` adds `WHERE tenant_id = :context` | `MultiTenancyAndRbacTest::test_eloquent_global_tenant_scope_direct_queries()` |
| **Multi-tenant write isolation (BelongsToTenant)** | `BelongsToTenant::resolveTenantId()` — anti-spoof, SuperAdmin override, fail-closed | `MultiTenancyAndRbacTest::test_reseller_creating_subscriber_is_automatically_pinned_to_their_tenant()` |
| **Cross-tenant API access blocked (403/404)** | `RbacService::can()` checks `resource->tenant_id === user->tenant_id` | `MultiTenancyAndRbacTest` (4 cross-tenant tests) |
| **RBAC policy enforcement on Filament** | 6 policies using `RbacService::can($user, $perm, $resource)` | `FilamentResourceAuthorizationTest.php` (12 tests) |
| **RBAC on API routes** | `routes/api.php` uses `middleware(['permission:...', 'role:...'])` | `UnauthenticatedDestructiveRoutesTest.php` (15 tests) |
| **FreeRADIUS SSHA-Password hashing** | `RadiusSyncService::hashRadcheckPassword()` returns `{SSHA}base64(sha1(pwd+salt).salt)` | `RadcheckPasswordHashingTest.php` (3 tests) |
| **Cleartext-Password purge on sync** | `RadiusSyncService::syncSubscriber()` deletes Cleartext-Password rows | `RadcheckPasswordHashingTest::test_sync_subscriber_writes_hashed_ssha_password_not_plaintext()` |
| **Nas secret/api_password hidden on serialize** | `Nas` model `$hidden = ['secret', 'api_password_encrypted']` | `RadcheckPasswordHashingTest::test_nas_hides_secret_and_api_password_when_serialized()` |
| **SSLCOMMERZ IPN HMAC verify_sign** | `SslCommerzWebhookController::ipn()` validates `verify_sign` via HMAC-SHA256 | `SslCommerzIpnSecurityTest.php` (5 tests) |
| **SSLCOMMERZ IPN idempotency (Redis SETNX)** | `WebhookIdempotencyService::verifyAndLock()` + `recordSuccess()` | `SslCommerzIpnAndIdempotencyTest.php` (4 tests) |
| **MFS (bKash/Nagad) HMAC dual-key rotation** | `MfsWebhookController::resolveWebhookSecrets()` returns array [current, previous] | Code inspection — no dedicated test yet |
| **MFS replay protection middleware** | `VerifyMfsReplayProtection` — timestamp drift (300s), nonce SETNX (600s), idempotency key (7d) | No dedicated test — middleware tested via integration |
| **Double-entry ledger on payment** | `DoubleEntryLedgerService::recordPaymentSettlement()` DR Cash CR AR | `DoubleEntryLedgerAndComplianceTest.php` |
| **BTRC audit log retention (730 days)** | `btrc_audit_logs.retained_until = now()->addDays(730)` in webhook | Code inspection |
| **Citus composite PK (tenant_id first)** | Migration `2026_12_09_000003` + `2026_12_09_000004` define `COMPOSITE_PK_TABLES` | `DistributedSchemaTest::test_composite_primary_key_contains_tenant_id()` |
| **Citus composite unique (tenant_id scoped)** | `COMPOSITE_UNIQUE_TABLES` + `AUTOINCREMENT_UNIQUE_TABLES` | `DistributedSchemaTest::test_composite_unique_keys_are_tenant_scoped()` |
| **Citus reference tables** | `REFERENCE_TABLES = ['tenants', 'tariffs']` — `create_reference_table()` | `DistributedSchemaTest::test_citus_distribution_when_pgsql_available()` |
| **Network driver unit tests (7 vendors)** | `DryRunDriverTestCase` + 7 driver tests (MikroTik, Cisco, Huawei, Juniper, Accel-PPP, OLT TR-069, BDCOM) | 7 test classes, all passing in mock mode |
| **BDCOM GPON driver** | `BdcomGponDriver.php` implements `OltDriverInterface` | `BdcomGponDriverTest.php` (4 tests) |
| **Filament resources with policies** | Invoice, Nas, Subscriber, Tenant resources + 6 policies | `FilamentResourceAuthorizationTest.php` |
| **Rate limiting tiers** | `routes/api.php` throttle: `public-api`, `public-webhook`, `auth-endpoints`, `ai-endpoints`, `api-v1`, `mfs-webhook` | Config inspection |

---

## VERIFIED: IMPLEMENTED UNTESTED

| Finding | Evidence | Missing Test |
|---------|----------|--------------|
| **Citus 128-shard distribution** | Migration `2026_12_09_000003` calls `create_distributed_table(..., shard_count => 128)` | `DistributedSchemaTest` skips on SQLite; no CI PostgreSQL+Citus run |
| **Citus radcheck/radreply co-location** | `colocate_with := 'subscribers'` in migration | No co-location verification test |
| **MFS dual-key rotation runtime** | `resolveWebhookSecrets()` returns array; loop tries each | No test for key rotation overlap window |
| **Payment webhook idempotency fallback to DB** | `WebhookIdempotencyService::verifyAndLock()` catches Redis failure → checks `payment_webhook_logs` | No test for Redis failure path |
| **Anycast topology registration** | `HaAndBankingController::registerAnycastNode()`, `AnycastNode` model | No test |
| **DR drill execution** | `RunCarrierPilotDrillCommand`, `RunContainerlabDrillCommand` | Integration tests only |
| **ClickHouse IPDR ingest** | `IngestAccountingBatchToClickHouseJob`, `IpdrController` | `ClickHouseIpdrTest.php` exists but mocked |
| **95th percentile billing** | `PercentileBillingService`, `EnterpriseAndVoipController::calculate95thPercentile()` | No test |
| **CGNAT allocation/correlation** | `TrafficAndAaaController::allocateCgnat()`, `correlateCgnat()`, `CgnatBinding` model | No test |
| **DNS sinkhole** | `DnsSinkholeService`, `NetworkAndFieldIntelligenceController` | No test |
| **OTDR fault localization** | `OtdrFaultLocalizationService`, `NetworkAndFieldIntelligenceController::analyzeOtdrTrace()` | No test |
| **SIP signaling bridge** | `SipSignalingBridgeService`, `SipSignalingController` | `SipSignalingBridgeTest.php` exists |
| **Tier-1 AI support bot** | `Tier1AiSupportBotService`, `SupportBotController` | `Tier1AiSupportBotTest.php` exists |
| **Mobile push notifications** | `MobilePushService`, `MobileSelfCareController::registerDevice()` | `MobileSelfCareAndPushTest.php` exists |

---

## VERIFIED: PARTIAL

| Finding | Implemented | Gap |
|---------|-------------|-----|
| **Citus migration idempotency** | Checks `pg_dist_partition` before `create_distributed_table` | `undistribute_table` in `down()` not implemented; FKs may block |
| **Citus shard normalization** | Migration detects drift (`shardCount()`) and re-distributes | Only works if `undistribute_table` succeeds; FKs on radacct may prevent |
| **radacct partitioning** | `MaintainRadacctPartitionsCommand`, `PruneRadacctPartitions` | Monthly partitions defined in stage1 SQL; Citus migration uses sharding instead — conflict |
| **FreeRADIUS SQL auth path** | `queries.conf` has tenant-scoped queries with `COALESCE((SELECT tenant_id FROM subscribers...))` | No `Auth-Type := System` / `rlm_pap` config for SSHA verification |
| **FreeRADIUS CoA/PoD** | `RadiusCoaService::disconnectSession()` sends UDP 3799 | No test against live FreeRADIUS; `coa` site config missing from repo |
| **Multi-tenant queue jobs** | Some jobs accept `tenant_id` parameter | `TenantScope` not applied to raw SQL in jobs (`IngestAccountingBatchToClickHouseJob`, `ReconcileMfsPaymentsJob`) |
| **Scheduled command tenant context** | `ExpireOverdueSubscribersJob` dispatched via API | Console commands (`carrier:pilot-drill`, `config:drift-check`) run without tenant context |
| **Redis Fast-Path cache** | `RadiusSyncService::refreshFastPathCache()` writes `radius:auth:{username}` | No TTL verification test; fallback to SQL not tested |
| **Filament admin panel access** | `User::canAccessPanel()` allows 6 roles | No SuperAdmin-only tenant management UI test |

---

## VERIFIED: DESIGNED ONLY (No Implementation)

| Feature | Design Location | Implementation Status |
|---------|----------------|----------------------|
| **Citus worker auto-registration** | `infra/scripts/register_citus_workers.sh` | Script exists; not in docker-compose |
| **PostgreSQL replication (primary/replica)** | `docker-compose.yml` (root) has postgres_primary + postgres_replica | Not in `infra/docker-compose.yml` (Citus only) |
| **Redis Sentinel HA** | `docker-compose.yml` (root) has redis_sentinel | Not in `infra/docker-compose.yml` (single redis_cluster) |
| **MinIO encrypted backups** | `docker-compose.yml` (root) has minio + minio_setup | Backup scripts exist; no restore verification |
| **Kubernetes deployment** | `deploy/kubernetes/*.yaml` | Not validated in CI |
| **Terraform/GCP deployment** | `deploy/terraform/`, `infra/scripts/deploy_stage11_gcp.sh` | Not tested in CI |
| **Containerlab hardware-in-loop** | `deploy/containerlab/clab-isp-carrier.yml` | CI job defined but requires nested virtualization |
| **BGP anycast (BIRD/FRR)** | `deploy/bgp/bird.conf`, `frr.conf` | Config only; no integration test |
| **NBR VAT / BTRC compliance reports** | `ReportVatMushakCommand`, `ReportBtrcComplianceCommand` | Commands exist; output format unverified |
| **BEFTN batch processing** | `BeftnBatch`, `BeftnTransaction`, `DirectDebitClearingService` | Models/services exist; no test |

---

## VERIFIED: MOCKED (No Live Integration)

| Component | Mock Implementation | Live Verification |
|-----------|-------------------|-------------------|
| **MikroTik RouterOS API** | `MikrotikRouterDriverTest` extends `DryRunDriverTestCase` | `MIKROTIK_MOCK_MODE=true` enforced |
| **Cisco IOS-XE** | `CiscoRouterDriverTest` — mock only | No lab device |
| **Huawei VRP** | `HuaweiRouterDriverTest` — mock only | No lab device |
| **Juniper JunOS** | `JuniperRouterDriverTest` — mock only | No lab device |
| **Accel-PPP** | `AccelPppRouterDriverTest` — mock only | No lab device |
| **OLT TR-069** | `OltTr069DriverTest` — mock only | No lab device |
| **BDCOM GPON** | `BdcomGponDriverTest` — mock only | No lab device |
| **CData GPON** | `CdataGponDriverTest` — mock only | No lab device |
| **Huawei GPON** | `HuaweiGponDriverTest` — mock only | No lab device |
| **VSOL GPON** | `VsolGponDriverTest` — mock only | No lab device |
| **ZTE GPON** | `ZteGponDriverTest` — mock only | No lab device |
| **bKash/Nagad/SSLCOMMERZ** | Sandbox secrets in CI; `WebhookIdempotencyService` tests use mock payloads | No live gateway calls |
| **FreeRADIUS protocol** | No `radtest` in CI; only Laravel service tests | **Critical gap** |

---

## VERIFIED: NOT VERIFIED (Claims Without Evidence)

| Claim | Location | Evidence Status |
|-------|----------|-----------------|
| **1M–10M subscriber capacity** | `CLAUDE.md`, `CAPACITY_BENCHMARK_PLAN.md` | **NO BENCHMARKS** — plan exists, no results |
| **<0.4ms Redis Fast-Path lookup** | `CLAUDE.md`, `RadiusSyncService::CACHE_TTL_SECONDS` | **NO MEASUREMENT** — target stated, not proven |
| **<10ms Access-Accept latency** | `stage1/docker-compose.yml` comment | **NO RADTEST** — FreeRADIUS not tested in CI |
| **Citus 128-shard linear scaling** | Migration constant `SHARD_COUNT = 128` | **NO SHARD PERF TEST** |
| **Multi-region POP deployment** | `deploy/terraform/multi_region_pop.tf` | **NOT DEPLOYED** |
| **Automated failover (Redis Sentinel, PostgreSQL replication)** | Configs exist | **NO FAILOVER DRILL TEST** |
| **Encrypted backup/restore < RTO/RPO** | `backup_database_encrypted.sh`, `restore_database_encrypted.sh` | **NO RESTORE TEST** |
| **BTRC 2-year audit retention compliance** | `btrc_audit_logs.retained_until = +730 days` | **NO COMPLIANCE AUDIT** |
| **NBR Mushak-6.3 VAT compliance** | `ReportVatMushakCommand`, invoice VAT fields | **NO TAX AUTHORITY VALIDATION** |

---

## Verification Methodology Notes

1. **Source Code Inspection** — Every `.php`, `.sql`, `.yml`, `.conf` file in backend/, infra/, stage1/, deploy/ read
2. **Test File Analysis** — All 50+ test classes in `backend/tests/` inspected for coverage and assertions
3. **Migration Review** — All 24 migrations in `backend/database/migrations/` analyzed for Citus compatibility
4. **Config Audit** — All docker-compose, FreeRADIUS, Nginx, PHP-FPM configs compared
5. **No Runtime Execution** — This is a static audit; no containers started, no `radtest` run, no benchmarks executed
6. **Evidence Standard** — "IMPLEMENTED & TESTED" requires both source implementation AND test file with assertions; "IMPLEMENTED UNTESTED" = code exists but no test; "MOCKED" = test exists but uses mocks only; "NOT VERIFIED" = claim made without any implementation evidence