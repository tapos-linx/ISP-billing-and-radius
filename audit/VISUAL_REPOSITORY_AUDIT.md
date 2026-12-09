# VISUAL_REPOSITORY_AUDIT.md

**ISP Billing & RADIUS Enterprise BSS/OSS — Stage 1 Multimodal Visual Repository Audit**
**Target repo:** `https://github.com/tapos-linx/ISP-billing-and-radius` (local checkout `Z:\dev\repos\ISP-billing-and-radius`)
**Audit role:** Principal Telco Architect / Senior Laravel 11 / Filament v3 / PostgreSQL 16 / FreeRADIUS 3.2 / SRE & Security Lead
**Audit mode:** READ-ONLY visual + multimodal reconnaissance; NO source modifications, NO database changes, NO live hardware access
**Audit date:** 2026-12-09T11:20–11:30 Asia/Dhaka
**Classification:** Evidence-based. Every finding carries Evidence Reference, Severity, Confidence, Required Source-Code Inspection, Suggested Verification Test.

---

## 0. Executive Limitation (Screenshot Rendering)

This audit is required to inspect two repository screenshots:

| Screenshot | Declared size | Manifest label | Evidence ref |
|---|---|---|---|
| `screenshots/desktop-preview.png` | 1920x1080 | "ISP Telecom BSS/OSS Architect Console" (wide) | `manifest.json#L126-131` |
| `screenshots/mobile-preview.png` | 1080x2400 | "ISP Billing Customer Self-Care & Real-Time Usage" (narrow) | `manifest.json#L117-124` |

**Unavoidable limitation:** Both `read_image` invocations returned `model "nvidia/nemotron-3.5-super-vl-120b-a12b" does not declare image input; switch to an image-capable model to read images`. A second attempt via AWS Textract (`aws textract detect-document-text` / `analyze-document` on the local PNGs through boto3) failed with `botocore.exceptions.ClientError: InvalidSignatureException: Signature expired` — the session's AWS credentials had expired (signature timestamp `20261209T052743Z` vs current `20261209T053432Z`). User consent for Textract was obtained, but credential refresh is outside this session's scope.

**Consequence:** No pixel-level visual inspection of the two screenshots was possible. All visual assertions below are derived from authoritative source code that *renders* those screens (`index.html`, React Native `mobile/`, Vue `stage5/`, Filament `backend/`), so they describe *verified UI intent*, not verified pixels. Screenshot-graded findings are flagged `UNVERIFIED (screenshot unavailable)` with Confidence `LOW` or `MEDIUM` where inference from source is the only basis.

## 1. Repository Layout Relevant to GUI

| Path | Role | Visual relevance |
|---|---|---|
| `index.html` | Single-file React 19 + Tailwind + Recharts SPA (CDN) | NOC dashboard, subscriber shards, tariffs, BNG fleet, ACS console, MFS webhook lab, CGNAT inspector, hardware exporter; dark mode `#0B132B` |
| `manifest.json` | PWA manifest; references both screenshots; shortcuts to Self-Care / CoA Lab / MikroTik / MFS Webhook | Declares screenshot refs and PWA shortcut URLs |
| `stage2/` | Laravel 11 Filament v3 admin (BSS) | SubscriberResource, InvoiceResource, NocCommandCenter, NOC telemetry widget, API routes |
| `backend/` | Expanded Laravel 11 (full carrier stack) | InvoiceResource, NasResource, TenantResource, SelfCareController, MFS webhooks, RadiusCoaService, AuditTracker |
| `stage5/resources/js/Pages/SelfCare/` | Inertia.js + Vue 3 customer self-care PWA | Dashboard.vue (invoice + 2FA), TwoFactorChallenge.vue |
| `mobile/` | React Native (Expo) self-care app | DashboardScreen + QuickPayCard / FupDataRing / SpeedBoostCard / OpticalPowerGauge; api.ts client |
| `app/` (`app/src/main/java/...`) | Kotlin + Jetpack Compose "Architect Console" | NOC Command Center, CoA screen, MFS webhook monitor, subscriber console, stage matrix, tools |
| `docs/03_UI_Spec.md` | UI color/layout spec | Deep Space `#0B132B`, Navy `#1C2541`, Cyan `#48CAE4`, Emerald `#06D6A0`, Amber `#FFD166`, Crimson `#EF476F`; 6 layout modules |
| `docs/02_AppFlow.md` | Subscriber/RADIUS/billing/CGNAT flows | Auth fast-path, expiry + walled garden + CoA, CGNAT inspector |

