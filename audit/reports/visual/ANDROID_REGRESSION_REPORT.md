# ANDROID REGRESSION REPORT — Mobile Self-Care + Architect Console (Stage 4B Visual Inspection)

**ISP Billing & RADIUS — Carrier BSS/OSS**
**Stage:** 4 — Independent Visual and GUI Regression QA (Stage 4B)
**Repository:** `Z:\dev\repos\ISP-billing-and-radius`
**Branch:** `audit/enterprise-p0-remediation`
**Current HEAD:** `de177d3b9f4a154b9d1a23c379ca9c6237c3997c` (short `de177d3`)
**Stage-4 baseline SHA:** `3cc9be4e309406b370d4df72cf8c58182c7ba8b1` (6 commits behind HEAD; working tree has uncommitted changes)
**Audit date:** 2026-12-09 Asia/Dhaka
**Mode:** READ-ONLY visual inspection. No source-code changes, no production access, no real payments, no real device.

---

## 1. Evidence & limitation (read before comparing)

| Item | Detail |
|---|---|
| Screenshots found | `screenshots/mobile-preview.png` (517,291 bytes; declared 1080×2400 narrow, label "ISP Billing Customer Self-Care & Real-Time Usage") and `screenshots/desktop-preview.png` (web, not Android). |
| Screen recordings / other Android screenshots | None found in repository. |
| Pixel inspection | **Not possible.** `read_image` returned: `model "nvidia/nemotron-3.5-super-vl-120b-a12b" does not declare image input; switch to an image-capable model to read images`. AWS Textract OCR failed: `InvalidSignatureException: Signature expired` (session AWS credentials expired). |
| Before/after comparison | **Not possible.** Only baseline screenshots exist (both at baseline SHA `3cc9be4`); there is no comparable "after" Android screenshot pair, no identifiable per-screenshot Git revision, and no runtime/device access. No pixel-level regression can be claimed. |
| Evidence basis | All Android findings below are inferred from authoritative source code that renders each screen (`mobile/` Expo/React Native; `app/` Kotlin Jetpack Compose), i.e. verified *UI intent*, not verified pixels. Findings that depend on unrenderable pixels are classified `SCREENSHOT UNAVAILABLE` or `UNVERIFIED` with Confidence `LOW`/`MEDIUM`. |
| Screenshot cross-reference | Baseline B-02 = `screenshots/mobile-preview.png`. Full inventory: `audit/SCREENSHOT_BASELINE_INDEX.md`; per-screen source table: `audit/GUI_VISUAL_INSPECTION.csv` (T1-13…T1-18 mobile rows). |

## 2. Classification definitions

| Classification | Meaning in this report |
|---|---|
| REGRESSION | Visual defect introduced between baseline `3cc9be4` and current HEAD `de177d3`, confirmed by a comparable before/after screenshot pair. |
| PRE-EXISTING DEFECT | Defect present in source at baseline and still present at HEAD; not introduced by Stage 3/4 (no before/after pixel proof available). |
| ACCEPTABLE CHANGE | Intentional Stage 3/4 change that renders correctly per source; no visual defect. |
| IMPROVEMENT | Visible improvement over baseline supported by source/diff. |
| UNVERIFIED | Cannot be confirmed or refuted from available evidence (requires pixel inspection, runtime, or device access). |
| SCREENSHOT UNAVAILABLE | Finding depends on screenshot pixels that cannot be inspected in this session. |

> **Authorization disclaimer:** A screenshot cannot prove backend authorization. All authorization findings in this report are `UNVERIFIED` unless supported by independent access-control test evidence (none executed in-session).

---

## 3. Structure of the two Android codebases (defect A-04)

Two unrelated Android implementations coexist in one repository with no navigation between them and no stated relationship:

| Codebase | Path | Framework | Entry point | Screens | Declared package |
|---|---|---|---|---|---|
| Android A — Self-Care (Expo / React Native) | `mobile/` | React Native + Expo | `mobile/App.tsx` → `DashboardScreen` only | 1 screen (`DashboardScreen`) | `com.carrier.selfcare` (`mobile/app.json`) |
| Android B — Architect Console (Kotlin Jetpack Compose) | `app/` | Kotlin + Jetpack Compose | `app/src/main/.../MainActivity.kt` → `MainAppScaffold` | ~9 screens (StageMatrix, NOC Command Center, CoA, MFS monitor, Subscriber Console, AI Architect, Carrier Ops Tools, PowerShell Vault, Toolkit Hub) | `com.example` (`AndroidManifest.xml`) |

