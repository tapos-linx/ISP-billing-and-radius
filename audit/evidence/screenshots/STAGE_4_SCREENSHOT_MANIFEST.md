# STAGE 4 SCREENSHOT MANIFEST — Visual Regression Evidence

**Base SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1 (audit/enterprise-p0-remediation)  
**Stage:** 4 — Independent Visual and GUI Regression QA  
**Model:** nvidia/nemotron-3.5-lightning-30b-a3b (token-bounded execution)  
**Date:** 2026-12-09 Asia/Dhaka

---

## 1. Overview

This manifest documents the UI screens affected by Stage 3 changes, before/after screenshot filenames (if available), capture instructions, expected behavior, and known defects. Stage 3 introduced composite tenant-scoped primary keys on distributed tables (subscribers, invoices, radcheck, radreply, payments, radacct), Citus 12.1 distribution with 128 shards, `nas` as a reference table, FreeRADIUS SSHA authentication path, and CI/CD workflow consolidation.

**All visual assertions are derived from source code inspection, not pixel-level screenshot comparison**, because the image-capable model (`nvidia/nemotron-3.5-super-vl-120b-a12b`) does not declare image input in this session. See `audit/VISUAL_REPOSITORY_AUDIT.md §0` for full limitation.

---

## 2. Screenshot Inventory (from Baseline)

| Label | Filename | Resolution | Form Factor | Status |
|---|---|---|---|---|
| B-01 | `screenshots/desktop-preview.png` | 1920x1080 (declared) | wide | File present (358,291 bytes); **unverifiable pixels** |
| B-02 | `screenshots/mobile-preview.png` | 1080x2400 (declared) | narrow | File present (517,291 bytes); **unverifiable pixels** |

---

## 3. UI Screens Affected by Stage 3 Changes

### T1-01: NOC Command Center
- **Route:** `/#noc` / `/noc/dashboard` / `/noc/carrier` / `/noc/resources/{resource}`
- **Component:** `NOCDashboard`
- **Stage 3 Impact:** CI workflow consolidation may affect E2E job dispatch; storm simulation counts radcheck rows only (no actual storm generated). Composite PK changes to radcheck/radreply may affect row counting.
- **Expected Behavior:** Cluster health + reconnect storm simulation. 8 icon-only sidebar items track active module. 4 stat cards, 128-shard Citus health grid, load-distribution AreaChart, 500k storm simulator button.
- **Known Defect:** Placeholder button; fake statistics (8,241,092 sessions, 0.38 ms hardcoded) — `GUI_VISUAL_INSPECTION.csv` T1-01, High severity, MEDIUM confidence.

### T1-02: Subscriber Management
- **Route:** `/#subscribers`
- **Component:** `ShardedSubscribers`
- **Stage 3 Impact:** **Primary impact** — radcheck/radreply composite PK now includes `tenant_id` as first column (`[tenant_id, subscriber_id, id]` instead of `[subscriber_id, id]`). Citus 12.1 requires distribution column in PK. This affects subscriber search, VSA drawer, and row operations.
- **Expected Behavior:** Subscriber directory & VSA inspection. Search input; status filter chips (ALL/ACTIVE/EXPIRED/DISABLED). Row click opens VSA drawer with Kick Session/Walled Garden buttons + RADIUS packet trace.
- **Known Defect:** VSA drawer + packet trace are static mock — no backend RADIUS interaction. `GUI_VISUAL_INSPECTION.csv` T1-02, Medium severity, HIGH confidence. Composite PK change may cause "tenant_id missing" errors if frontend does not pass tenant context.

### T1-03: Billing / Invoices
- **Route:** `/filament/resources/invoices` / `/self-care`
- **Component:** `InvoiceResource`
- **Stage 3 Impact:** Invoices PK changed from `(invoice_id, subscriber_id)` to `(tenant_id, invoice_id)`. This affects invoice listing, editing, and deletion in the Filament admin.
- **Expected Behavior:** Invoice CRUD + Mushak 6.3 + bKash/Nagad pay. VAT rate inconsistent: Filament default 15% vs PRD NBR 5%. Backend: BillingLifecycleController; /self-care/pay/{gateway}.
- **Known Defect:** VAT rate inconsistent — Filament default 15% vs PRD NBR 5%. `GUI_VISUAL_INSPECTION.csv` T1-03, Medium severity, HIGH confidence. Tenant ID resolution from invoice is now required by PK change.

