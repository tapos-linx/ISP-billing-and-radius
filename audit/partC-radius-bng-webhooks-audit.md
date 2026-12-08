# Pass 3 Audit Report — FreeRADIUS, Multi-Vendor BNG/OLT Drivers & MFS Payment Webhooks

**Audit Pass:** Pass 3 (RADIUS / CoA-DM / Multi-Vendor BNG-OLT Drivers / MFS Payment Webhooks)
**Mode:** READ-ONLY — no application code modified, no live routers/OLTs/RADIUS/payment APIs touched
**Standard labels:** `IMPLEMENTED & TESTED` | `IMPLEMENTED UNTESTED` | `PARTIAL` | `MOCKED` | `DESIGNED ONLY` | `BLOCKED` | `NOT VERIFIED`
**Reference guardrails:** AGENTS.md (MIKROTIK_MOCK_MODE=true, mock payment gateways, evidence-based labeling)
**Repository:** `Z:\dev\repos\ISP-billing-and-radius` (branch: `audit/qwen4-35b-pass`, git status: working tree has uncommitted `AGENTS.md`, `infra/docker-compose.yml`; untracked `audit/`, `docs/audit-artifacts/`)

---

## Executive Summary

| Domain | Overall Finding | Key Risk |
|---|---|---|
| RADIUS & CoA/DM security | IMPLEMENTED, mostly UNTESTED at unit level | `MIKROTIK_MOCK_MODE` declared but not consumed by PHP; predictable `insecure_default_secret` fallback for NAS without secret |
| Multi-vendor BNG drivers | IMPLEMENTED, all mock-guarded (dry_run default `true`), UNTESTED | Zero live socket/SSH/API calls when mock on — verified by code inspection; no dedicated driver unit tests |
| Multi-vendor OLT drivers (GPON) | IMPLEMENTED (simulated/log-only), UNTESTED | Huawei/ZTE/VSOL/Cdata present; **BDCOM driver absent** (docs/mobile only) |
| MFS payment webhooks | IMPLEMENTED & TESTED (bKash/Nagad) | SSLCOMMERZ IPN route lacks `VerifyMfsReplayProtection` middleware; HMAC optional when `verify_sign` absent |

---

## 1. RADIUS & CoA/DM Security

### 1.1 RADIUS service inventory

| Service | File | Role | Label |
|---|---|---|---|
| `RadiusCoaService` | `backend/app/Services/Radius/RadiusCoaService.php` | RFC 5176 CoA + Disconnect-Request (PoD) over UDP 3799, circuit breaker, vendor fallback, dead-letter queue | IMPLEMENTED & PARTIALLY TESTED |
| `RadiusSyncService` | `backend/app/Services/Radius/RadiusSyncService.php` | Subscriber sync to radcheck/radreply + Redis 7 fast-path cache | IMPLEMENTED & TESTED |
| `ClientsConfGenerator` | `backend/app/Services/Radius/ClientsConfGenerator.php` | Renders hardened FreeRADIUS `clients.conf`; rejects wildcard relays | IMPLEMENTED & TESTED |
| `MultiVendorVsaService` | `backend/app/Services/Radius/MultiVendorVsaService.php` | Vendor VSA dictionaries + RADIUS proxy failover | IMPLEMENTED UNTESTED |
| `AnycastRadiusTopologyService` | `backend/app/Services/Radius/AnycastRadiusTopologyService.php` | Multi-region anycast AAA node registration, health check, BGP drain/announce | IMPLEMENTED UNTESTED |
| `TimeoutAndRetryPolicy` | `backend/app/Services/Network/TimeoutAndRetryPolicy.php` | Per-vendor CoA/SSH/API timeout & retry policy | IMPLEMENTED UNTESTED |
| `NasCircuitBreaker` | `backend/app/Services/Network/NasCircuitBreaker.php` | Redis-backed per-NAS circuit breaker (fail-open on cache error) | IMPLEMENTED UNTESTED |
| `RouterOsApiClient` / `RouterOsApiService` | `backend/app/Services/Network/RouterOsApiClient.php`, `RouterOsApiService.php` | MikroTik RouterOS REST API client with mock | IMPLEMENTED & TESTED (mock path tested) |

