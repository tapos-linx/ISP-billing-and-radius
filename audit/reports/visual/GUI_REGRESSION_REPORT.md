# GUI REGRESSION REPORT — Web / Filament GUI (Stage 4B Visual Inspection)

**ISP Billing & RADIUS — Carrier BSS/OSS**
**Stage:** 4 — Independent Visual and GUI Regression QA (Stage 4B)
**Repository:** `Z:\dev\repos\ISP-billing-and-radius`
**Branch:** `audit/enterprise-p0-remediation`
**Current HEAD:** `de177d3b9f4a154b9d1a23c379ca9c6237c3997c` (short `de177d3`)
**Stage-4 baseline SHA:** `3cc9be4e309406b370d4df72cf8c58182c7ba8b1` (6 commits behind HEAD; working tree has uncommitted changes)
**Audit date:** 2026-12-09 Asia/Dhaka
**Mode:** READ-ONLY visual inspection. No source-code changes, no production access, no real payments.

---

## 1. Evidence & limitation (read before comparing)

| Item | Detail |
|---|---|
| Screenshots found | `screenshots/desktop-preview.png` (358,291 bytes; declared 1920×1080 wide, label "ISP Telecom BSS/OSS Architect Console") and `screenshots/mobile-preview.png` (517,291 bytes; declared 1080×2400 narrow, label "ISP Billing Customer Self-Care & Real-Time Usage"). |
| Screen recordings / other screenshots | None found in repository. |
| Pixel inspection | **Not possible.** `read_image` returned: `model "nvidia/nemotron-3.5-super-vl-120b-a12b" does not declare image input; switch to an image-capable model to read images`. AWS Textract OCR failed: `InvalidSignatureException: Signature expired` (session AWS credentials expired). |
| Before/after comparison | **Not possible.** Only baseline screenshots exist (both at baseline SHA `3cc9be4`); there is no comparable "after" screenshot pair, no identifiable per-screenshot Git revision, and viewports cannot be confirmed comparable. No pixel-level regression can be claimed. |
| Evidence basis | All GUI findings below are inferred from authoritative source code that renders each screen (`index.html` SPA, Filament `backend/` resources/pages/widgets, `stage5/` Vue self-care, `openapi.yaml`), i.e. verified *UI intent*, not verified pixels. Findings that depend on unrenderable pixels are classified `SCREENSHOT UNAVAILABLE` or `UNVERIFIED` with Confidence `LOW`/`MEDIUM`. |
| Screenshot cross-reference | Baseline B-01 = `screenshots/desktop-preview.png`; B-02 = `screenshots/mobile-preview.png`. Manifest refs: `manifest.json#L117-131`. Full inventory: `audit/SCREENSHOT_BASELINE_INDEX.md`. |

## 2. Classification definitions

| Classification | Meaning in this report |
|---|---|
| REGRESSION | Visual defect introduced between baseline `3cc9be4` and current HEAD `de177d3`, confirmed by a comparable before/after screenshot pair. |
| PRE-EXISTING DEFECT | Defect present in source at baseline and still present at HEAD; not introduced by Stage 3/4 (no before/after pixel proof available). |
| ACCEPTABLE CHANGE | Intentional Stage 3/4 change that renders correctly per source; no visual defect. |
| IMPROVEMENT | Visible improvement over baseline supported by source/diff. |
| UNVERIFIED | Cannot be confirmed or refuted from available evidence (requires pixel inspection, runtime, or access-control test evidence). |
| SCREENSHOT UNAVAILABLE | Finding depends on screenshot pixels that cannot be inspected in this session. |

> **Authorization disclaimer:** A screenshot cannot prove backend authorization. All authorization findings in this report are `UNVERIFIED` unless supported by independent access-control test evidence (none executed in-session; `backend/tests/Feature/TenantRbacPolicyTest.php` exists but was not run).

---

## 3. GUI findings (Web / Filament / stage5 self-care)

Findings G-01 … G-19 map to visual inventory T1-01 … T1-18 (`audit/GUI_VISUAL_INSPECTION.csv`) plus the screenshot-evidence gap. SHA column: baseline `3cc9be4` → current HEAD `de177d3`.