## 2. TASK 1 — Visual Repository Inspection (Screens & Evidence)

| # | Screen / area | Evidence source (code) | Visual appearance (from source) | Verified backend functionality? | Confidence |
|---|---|---|---|---|---|
| T1-01 | NOC Command Center (dashboard) | `index.html#L167-275` (`NOCDashboard`); `backend/app/Filament/Pages/NocCommandCenter.php` | 128-shard Citus health grid, 4 stat cards (Active Sessions 8,241,092 / 450 Gbps / 0.38 ms / 42 LOS alarms), area chart, 500k storm simulator button | Storm "Run 500k Storm" is **frontend-only** `setTimeout` mock; Filament backend `simulateReconnectStorm` only counts `radcheck` rows and caches a latency — **does not generate 500k reconnects** | MEDIUM |
| T1-02 | Subscriber Management (shards/table) | `index.html#L277-457` (`ShardedSubscribers`); Filament `SubscriberResource` + `ListSubscribers` | 20 mock subscribers table with status badges, shard badges `#000-#127`, division, IP, VSA drawer with "Kick Session"/"Walled Garden" buttons, RADIUS packet trace | Filament table is REAL (Eloquent + migrations); VSA drawer actions and packet trace are **static mock text** — no live RADIUS packet capture | HIGH (table), LOW (drawer/trace) |
| T1-03 | Billing / Invoice screens | `backend/app/Filament/Resources/InvoiceResource.php`; `stage5/.../Dashboard.vue`; `index.html MFSWebhookLab` | Invoice table (amount BDT, VAT, total, status badges, due date, tenant), Mushak 6.3 number, customer BIN/NID, pay with bKash/Nagad buttons, webhook trace log | InvoiceResource is REAL (gates, validation, money formatting). MFS lab "Test Valid/401/Duplicate" buttons write **only to local React state** — no backend call | HIGH (invoice CRUD), LOW (lab sim) |
| T1-04 | Payment screens | `mobile/QuickPayCard.tsx`; `stage5/Dashboard.vue` payWith; `index.html MFSWebhookLab` | bKash/Nagad 1-click buttons, due amount BDT + 5% NBR VAT breakdown, Mushak-6.3, due date; "Simulate Payment Success" alert | `QuickPayCard.handleMfsPay` builds `http://localhost:8000/api/v1/billing/pay/{gateway}` then calls `Linking.openURL` — **no actual HTTP payment call**, falls back to a simulated alert | MEDIUM |
| T1-05 | RADIUS management | `backend/app/Services/Radius/RadiusCoaService.php`; `FreeRadiusCoaScreen.kt`; `index.html` BNG fleet | CoA/PoD (disconnect, change-speed, walled-garden, restore), NAS table, vendor VSA dropdown (MikroTik/Huawei/Juniper), rate-limit slider 1-1000 Mbps, latency gauge | `RadiusCoaService` is REAL (radclient UDP 3799, circuit breaker, vendor fallback, dead-letter queue, P0-04 secret fail-closed). Kotlin CoA screen is **local simulation state** (`coaResult`, `isKicking`) — backend wiring not visible in this file | HIGH (service), LOW (mobile UI wiring) |
| T1-06 | NAS management | `backend/app/Filament/Resources/NasResource.php` (17,980 bytes); `index.html BNGFleetManager` | NAS list (DHAKA-CORE-01 CCR2216, CTG-EDGE-02 Huawei, SYLHET-CORE-01 Juniper "maintenance"), status badges, active sessions, management IP, "Test CoA"/"VSA Sync" hover buttons | NasResource is REAL (Filament resource). Fleet cards + Test CoA/VSA Sync buttons are **frontend-only mock**; no backend action bound | HIGH (resource), LOW (cards/buttons) |
| T1-07 | OLT / BNG management | `index.html` ACS Console (`GenieACS TR-069 Control Center`), BNG Fleet; `backend/app/Http/Controllers/Api/V1/FieldAndCpeController.php` | 3 ONT cards (ZTE F670L, Huawei HG8145V5, VSOL V2801SG) with Rx optical dBm, CWMP task "Idle", SSID/PPPoE, Sync Optical / Push Auth / Update Wi-Fi / Reboot buttons | ACS console is **hardcoded mock device list**; no GenieACS NBI call visible. `FieldAndCpeController` exists in backend but not bound to these UI buttons | LOW |
| T1-08 | Network monitoring / telemetry | `index.html` NOC stats + area chart; `NocTelemetryStatsWidget`; `backend/.../IpdrController.php`, `NocConsoleController` | 4 SLA stat cards, load-distribution area chart, AAA latency, "Citus Cluster Healthy" pill, live clock | Widget queries real `Subscriber`/`Invoice`/`Nas` counts; AAA latency read from cache default `0.38` — **not a live measurement** | MEDIUM |
| T1-09 | Reports | `backend/app/Http/Controllers/Api/V1/FinOpsAndBiController.php`, `ReportBtrcComplianceCommand`, `ReportVatMushakCommand`; CGNAT Inspector (`index.html`) | CGNAT resolver form (public IPv4 + source port → "Resolved Subscriber Profile" with NID, ONT, shard, offset), "View Full Accounting Logs (ClickHouse)" button | CGNAT math is `Math.random()` **mock**; BTRC/VAT report commands exist backend-side but no report UI screens found | LOW |
| T1-10 | User and role management | `backend/app/Filament/Resources/TenantResource.php`; `MobileSelfCareController` tenant scope; PRD FR-001 RBAC | Tenant list/create/edit; role-gated gates (`canViewAny`, `Gate::allows`) on Invoice/Subscriber resources | Tenant RBAC is REAL in code (gates, tenant scoping). No dedicated "role management" UI screen identified beyond tenant resource | MEDIUM |
| T1-11 | Login and authentication screens | `stage5/TwoFactorChallenge.vue` (6-digit TOTP); `index.html` has logout icon only, **no login form** | 2FA verification form (6-digit input, Verify & Continue); top-bar "Citus Cluster Healthy" pill; logout button | 2FA posts to `/two-factor-challenge` (real route, `openapi.yaml#L154-168`). No login screen found anywhere — **auth entry point missing from visual inventory** | HIGH (2FA), LOW (login missing) |
| T1-12 | Android application screens | `mobile/` (Expo React Native) + `app/` (Kotlin Compose) | `mobile`: single DashboardScreen (QuickPay, FUP ring, Speed Boost, Optical gauge). `app`: StageMatrix, NOC Command Center, CoA, MFS monitor, Subscriber Console, AI Architect, PowerShell Vault, Toolkit Hub | `mobile` API client points at `http://localhost:8000/api/v1/mobile/selfcare` with Bearer token; backend `MobileSelfCareController` exists and is tenant-scoped (real). `app/` Compose screens use **local mock state** (`NocTelemetry.sourceLabel = "Local Mock State"`) | MEDIUM |
| T1-13 | Error messages / loading states | `mobile/DashboardScreen.tsx` (ActivityIndicator + error banner "Operating in offline mode"); `TwoFactorChallenge.vue` processing state; `index.html` splash screen with loader | Splash loader "Initializing 128 Citus Shards..."; offline error banner; 2FA processing disabled button; speed-boost ActivityIndicator | Loading/error UI is **frontend state handling** only; no evidence of backend error contracts being surfaced consistently | MEDIUM |
| T1-14 | Empty states | `index.html` "No subscribers match..." table empty row; "Select a subscriber to inspect"; CGNAT "No Profile Resolved" | Static placeholder text/illustrations | Purely presentational; no backend empty-state contract verified | MEDIUM |
| T1-15 | Mobile layouts | `mobile/` (Expo, portrait, `userInterfaceStyle: dark`); `manifest.json` screenshots `1080x2400 narrow` | Dark theme, SafeAreaView, StatusBar light-content, scrollable cards | Expo config declares portrait-only dark UI; responsive breakpoint behavior not evidenced | MEDIUM |