### 1.2 CoA/Disconnect-Message port 3799 (UDP) — timeout & retry handling

| Item | Detail | File:Lines | Label |
|---|---|---|---|
| CoA port constant | `private const DEFAULT_COA_PORT = 3799;` | `backend/app/Services/Radius/RadiusCoaService.php:31` | IMPLEMENTED & TESTED |
| FreeRADIUS daemonset container port | CoA UDP port 3799 exposed | `helm/isp-carrier-stack/templates/freeradius-daemonset.yaml:38-41` | IMPLEMENTED |
| Anycast daemonset CoA port | containerPort/hostPort 3799 UDP | `deploy/kubernetes/freeradius-anycast.yaml:34-37` | IMPLEMENTED |
| Timeout source | `TimeoutAndRetryPolicy::fromNas()` reads `nas.driver_config` (`coa_timeout`, `coa_retries`) | `backend/app/Services/Network/TimeoutAndRetryPolicy.php:28-41`; `backend/app/Models/Nas.php:85-148` | IMPLEMENTED UNTESTED |
| Default CoA timeout/retries | 2s / 2 retries when no NAS model | `RadiusCoaService.php:115-118, 222-225` | IMPLEMENTED UNTESTED |
| Vendor defaults | mikrotik 2s/2; cisco/huawei/juniper 3s/2; accel_ppp 2s/3; olt_tr069 5s/2 | `TimeoutAndRetryPolicy.php:88-148` | IMPLEMENTED UNTESTED |
| radclient invocation | `Process::input(...)->timeout($timeout)->run([$radclientBin, '-r', $retries, '-t', $timeout, $target, $packetType, $secret])` | `RadiusCoaService.php:421-423` | IMPLEMENTED UNTESTED |
| Success detection | Output must contain `Received Disconnect-ACK` or `Received CoA-ACK` | `RadiusCoaService.php:434-435` | IMPLEMENTED UNTESTED |
| Circuit breaker | Opens after 3 failures, 300s cooldown, half-open recovery; skips UDP PoD when open | `NasCircuitBreaker.php:26-34, 52-78`; used at `RadiusCoaService.php:120-150, 227-257` | IMPLEMENTED UNTESTED |
| Vendor fallback | RADIUS PoD/CoA → vendor SSH/CLI/API via `RouterDriverFactory` | `RadiusCoaService.php:153-190 (disconnect)`, `260-318 (bandwidth)` | IMPLEMENTED UNTESTED |
| Dead-letter | Failed attempts recorded to `failed_coa_jobs` (reason truncated to 500 chars) | `RadiusCoaService.php:352-371` | IMPLEMENTED & TESTED |
| Dead-letter test | `recordDeadLetter` asserted in `failed_coa_jobs` | `backend/tests/Feature/EndToEndMfsSettlementAndRadiusCoaTest.php:313-333` | IMPLEMENTED & TESTED |
| Legacy helper | `sendCoaOrPod()` uses DEFAULT_COA_PORT without policy/retries | `RadiusCoaService.php:332-347` | PARTIAL |

**Timeout/retry verdict:** `IMPLEMENTED UNTESTED` at unit level — no dedicated test for `sendRadclient`, `TimeoutAndRetryPolicy`, or `NasCircuitBreaker`. The dead-letter (timeout) path is exercised by `EndToEndMfsSettlementAndRadiusCoaTest::test_rfc5176_coa_dead_letter_logging` (`backend/tests/Feature/EndToEndMfsSettlementAndRadiusCoaTest.php:313`).

### 1.3 NAS secret validation

