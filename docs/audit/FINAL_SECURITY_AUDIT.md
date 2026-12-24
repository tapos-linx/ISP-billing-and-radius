# Final Security Audit — ISP Billing & FreeRADIUS

**Audit Date (UTC):** 2026-12-25  
**Repository:** `/root/projects/ISP-billing-and-radius`  
**Branch:** `docs/final-audit-reviews` (cut from `main`)  
**Audited Checkpoint:** `main` @ `27320cb4d0159473e1d40330dc9243717300730f`  
**Included Merges Audited:** `92bb08da` (P1-18 Attendance & Leave), `c82d3cc5` (P2 Batch A — Capacity Forecasting, Fault Correlation), `915fd321` (P2 Batch B — Vendor Cert Center, SaaS Subscription), `27320cb4` (P2 Batch C — Fraud Detection, Credit-Risk, Financial Anomaly)  
**CI Baseline (`main` @ `27320cb4`):** `CI Quality and Test` #115 PASS (`858` tests, `74,992` assertions, Pint, PHPStan L8); `Carrier BSS/OSS CI/CD Pipeline` #161 PASS (3-node Citus + Compose + Trivy)  
**Methodology Applied:** `hunt-api-misconfig` (mass assignment, verb tampering, missing authorization), `hunt-business-logic` (server-trust boundaries, replay, missing guards), and `evidence-hygiene` (no secret/session/PII values recorded in this report)  
**Evidence Basis:** Source lines read from disk at `27320cb4`. No live DB/Redis container was queried in this sandbox; no secret values are reproduced here.

---

## 1. Security Verdict

**Independent Security Audit Verdict: PASS for APP_ONLY code at `27320cb4`, with 2 hardening items and operational pre-rollout gates.**

- Verified fixes: cross-tenant IDOR/BOLA paths in P2 Batch A/C controllers now resolve tenant strictly and pass `tenant_id` into tenant-filtered service queries.
- Verified controls: RBAC permission middleware on all audited routes; model-level `TenantScope` with explicit tenant filters in services; fail-closed M2M authentication; MFS webhook HMAC + nonce replay protection.
- Remaining items: M2M HMAC lacks nonce-based replay cache inside the ±300s window; hardcoded actor ID `1` weakens audit attribution. Both are recorded as hardening items, not open P0 blockers.
- Operational gates remain: key rotation, `M2M_INGEST_SECRET` provisioning before live M2M traffic, and controlled rollout to `/opt/isp-billing` (still at `c0f47f67`).

---

## 2. Verified Controls & Fixes

### 2.1 Multi-Tenant Isolation & `withoutGlobalScopes()` Audit
All `withoutGlobalScopes()` call sites in the four audited services pair the query with an explicit `where('tenant_id', $tenantId)` or a tenant-keyed `create`/`updateOrCreate`:

- **FraudDetectionService:** `backend/app/Services/Fraud/FraudDetectionService.php:33-36` (subscriber lookup), `:42-45` (rules), `:87-88` (`updateOrCreate` keyed by `tenant_id` + `subscriber_id`), `:121-124` (subscriber belongs to tenant), `:128-131` (rule belongs to tenant), `:134-136` (create with tenant), `:160-162` (resolve case by tenant), `:187-190` (velocity subject check), `:194-196` (velocity create), `:218-220` (list by tenant).
- **CreditRiskService:** `backend/app/Services/Credit/CreditRiskService.php:33-36`, `:70-71` (`updateOrCreate` keyed by tenant + subscriber), `:117-119`, `:130-133`, `:135-137`, `:159-161`, `:185-188`, `:190-192`, `:212-214`, `:235-237`.
- **FinancialAnomalyService:** `backend/app/Services/Finance/FinancialAnomalyService.php:32-34`, `:62-64`, `:98-102` (rule ownership check), `:105-107`, `:134-136`, `:162-164`, `:189-191`, `:220-222`.
- **FaultCorrelationService:** `backend/app/Services/Network/FaultCorrelationService.php:38-40`, `:61-62`, `:80-82`, `:91-93`, `:118-120`.