## 3. TASK 2 — GUI Functionality Reconnaissance (per visible control)

Inventory of displayed menus/controls, expected function, route, component, inputs, actions, backend interaction, persistence, permissions, validation. Flags per the task list.

### Sidebar navigation (index.html `NAV_ITEMS`)

| # | Displayed name | Expected function | Route / URL | Component | Input fields | Actions / buttons | Backend interaction | DB persistence | Required permissions | Validation / errors | Flags |
|---|---|---|---|---|---|---|---|---|---|---|---|
| G1 | NOC Command | Cluster health + storm sim | `/#noc` (client-side) | `NOCDashboard` | none | "Run 500k Storm" button | Filament `simulateReconnectStorm` counts radcheck only (no storm) | writes cache key only | none | none | **Placeholder button** (mock storm), **fake statistics** (8,241,092 sessions, 0.38 ms hardcoded) |
| G2 | Subscriber Shards | Subscriber directory | `/#subscribers` | `ShardedSubscribers` | search input, status filter chips | row click → VSA drawer | none (frontend mock) | none | none | search text | **Duplicate menus?** Filament `SubscriberResource` covers same domain |
| G3 | VSA Architect | Compile vendor VSAs | `/#tariffs` | `MultiVendorTariffs` | vendor select, speed range 1-1000 | "Copy to Shard Cluster" | none | none | none | range min/max | **Placeholder button** ("Copy..." no action) |
| G4 | BNG Fleet | BNG node status | `/#bng` | `BNGFleetManager` | none | "Test CoA", "VSA Sync" (hover) | none | none | none | none | **Placeholder buttons**, **misleading label** (Juniper node "maintenance", 0 sessions) |
| G5 | GenieACS Console | TR-069 device mgmt | `/#acs` | `ACSConsole` | none | Sync Optical, Push Auth, Update Wi-Fi, Reboot | none | none | none | none | **Placeholder buttons**, **disconnected from backend** |
| G6 | Webhook Lab | MFS sim | `/#billing` | `MFSWebhookLab` | trxId input | Test Valid / Test 401 / Duplicate | none (local state logs) | none | none | none | **Placeholder buttons**, **fake statistics** |
| G7 | BTRC CGNAT | CGNAT resolver | `/#cgnat` | `CGNATInspector` | IPv4 input, port input | "Inspect Internal Profile" | none | none | none | none | **Placeholder button**, results are `Math.random()` mock |
| G8 | Deploy Exporter | Hardware config export | `/#deploy` | `HardwareExporter` | tab select | "Download Complete Stack (.zip)" | none | none | none | none | **Placeholder button** (no zip generated) |
| G9 | (top bar) System v2.5.0 / status | status pill | — | header | none | none | none | none | none | none | "Citus Cluster Healthy" pill is static (`animate-pulse` only) — **fake statistic** |