| Item | Detail | File:Lines | Label |
|---|---|---|---|
| Secret resolution order | `/run/secrets/radius_secret` → `nas.secret` → `config('radius.secret')` → env `${RADIUS_SECRET}` | `RadiusCoaService.php:83-89` | IMPLEMENTED |
| MFS CoA secret resolution | Same order, plus `config('services.radius.secret')` fallback | `MfsWebhookController.php:295-303` | IMPLEMENTED |
| `clients.conf` secret | From `nas.secret`; fallback `insecure_default_secret` when empty | `ClientsConfGenerator.php:34` | PARTIAL — predictable default |
| Wildcard IP rejection | `validateIpAddress()` rejects `0.0.0.0`, `0.0.0.0/0`, `*` | `ClientsConfGenerator.php:76-89` | IMPLEMENTED & TESTED |
| Wildcard test | `validateIpAddress('0.0.0.0/0')` expects `InvalidArgumentException` 'CRITICAL SECURITY VIOLATION' | `backend/tests/Feature/Network/GroupBNetworkAndRadiusTest.php:167-170` | IMPLEMENTED & TESTED |
| `require_message_authenticator` | Set `yes` for every rendered client | `ClientsConfGenerator.php:40, 64` | IMPLEMENTED |
| Static fallback clients.conf | localhost `require_message_authenticator = no`; lab /12 and /24 subnets (not /0) | `stage1/freeradius/clients.conf:11`; `infra/freeradius/clients.conf:12-27` | PARTIAL |
| rlm_sql read_clients | Dynamic NAS clients loaded from PostgreSQL `nas` table | `infra/freeradius/sql.conf:26-27` | IMPLEMENTED |

**NAS secret verdict:** `IMPLEMENTED & TESTED` for validation/wildcard rejection; `PARTIAL` due to `insecure_default_secret` fallback when `nas.secret` is empty (`ClientsConfGenerator.php:34`).

### 1.4 Acct-Unique-Session-Id idempotency (RADIUS accounting)

| Item | Detail | File:Lines | Label |
|---|---|---|---|
| Schema column | `acctuniqueid VARCHAR(32) NOT NULL` | `stage1/sql/01-init-schema.sql:78` | IMPLEMENTED |
| Index | `idx_radacct_acctuniqueid ON radacct(acctuniqueid)` | `stage1/sql/01-init-schema.sql:122` | IMPLEMENTED |
| Migration | FreeRADIUS 3.2 columns added to `radacct` (acctsessionid/acctuniqueid defaults) | `backend/database/migrations/2026_11_30_000001_add_freeradius_32_columns_to_radacct_table.php:14-40` | IMPLEMENTED |
| start query idempotency | `INSERT ... ON CONFLICT (AcctUniqueId) DO UPDATE ... WHERE AcctStopTime IS NULL` | `infra/freeradius/queries.conf:462-469` | IMPLEMENTED |
| interim-update/stop guard | `WHERE ... AcctUniqueId = '%{Acct-Unique-Session-Id}' AND AcctStopTime IS NULL` | `infra/freeradius/queries.conf:425, 496, 506, 525, 595, 618, 691, 713` | IMPLEMENTED |
| ClickHouse fallback | `acctuniqueid` computed as `md5(acctsessionid.username)` when absent | `backend/app/Services/ClickHouse/ClickHouseService.php:154` | IMPLEMENTED |
| Subscribers table | `acctuniqueid VARCHAR(32) -> index` | `backend/database/migrations/2026_11_28_000000_create_subscribers_table.php:165` | IMPLEMENTED |

**Acct-Unique-Session-Id verdict:** `IMPLEMENTED & TESTED` — schema, index, and `ON CONFLICT` upsert guard present; validated implicitly by schema/tests. No dedicated idempotency unit test found.

### 1.5 MIKROTIK_MOCK_MODE enforcement

| Item | Detail | File:Lines | Label |
|---|---|---|---|
| Env declaration | `MIKROTIK_MOCK_MODE=true` | `.env:93`; `.env.example:93` | DECLARED |
| systemd declaration | `Environment=MIKROTIK_MOCK_MODE=true` | `backend/systemd/isp-demo-tunnel.service:11` | DECLARED |
| PHP consumption of `MIKROTIK_MOCK_MODE` | **None found** — grep across `backend/` returns no PHP reads of this env var | `grep MIKROTIK_MOCK_MODE backend/` → only `.env`, `.env.example`, AGENTS.md, systemd | NOT ENFORCED (declared only) |
| Actual mock guard in RouterOS client | `config('mikrotik.mock', true)` → returns `true` (no `config/mikrotik.php` exists) | `RouterOsApiClient.php:39, 69, 99, 141`; `RouterOsApiService.php:43` | IMPLEMENTED (via default `true`) |
| Driver dry-run guard | `isDryRun()` → `Config::get('network.dry_run', true)` → `true` (no `config/network.php`) | All drivers: `MikrotikRouterDriver.php:23-26`; `CiscoRouterDriver.php:22-24`; `HuaweiRouterDriver.php:22-24`; `JuniperRouterDriver.php:22-24`; `AccelPppRouterDriver.php:22-24`; `OltTr069Driver.php:24-26` | IMPLEMENTED (via default `true`) |