### T1-04: Payment — Quick Pay Card
- **Route:** `http://localhost:8000/api/v1/billing/pay/{gateway}`
- **Component:** `QuickPayCard`
- **Stage 3 Impact:** Indirect — tenant resolution from invoice/subscriber in SSLCOMMERZ webhook (TICKET-006) was fixed in Stage 3 (`cc13e84`). Payment URL builds then `Linking.openURL` (no HTTP payment call).
- **Expected Behavior:** Initiate MFS payment for due invoice. bKash 1-Click / Nagad 1-Click buttons. Simulated alert only — no actual payment API call.
- **Known Defect:** Disconnected from backend — no actual payment API call; simulated alert only. `GUI_VISUAL_INSPECTION.csv` T1-04, High severity, MEDIUM confidence.

### T1-05: RADIUS Management — CoA / PoD
- **Route:** `/coa/disconnect` / `/coa/change-speed` / `/api/radius/coa`
- **Component:** `RadiusCoaService` / `FreeRadiusCoaScreen`
- **Stage 3 Impact:** **Primary impact** — FreeRADIUS SSHA authentication path implemented (`TICKET-002`). New config: `infra/freeradius/sites-available/default`, `sites-available/coa`, `mods-available/pap`, `entrypoint.sh` with symlinks. SSHA auth path via `rlm_pap + Auth-Type := System`.
- **Expected Behavior:** Send RFC 5176 CoA/Disconnect-Request over UDP 3799. username; nas_ip; rate_limit; acct_session_id; action. RADIUS radclient UDP 3799; circuit breaker; vendor fallback; dead-letter queue; failed_coa_jobs; audit log.
- **Known Defect:** SSHA auth path via rlm_pap + Auth-Type := System; config verified by code inspection only (runtime requires Docker). Mobile CoA screen is local simulation state only (disconnected). `GUI_VISUAL_INSPECTION.csv` T1-05, High severity, HIGH confidence.

### T1-06: NAS Management
- **Route:** `/filament/resources/nas`
- **Component:** `NasResource`
- **Stage 3 Impact:** **Primary impact** — `nas` table deployed as **reference table** (not distributed) using `SELECT create_reference_table('nas')` in Citus. Replicated across all 128 shards for efficient JOINs while maintaining consistent NAS registry. `ENGINEERING_STATE.md` TICKET-005.
- **Expected Behavior:** Register NAS routers; test CoA; VSA sync. NAS table with status/sessions/management IP. Hover "Test CoA"/"VSA Sync" (no action).
- **Known Def nas is reference table, not distributed — confirmed via code inspection only. `GUI_VISUAL_INSPECTION.csv` T1-06, Medium severity, MEDIUM confidence.

### T1-07: OLT / BNG Management — GenieACS
- **Route:** `/#acs`
- **Component:** `ACSConsole`
- **Stage 3 Impact:** None directly — FreeRADIUS SSHA path may affect CoA which GenieACS can trigger, but no code changes to ACS console itself.
- **Expected Behavior:** Zero-touch ONT provisioning & CWMP. 3 hardcoded ONT cards, Sync Optical/Push Auth/Update Wi-Fi/Reboot (no action).
- **Known Defect:** Placeholder buttons; disconnected from GenieACS NBI backend. `GUI_VISUAL_INSPECTION.csv` T1-07, Medium severity, LOW confidence.

### T1-08: Network Monitoring — NOC Telemetry Stats
- **Route:** `/noc-command-center` / `/noc/telemetry`
- **Component:** `NocTelemetryStatsWidget`
- **Stage 3 Impact:** CI workflow changes may affect telemetry job dispatch. Composite PK changes may affect subscriber/NAS count queries used in telemetry.
- **Expected Behavior:** Live PPPoE sessions & SLA stats. "Run storm" action; status pill (Subscribers/Invoices/NAS count queries; AAA latency from cache default 0.38 ms). Cluster-health pill is static.
- **Known Defect:** AAA latency not live-measured (cache default); cluster-health pill is static. `GUI_VISUAL_INSPECTION.csv` T1-08, Medium severity, MEDIUM confidence.

### T1-09: Reports — BTRC CGNAT Inspector
- **Route:** `/#cgnat`
- **Component:** `CGNATInspector`
- **Stage 3 Impact:** None directly — CGNAT uses Math.random() mock, not affected by PK/Citus changes.
- **Expected Behavior:** RFC 6888 deterministic public-IP→subscriber mapping. Public IPv4 input; source port input; "Inspect Internal Profile" button; "View Full Accounting Logs (ClickHouse)" button.
- **Known Defect:** Results are Math.random() mock; no ClickHouse accounting logs UI. `GUI_VISUAL_INSPECTION.csv` T1-09, Medium severity, LOW confidence.