**Result:** No cross-tenant read, update, or create path was found in these services. The `withoutGlobalScopes()` pattern removes model-level protection inside the service, so each new method must keep the explicit `tenant_id` predicate; this is enforced by the feature tests listed below and by review.

### 2.2 IDOR/BOLA Fixes Verified (P2 Batch C and Batch A)
- Fraud case resolution now resolves tenant strictly and scopes lookup+update by `tenant_id`: `backend/app/Http/Controllers/Api/V1/FraudDetectionController.php:132-135`; service filter at `FraudDetectionService.php:160-163`.
- Credit alert acknowledgement now resolves tenant strictly and scopes lookup by `tenant_id`: `backend/app/Http/Controllers/Api/V1/CreditRiskController.php:128-132`; service filter at `CreditRiskService.php:159-162`.
- Financial anomaly investigation now resolves tenant strictly and scopes lookup by `tenant_id`: `backend/app/Http/Controllers/Api/V1/FinancialAnomalyController.php:133-145`; service filter at `FinancialAnomalyService.php:134-137`.
- Fault correlation status update now passes tenant into a tenant-filtered lookup: `backend/app/Http/Controllers/Api/V1/FaultCorrelationController.php:148-156`; service filter at `FaultCorrelationService.php:91-94`.
- A cross-tenant request now receives `null`/`404` instead of operating on another tenant's record (`FraudDetectionController.php:137-142`, `CreditRiskController.php:134`, `FinancialAnomalyController.php:147-152`, `FaultCorrelationController.php:158-163`).

### 2.3 P1-18 Tenant Ownership Hardening
- Attendance/Leave validation now uses integer `employees.id` (`AttendanceController.php:50`, `:115`; `LeaveController.php:50`, `:118`), preventing cross-tenant employee FK injection.
- Tenant ownership is enforced before create/update: `AttendanceController.php:58-63`, `:123-128`; `LeaveController.php:60-65`, `:128-133`.
- Created records bind the authenticated user's tenant: `AttendanceController.php:66`, `LeaveController.php:68-69`.
- `TenantScope` is active on `Attendance`, `Leave`, and `Employee`: `backend/app/Models/Attendance.php:32`, `backend/app/Models/Leave.php:34`, `backend/app/Models/Employee.php:38`.
- Routes carry `auth.token` + RBAC permissions: `backend/routes/api.php:553`, `:576-587`.

### 2.4 RBAC Middleware Alignment on Audited API Routes (`routes/api.php`)
- Fault Correlation: `nas.manage` for mutations, `nas.view` for reads, at `backend/routes/api.php:702-708`.
- Vendor Cert Center: `vendors.manage` for mutations, `vendors.view` for reads, at `backend/routes/api.php:711-718`.
- SaaS Subscription: `subscribers.create`/`subscribers.view`/`subscribers.update`/`invoices.create` per operation, at `backend/routes/api.php:721-729`.
- Fraud Detection: `subscribers.view`/`create`/`update` per operation, at `backend/routes/api.php:732-738`.
- Credit-Risk: `subscribers.view`/`create`/`update`/`manage` per operation, at `backend/routes/api.php:741-749`.
- Financial Anomaly: `reports.audit` on every route, at `backend/routes/api.php:752-760`.
- Regions static routes (`/snapshots`, `/alerts`, `/incidents`, `/forecasts`, `/dashboard`) are matched before `/{code}` (`backend/routes/api.php:685-699`), preventing wildcard shadowing of protected static endpoints.