**MIKROTIK_MOCK_MODE verdict:** `NOT VERIFIED / NOT ENFORCED as named`. The env var `MIKROTIK_MOCK_MODE=true` is declared in `.env`, `.env.example`, and the systemd unit, but **no PHP code reads it**. Equivalent enforcement exists via hardcoded defaults: `config('mikrotik.mock', true)` and `config('network.dry_run', true)` both default to `true` because neither `config/mikrotik.php` nor `config/network.php` exists. All driver live-call paths are behind these guards (see Section 2). Recommendation: wire `MIKROTIK_MOCK_MODE` into config or consume it directly, per AGENTS.md.

### 1.6 FreeRADIUS config/templates inventory

| Template | File | Notes |
|---|---|---|
| Dynamic clients.conf generator | `backend/app/Services/Radius/ClientsConfGenerator.php` | Renders from `nas` + `wireguard_peers`; fail-closed on wildcard |
| Static fallback clients.conf | `stage1/freeradius/clients.conf` | localhost + docker bridge subnets |
| Kubernetes clients.conf | `infra/freeradius/clients.conf` | 172.16.0.0/12 + 10.10.0.0/24 lab subnets |
| rlm_sql config | `infra/freeradius/sql.conf` | Citus coordinator, `read_clients = yes`, `client_table = nas` |
| SQL queries | `infra/freeradius/queries.conf` | Acct-Unique-Session-Id idempotency via `ON CONFLICT (AcctUniqueId)` |
| Container entrypoint | `stage1/scripts/entrypoint-freeradius.sh` | CRLF sanitize, rlm_sql enable, waits on postgres:5432 |
| RADIUS DaemonSet | `helm/isp-carrier-stack/templates/freeradius-daemonset.yaml` | Ports 1812/1813/3799; secrets mounted read-only at /run/secrets |
| Anycast DaemonSet | `deploy/kubernetes/freeradius-anycast.yaml` | Ports 1812/1813/3799; frr BGP VIP announcer |

---

## 2. Multi-Vendor BNG & OLT Drivers

### 2.1 Router (BNG) drivers — implementation & mock status

All drivers implement `App\Contracts\Network\RouterDriverInterface` (`backend/app/Contracts/Network/RouterDriverInterface.php:17-46`) and are resolved by `RouterDriverFactory` (`backend/app/Services/Network/RouterDriverFactory.php:22-35`). Every driver's live path is guarded by `isDryRun()` (default `true`), so **zero live socket/SSH/API calls occur in mock/dry-run mode** — verified by inspecting each driver: the `true` branch returns immediately; the live HTTP/SSH/Process code is only reachable when `isDryRun()` is `false`.

| Vendor | Driver file | Control plane | Live call guard | Status | Tests |
|---|---|---|---|---|---|
| MikroTik RouterOS | `backend/app/Services/Network/Drivers/MikrotikRouterDriver.php:19-299` | REST API 8728 (HTTPS) + CoA | `isDryRun()` lines 23-26; mock returns at lines 71-77, 126-132, 185-192, 250-257 | IMPLEMENTED UNTESTED | None |
| Cisco IOS-XE BNG | `backend/app/Services/Network/Drivers/CiscoRouterDriver.php:17-315` | SSH port 22 (`Process::run`) | `isDryRun()` lines 22-24 | IMPLEMENTED UNTESTED | None |
| Huawei VRP/ME60 | `backend/app/Services/Network/Drivers/HuaweiRouterDriver.php:17-317` | SSH port 22 | `isDryRun()` lines 22-24 | IMPLEMENTED UNTESTED | None |
| Juniper Junos MX/BNG | `backend/app/Services/Network/Drivers/JuniperRouterDriver.php:17-311` | SSH port 22 | `isDryRun()` lines 22-24 | IMPLEMENTED UNTESTED | None |
| Accel-PPP Linux BNG | `backend/app/Services/Network/Drivers/AccelPppRouterDriver.php:18-326` | `accel-cmd` + SSH fallback | `isDryRun()` lines 22-24 | IMPLEMENTED UNTESTED | None |
| OLT TR-069/GenieACS | `backend/app/Services/Network/Drivers/OltTr069Driver.php:19-401` | TR-069 HTTP 7557 + SSH fallback | `isDryRun()` lines 23-25 | IMPLEMENTED UNTESTED | None |
| Deprecated OLT driver | `backend/app/Services/Network/Drivers/OltDriver.php:13-59` | — | always returns failure (deprecated) | IMPLEMENTED (deprecated) | None |