### Filament admin resources (backend/stage2)

| # | Displayed name | Expected function | Route | Component | Inputs | Actions | Backend | Persistence | Permissions | Validation | Flags |
|---|---|---|---|---|---|---|---|---|---|---|---|
| G10 | Subscribers Directory | CRUD subscribers + RADIUS sync | `/filament/resources/subscribers` | `SubscriberResource` / `ListSubscribers` | username, password, shard, nas, tariff, status, ip, expiry, ONT, rx dBm | Create / Edit / Delete; tabs All/Active/Expired/Suspended | `SubscriberObserver` → `RadiusSyncService` (radcheck/radreply + Redis) in transaction | `subscribers`, `radcheck`, `radreply`, Redis | implied auth (no gate on SubscriberResource — **missing authorization**) | unique username/ONT, required fields, IPv4, email? | **Missing Gate authorization** on SubscriberResource (unlike InvoiceResource) |
| G11 | Invoices | Invoice CRUD + Mushak 6.3 | `/filament/resources/invoices` | `InvoiceResource` | subscriber, amount, VAT %, status, due/paid dates, Mushak #, BIN/NID | View / Edit / Delete; status filter, tenant filter | `BillingLifecycleController` (invoices) | `invoices` | `Gate::allows('viewAny/create/update/delete', Invoice)` | numeric step 0.01, required | None significant |
| G12 | NAS | NAS/BNG register | `/filament/resources/nas` | `NasResource` | — | Create/Edit/Delete | — | `nas` | — | — | Resource file is 17,980 bytes (not fully inspected) |
| G13 | Tenants | Multi-tenant | `/filament/resources/tenants` | `TenantResource` | — | Create/Edit/Delete | — | `tenants` | — | — | — |
| G14 | NOC Command Center (Filament) | NOC page + storm action | `/noc-command-center` | `NocCommandCenter` | none | "Run 500k Power-Cut Storm Test" (confirmation modal) | counts `radcheck`, caches latency | cache only | none | confirmation required | **Misleading label** ("500k storm" but only row count) |