### G-01 — NOC Command Center: fake statistics + placeholder storm button
| Field | Value |
|---|---|
| Finding ID | G-01 |
| Screen / workflow | Web GUI — NOC Command Center (NOCDashboard), client-side SPA, `index.html` |
| Screenshot / evidence | B-01 `screenshots/desktop-preview.png` (pixels unverifiable); `index.html#L167-275`; `backend/app/Filament/Pages/NocCommandCenter.php#L44-56` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` (unchanged) |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | "Run 500k Storm" triggers a real reconnect-storm job; stat cards reflect live cluster metrics |
| Observed behavior | Button runs a frontend-only `setTimeout` pushing mock log lines; stat cards hardcoded (8,241,092 sessions, 450 Gbps, 0.38 ms, 42 LOS alarms); Filament `simulateReconnectStorm` only counts `radcheck` rows and writes a cache key — no storm generated |
| Reproduction | Open desktop SPA → NOC module → click "Run 500k Storm"; observe console/network: no backend load, only cache write `noc.last_storm_latency_ms` |
| Recommended correction | Back the button with a real dispatched job; replace hardcoded stat values with live metrics; label any simulated data as "mock" |

### G-02 — Subscriber Management: duplicate menu domain + static VSA drawer
| Field | Value |
|---|---|
| Finding ID | G-02 |
| Screen / workflow | Web GUI — Subscriber Management (`ShardedSubscribers`), route `/#subscribers` |
| Screenshot / evidence | B-01 (pixels unverifiable); `index.html#L277-457`; Filament `SubscriberResource` covers the same area |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | HIGH |
| Expected behavior | Single subscriber directory; row click opens live VSA drawer with Kick Session / Walled Garden + real RADIUS packet trace |
| Observed behavior | Duplicate menu domain (Filament `SubscriberResource` overlaps SPA area); VSA drawer + RADIUS packet trace are static mock — no backend RADIUS interaction |
| Reproduction | Open Subscriber module → click a row → VSA drawer opens with static content; no UDP/RADIUS exchange occurs |
| Recommended correction | Consolidate duplicate menu entries; back VSA drawer and packet trace with live RADIUS/CoA calls |

### G-03 — Billing / Invoices: VAT rate inconsistency (15% vs NBR 5%)
| Field | Value |
|---|---|
| Finding ID | G-03 |
| Screen / workflow | Web GUI — Billing / Invoices (`InvoiceResource`), route `/filament/resources/invoices` and `/self-care` |
| Screenshot / evidence | B-01 (pixels unverifiable); `backend/app/Filament/Resources/InvoiceResource.php#L82` (default `vat_rate_percent` 15.00); PRD NBR 5%; `mobile/components/QuickPayCard.tsx#L23-24` (5% VAT) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | HIGH |
| Expected behavior | VAT rate consistent with PRD/NBR (5%) everywhere invoices are displayed |
| Observed behavior | Filament `InvoiceResource` defaults `vat_rate_percent` to 15%; self-care QuickPayCard uses NBR 5%; discrepancy between admin and customer-facing views |
| Reproduction | Create/view an invoice in Filament admin → observe 15% default VAT; open customer QuickPayCard → observe 5% VAT breakdown |
| Recommended correction | Align Filament default and self-care display to PRD NBR 5%; make VAT rate tenant-configurable with a single source of truth |

### G-04 — Payment (Quick Pay Card): disconnected from backend / simulated alert
| Field | Value |
|---|---|
| Finding ID | G-04 |
| Screen / workflow | Web + self-care payment — Quick Pay / bKash-Nagad, route `/self-care/pay/{gateway}`; client builds `http://localhost:8000/api/v1/billing/pay/{gateway}` |
| Screenshot / evidence | B-01 / B-02 (pixels unverifiable); `stage5/.../Dashboard.vue#L51-53`; `mobile/components/QuickPayCard.tsx#L26-46`; OpenAPI has `/self-care/pay/{gateway}`, no `/api/v1/billing/pay` route |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | Paying an invoice issues a real payment request to the configured gateway backend |
| Observed behavior | `handleMfsPay`/`payWith` builds a pay URL then calls `Linking.openURL` (mobile) / shows a simulated "Payment Success" alert (web) — no actual HTTP payment call; `/api/v1/billing/pay/{gateway}` route does not exist in backend |
| Reproduction | Tap/click bKash or Nagad 1-Click on a due invoice; capture network — no outbound payment request; simulated alert only |
| Recommended correction | Implement real gateway payment call to `/self-care/pay/{gateway}`; remove simulated success alert; align mobile URL with defined OpenAPI route |