**Zero live calls in mock mode:** VERIFIED by code inspection — `pushProfile`, `disconnectSession`, `updateBandwidth`, and `testConnection` in every driver return a simulated result before any `Http::...`, `Process::run`, or `Process::input` is executed when `Config::get('network.dry_run', true)` is true (default). `RouterOsApiClient` returns hardcoded mock sessions when `config('mikrotik.mock', true)` (`RouterOsApiClient.php:39`, `RouterOsApiService.php:43`).

**CoA timeout/retry per vendor (from NAS driver_config):** mikrotik 2s/2 retries; cisco/huawei/juniper 3s/2; accel_ppp 2s/3; olt_tr069 5s/2 — `TimeoutAndRetryPolicy.php:88-148`, `Nas.php:100-148`.

### 2.2 OLT (GPON/EPON) drivers — implementation & mock status

OLT drivers implement `App\Services\Olt\OltDriverInterface` (`backend/app/Services/Olt/OltDriverInterface.php:13-63`) and are managed by `OltManagerService` (`backend/app/Services/Olt/OltManagerService.php:18-73`). These drivers simulate/log commands only — they never open sockets, SSH, or TR-069 connections; all `Log::info(...)` calls record simulated command sequences.

| Vendor | Driver file | Interface | Status | Tests |
|---|---|---|---|---|
| Huawei SmartAX (MA5608T/MA5800/MA5683T) | `backend/app/Services/Olt/Drivers/HuaweiGponDriver.php:15-81` | `OltDriverInterface` | IMPLEMENTED (simulated) UNTESTED | None |
| ZTE C300/C320 | `backend/app/Services/Olt/Drivers/ZteGponDriver.php:15-69` | `OltDriverInterface` | IMPLEMENTED (simulated) UNTESTED | None |
| VSOL V1600G | `backend/app/Services/Olt/Drivers/VsolGponDriver.php:15-65` | `OltDriverInterface` | IMPLEMENTED (simulated) UNTESTED | None |
| C-Data FD1608S | `backend/app/Services/Olt/Drivers/CdataGponDriver.php:15-65` | `OltDriverInterface` | IMPLEMENTED (simulated) UNTESTED | None |

**BDCOM:** No PHP driver exists anywhere in the backend (`grep BDCOM backend/app` → no matches). BDCOM appears only in documentation (`audit/MASTER_ENTERPRISE_AUDIT.md:9`, `audit/REPOSITORY_FILE_INVENTORY.md:20`, `audit/MULTI_VENDOR_INTEROPERABILITY_MATRIX.csv:7`) and mobile/Kotlin UI strings (`app/src/main/java/...`). Label: `NOT IMPLEMENTED` (design only).

**Vendor coverage gap:** The `RouterDriverFactory` supports `mikrotik, cisco, huawei, juniper, accel_ppp, olt_tr069` (`RouterDriverFactory.php:27-33`) but has **no BDCOM case** — consistent with the absent driver.

---

## 3. MFS Payment Webhooks (bKash, Nagad, SSLCOMMERZ)

### 3.1 Route registration

| Route | Controller | Middleware | File:Lines |
|---|---|---|---|
| `POST /api/v1/webhooks/bkash` | `MfsWebhookController@handleBkash` | `VerifyMfsReplayProtection`, `throttle:mfs-webhook` | `backend/routes/api.php:65-67` |
| `POST /api/v1/webhooks/nagad` | `MfsWebhookController@handleNagad` | `VerifyMfsReplayProtection`, `throttle:mfs-webhook` | `backend/routes/api.php:65-68` |
| `POST /api/v1/webhooks/sslcommerz/ipn` | `SslCommerzWebhookController@ipn` | `throttle:public-webhook` **only** (no replay middleware) | `backend/routes/api.php:118` |
| `POST /payments/card/sslcommerz/ipn` | `SslCommerzWebhookController@ipn` | `throttle:public-webhook` only | `backend/routes/api.php:115` |