### Mobile self-care (Expo React Native)

| # | Displayed name | Expected function | Route | Component | Inputs | Actions | Backend | Persistence | Permissions | Validation | Flags |
|---|---|---|---|---|---|---|---|---|---|---|---|
| G15 | Dashboard | Subscriber self-care home | `/` | `DashboardScreen` | none (auto) | refresh pull, pay bKash/Nagad, speed boost | `api.getDashboard/usage/optical-diagnostics` (GET `http://localhost:8000/api/v1/mobile/selfcare/...`) | none local | Bearer auth | none | **API base is localhost** (not production); error banner generic; offline mode notice |
| G16 | Quick Pay Card | Pay due via bKash/Nagad | — | `QuickPayCard` | none | bKash 1-Click / Nagad 1-Click | builds pay URL then `Linking.openURL` (no HTTP call) | none | Bearer (via api client, unused here) | none | **Disconnected from backend** — no actual payment API call; "Simulate Payment Success" alert |
| G17 | FUP Data Ring | Usage gauge | — | `FupDataRing` | props | none | none | none | — | — | Hardcoded fallback values (142.5/300 GB) when API missing |
| G18 | Speed Boost Card | Turbo via CoA | — | `SpeedBoostCard` | speed chip (50/100/200), duration chip (1/3/6) | "Activate ... Boost (1-Tap)" | `api.triggerSpeedBoost` POST `/speed-boost` | none | Bearer | min/max not on client | Loading indicator present; error alert on failure |
| G19 | Optical Power Gauge | ONT Rx dBm | — | `OpticalPowerGauge` | props | none | none | none | — | — | Hardcoded fallback `-21.45 dBm` |

### Customer self-care PWA (Vue/Inertia, stage5)

| # | Displayed name | Expected function | Route | Component | Inputs | Actions | Backend | Persistence | Permissions | Validation | Flags |
|---|---|---|---|---|---|---|---|---|---|---|---|
| G20 | Self-Care Dashboard | Invoice + 2FA | `/selfcare` | `Dashboard.vue` | none | Pay bKash / Pay Nagad; Enable 2FA | `router.post('/self-care/pay/{gateway}')`; `/self-care/2fa/toggle` | invoices | — | none | — | Invoice `vat_rate_percent` default 15% in Filament but PRD says NBR 5% VAT — **inconsistent VAT rate** |
| G21 | 2FA Challenge | TOTP verify | `/two-factor-challenge` | `TwoFactorChallenge.vue` | 6-digit code | Verify & Continue | POST `/two-factor-challenge` | — | — | `^[0-9]{6}$` | 422 on invalid code |

### API contract surface (openapi.yaml)

| # | Endpoint | Method | Function | Notes |
|---|---|---|---|---|
| G22 | `/health` | GET | Citus/Redis/RabbitMQ/FreeRADIUS health | — |
| G23 | `/subscribers` | GET/POST | list/create subscriber + RADIUS sync | tenant_id isolated |
| G24 | `/app/subscribers` | GET | Android directory sync | — |
| G25 | `/coa/disconnect`, `/coa/change-speed`, `/api/radius/coa` | POST | CoA/PoD | real RadiusCoaService backing likely |
| G26 | `/webhooks/bkash`, `/webhooks/nagad`, `/api/webhooks/mfs` | POST | MFS settlement | HMAC + SETNX idempotency |
| G27 | `/self-care/pay/{gateway}` | POST | invoice pay init | bKash/nagad/sslcommerz |
| G28 | `/two-factor-challenge`, `/self-care/2fa/toggle` | POST | 2FA | — |
| G29 | `/jobs/expire-overdue` | POST | midnight expiry + walled garden + PoD | — |
| G30 | `/noc/telemetry`, `/app/telemetry` | GET | telemetry | — |
| G31 | `/ai/diagnose` | POST | Gemini copilot | requires GEMINI_API_KEY |