### G-05 — RADIUS / session management: CoA screen web present, mobile is local simulation
| Field | Value |
|---|---|
| Finding ID | G-05 |
| Screen / workflow | Web/Filament RADIUS CoA/PoD (`FreeRadiusCoaScreen`, `RadiusCoaService`); mobile CoA screen is local simulation state only |
| Screenshot / evidence | B-01 (pixels unverifiable); `backend/app/Services/Radius/RadiusCoaService.php`; `app/.../FreeRadiusCoaScreen.kt`; `infra/freeradius/sites-available/{default,coa}`, `mods-available/pap`, `entrypoint.sh` (SSHA path, TICKET-002) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT (web side); UNVERIFIED visually (mobile side pixels unavailable) |
| Severity | High |
| Confidence | HIGH (source); MEDIUM (visual) |
| Expected behavior | CoA/PoD (disconnect, change-speed, walled-garden, restore) sends RFC 5176 CoA/Disconnect-Request over UDP 3799 with circuit breaker and dead-letter queue |
| Observed behavior | Web: `RadiusCoaService` implemented with circuit breaker + dead-letter queue; FreeRADIUS SSHA auth path configured by code inspection only (runtime requires Docker). Mobile: CoA screen is local simulation state, disconnected from backend |
| Reproduction | Open CoA screen → enter username/nas_ip/rate_limit/acct_session_id/action → "Test CoA"; confirm no UDP 3799 packet leaves the client (mobile) or confirm real `radclient` flow (web, requires Docker+Citus+FreeRADIUS) |
| Recommended correction | Connect mobile CoA screen to real CoA API; execute runtime CoA test against mock NAS to verify SSHA path |

### G-06 — NAS / BNG management: placeholder "Test CoA" / "VSA Sync" hover buttons
| Field | Value |
|---|---|
| Finding ID | G-06 |
| Screen / workflow | Web GUI — NAS Management (`NasResource`), route `/filament/resources/nas` |
| Screenshot / evidence | B-01 (pixels unverifiable); `index.html#L825-869` (BNGFleetManager); `backend/app/Filament/Resources/NasResource.php` (17,980 bytes, not fully inspected) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | MEDIUM |
| Expected behavior | NAS rows register/test via CoA; "Test CoA" / "VSA Sync" trigger real actions |
| Observed behavior | Hover buttons show static state with no bound action; no backend interaction; `NasResource` not fully inspected |
| Reproduction | Open NAS management → hover/click "Test CoA" / "VSA Sync"; confirm no action or UDP 3799 packet |
| Recommended correction | Bind hover buttons to real CoA/VSA-sync actions or disable/hide them; complete `NasResource` inspection |

### G-07 — OLT / BNG GenieACS TR-069 Console: placeholder buttons, disconnected
| Field | Value |
|---|---|
| Finding ID | G-07 |
| Screen / workflow | Web GUI — GenieACS Console (`ACSConsole`), route `/#acs` |
| Screenshot / evidence | B-01 (pixels unverifiable); `index.html#L459-541`; `backend/app/Http/Controllers/Api/V1/FieldAndCpeController.php` exists but not bound to UI buttons |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | LOW |
| Expected behavior | Zero-touch ONT provisioning & CWMP: Sync Optical / Push Auth / Update Wi-Fi / Reboot call GenieACS NBI |
| Observed behavior | 3 hardcoded ONT cards; buttons write only to local state; no GenieACS NBI call; device data is a static array |
| Reproduction | Click "Reboot"/"Push Auth"/"Update Wi-Fi"; confirm no NBI request is sent |
| Recommended correction | Bind buttons to GenieACS NBI endpoints or mark as placeholder/not implemented |

### G-08 — NOC Telemetry Stats: static cluster-health pill, cached AAA latency
| Field | Value |
|---|---|
| Finding ID | G-08 |
| Screen / workflow | Web GUI — NOC Telemetry Stats (`NocTelemetryStatsWidget`), routes `/noc-command-center` / `/noc/telemetry` |
| Screenshot / evidence | B-01 (pixels unverifiable); `backend/app/Filament/Widgets/NocTelemetryStatsWidget.php`; `index.html#L167-202` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | MEDIUM |
| Expected behavior | Live PPPoE sessions & SLA stats; AAA latency measured live |
| Observed behavior | AAA latency shown from cache default (0.38 ms hardcoded), not live-measured; cluster-health pill is static; count queries against subscribers/invoices/nas |
| Reproduction | Open NOC telemetry; observe status pill and AAA latency; confirm values do not change with real load |
| Recommended correction | Replace cached default with live AAA latency measurement; make cluster-health pill dynamic |