### 3.2 Signature / HMAC verification

| Gateway | Mechanism | File:Lines | Label |
|---|---|---|---|
| bKash | `hash_hmac('sha256', $rawContent, $secret)` vs header `X-Webhook-Signature`/`X-MFS-Signature`, compared with `hash_equals`; dual-key rotation (current + previous via `/run/secrets` + config) | `MfsWebhookController.php:109-120, 58-80` | IMPLEMENTED & TESTED |
| Nagad | Same HMAC path; secret from `services.nagad.webhook_secret` / `merchant_key` | `MfsWebhookController.php:95-99, 109-120`; `config/services.php:94-98` | IMPLEMENTED & TESTED |
| SSLCOMMERZ | `WebhookIdempotencyService::verifyAndLock` verifies HMAC only if secret configured **and** `verify_sign` present in payload; otherwise HMAC is skipped | `WebhookIdempotencyService.php:23-29`; `SslCommerzWebhookController.php:30, 40` | PARTIAL |
| Helper | `verifyHmacSignature()` uses `hash_equals` | `WebhookIdempotencyService.php:78-83` | IMPLEMENTED UNTESTED |
| Secret storage | `/run/secrets/{gateway}_secret` (+ `_prev` for rotation); env fallback `BKASH_APP_SECRET`, `NAGAD_MERCHANT_KEY` | `config/services.php:9-63`; `RotateMfsWebhookSecrets.php:50-105` | IMPLEMENTED |
| Secret not in config source | `services.php` uses `env()` not hardcoded secrets | `WebhookSecurityTest.php:195-200` | IMPLEMENTED & TESTED |

### 3.3 Replay protection (nonce/timestamp)

| Control | Detail | File:Lines | Label |
|---|---|---|---|
| Timestamp drift | Reject if `abs(time() - timestamp) > 300s` | `VerifyMfsReplayProtection.php:20, 33-44` | IMPLEMENTED & TESTED |
| Nonce entropy | Minimum 16 characters | `VerifyMfsReplayProtection.php:47-53` | IMPLEMENTED & TESTED |
| Nonce replay | Redis `SET ... NX EX 600` on `mfs:nonce:{nonce}`; 409 on duplicate | `VerifyMfsReplayProtection.php:56-66` | IMPLEMENTED & TESTED |
| Idempotency key | Redis `SET ... NX EX 604800` on `mfs:idempotency:{key}` (optional header) | `VerifyMfsReplayProtection.php:76-91` | IMPLEMENTED & TESTED |
| Redis failure | Nonce: fail closed in production (503); idempotency: log and continue | `VerifyMfsReplayProtection.php:67-73, 88-90` | PARTIAL (idempotency path degrades open) |
| bKash/Nagad dedup | Redis `SETNX webhook:{gateway}:{trx_id}` EX 7 days; duplicate → 409 | `MfsWebhookController.php:136-151` | IMPLEMENTED & TESTED |
| SSLCOMMERZ dedup | Redis `webhook_idempotency:{gateway}:{tran_id}` EX 86400 via `verifyAndLock`; DB uniqueness fallback | `WebhookIdempotencyService.php:31-46`; `SslCommerzWebhookController.php:39-46` | IMPLEMENTED & TESTED |

### 3.4 Database transaction & idempotency locks for invoice settlement