This duplication is tracked as defect **A-04** (also D-04 in the visual defect register), Severity Medium.

---

## 4. Android findings

### A-01 — Self-Care Dashboard: single screen, no router/login, unauthenticated API calls, hardcoded fallbacks
| Field | Value |
|---|---|
| Finding ID | A-01 |
| Screen / workflow | Android A — Self-Care (`mobile/App.tsx` → `DashboardScreen`, only screen) |
| Screenshot / evidence | B-02 `screenshots/mobile-preview.png` (pixels unverifiable); `mobile/App.tsx`; `mobile/screens/DashboardScreen.tsx`; `mobile/services/api.ts` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | Authenticated subscriber dashboard with live usage, billing and payment; navigation to settings/notifications |
| Observed behavior | `App.tsx` imports only `DashboardScreen` — no router, no navigation container, no login screen, no settings, no notifications screen. `SelfCareApiClient` base URL `http://localhost:8000/api/v1/mobile/selfcare`; Bearer token supported via `setAuthToken` but `App.tsx` never populates it → **all calls unauthenticated**. `Promise.all` with `.catch(() => null)` per endpoint; generic error banner "Notice: Operating in offline mode…"; `ActivityIndicator` + "Connecting to Carrier Core…". Hardcoded fallback values used when API fails. Tablet `supportsTablet: true` but no tablet layout. |
| Reproduction | Launch Android A → confirm dashboard renders hardcoded fallbacks; disable network → confirm offline banner, no retry; call self-care API without Bearer token → confirm 401/403 |
| Recommended correction | Add router/login flow; populate auth token; connect to production base URL; implement real error/retry handling; add tablet layout |

### A-02 — Quick Pay Card: payment disconnected from backend / simulated alert
| Field | Value |
|---|---|
| Finding ID | A-02 |
| Screen / workflow | Android A — `mobile/components/QuickPayCard.tsx` (bKash 1-Click / Nagad 1-Click) |
| Screenshot / evidence | B-02 (pixels unverifiable); `mobile/components/QuickPayCard.tsx#L26-46`; OpenAPI has `/self-care/pay/{gateway}`, no `/api/v1/billing/pay` route |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | Tapping bKash/Nagad 1-Click issues a real payment request to the configured gateway backend |
| Observed behavior | `handleMfsPay(gateway)` builds `http://localhost:8000/api/v1/billing/pay/{gateway}?subscriber_id=...&amount=...`, calls `Linking.canOpenURL`/`openURL`, falls back to a fake "Simulate Payment Success" alert. **No HTTP payment call is issued.** NBR 5% VAT breakdown displayed (due badge red if due/green if paid, amount BDT large text, Mushak-6.3, due date). `/api/v1/billing/pay/{gateway}` route does not exist in backend |
| Reproduction | Tap bKash 1-Click with network capture → confirm no outbound payment request; only simulated alert |
| Recommended correction | Implement real gateway payment call to `/self-care/pay/{gateway}`; remove simulated success alert; align mobile URL with defined OpenAPI route |

### A-03 — Self-Care offline / error state: static banner, no retry or queue
| Field | Value |
|---|---|
| Finding ID | A-03 |
| Screen / workflow | Android A — Offline banner + API error handling in `DashboardScreen.tsx` / `api.ts` |
| Screenshot / evidence | B-02 (pixels unverifiable); `mobile/screens/DashboardScreen.tsx#L94-98`; `mobile/services/api.ts` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | MEDIUM |
| Expected behavior | Offline/error state with retry action and request queue that syncs on reconnect |
| Observed behavior | Generic error banner "Notice: Operating in offline mode. {error}" — static only; `Promise.all` `.catch(() => null)` swallows per-endpoint errors; no retry button, no offline queue, no sync-on-reconnect |
| Reproduction | Disable network; observe offline banner; tap/retry — no recovery action available |
| Recommended correction | Add retry button and offline request queue that syncs on reconnect; surface per-endpoint errors |