## 4. TASK 3 — Android Visual Audit

Two distinct Android codebases exist — **this is a structural defect** (see D-04):

### Android A — Expo React Native (`mobile/`)
- Single screen: `DashboardScreen` only; `App.tsx` renders just `DashboardScreen` — **no navigation, no login, no settings, no notifications screen**.
- API client `api.ts` base `http://localhost:8000/api/v1/mobile/selfcare`; Bearer token supported but never populated in `App.tsx` → **calls go unauthenticated**.
- `QuickPayCard.handleMfsPay`: builds payment URL, calls `Linking.canOpenURL`/`openURL` — **no HTTP payment request**, falls back to a fake "Simulate Payment Success" alert. **Disconnected from Laravel backend.**
- Error handling: `catch` blocks set generic strings; offline banner text is static. No retry, no offline queue, no secure credential storage (token held in plain JS variable).
- Responsive: `SafeAreaView`, `StatusBar`, portrait-only (`app.json orientation: portrait`), dark theme. Tablet not optimized despite `supportsTablet: true`.

### Android B — Kotlin Jetpack Compose (`app/`)
- Multi-screen Architect Console: `StageMatrixScreen`, `NocCommandCenterScreen`, `FreeRadiusCoaScreen`, `MfsWebhookMonitorScreen`, `SubscriberConsoleScreen`, `AiArchitectScreen`, `CarrierOpsToolsScreen`, `PowerShellVaultScreen`, `ToolkitHubScreen`.
- `MainActivity.kt` uses `MainAppScaffold` with `AppNavTab` navigation; `IspArchitectViewModel`.
- `NocTelemetry.sourceLabel = "Local Mock State"` — **NOC data is mock, not live backend**.
- `CloudRunApiClient`: probes `https://` Cloud Run URL, `BackendConnectionStatus.MOCK_LOCAL` default. Secure credential handling: saves base URL + useCloud flag in `SharedPreferences` (plaintext, no encryption) — **security finding**.
- MFS screen shows `WebhookSignatureStatus` enum with `VERIFIED_MOCK`, `DUPLICATE_LOCKED` — explicit mock states.

### Screens disconnected from Laravel backend (Android)
| Screen | Disconnected element | Evidence |
|---|---|---|
| mobile DashboardScreen | whole dashboard falls back to hardcoded values when API missing | `api.get...catch(() => null)` + fallback literals |
| mobile QuickPayCard | no actual payment API call | `Linking.openURL` + simulated alert only |
| app FreeRadiusCoaScreen | local `coaResult`/`isKicking` state only | viewModel state, no HTTP call visible in first 60 lines |
| app MfsWebhookMonitorScreen | `MFS simulation mode`, mock `WebhookSignatureStatus.VERIFIED_MOCK` | mock enums |
| app NocCommandCenterScreen | `sourceLabel = "Local Mock State"` | CarrierModels.kt#L28 |

## 5. TASK 4 — Document & Configuration Inspection

| Doc | Content | OCR status | Notes |
|---|---|---|---|
| `manifest.json` | PWA manifest incl. screenshot refs (1920x1080 wide, 1080x2400 narrow) + 4 shortcuts | N/A (JSON) | Declares screenshots that exist but cannot be rendered here |
| `docker-compose.yml` | PostgreSQL 16 primary/replica, Redis, FreeRADIUS, secrets via files | N/A (YAML) | Secrets: `radius_secret.txt` referenced; `.env` has `RADIUS_SECRET` empty |
| `docs/03_UI_Spec.md` | color palette + 6 layout modules | N/A | No screenshots embedded |
| `docs/02_AppFlow.md` | subscriber/RADIUS/billing/CGNAT flows | N/A | Text-only flow diagrams |
| `docs/openapi.yaml` | 3.1.0 API spec, 21 paths | N/A | Defines routes but no visual |
| `.env` | 95 keys, many empty (`APP_KEY=`, `BKASH_APP_KEY=`, `GEMINI_API_KEY=MY_GEMINI_API_KEY`, `RADIUS_SECRET=`) | N/A | Placeholder/empty secrets — config defect |