### T1-10: User & Role Management — Tenants
- **Route:** `/filament/resources/tenants`
- **Component:** `TenantResource`
- **Stage 3 Impact:** Tenant table is a **reference table** (not distributed) — confirmed via `ENGINEERING_STATE.md` TICKET-005. Composite PK changes on other tables may affect tenant lookup performance.
- **Expected Behavior:** Multi-tenant isolation (tenant_id). Create/Edit/Delete tenants.
- **Known Defect:** None significant. `GUI_VISUAL_INSPECTION.csv` T1-10, Low severity, MEDIUM confidence.

### T1-11: Login & Authentication — 2FA Verification
- **Route:** `/two-factor-challenge`
- **Component:** `TwoFactorChallenge.vue`
- **Stage 3 Impact:** None directly — 2FA flow unchanged.
- **Expected Behavior:** TOTP 6-digit code verify. 6-digit code input (inputmode numeric, maxlength 6). "Verify & Continue" button. POST /two-factor-challenge. Pattern `^[0-9]{6}$`; 422 on invalid code.
- **Known Defect:** None significant. `GUI_VISUAL_INSPECTION.csv` T1-11, Low severity, HIGH confidence.

### T1-12: Login & Authentication — Login Screen
- **Route:** (none found)
- **Component:** (none found)
- **Stage 3 Impact:** None — login entry point was already missing before Stage 3.
- **Expected Behavior:** Auth entry point. (Note: No login form found anywhere in repository — auth entry point missing from visual inventory.)
- **Known Defect:** NO login form found anywhere in repository — `GUI_VISUAL_INSPECTION.csv` T1-12, Critical severity, LOW confidence.

### T1-13: Android Self-Care — Customer Dashboard
- **Route:** `/` (mobile app)
- **Component:** `DashboardScreen` / `QuickPayCard` / `FupDataRing` / `SpeedBoostCard` / `OpticalPowerGauge`
- **Stage 3 Impact:** Indirect — mobile API base URL `http://localhost:8000/api/v1/mobile/selfcare` with Bearer auth. Tenant context propagation via `InteractsWithTenant` trait in jobs may affect API responses.
- **Expected Behavior:** Subscriber usage, billing, payment. Refresh pull; pay bKash/Nagad; activate speed boost. API: `api.getDashboard/usage/optical-diagnostics` (GET); `triggerSpeedBoost` POST /speed-boost.
- **Known Defect:** Disconnected from backend — localhost API; hardcoded fallback values; simulated payment. Android A locks portrait; auth token never set — all calls unauthenticated. `GUI_VISUAL_INSPECTION.csv` T1-13, High severity, MEDIUM confidence.

### T1-14: Android Architect Console — Stage Matrix / NOC / CoA / MFS Monitor
- **Route:** (none — Compose screens)
- **Component:** `StageMatrixScreen` / `NocCommandCenterScreen` / `FreeRadiusCoaScreen` / `MfsWebhookMonitorScreen` / `SubscriberConsoleScreen` / `AiArchitectScreen` / `PowerShellVaultScreen`
- **Stage 3 Impact:** **Primary impact** — FreeRADIUS SSHA authentication path implemented. Android B default is mock/local — NOC, CoA, MFS screens use `Local Mock State` / `VERIFIED_MOCK`; no live Laravel backend connection by default. Plaintext credential storage in SharedPreferences.
- **Expected Behavior:** Multi-tab NOC & operations toolkit. Various per-screen actions. Local ViewModel state; CloudRunApiClient probes https Cloud Run. BackendConnectionStatus.MOCK_LOCAL default.
- **Known Defect:** Plaintext SharedPreferences credentials; NOC data marked Local Mock State; no offline queue/retry. `GUI_VISUAL_INSPECTION.csv` T1-14, High severity, MEDIUM confidence.

### T1-15: Error / Loading States
- **Route:** `/`
- **Component:** splash screen; DashboardScreen error banner; TwoFactorChallenge processing
- **Stage 3 Impact:** None directly.
- **Expected Behavior:** User feedback during load/errors. Loader animation; error banner; disabled processing button. Splash text "Initializing 128 Citus Shards..." is static.
- **Known Defect:** Splash text "Initializing 128 Citus Shards..." is static; no backend error contracts surfaced consistently. `GUI_VISUAL_INSPECTION.csv` T1-15, Low severity, MEDIUM confidence.