### 2.5 FORCE RLS Alignment
- Recorded baseline at `27320cb4`: `46/46` tenant tables have live `FORCE RLS` and `50` policies; `freeradius_aaa` runs on the dedicated `freeradius_app` role. This was the verified baseline for the merge train and is not re-queried in this sandbox.
- Application-layer alignment: every audited P2 model registers `TenantScope` — `BillingReconciliationGap.php:74`, `FinancialAnomaly.php:73`, `FinancialAnomalyRule.php:61`, `RevenueLeakageTracker.php:61`, `VendorComplianceAssessment.php:65`, `VendorPerformanceScorecard.php:72`, `SaasSubscription.php:67`, `SaasUsageRecord.php:58`, `SaasInvoice.php:66`. Services additionally pass explicit `tenant_id` predicates, giving defense in depth above RLS.
- `SaasPlan` intentionally has no tenant scope and no `tenant_id` column (`SaasPlan.php:28-57`); it is a shared catalog model. No tenant data is stored in it.

### 2.6 Mass Assignment & Input Validation (`hunt-api-misconfig`)
- Request data is validated with explicit allow-lists before service calls; controllers do not mass-assign raw request arrays:
  - `FraudDetectionController.php:36-38`, `:64-75`, `:126-130`.
  - `FinancialAnomalyController.php:135-140`.
  - `FaultCorrelationController.php:150-152`.
- Services build explicit attribute arrays for `create`/`update` and pass `tenant_id` from the resolved context, not from request input: `FraudDetectionService.php:134-150`, `:169-175`; `CreditRiskService.php:135-149`, `:168-173`; `FinancialAnomalyService.php:105-124`, `:143-150`; `FaultCorrelationService.php:38-49`, `:100-103`. No `tenant_id` is accepted from the client on these paths.
- No HTTP verb override or debug-route bypass was found in the audited route groups; all require `auth.token` (`backend/routes/api.php:553`, `:685`, `:702`, `:711`, `:721`, `:732`, `:741`, `:752`).

### 2.7 M2M HMAC & Machine Token Authentication
- `AuthenticateMachineIngest` fails closed when the secret is unset (HTTP `503`): `backend/app/Http/Middleware/AuthenticateMachineIngest.php:27-38`.
- HMAC-SHA256 uses `X-Ingest-Timestamp` + `X-Ingest-Signature` over `timestamp.body`, rejects non-numeric timestamps, enforces `±300s` drift, and compares with `hash_equals`: `AuthenticateMachineIngest.php:23`, `:40-60`.
- Machine token option uses constant-time `hash_equals`: `AuthenticateMachineIngest.php:62-70`.
- Rejection responses do not echo secret or header values: `AuthenticateMachineIngest.php:75-85`; test assertion at `backend/tests/Feature/Security/M2mIngestAuthTest.php:102-103`.
- Tests cover expired/future/non-numeric timestamps and invalid signatures: `M2mIngestAuthTest.php:107-129`, plus valid machine-token/HMAC path at `:131-135`.

### 2.8 MFS Webhook HMAC & Replay Protection (`hunt-business-logic`)
- Replay protection middleware verifies timestamp drift `<= 300s`, requires a `>=16` character nonce, uses atomic Redis `SET ... NX` with a 600s TTL, and fails closed in production if Redis is unavailable: `backend/app/Http/Middleware/VerifyMfsReplayProtection.php:32-44`, `:46-53`, `:56-66`, `:67-73`.
- Optional idempotency-key enforcement uses a second atomic Redis `NX` key: `VerifyMfsReplayProtection.php:75-79`.
- Webhook signature tests verify invalid HMAC rejection and valid HMAC acceptance: `backend/tests/Feature/Security/WebhookSecurityTest.php:93-109`, `:112-129`, `:172-182`; replay path covered at `:218-223`.