### G-09 — BTRC CGNAT Inspector: Math.random() mock, false deterministic claim
| Field | Value |
|---|---|
| Finding ID | G-09 |
| Screen / workflow | Web GUI — CGNAT Inspector (`CGNATInspector`), route `/#cgnat` |
| Screenshot / evidence | B-01 (pixels unverifiable); `index.html#L544-657` (`calculate()` uses `Math.random()`) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | LOW |
| Expected behavior | Deterministic RFC 6888 public-IP→subscriber mapping from ClickHouse accounting logs |
| Observed behavior | "Inspect Internal Profile" returns `Math.random()`-generated subscriber/phone/NID/ONT/shard/offset; "View Full Accounting Logs (ClickHouse)" has no action; no ClickHouse accounting logs UI |
| Reproduction | Input public IPv4 + source port → click Inspect; confirm output changes randomly on repeat, not deterministic |
| Recommended correction | Back CGNAT lookup with real ClickHouse accounting-log query; remove random mock and false deterministic claim |

### G-10 — Tenants directory: no significant defect
| Field | Value |
|---|---|
| Finding ID | G-10 |
| Screen / workflow | Web GUI — Tenants directory (`TenantResource`), route `/filament/resources/tenants` |
| Screenshot / evidence | B-01 (pixels unverifiable); `backend/app/Filament/Resources/TenantResource.php` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | ACCEPTABLE CHANGE |
| Severity | Low |
| Confidence | MEDIUM |
| Expected behavior | Tenant CRUD available in Filament admin |
| Observed behavior | `TenantResource` provides Create/Edit/Delete; gate policies present; no significant visual defect found |
| Reproduction | Open Tenants directory; verify CRUD renders |
| Recommended correction | None (tenant column visibility in invoices tracked in G-17/D-17) |

### G-11 — 2FA Verification: contract present
| Field | Value |
|---|---|
| Finding ID | G-11 |
| Screen / workflow | Web GUI — 2FA Verification (`TwoFactorChallenge.vue`), route `/two-factor-challenge` |
| Screenshot / evidence | B-01 / B-02 (pixels unverifiable); `stage5/.../TwoFactorChallenge.vue`; `openapi.yaml#L154-168` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | ACCEPTABLE CHANGE |
| Severity | Low |
| Confidence | HIGH |
| Expected behavior | POST `/two-factor-challenge` with 6-digit code → 200 valid / 422 invalid |
| Observed behavior | 6-digit numeric input (inputmode numeric, maxlength 6); pattern `^[0-9]{6}$`; 422 on invalid code; no preceding login flow to reach this screen (see G-12) |
| Reproduction | POST `/two-factor-challenge` with valid 6-digit code → expect 200; invalid → expect 422 |
| Recommended correction | None for the challenge itself; gate reachability behind a real login flow (G-12) |

### G-12 — Login & authentication: NO login form exists anywhere (Critical)
| Field | Value |
|---|---|
| Finding ID | G-12 |
| Screen / workflow | Web GUI — Login / authentication entry point |
| Screenshot / evidence | B-01 (pixels unverifiable); `index.html` (logout icon only, no username/password form); `stage5/.../TwoFactorChallenge.vue` unreachable without preceding login; `openapi.yaml#L154-168` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Critical |
| Confidence | LOW (screen absence source-verified; pixels unavailable) |
| Expected behavior | App presents a login/auth entry point (username + password, or SSO) before any subscriber/billing data is shown |
| Observed behavior | No login screen, login form, `/login` route, or auth entry point exists anywhere in the repository; `index.html` shows only a logout icon; top bar shows "Citus Cluster Healthy" and a clock; 2FA challenge exists but is unreachable |
| Reproduction | Open the app; search all HTML/Vue/TSX/Kotlin for login/password forms; confirm no `/login` route renders |
| Recommended correction | Implement a real login/auth entry point with session management before exposing any subscriber or billing UI |