### A-04 — Duplicate Android implementations (parallel apps, no relationship)
| Field | Value |
|---|---|
| Finding ID | A-04 |
| Screen / workflow | Repo-wide Android structure (`mobile/` vs `app/`) |
| Screenshot / evidence | `mobile/app.json`; `AndroidManifest.xml`; `app/src/main/.../MainActivity.kt`; `audit/ANDROID_VISUAL_AUDIT.md` §A |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | HIGH |
| Expected behavior | Single Android product (self-care or console), one package, clear relationship |
| Observed behavior | Two unrelated implementations: Expo RN `mobile/` (1 screen, `com.carrier.selfcare`) and Kotlin Compose `app/` (~9 screens, `com.example`). No navigation between them; duplicate Stage Matrix / NOC / MFS concepts; no stated relationship |
| Reproduction | Confirm the two APKs/apps are independent and not meant to be one product |
| Recommended correction | Consolidate into a single Android product or clearly separate into two repositories; define the relationship |

### A-05 — Architect Console: NOC/CoA/MFS screens are local mock state, disconnected from backend
| Field | Value |
|---|---|
| Finding ID | A-05 |
| Screen / workflow | Android B — NOC Command Center, FreeRadiusCoaScreen, MfsWebhookMonitorScreen, StageMatrixScreen |
| Screenshot / evidence | B-02 (pixels unverifiable); `app/src/main/java/.../MainAppScaffold.kt` and screen files (`NocCommandCenterScreen.kt`, `FreeRadiusCoaScreen.kt`, `MfsWebhookMonitorScreen.kt`, `StageMatrixScreen.kt`) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | Live NOC / CoA / MFS screens connected to backend with real RADIUS/SSLCOMMERZ data |
| Observed behavior | All such screens default to `Local Mock State` / `VERIFIED_MOCK`; `BackendConnectionStatus.MOCK_LOCAL`; no live Laravel backend connection by default |
| Reproduction | Open NOC/CoA/MFS screens in Android B; confirm content is local mock, not fetched from backend |
| Recommended correction | Connect screens to real backend APIs; remove `VERIFIED_MOCK` defaults for production |

### A-06 — Android B insecure credential storage (SharedPreferences plaintext)
| Field | Value |
|---|---|
| Finding ID | A-06 |
| Screen / workflow | Android B — `CloudRunApiClient.saveConfig` (base URL + useCloud flag) |
| Screenshot / evidence | `app/src/main/.../CloudRunApiClient.kt#L49-57`; `audit/ANDROID_VISUAL_AUDIT.md` §B.6 |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | HIGH |
| Expected behavior | Base URL / cloud flag stored encrypted (Keystore / EncryptedSharedPreferences) |
| Observed behavior | `saveConfig` writes base URL + useCloud flag to `SharedPreferences` in plaintext (`MODE_PRIVATE`, no encryption/keystore) |
| Reproduction | Inspect app `SharedPreferences` on device → confirm plaintext endpoint storage |
| Recommended correction | Migrate to `EncryptedSharedPreferences` / Android Keystore; never store endpoint config plaintext |

### A-07 — No offline queue / retry in either Android codebase
| Field | Value |
|---|---|
| Finding ID | A-07 |
| Screen / workflow | Android A (`DashboardScreen.tsx` / `api.ts`) and Android B offline handling |
| Screenshot / evidence | `mobile/screens/DashboardScreen.tsx`; `mobile/services/api.ts`; `app/src/main/java/...` offline handling |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | MEDIUM |
| Expected behavior | Offline requests queued and synced on reconnect; retry UI exposed |
| Observed behavior | Static offline banner only (Android A); Android B uses `Local Mock State`; no offline queue, no retry, no sync-on-reconnect in either codebase |
| Reproduction | Disable network; attempt an action; confirm no queue/retry/recovery |
| Recommended correction | Implement offline queue + retry + sync-on-reconnect in both codebases |

### A-08 — Android A locks portrait; Android B unconstrained (inconsistent orientation)
| Field | Value |
|---|---|
| Finding ID | A-08 |
| Screen / workflow | Orientation handling across Android A and B |
| Screenshot / evidence | `mobile/app.json` (`orientation: portrait`); `AndroidManifest.xml` (no orientation constraint evident) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Low |
| Confidence | LOW |
| Expected behavior | Consistent orientation policy across both Android implementations |
| Observed behavior | Android A locks portrait; Android B does not constrain orientation; inconsistent UX |
| Reproduction | Rotate each app; confirm portrait lock vs unconstrained behavior differs |
| Recommended correction | Align orientation policy across both codebases; add tablet layouts |