### 2.9 Secret & Credential Hygiene (`evidence-hygiene`)
- No secret values, tokens, cookies, or personal data are recorded in this audit document.
- M2M secret is read from config (`services.m2m_ingest.secret`) with no hardcoded fallback: `AuthenticateMachineIngest.php:27-28`.
- Rejection logs record only path and reason, not credential values: `AuthenticateMachineIngest.php:31-33`, `:77-80`.
- Live runtime `/opt/isp-billing` was not touched; secrets under `/opt/isp-billing/infra/secrets/*` were not read or reproduced.

---

## 3. Remaining Hardening Items

| ID | Severity | Finding | Evidence | Recommendation |
|---|---|---|---|---|
| **S-1** | **Medium** | M2M HMAC authentication has no nonce/idempotency cache. A valid signed request can be replayed within the `±300s` timestamp window; the machine-token option has no expiry or replay limit. | `backend/app/Http/Middleware/AuthenticateMachineIngest.php:40-57` (timestamp window only, no nonce check), `:62-67` (static token); contrast with MFS replay middleware at `VerifyMfsReplayProtection.php:55-66`. | Add a Redis `SET NX` nonce (or request-id) cache with TTL ≥ 2× drift window for HMAC requests, and document token rotation for `X-Machine-Token`. |
| **S-2** | **Low** | Hardcoded actor ID `1` is passed on state-changing P2 actions, and some service actor parameters are unused. This weakens audit attribution (who resolved/acknowledged) and stores `null` where a UUID is expected. | `FraudDetectionController.php:132`; `CreditRiskController.php:132` with `CreditRiskService.php:170`; `FinancialAnomalyController.php:142` with `FinancialAnomalyService.php:132-152`; `FaultCorrelationController.php:156` with `FaultCorrelationService.php:89-105`. | Use the authenticated user identifier and persist it consistently. |
| **S-3** | **Low** | Attendance/Leave create paths use `Auth::user()?->tenant_id` instead of strict tenant resolution; inconsistent tenant context could write `null`. | `AttendanceController.php:66`; `LeaveController.php:68-69`. | Use the same strict tenant resolver as the P2 controllers. |
| **S-4** | **Info** | Detection/scoring services are simulation-labeled and do not consume a live event stream. This is a functional scope limit, not an auth flaw. | `FraudDetectionService.php:54-64`, `:108-109`; `CreditRiskService.php:42-43`, `:107-108`; `FinancialAnomalyService.php:78-79`; `FaultCorrelationService.php:133-134`. | Track as product follow-up before live detection is claimed. |
| **S-5** | **Info** | `M2mIngestAuthTest.php:118` assertion depends on a `time() ± 301` boundary against a `±300s` validator; a second-boundary crossing can make the test time-sensitive. | `backend/tests/Feature/Security/M2mIngestAuthTest.php:112-119`; `AuthenticateMachineIngest.php:23`, `:50`. | Use a frozen clock or wider margin. |

---

## 4. Operational Pre-Rollout Gates (Not Closed by This Audit)

1. **Controlled rollout to `/opt/isp-billing`** remains gated behind Category B/C approval; live runtime is still at `c0f47f67`, not `27320cb4`.
2. **`M2M_INGEST_SECRET` provisioning** must occur before live M2M telemetry/ingest traffic; without it, `auth.m2m` fails closed with HTTP `503` (`AuthenticateMachineIngest.php:30-38`).
3. **Key rotation** for previously exposed research credentials remains an operator-controlled Category B action per prior audit history (`docs/audit/REMEDIATION_MATRIX.md` `P0-11` closure record).
4. **Live external gates** remain: live OLT/ONU hardware, live bank BEFTN SFTP/API, physical mobile device E2E, and isolated-lab Part 10 benchmarks (`docs/audit/CAPACITY_BENCHMARK_PLAN.md`, recorded `[BLOCKED]`).

---

## 5. Cross-Reference

- Code quality review: `docs/audit/FINAL_CODE_REVIEW.md`.
- Release state: `docs/audit/RELEASE_READINESS.md`.
- Finding history: `docs/audit/REMEDIATION_MATRIX.md`.