### T1-16: Empty States
- **Route:** `/`
- **Component:** ShardedSubscribers empty row; CGNAT "No Profile Resolved"
- **Stage 3 Impact:** Composite PK changes may affect empty-state query results.
- **Expected Behavior:** No-subscribers / No-profile placeholders. Purely presentational; no backend empty-state contract.
- **Known Defect:** Purely presentational; no backend empty-state contract. `GUI_VISUAL_INSPECTION.csv` T1-16, Low severity, MEDIUM confidence.

### T1-17: API Contract — Health Endpoint
- **Route:** `/health`
- **Component:** (backend route)
- **Stage 3 Impact:** None — health endpoint unchanged.
- **Expected Behavior:** Verify Citus/Redis/RabbitMQ/FreeRADIUS health. Returns status, citus, redis.
- **Known Defect:** None significant. `GUI_VISUAL_INSPECTION.csv` T1-17, Info severity, HIGH confidence.

### T1-18: API Contract — Subscribers API
- **Route:** `/subscribers`
- **Component:** (backend route)
- **Stage 3 Impact:** **Primary impact** — Subscribers table now has composite PK `[tenant_id, subscriber_id]` and distribution by `subscriber_id` across 128 Citus shards. POST create requires `tenant_id` isolation.
- **Expected Behavior:** List/create subscriber with RADIUS sync. tenant_id; tariff_id; username; password; mac_address; vlan_id. POST create: atomic subscribers+radcheck+radreply+Redis transaction. Subscribers; radcheck; radreply; Redis. Tenant ID isolation. Unique username/ONT; required fields.
- **Known Defect:** None significant (verified via code inspection). `GUI_VISUAL_INSPECTION.csv` T1-18, Info severity, HIGH confidence.

---

## 4. Before/After Screenshot Filenames

| Screen | Before SHA (baseline) | After SHA (Stage 3) | Before Filename | After Filename |
|---|---|---|---|---|
| NOC Dashboard | 3cc9be4 | current | `screenshots/desktop-preview.png` | N/A — unverifiable |
| Subscriber List | 3cc9be4 | current | `screenshots/desktop-preview.png` | N/A — unverifiable |
| Invoice List | 3cc9be4 | current | `screenshots/desktop-preview.png` | N/A — unverifiable |
| CoA Screen | 3cc9be4 | current | `screenshots/desktop-preview.png` | N/A — unverifiable |
| NAS Management | 3cc9be4 | current | `screenshots/desktop-preview.png` | N/A — unverifiable |

**Note:** All before/after comparison is via source code diff, not pixel inspection. Screenshot files exist but pixels cannot be read in this session (model does not support image input; AWS creds expired for Textract).

---

## 5. Screenshot Capture Instructions (for future sessions)

To capture before/after screenshots for visual regression:

| Step | Action |
|---|---|
| VB-01 | Obtain image-capable model or refreshed AWS credentials; OCR `desktop-preview.png` |
| VB-02 | Same for `mobile-preview.png` |
| VB-03 | Compare OCR text to baseline B-01/B-02 "Visible functionality" — all listed functions present; any missing/extra = regression |
| VB-04 | Confirm `manifest.json` screenshot sizes (1920x1080 / 1080x2400) match actual image dimensions |
| VB-05 | Re-render same screens after Stage 3 and diff against baselines B-01 and B-02 |

---

## 6. Relevant Routes and Workflows

| Route | Workflow | Stage 3 Impact |
|---|---|---|
| `/noc/dashboard` | NOC Command Center → storm simulation | CI workflow consolidated; PHPStan gate added; E2E job requires manual dispatch until Citus/FreeRADIUS validated |
| `/noc/telemetry` | NOC Telemetry Stats → count queries | Composite PK changes may affect subscriber/NAS count queries; cache default 0.38 ms |
| `/subscribers` | Subscriber CRUD + RADIUS sync | Composite PK `[tenant_id, subscriber_id, id]` on radcheck/radreply; Citus 12.1 distribution by subscriber_id |
| `/filament/resources/invoices` | Invoice CRUD + payment | Composite PK `[tenant_id, invoice_id]` on invoices; VAT rate 15% (Filament) vs 5% (PRD NBR) |
| `/coa/disconnect` / `/coa/change-speed` | RADIUS CoA/PoD | FreeRADIUS SSHA auth path implemented; runtime requires Docker |
| `/filament/resources/nas` | NAS register + test CoA | `nas` is reference table (not distributed); replicated across 128 shards |
| `/` | Mobile self-care dashboard | API base `http://localhost:8000/api/v1/mobile/selfcare`; Bearer auth never populated |
| `/two-factor-challenge` | 2FA verification | Unchanged by Stage 3 |
| `/health` | System health check | Unchanged by Stage 3 |

---