### A-09 — Self-Care dashboard visual inventory (T1-13…T1-18 cross-reference)
| Field | Value |
|---|---|
| Finding ID | A-09 |
| Screen / workflow | Android A `DashboardScreen` areas: navigation, login, subscriber info, billing, payment, notifications, API error handling, loading, offline, credential security, responsive |
| Screenshot / evidence | B-02 (pixels unverifiable); `mobile/screens/DashboardScreen.tsx`; `mobile/services/api.ts`; `audit/GUI_VISUAL_INSPECTION.csv` T1-13…T1-18 |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | Full subscriber self-care workflow: login → subscriber info → billing → payment → notifications, with error/loading/offline handling |
| Observed behavior | Navigation: None — single screen. Login: None. Subscriber info: header "Welcome back," name, ID, connection type, status pill (active/suspended). Billing: QuickPayCard due BDT + 5% VAT + Mushak-6.3 + due date. Payment: bKash/Nagad 1-Click (simulated). Notifications: None. API error handling: `.catch(() => null)` + generic offline banner. Loading: `ActivityIndicator` + "Connecting to Carrier Core…". Offline: static banner, no retry. Credential security: token in plain JS variable, no secure storage. Responsive: `SafeAreaView`/`StatusBar`, portrait-only, `ScrollView`; tablet not optimized |
| Reproduction | Walk each area in the dashboard per the inventory table |
| Recommended correction | Implement the missing areas (login, notifications, navigation, secure storage, retry) per the defect recommendations above |

---

## 5. BEFORE / AFTER comparison — not possible

A BEFORE/AFTER visual regression comparison requires (a) the same screen, (b) comparable viewports, (c) identifiable Git revisions for each screenshot, and (d) comparable data/state. None of these can be satisfied:

- Only baseline screenshot B-02 exists for mobile; no "after" Android screenshot at HEAD `de177d3`.
- B-02 is tied to baseline SHA `3cc9be4`; no per-screenshot Git revision is identifiable.
- Pixels of B-02 are unverifiable (model does not declare image input; Textract credentials expired).
- Viewport comparability cannot be confirmed (declared 1080×2400 only).
- No real device/runtime access in-session to render current screens.

**Result:** No REGRESSION classification is assigned to any Android visual finding. All UI defects are classified PRE-EXISTING DEFECT (source-verified at baseline and HEAD) or UNVERIFIED/SCREENSHOT UNAVAILABLE where pixel evidence would be needed.

---

## 6. Findings summary (Android)

| Classification | Count | IDs |
|---|---|---|
| PRE-EXISTING DEFECT | 9 | A-01, A-02, A-03, A-04, A-05, A-06, A-07, A-08, A-09 |
| ACCEPTABLE CHANGE | — | none |
| UNVERIFIED | — | (pixel-dependent aspects subsumed per finding) |
| SCREENSHOT UNAVAILABLE | — | pixel evidence for B-02-dependent findings (noted per finding) |
| Critical | — | none standalone (A-01/A-02 are High) |
| High | 4 | A-01, A-02, A-05, A-09 |
| Medium | 4 | A-03, A-04, A-06, A-07 |
| Low | 1 | A-08 |

---

## 7. Recommendations

1. Obtain an image-capable model or refreshed AWS Textract credentials; OCR `screenshots/mobile-preview.png` to confirm/refute source-inferred Android UI claims (especially A-01, A-02).
2. Capture "after" Android screenshots at HEAD `de177d3` (same viewport as B-02) to enable true before/after regression comparison for Stage 5.
3. Fix High A-01 (no login/auth, unauthenticated calls to localhost), A-02 (disconnected payment), A-05 (mock-state console screens).
4. Secure credential storage (A-06), implement offline queue/retry (A-03/A-07), consolidate duplicate Android implementations (A-04).
5. All findings are read-only; no source was modified. Return to the engineering owner and Stage 5 final acceptance reviewer.