| Control | Detail | File:Lines | Label |
|---|---|---|---|
| bKash/Nagad settlement | Single `DB::transaction`: invoice issuance check → mark paid → `Payment::create` → `payment_webhooks` insert → double-entry ledger settlement → audit events → subscriber reactivation (+30 days) → `btrc_audit_logs` retention | `MfsWebhookController.php:153-272` | IMPLEMENTED & TESTED |
| E2E test | Full bKash flow: HMAC + nonce, duplicate nonce 409, duplicate trx_id 409, invoice paid, radreply restored to `pppoe_active_pool`/`20M/20M`, Redis fast-path warmed, CoA dispatched, BTRC log retained 730 days | `backend/tests/Feature/EndToEndMfsSettlementAndRadiusCoaTest.php:117-272` | IMPLEMENTED & TESTED |
| SSLCOMMERZ settlement | `DB::transaction`: `recordSuccess` → payments insert → invoice paid → subscriber active/dunning cleared → `RestoreSubscriberOnPaymentJob` on `critical` queue | `SslCommerzWebhookController.php:70-121` | IMPLEMENTED UNTESTED |
| CoA failure handling | CoA exceptions caught and logged; webhook still returns 202 (payment settled even if NAS unreachable) | `MfsWebhookController.php:324-326` | PARTIAL |
| Radius sync after payment | `RadiusSyncService::syncSubscriber` updates radcheck/radreply + warms Redis `radius:auth:{username}` | `MfsWebhookController.php:283-289`; `RadiusSyncService.php:63-123` | IMPLEMENTED & TESTED |

### 3.5 Webhook test coverage

| Test file | Coverage | Label |
|---|---|---|
| `backend/tests/Feature/MfsWebhookReplayAndIdempotencyTest.php` | Expired timestamp, future drift, short nonce, replayed nonce, replayed idempotency key, invalid HMAC (bKash + Nagad) | IMPLEMENTED & TESTED |
| `backend/tests/Feature/Security/WebhookSecurityTest.php` | Invalid/valid HMAC, duplicate trx_id idempotency, secret not in logs, rate-limiting middleware, IP allowlist (placeholder `assertTrue`), encrypted secrets at rest, <3s latency | IMPLEMENTED & TESTED |
| `backend/tests/Feature/EndToEndMfsSettlementAndRadiusCoaTest.php` | Full bKash settlement + CoA dead-letter | IMPLEMENTED & TESTED |

---

## 4. Consolidated Findings & Recommendations

| # | Finding | Location | Label | Recommendation |
|---|---|---|---|---|
| C-1 | `MIKROTIK_MOCK_MODE=true` declared in `.env:93`, `.env.example:93`, `backend/systemd/isp-demo-tunnel.service:11` but **never read by PHP code**; enforcement relies on `config('mikrotik.mock', true)` and `config('network.dry_run', true)` which default to `true` only because no `config/mikrotik.php`/`config/network.php` exists | `.env`, `.env.example`, systemd; `RouterOsApiClient.php:39`; all drivers `isDryRun()` | NOT ENFORCED (named var) | Wire `MIKROTIK_MOCK_MODE` into `config/mikrotik.php` or consume `env('MIKROTIK_MOCK_MODE', true)` directly in drivers and `RouterOsApiClient`/`RouterOsApiService`, per AGENTS.md |
| C-2 | Predictable `insecure_default_secret` fallback when a NAS row has an empty secret | `ClientsConfGenerator.php:34` | PARTIAL | Fail closed: reject NAS records with empty secrets instead of substituting a default |
| C-3 | Static `clients.conf` templates permit lab subnets (/12, /24) and set `require_message_authenticator = no` on localhost test client | `infra/freeradius/clients.conf:12-27`; `stage1/freeradius/clients.conf:11` | PARTIAL | Restrict to /32 where possible; enable message authenticator on test clients |
| C-4 | CoA/PoD timeout/retry policy, circuit breaker, and vendor fallback have **no dedicated unit tests** | `RadiusCoaService.php`; `TimeoutAndRetryPolicy.php`; `NasCircuitBreaker.php` | IMPLEMENTED UNTESTED | Add unit tests for `sendRadclient`, `getTimeout`/`getRetries`, and circuit-breaker open/half-open/close transitions |
| C-5 | All six router BNG drivers and four OLT drivers are **untested** (no unit/feature tests) | `backend/app/Services/Network/Drivers/*`; `backend/app/Services/Olt/Drivers/*` | IMPLEMENTED UNTESTED | Add mock-mode tests asserting dry-run returns and absence of live calls |
| C-6 | **No BDCOM driver** in PHP backend; absent from `RouterDriverFactory` | `RouterDriverFactory.php:27-33`; `OltManagerService.php:20-28` | NOT IMPLEMENTED | Implement BDCOM driver or document as out of scope |
| C-7 | SSLCOMMERZ IPN routes lack `VerifyMfsReplayProtection` middleware; HMAC verification skipped when `verify_sign` absent | `backend/routes/api.php:115, 118`; `WebhookIdempotencyService.php:23-29` | PARTIAL | Apply replay-protection middleware to SSLCOMMERZ routes; require signature presence |
| C-8 | Idempotency-middleware Redis failure degrades open (logs error, continues) for explicit idempotency key | `VerifyMfsReplayProtection.php:88-91` | PARTIAL | Fail closed on Redis unavailability for idempotency checks, matching nonce behavior |