### G-13 — Android self-care dashboard (web-adjacent): disconnected backend — see ANDROID report
| Field | Value |
|---|---|
| Finding ID | G-13 |
| Screen / workflow | Customer self-care dashboard (Expo RN `DashboardScreen`) — cross-reference ANDROID_REGRESSION_REPORT A-01…A-03 |
| Screenshot / evidence | B-02 `screenshots/mobile-preview.png` (pixels unverifiable); `mobile/screens/DashboardScreen.tsx`; `mobile/services/api.ts` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | Authenticated subscriber dashboard with live usage, billing and payment |
| Observed behavior | Single screen, no router/login; API calls unauthenticated to `http://localhost:8000`; hardcoded fallback values; payment is simulated |
| Reproduction | See ANDROID_REGRESSION_REPORT A-01…A-03 |
| Recommended correction | See ANDROID_REGRESSION_REPORT A-01…A-03 |

### G-14 — Android Architect Console: mock-state NOC/CoA/MFS — see ANDROID report
| Field | Value |
|---|---|
| Finding ID | G-14 |
| Screen / workflow | Android B (Kotlin Compose) Architect Console — cross-reference ANDROID_REGRESSION_REPORT A-04…A-05, A-07 |
| Screenshot / evidence | B-02 (pixels unverifiable); `app/src/main/java/...` (StageMatrixScreen, NocCommandCenterScreen, FreeRadiusCoaScreen, MfsWebhookMonitorScreen) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | Live NOC / CoA / MFS screens connected to backend |
| Observed behavior | All such screens default to `Local Mock State` / `VERIFIED_MOCK`; `BackendConnectionStatus.MOCK_LOCAL` |
| Reproduction | See ANDROID_REGRESSION_REPORT |
| Recommended correction | See ANDROID_REGRESSION_REPORT |

### G-15 — Error / loading states: static splash, no backend error contracts
| Field | Value |
|---|---|
| Finding ID | G-15 |
| Screen / workflow | Web GUI — Splash screen + offline banner + processing states, route `/` |
| Screenshot / evidence | B-01 / B-02 (pixels unverifiable); `index.html#L70-90`; `mobile/screens/DashboardScreen.tsx#L94-98` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Low |
| Confidence | MEDIUM |
| Expected behavior | Loader animation, error banners, disabled processing buttons surfacing real backend error contracts |
| Observed behavior | Splash text "Initializing 128 Citus Shards..." is static; error handling uses generic catch strings; offline banner static with no retry; no consistent backend error contracts |
| Reproduction | Trigger offline/failed API state; observe loader, error banner, processing-button state; confirm no actionable recovery |
| Recommended correction | Surface real backend error contracts; add retry/offline queue; replace static splash with dynamic init status |

### G-16 — Empty states: presentational only
| Field | Value |
|---|---|
| Finding ID | G-16 |
| Screen / workflow | Web GUI — Empty states ("No subscribers match…", "Select a subscriber to inspect", CGNAT "No Profile Resolved") |
| Screenshot / evidence | B-01 (pixels unverifiable); `index.html#L374-379`, `#447-452`, `#647-652` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Low |
| Confidence | MEDIUM |
| Expected behavior | Empty states offer actionable recovery guidance |
| Observed behavior | Purely presentational placeholders; no backend empty-state contract; CGNAT "No Profile Resolved" has no resolution path |
| Reproduction | Apply filters yielding zero results; confirm no recovery action offered |
| Recommended correction | Add actionable empty-state guidance tied to real backend states |

### G-17 — Invoices table: tenant column hidden by default (reseller context risk)
| Field | Value |
|---|---|
| Finding ID | G-17 |
| Screen / workflow | Web GUI — Invoices table (`InvoiceResource`), route `/filament/resources/invoices` |
| Screenshot / evidence | B-01 (pixels unverifiable); `backend/app/Filament/Resources/InvoiceResource.php#L165-169` (`toggleable(isToggledHiddenByDefault: true)`) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Low |
| Confidence | MEDIUM |
| Expected behavior | Tenant context visible by default in a carrier reseller model |
| Observed behavior | Tenant column hidden by default, which may hide multi-tenancy context from admins |
| Reproduction | View invoice list as reseller admin; confirm tenant column is hidden unless toggled |
| Recommended correction | Show tenant column by default for reseller/admin views; keep toggleable for operators |

