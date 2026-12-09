# SCREENSHOT_BASELINE_INDEX.md

**ISP Billing & RADIUS — Visual Regression Baseline**
**Stage 1 Multimodal Audit** | **READ-ONLY** | **Date:** 2026-12-09 Asia/Dhaka
**Purpose:** Establish a repeatable visual baseline for later regression comparisons. Records screen name, screenshot reference, resolution, layout, navigation structure, visible functionality, known visual defects, and expected behavior.

---

## Baseline limitation (read before comparing)

Both declared screenshots could **not** be pixel-inspected in this session:
- `read_image` returned: `model "nvidia/nemotron-3.5-super-vl-120b-a12b" does not declare image input`.
- AWS Textract OCR (DetectDocumentText / AnalyzeDocument) failed: `botocore.exceptions.ClientError: InvalidSignatureException: Signature expired` — session AWS credentials expired before the call completed.

**Therefore every baseline row below is inferred from the source code that renders each screen (`index.html`, `mobile/`, `stage5/`, Filament), not from the actual pixels.** Resolution values are taken from `manifest.json` declarations only. Treat all "visible functionality" and "known visual defects" as *UI intent* until OCR/pixel confirmation is possible. Marked `UNVERIFIED (screenshot unavailable)` where applicable.

---

## Declared screenshot inventory (from manifest.json)

| # | Screenshot | Declared size | form_factor | Label (manifest) | Status |
|---|---|---|---|---|---|
| B-01 | `screenshots/desktop-preview.png` | 1920x1080 | wide | "ISP Telecom BSS/OSS Architect Console" | File present (358,291 bytes); **unverifiable pixels** |
| B-02 | `screenshots/mobile-preview.png` | 1080x2400 | narrow | "ISP Billing Customer Self-Care & Real-Time Usage" | File present (517,291 bytes); **unverifiable pixels** |

Both are referenced by `manifest.json#L117-131` under `screenshots`. No other screenshots, diagrams, or PDFs were found in the repository.

---

## Baseline B-01 — Desktop Architect Console (wide)