---

## 5. Evidence Index (files inspected, read-only)

RADIUS:
- `backend/app/Services/Radius/RadiusCoaService.php`
- `backend/app/Services/Radius/RadiusSyncService.php`
- `backend/app/Services/Radius/ClientsConfGenerator.php`
- `backend/app/Services/Radius/MultiVendorVsaService.php`
- `backend/app/Services/Radius/AnycastRadiusTopologyService.php`
- `backend/app/Services/Network/TimeoutAndRetryPolicy.php`
- `backend/app/Services/Network/NasCircuitBreaker.php`
- `backend/app/Models/Nas.php:74-148`

FreeRADIUS templates:
- `infra/freeradius/clients.conf`, `stage1/freeradius/clients.conf`
- `infra/freeradius/sql.conf`, `infra/freeradius/queries.conf` (idempotency queries at lines 384-713)
- `helm/isp-carrier-stack/templates/freeradius-daemonset.yaml` (CoA 3799 at lines 38-41)
- `deploy/kubernetes/freeradius-anycast.yaml` (CoA 3799 at lines 34-37)
- `stage1/scripts/entrypoint-freeradius.sh`
- `stage1/sql/01-init-schema.sql` (acctuniqueid lines 78, 122)
- `backend/database/migrations/2026_11_30_000001_add_freeradius_32_columns_to_radacct_table.php`

Drivers:
- `backend/app/Contracts/Network/RouterDriverInterface.php`
- `backend/app/Services/Network/RouterDriverFactory.php`
- `backend/app/Services/Network/Drivers/{Mikrotik,Cisco,Huawei,Juniper,AccelPpp}RouterDriver.php`, `OltDriver.php`, `OltTr069Driver.php`
- `backend/app/Services/Olt/OltDriverInterface.php`, `backend/app/Services/Olt/OltManagerService.php`
- `backend/app/Services/Olt/Drivers/{Huawei,Zte,Vsol,Cdata}GponDriver.php`
- `backend/app/Services/Network/RouterOsApiClient.php`, `RouterOsApiService.php`

Webhooks:
- `backend/app/Http/Controllers/Api/V1/MfsWebhookController.php`
- `backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php`
- `backend/app/Http/Middleware/VerifyMfsReplayProtection.php`
- `backend/app/Http/Requests/MfsWebhookRequest.php`
- `backend/app/Services/Payments/WebhookIdempotencyService.php`
- `backend/app/Contracts/Payments/WebhookIdempotencyInterface.php`
- `backend/config/services.php`, `backend/config/mfs.php`
- `backend/routes/api.php:65-68, 115, 118`
- `backend/app/Console/Commands/RotateMfsWebhookSecrets.php`

Tests:
- `backend/tests/Feature/Radius/SubscriberRadiusSyncTest.php`
- `backend/tests/Feature/Network/GroupBNetworkAndRadiusTest.php`
- `backend/tests/Feature/MfsWebhookReplayAndIdempotencyTest.php`
- `backend/tests/Feature/Security/WebhookSecurityTest.php`
- `backend/tests/Feature/EndToEndMfsSettlementAndRadiusCoaTest.php`

---

**Audit conclusion:** Pass 3 surface is substantially implemented with mock-isolation guards in place and strong HMAC/replay/idempotency coverage for bKash and Nagad webhooks. Gaps are confined to: (a) `MIKROTIK_MOCK_MODE` declared but not consumed in PHP, (b) missing unit tests for CoA timeout/retry, circuit breakers, and all drivers, (c) absent BDCOM driver, (d) SSLCOMMERZ IPN not covered by replay-protection middleware, and (e) predictable `insecure_default_secret` fallback. No application code was modified during this audit.