No Docker diagrams, database diagrams, CI/CD screenshots, terminal output, build errors, Android build screens, or PDF reports found in the repository. `UNVERIFIED` where referenced but absent.

## 6. TASK 5 — Visual Regression Baseline

Baseline established from source (screenshots unavailable — marked UNVERIFIED).

| Screen | Ref | Declared resolution | Layout | Navigation | Visible functionality | Known visual defects | Expected behavior |
|---|---|---|---|---|---|---|---|
| ISP Telecom BSS/OSS Architect Console | `screenshots/desktop-preview.png` | 1920x1080 (manifest) | Dark NOC dashboard, left icon-only sidebar, 8 modules | icon sidebar (NOC, Subscribers, Tariffs, BNG, ACS, Webhook Lab, CGNAT, Deploy) + top bar | NOC stats, shard grid, subscriber table, VSA compiler, BNG fleet, ACS devices, MFS lab, CGNAT, hardware exporter | All stat values hardcoded/mock; no real-time data | Live NOC telemetry, real RADIUS stats |
| ISP Billing Customer Self-Care & Usage | `screenshots/mobile-preview.png` | 1080x2400 (manifest) | Dark mobile cards, header, status pill | none (single screen) | QuickPay bKash/Nagad, FUP ring, Speed Boost, Optical gauge | Hardcoded fallback data; localhost API; simulated payment | Live subscriber data, real MFS payment |

## 7. Severity / Confidence / Evidence Legend

- **Severity:** Critical / High / Medium / Low / Info
- **Confidence:** HIGH = directly verified in source; MEDIUM = strong inference from source; LOW = inference only / screenshot unavailable
- **Evidence refs:** `path#Lnn` or `manifest.json#Lnn`

---

## 8. Required Source-Code Inspection (for Nemotron 3 Ultra handoff)

1. `index.html` (full 1032 lines) — the desktop SPA UI; all 8 modules are frontend-only mocks.
2. `backend/app/Filament/Resources/SubscriberResource.php` — missing Gate authorization (contrast InvoiceResource).
3. `backend/app/Services/Radius/RadiusCoaService.php` — real CoA/PoD implementation; P0-04 fail-closed secret check.
4. `backend/app/Http/Controllers/Api/V1/MobileSelfCareController.php` — tenant-scoped mobile API (real).
5. `mobile/services/api.ts` + `mobile/screens/DashboardScreen.tsx` + `mobile/components/QuickPayCard.tsx` — mobile self-care; disconnected payment.
6. `app/src/main/java/.../MainActivity.kt`, `IspArchitectViewModel.kt`, `CarrierModels.kt` — Kotlin Compose app; mock state, plaintext SharedPreferences.
7. `stage5/resources/js/Pages/SelfCare/Dashboard.vue` + `TwoFactorChallenge.vue` — self-care PWA; VAT rate inconsistency (15% vs 5%).
8. `manifest.json` — screenshot references; `docs/openapi.yaml` — route contract.
9. `docker-compose.yml` + `.env` — secrets config (empty/placeholder values).

## 9. Suggested Verification Tests

| Test | Target | Method |
|---|---|---|
| V-01 | NOC "500k storm" button | Click in SPA; verify no backend load generated, only cache write |
| V-02 | SubscriberResource authorization | Attempt unauthenticated access; confirm no Gate policy exists |
| V-03 | CoA/PoD latency | `radclient` UDP 3799 against mock NAS; confirm <500ms and dead-letter on fail |
| V-04 | Mobile payment | Trigger QuickPayCard bKash; confirm no HTTP call to `/api/v1/billing/pay` |
| V-05 | Self-care VAT | Create invoice; confirm 15% (Filament) vs 5% (PRD NBR) discrepancy |
| V-06 | 2FA flow | POST `/two-factor-challenge` with 6-digit code; confirm 200/422 |
| V-07 | Mobile tenant scoping | Call mobile API with another tenant's subscriber_id; expect 403 |
| V-08 | Screenshot render | Obtain image-capable model / refreshed AWS creds; OCR both PNGs |

---

**END OF STAGE 1 VISUAL AUDIT.** No implementation performed. Read-only. Handoff document: `audit/VISUAL_EVIDENCE_FOR_ULTRA.md` (top-20 findings).