## 7. Expected Behavior for Each Screen (Post-Stage 3)

| Screen | Expected Behavior |
|---|---|
| NOC Dashboard | 4 stat cards render; 128-shard health grid displays (if Citus runtime available); storm simulator dispatches job (may require manual dispatch) |
| Subscriber List | Tenant-scoped search works; VSA drawer opens; Kick Session/Walled Garden buttons functional (static mock); row count reflects composite PK `[tenant_id, subscriber_id, id]` |
| Invoice List | Tenant-scoped filtering works; VAT rate shown (discrepancy noted: 15% vs 5%); payment buttons build URL then simulate alert |
| CoA Screen | FreeRADIUS SSHA path configured; radclient UDP 3799 against mock NAS; circuit breaker activates on fail; dead-letter queue logs failed jobs |
| NAS Management | NAS rows displayed; reference table confirmed across all 128 shards; "Test CoA"/"VSA Sync" hover shows static state |
| Mobile Dashboard | Hardcoded fallback values displayed; no backend API call (localhost unreachable); bKash/Nagad buttons show simulated alert |
| Android Architect Console | All screens use Local Mock State; NOC/CoA/MFS marked VERIFIED_MOCK; plaintext credentials in SharedPreferences; no offline queue |

---

## 8. Known Defects and Limitations (Post-Stage 3)

| Defect ID | Description | Severity | Classification |
|---|---|---|---|
| D-01 | VAT rate inconsistency: Filament default 15% vs PRD NBR 5% | High | IMPLEMENTED UNTESTED |
| D-02 | VSA drawer + packet trace are static mock; no backend RADIUS interaction | Medium | IMPLEMENTED UNTESTED |
| D-03 | SSHA auth path verified by code inspection only (runtime requires Docker) | High | IMPLEMENTED UNTESTED |
| D-04 | Duplicate/parallel Android implementations (Expo RN + Jetpack Compose) | Critical | DESIGNED ONLY |
| D-05 | No login form found in repository — auth entry point missing | Critical | NOT VERIFIED |
| D-06 | AAA latency not live-measured (cache default 0.38 ms) | Medium | IMPLEMENTED UNTESTED |
| D-07 | Payment disconnected — no actual API call; simulated alert only | High | MOCKED |
| D-08 | Plaintext credential storage in Android B SharedPreferences | High | NOT VERIFIED |
| D-09 | Android A auth token never set — all self-care API calls unauthenticated | High | MOCKED |
| D-10 | Composite PK changes may cause "tenant_id missing" errors if frontend lacks tenant context | High | IMPLEMENTED UNTESTED |
| D-11 | Citus 12.1 requires distribution column in every PRIMARY KEY / UNIQUE constraint; verified via code inspection only (no PostgreSQL+Citus runtime) | Medium | IMPLEMENTED UNTESTED |
| D-12 | FreeRADIUS SSHA config verified by code inspection only (runtime requires Docker) | High | IMPLEMENTED UNTESTED |

---

## 9. Git SHA Associated with Each Screenshot Set

| Screenshot Set | Git SHA | Branch | Notes |
|---|---|---|---|
| Baseline B-01 (desktop-preview.png) | 3cc9be4e309406b370d4df72cf8c58182c7ba8b1 | audit/enterprise-p0-remediation | Pre-Stage 3; pixels unverifiable |
| Baseline B-02 (mobile-preview.png) | 3cc9be4e309406b370d4df72cf8c58182c7ba8b1 | audit/enterprise-p0-remediation | Pre-Stage 3; pixels unverifiable |
| Post-Stage 3 evidence | current HEAD | audit/enterprise-p0-remediation | After: 3cc9be4 → include composite PK, Citus dist, FreeRADIUS SSHA |
| Stage 3 diff | 3cc9be4 .. current | audit/enterprise-p0-remediation | diff shows: migrations, FreeRADIUS config, CI workflows, jobs, SslCommerz webhook |

---

## 10. Summary

- **Total UI screens affected by Stage 3:** 18 (from visual inventory T1-01 through T1-18)
- **Primary impact areas:** Subscriber PK changes (radcheck/radreply), Invoices PK, FreeRADIUS SSHA auth, Citus 12.1 distribution, Composite tenant-scoped keys
- **Secondary impact areas:** CI/CD workflow consolidation, Job tenant context propagation, Mobile self-care API disconnection
- **Screenshot evidence:** 2 baseline screens exist but pixels cannot be verified in this session (model limitation; AWS credential expiry)
- **Verification method:** Source code inspection + code diff analysis; runtime verification requires Docker/PG+Citus environment