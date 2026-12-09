# VISUAL_EVIDENCE_FOR_ULTRA.md

**ISP Billing & RADIUS — Stage 1 Visual Audit: Top-20 Engineering Handoff**
**For:** NVIDIA Nemotron 3 Ultra (deeper architectural & source-code audit)
**From:** Stage 1 multimodal visual auditor (read-only)
**Date:** 2026-12-09 Asia/Dhaka
**Repo:** `https://github.com/tapos-linx/ISP-billing-and-radius` (local `Z:\dev\repos\ISP-billing-and-radius`)
**Status:** READ-ONLY. No implementation performed. This is the handoff only.

---

## Critical caveat — screenshot evidence unavailable

The two repository screenshots declared in `manifest.json` (`screenshots/desktop-preview.png` 1920x1080 wide; `screenshots/mobile-preview.png` 1080x2400 narrow) **could not be pixel-inspected**: `read_image` is unsupported by this model, and AWS Textract OCR failed with expired credentials (`InvalidSignatureException: Signature expired`). All visual findings below are therefore inferred from the source code that renders each screen (`index.html`, `mobile/`, `stage5/`, Filament `backend/`), not from the actual pixels. Where a finding depends on the unrenderable screenshot it is flagged `(screenshot unavailable — UNVERIFIED)`.

Nemotron 3 Ultra should re-verify these against actual pixels (OCR / image-capable model) before treating any screenshot-dependent item as confirmed.

---

## The 20 most important visual & GUI findings

| # | Finding | Screen / component | Severity | Confidence | Evidence ref | Required source-code inspection | Suggested verification test |
|---|---|---|---|---|---|---|---|
| 1 | **No login/auth entry point exists** — `index.html` shows only a logout icon; no username/password form anywhere; 2FA challenge (`TwoFactorChallenge.vue`) is unreachable without a preceding login | Login/auth (missing screen) | Critical | LOW (absence verified in source) | index.html (logout icon only); stage5/.../TwoFactorChallenge.vue | Search all HTML/Vue/TSX/Kotlin for login/password forms; confirm no `/login` route | Open the app; confirm no login route renders |
| 2 | **SubscriberResource has no authorization gate** — unlike InvoiceResource (which gates all 4 actions via Gate), SubscriberResource declares no `canViewAny`/`canCreate`/`canEdit`/`canDelete`, so subscriber CRUD is reachable without role checks | Filament admin — Subscribers Directory | High | HIGH | backend/app/Filament/Resources/SubscriberResource.php (no Gate); contrast InvoiceResource.php#L33-51 | SubscriberResource.php; look for Policy classes | Attempt subscriber CRUD without admin role; expect 403 if gated |
| 3 | **Android self-care payment disconnected** — QuickPayCard builds `http://localhost:8000/api/v1/billing/pay/{gateway}` but never issues an HTTP call; uses `Linking.openURL` and fakes a "Payment Success" alert | Android A — QuickPayCard | High | MEDIUM | mobile/components/QuickPayCard.tsx#L26-46 | QuickPayCard.tsx; check for `/api/v1/billing/pay` route (none — openapi.yaml has `/self-care/pay/{gateway}`) | Tap bKash 1-Click with network capture; confirm no outbound payment request |
| 4 | **Android self-care calls unauthenticated to localhost** — `SelfCareApiClient` supports Bearer token but `App.tsx` never sets it; base URL is `http://localhost:8000` (not production) | Android A — api.ts / App.tsx | High | MEDIUM | mobile/services/api.ts#L19-55,#92; mobile/App.tsx | api.ts; App.tsx; MobileSelfCareController | Call mobile API without Bearer token; expect 401/403 |
| 5 | **NOC "500k storm" is a frontend-only mock** — button runs `setTimeout` pushing fake log lines; stat cards hardcode 8,241,092 sessions / 450 Gbps / 0.38 ms / 42 LOS alarms; Filament backend only counts `radcheck` rows | NOC Command Center | High | HIGH | index.html#L167-280; NocCommandCenter.php#L44-56 | NocCommandCenter.php; index.html NOCDashboard | Click storm button; confirm no backend load, only cache write |
| 6 | **Two unrelated Android implementations in one repo** — Expo React Native `mobile/` (1 screen, `com.carrier.selfcare`) vs Kotlin Compose `app/` (~9 screens, `com.example`); no shared navigation, duplicate stage-matrix/NOC/MFS concepts | Android (repo-wide) | Medium | HIGH | mobile/app.json; AndroidManifest.xml; app/.../MainActivity.kt | mobile/ vs app/ directory trees | Confirm the two apps are independent products |
| 7 | **Kotlin Compose stores endpoint config plaintext** — `CloudRunApiClient.saveConfig` writes base URL + useCloud flag to SharedPreferences (MODE_PRIVATE, no encryption/keystore) | Android B — CloudRunApiClient | Medium | HIGH | app/.../CloudRunApiClient.kt#L49-57 | CloudRunApiClient.kt | Inspect app SharedPreferences on device; confirm plaintext |
| 8 | **VAT rate inconsistency** — Filament `InvoiceResource` defaults `vat_rate_percent` to `15.00`; PRD/mobile reference **NBR 5% VAT**; regulatory mismatch | Self-care / Invoices | Medium | HIGH | InvoiceResource.php#L82; QuickPayCard.tsx#L23-24; docs/PRD.md FR-006 | InvoiceResource.php; PRD.md; QuickPayCard.tsx | Create invoice; confirm VAT % applied |
| 9 | **GenieACS ACS Console buttons are placeholders** — Sync Optical/Push Auth/Update Wi-Fi/Reboot have no NBI call; device data is a static hardcoded array; `FieldAndCpeController` exists but is unbound | ACS Console (index.html) | Medium | LOW | index.html#L459-541; backend FieldAndCpeController | FieldAndCpeController routes; index.html ACSConsole | Click Reboot/Push Auth; confirm no NBI request |
| 10 | **BNG Fleet "Test CoA"/"VSA Sync" are placeholders** — hover buttons with no bound action; Juniper node marked "maintenance" with 0 sessions (partial inventory) | BNG Fleet Manager | Medium | LOW | index.html#L825-869 | BNGFleetManager; check for CoA route binding | Click Test CoA; confirm no UDP 3799 packet sent |
| 11 | **MFS Webhook Lab buttons are placeholders** — Test Valid/401/Duplicate write only to local React `logs` state; no webhook actually sent | MFS Webhook Lab | Medium | LOW | index.html#L877-933 | MFSWebhookLab | Click Test Valid; confirm no outbound webhook |
| 12 | **CGNAT Inspector output is `Math.random()`** — mislabeled as "deterministic RFC 6888 mapping"; returns random subscriber/phone/NID/ONT/shard/offset; "View Full Accounting Logs" button has no action | CGNAT Inspector | High | MEDIUM | index.html#L550-561,#597-598 | CGNATInspector calculate() | Click Inspect; confirm output is random |
| 13 | **Deploy Exporter "Download Complete Stack (.zip)" is a placeholder** — no download handler; configs are static strings | Deploy Exporter | Low | LOW | index.html#L660-759 | HardwareExporter | Click Download; confirm no zip produced |
| 14 | **VSA Architect "Copy to Shard Cluster" is a placeholder** — no clipboard action; VSA string only displayed in `<pre>` | VSA Architect | Low | LOW | index.html#L812-819 | MultiVendorTariffs | Click Copy; confirm clipboard not written |
| 15 | **Android self-care has one screen only** — `DashboardScreen`; no login, navigation, settings, or notifications screen; `App.tsx` renders just `DashboardScreen` | Android A | Medium | HIGH | mobile/App.tsx; mobile/screens/DashboardScreen.tsx | mobile/App.tsx | Launch app; confirm only one screen exists |
| 16 | **Android B defaults to mock/local** — NocTelemetry `sourceLabel = "Local Mock State"`; `WebhookSignatureStatus.VERIFIED_MOCK`; NOC/CoA/MFS screens simulate rather than call backend | Android B | Medium | MEDIUM | CarrierModels.kt#L28; MfsWebhookMonitorScreen | IspArchitectViewModel; CloudRunApiClient | Toggle CloudRun to CONNECTED; confirm live data flows |
| 17 | **Android self-care offline handling is a static banner** — "Operating in offline mode" with no retry button, offline queue, or failed-endpoint identification | Android A — DashboardScreen | Low | MEDIUM | mobile/screens/DashboardScreen.tsx#L94-98 | DashboardScreen error handling | Disable network; confirm no retry/queue offered |
| 18 | **API route mismatch between mobile client and OpenAPI** — mobile expects `/api/v1/billing/pay/{gateway}`; OpenAPI defines `/self-care/pay/{gateway}`; no route matches the client | API contract vs UI | Medium | MEDIUM | QuickPayCard.tsx#L29; openapi.yaml#L134-153 | QuickPayCard.tsx; openapi.yaml; routes | Confirm `/api/v1/billing/pay` route does not exist |
| 19 | **Screenshots unverifiable** — both PNGs present but unrenderable (read_image unsupported; Textract credentials expired). Baseline is source-inferred, not pixel-verified | Evidence (both screenshots) | Info | LOW | manifest.json#L117-131 | N/A | Obtain image-capable model / refreshed AWS creds; OCR both PNGs |
| 20 | **Empty states are static placeholders** — "No subscribers match...", "Select a subscriber to inspect", "No Profile Resolved" with no recovery action | Multiple | Low | MEDIUM | index.html#L374-379,#447-452,#647-652 | index.html | Zero-result filters; confirm no recovery action |