| Field | Value |
|---|---|
| **Screen name** | ISP Telecom BSS/OSS Architect Console |
| **Screenshot reference** | `screenshots/desktop-preview.png` |
| **Declared resolution** | 1920x1080 (manifest.json#L126-131) — **UNVERIFIED** |
| **Actual image bytes** | 358,291 (filesystem) |
| **Layout** | Dark-mode single-page React SPA (`index.html`): left icon-only sidebar (`w-16`), top bar (`h-14`) with system version/health pill/clock, main view area. Tailwind palette: Deep Space `#0B132B` bg, Navy `#1C2541` surface, Cyan `#48CAE4` primary, Emerald `#06D6A0` success, Amber `#FFD166` warning, Crimson `#EF476F` danger (`docs/03_UI_Spec.md`, index.html#L27-46). |
| **Navigation structure** | 8 icon-only sidebar items (`NAV_ITEMS`, index.html#L952-961): NOC Command, Subscriber Shards, VSA Architect, BNG Fleet, GenieACS Console, Webhook Lab, BTRC CGNAT, Deploy Exporter. Plus a logout icon. Client-side module switching (no URL routes); top bar title tracks active module. |
| **Visible functionality (inferred from source)** | `NOCDashboard`: 4 stat cards, 128-shard Citus health grid, load-distribution AreaChart, 500k storm simulator button. `ShardedSubscribers`: 20-row mock subscriber table with status/shard/division/IP, search input, status filter chips, VSA drawer with Kick Session/Walled Garden buttons + RADIUS packet trace. `MultiVendorTariffs`: vendor select (MikroTik/Huawei/Juniper), speed range 1-1000, compiled VSA output, "Copy to Shard Cluster" (no action). `BNGFleetManager`: 3 BNG node cards with status/sessions/management IP, hover "Test CoA"/"VSA Sync" (no action). `ACSConsole`: 3 hardcoded ONT cards, Sync Optical/Push Auth/Update Wi-Fi/Reboot (no action). `MFSWebhookLab`: trxId input, Test Valid/Test 401/Duplicate buttons, webhook trace log (local state only). `CGNATInspector`: IPv4 + port inputs, "Inspect Internal Profile" (random output), "View Full Accounting Logs (ClickHouse)" (no action). `HardwareExporter`: 4 config tabs (Citus/MikroTik/FreeRADIUS/GenieACS), "Download Complete Stack (.zip)" (no action). |
| **Known visual defects** | All stat values hardcoded/mock (D-01); placeholder buttons with no actions (D-10, D-11, D-13, D-14); random CGNAT output mislabeled deterministic (D-12); "Citus Cluster Healthy" pill is static animation only; no login screen (D-02). |
| **Expected behavior** | Real-time NOC telemetry from live backend; live RADIUS stats; functional CoA/VSA/Reboot/download actions; deterministic CGNAT mapping; authentic login flow. |
| **Regression check points** | Sidebar still has exactly 8 modules; top bar shows version/health/clock; stat card labels unchanged; palette unchanged. Any new/removed module or changed color is a regression. |
| **Confidence** | MEDIUM (source-inferred; pixels unverifiable) |

---

## Baseline B-02 — Mobile Customer Self-Care (narrow)

| Field | Value |
|---|---|
| **Screen name** | ISP Billing Customer Self-Care & Real-Time Usage |
| **Screenshot reference** | `screenshots/mobile-preview.png` |
| **Declared resolution** | 1080x2400 (manifest.json#L117-124) — **UNVERIFIED** |
| **Actual image bytes** | 517,291 (filesystem) |
| **Layout** | Single-screen dark React Native app (`mobile/DashboardScreen.tsx`): `SafeAreaView`, `StatusBar` light-content, `ScrollView` with `RefreshControl`. Header card (greeting, name, ID/connection type, status pill active/suspended). Cards stacked vertically: QuickPay Card, FUP Data Ring (180px SVG ring), Speed Boost Card, Optical Power Gauge (TR-069). Expo config: portrait-only, dark `userInterfaceStyle` (`mobile/app.json`). |
| **Navigation structure** | None — `mobile/App.tsx` renders only `DashboardScreen`; no navigator, no tabs, no login screen. |
| **Visible functionality (inferred from source)** | Subscriber header with status pill; QuickPay shows "Payment Due"/"All Clear" badge, due amount BDT, net base + NBR 5% VAT breakdown, Mushak-6.3, due date, bKash/Nagad 1-click buttons; FUP ring shows used/total GB, percent used, reset date, throttled badge; Speed Boost shows current plan, speed/duration chips, Activate button with ActivityIndicator; Optical gauge shows Rx dBm, status badge, gauge bar -32 to -8 dBm, ONT model, upstream PON, recommendation. Loading: `ActivityIndicator` + "Connecting to Carrier Core..."; error: static offline banner. |
| **Known visual defects** | Hardcoded fallback values when API missing (142.5/300 GB; 47.5%; -21.45 dBm); bKash/Nagad payment simulated via `Linking.openURL` + fake alert (no HTTP call) (D-03); unauthenticated API calls (token never set) (D-05); no login/navigation/notifications screens (D-04/D-02). |
| **Expected behavior** | Live subscriber data from `http://localhost:8000/api/v1/mobile/selfcare` (should be production URL); authentic bKash/Nagad payment; authenticated calls; login + navigation. |
| **Regression check points** | Four cards present in order; status pill color (green active / red suspended); ring color by % used; dark theme preserved; portrait orientation. Any missing card or theme change is a regression. |
| **Confidence** | MEDIUM (source-inferred; pixels unverifiable) |

---

## Cross-version regression notes

Only one screenshot set exists per form factor (desktop wide, mobile narrow). No historical/alternate versions were found in the repository, so **no cross-version regression comparison is possible** at this time. Future regressions should be detected by re-rendering the same screens and diffing against baselines B-01 and B-02.

---

## Suggested verification tests for baseline establishment

| Test | Action | Expected result |
|---|---|---|
| VB-01 | Obtain image-capable model or refreshed AWS credentials; OCR `desktop-preview.png` | Extract readable text confirming NOC dashboard, sidebar modules, stat cards |
| VB-02 | Same for `mobile-preview.png` | Extract readable text confirming QuickPay, FUP ring, Speed Boost, Optical gauge |
| VB-03 | Compare OCR text to baseline B-01/B-02 "Visible functionality" | All listed functions present in pixels; any missing/extra = regression |
| VB-04 | Confirm `manifest.json` screenshot sizes (1920x1080 / 1080x2400) match actual image dimensions | Dimensions match declared; mismatch = manifest out of sync |