### G-18 — Health endpoint: OK
| Field | Value |
|---|---|
| Finding ID | G-18 |
| Screen / workflow | API contract — Health endpoint `GET /health` |
| Screenshot / evidence | B-01 (pixels unverifiable); `openapi.yaml#L12-17` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | ACCEPTABLE CHANGE |
| Severity | Info |
| Confidence | HIGH |
| Expected behavior | 200 OK; returns Citus/Redis/RabbitMQ/FreeRADIUS health |
| Observed behavior | Health route defined; runtime verification requires Docker+Citus+FreeRADIUS (not available in-session) |
| Reproduction | GET `/health`; confirm 200 and health payload |
| Recommended correction | Execute runtime health check in target environment |

### G-19 — Subscribers API: composite-PK create contract present
| Field | Value |
|---|---|
| Finding ID | G-19 |
| Screen / workflow | API contract — Subscribers create `POST /api/v1/v1/subscribers` (RADIUS sync) |
| Screenshot / evidence | B-01 (pixels unverifiable); `openapi.yaml#L18-47`; PRD FR-002; migration `2026_12_09_000004_composite_tenant_primary_keys.php` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | ACCEPTABLE CHANGE (source); UNVERIFIED visually |
| Severity | Info |
| Confidence | HIGH |
| Expected behavior | Atomic subscribers + radcheck + radreply + Redis transaction; `tenant_id` isolation; unique username/ONT |
| Observed behavior | Contract defined; composite PK `[tenant_id, subscriber_id]`; Citus 12.1 distribution column in PK; verified by code inspection only (no PostgreSQL+Citus runtime) |
| Reproduction | POST valid subscriber payload with `tenant_id`; expect 201 and atomic writes |
| Recommended correction | Runtime-verify subscriber create against PostgreSQL 16 + Citus 12.1 |

---

## 4. BEFORE / AFTER comparison — not possible

A BEFORE/AFTER visual regression comparison requires (a) the same screen, (b) comparable viewports, (c) identifiable Git revisions for each screenshot, and (d) comparable data/state. None of these can be satisfied:

- Only baseline screenshots B-01 and B-02 exist; no "after" screenshots were captured at HEAD `de177d3`.
- Both screenshots are tied to baseline SHA `3cc9be4`; no per-screenshot Git revision is identifiable.
- Pixels of both screenshots are unverifiable (model does not declare image input; Textract credentials expired).
- Viewport comparability cannot be confirmed (declared resolutions only: 1920×1080 and 1080×2400).

**Result:** No REGRESSION classification is assigned to any visual finding. All UI defects are classified PRE-EXISTING DEFECT (source-verified at baseline and HEAD), ACCEPTABLE CHANGE, UNVERIFIED, or SCREENSHOT UNAVAILABLE.

---

## 5. Findings summary (GUI)

| Classification | Count | IDs |
|---|---|---|
| PRE-EXISTING DEFECT | 13 | G-01, G-02, G-03, G-04, G-05, G-06, G-07, G-08, G-09, G-12, G-13, G-14, G-15, G-16, G-17 |
| ACCEPTABLE CHANGE | 5 | G-10, G-11, G-18, G-19 |
| UNVERIFIED | — | (none standalone; subsumed in G-05/G-19 visual aspects) |
| SCREENSHOT UNAVAILABLE | — | pixel evidence for all B-01/B-02-dependent findings (noted per finding) |
| Critical | 1 | G-12 (missing login/auth entry point) |
| High | 7 | G-01, G-04, G-05, G-12, G-13, G-14 (+ Android payment/auth) |
| Medium | 6 | G-02, G-03, G-06, G-07, G-08, G-09 |
| Low | 4 | G-10, G-11, G-15, G-16, G-17 |
| Info | 2 | G-18, G-19 |

---

## 6. Recommendations

1. Obtain an image-capable model or refreshed AWS Textract credentials; OCR `screenshots/desktop-preview.png` and `screenshots/mobile-preview.png` to confirm/refute source-inferred UI claims (especially G-01, G-04, G-07, G-09).
2. Capture "after" screenshots at HEAD `de177d3` (same viewports as B-01/B-02) to enable true before/after regression comparison for Stage 5.
3. Fix Critical G-12 (missing login/auth entry point) before any subscriber or billing UI is exposed.
4. Align VAT rate (G-03), implement real payment calls (G-04), bind CoA/NAS/ACS buttons to real backend actions (G-05…G-07), and add authorization gates on `SubscriberResource` (tracked in VISUAL_SECURITY_FINDINGS S-02).
5. All findings are read-only; no source was modified. Return to the engineering owner and Stage 5 final acceptance reviewer.