---

## Evidence package for Nemotron 3 Ultra

| Deliverable | Path | Purpose |
|---|---|---|
| Master visual audit | `audit/VISUAL_REPOSITORY_AUDIT.md` | Full screen-by-screen inventory with evidence refs |
| GUI control inventory | `audit/GUI_VISUAL_INSPECTION.csv` | 18-row CSV: name/function/route/component/inputs/actions/backend/persistence/permissions/validation/flags |
| Android audit | `audit/ANDROID_VISUAL_AUDIT.md` | Both Android codebases; disconnected screens; credential security |
| Defect register | `audit/VISUAL_DEFECT_REGISTER.md` | 20 defects (D-01..D-20) with severity/confidence/tests |
| Screenshot baseline | `audit/SCREENSHOT_BASELINE_INDEX.md` | Baselines B-01/B-02 with regression check points |
| This handoff | `audit/VISUAL_EVIDENCE_FOR_ULTRA.md` | Top-20 findings (this document) |

---

## Recommended next steps for Nemotron 3 Ultra

1. **Re-render screenshots** (image-capable model or refreshed AWS Textract creds) and OCR both PNGs to confirm/refute source-inferred UI claims — especially findings 1, 3, 5, 9–13.
2. **Source-code audit priorities:** authorization gates on SubscriberResource (finding 2), mobile payment/auth disconnect (findings 3–4, 18), plaintext SharedPreferences (finding 7), CoA/PoD real implementation in `RadiusCoaService.php` (contrasts with mock mobile CoA screen), VAT rate alignment (finding 8).
3. **Do not implement** — this remains a read-only handoff. All findings require backend verification before remediation.
