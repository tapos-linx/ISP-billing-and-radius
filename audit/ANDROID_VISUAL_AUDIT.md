# ANDROID_VISUAL_AUDIT.md

**ISP Billing & RADIUS — Android Application Visual Audit**
**Repo:** `https://github.com/tapos-linx/ISP-billing-and-radius` (local `Z:\dev\repos\ISP-billing-and-radius`)
**Audit mode:** READ-ONLY; source-code-based (screenshot rendering unavailable — see limitation in VISUAL_REPOSITORY_AUDIT.md §0)
**Date:** 2026-12-09 Asia/Dhaka
**Confidence legend:** HIGH = verified in source; MEDIUM = strong inference from source; LOW = inference only

---

## A. Two Distinct Android Codebases Found (Structural Defect — see D-04)

| Codebase | Path | Framework | Entry point | Screens | Declared package / manifest |
|---|---|---|---|---|---|
| Android A — Self-Care (Expo / React Native) | `mobile/` | React Native + Expo | `mobile/App.tsx` → `DashboardScreen` only | 1 screen (`DashboardScreen`) | `com.carrier.selfcare` (`mobile/app.json` android.package) |
| Android B — Architect Console (Kotlin Jetpack Compose) | `app/` | Kotlin + Jetpack Compose | `app/src/main/.../MainActivity.kt` → `MainAppScaffold` | ~9 screens (StageMatrix, NOC Command Center, CoA, MFS monitor, Subscriber Console, AI Architect, Carrier Ops Tools, PowerShell Vault, Toolkit Hub) | `com.example` (`AndroidManifest.xml`) |

Both live in the same repository with no navigation between them and no stated relationship. This is flagged as defect **D-04** (duplicate/parallel Android implementations).

---

## B. Android A — Expo React Native Self-Care App (`mobile/`)

### B.1 Configuration
- `mobile/app.json`: name "Carrier Self-Care", slug `isp-subscriber-selfcare`, version `2.2.0`, orientation **portrait**, `userInterfaceStyle: dark`, package `com.carrier.selfcare`, supportsTablet `true` (but no tablet layout evident).
- `mobile/App.tsx`: imports and renders only `DashboardScreen`. **No router, no navigation container, no login screen, no settings, no notifications screen.**
- `mobile/types/selfcare-api.ts`: TypeScript contracts for `SubscriberProfileResponse`, `BandwidthUsageResponse`, `OntDiagnosticsResponse`, `SpeedBoostRequest/Response`, `DeviceRegistrationRequest`, `PushNotificationRecord`. NBR 5% VAT is referenced in `QuickPayCard` (billing breakdown).
- `mobile/services/api.ts`: `SelfCareApiClient` with base URL `http://localhost:8000/api/v1/mobile/selfcare`. Methods: `getDashboard`, `getUsage`, `getOpticalDiagnostics`, `triggerSpeedBoost`, `registerDevice`. Auth via Bearer `authToken` (set via `setAuthToken`, never called in `App.tsx` → **all calls unauthenticated**).

### B.2 Screen-by-screen visual audit

| Screen | Navigation | Login | Subscriber info | Billing | Payment | Notifications | API error handling | Loading | Offline | Credential security | Responsive |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `DashboardScreen` (only screen) | None — single screen, no nav | None | Header: "Welcome back," name, ID, connection type, status pill (active/suspended) | QuickPayCard shows due amount BDT + 5% VAT + Mushak-6.3 + due date | bKash 1-Click / Nagad 1-Click buttons | None | `Promise.all` with `.catch(() => null)` per endpoint; generic error banner "Notice: Operating in offline mode. {error}" | `ActivityIndicator` + "Connecting to Carrier Core..." | Static offline banner only (no retry/queue) | Token held in plain JS variable; no secure storage | `SafeAreaView`, `StatusBar`, portrait-only, `ScrollView`; tablet not optimized |

### B.3 Component detail

**QuickPayCard** (`mobile/components/QuickPayCard.tsx`)
- Visual: due badge (red if due, green if paid), amount BDT large text, net base + NBR 5% VAT breakdown, Mushak-6.3, due date, two pay buttons (bKash pink `#e2136e`, Nagad orange `#f7941d`).
- Function gap: `handleMfsPay(gateway)` builds `http://localhost:8000/api/v1/billing/pay/{gateway}?subscriber_id=...&amount=...`, calls `Linking.canOpenURL`/`openURL` — **no HTTP payment request is made**. Falls back to `Alert.alert` "Simulate Payment Success". **Disconnected from Laravel backend.**
- No loading state beyond `setPaying`; catch shows generic "Unable to initiate mobile checkout."

**FupDataRing** (`mobile/components/FupDataRing.tsx`)
- Visual: SVG ring 180px, color green/amber/red by % used, center text "X.X / Y GB", "Z% Used", reset date, throttled badge "⚠️ FUP Throttled to 1M/1M".
- Falls back to hardcoded `142.5 / 300 GB`, 47.5%, resets 2026-12-01 when usage API missing.

**SpeedBoostCard** (`mobile/components/SpeedBoostCard.tsx`)
- Visual: speed chips 50/100/200 Mbps, duration chips 1/3/6 hours, "Activate ... Boost (1-Tap)" button, `ActivityIndicator` while loading, "Active: X" after success.
- Calls `api.triggerSpeedBoost` POST `/speed-boost` (real endpoint contract). Error alert "Activation Failed". Loading indicator present — good practice.

**OpticalPowerGauge** (`mobile/components/OpticalPowerGauge.tsx`)
- Visual: "Fiber Optical Health (TR-069)", Rx dBm large value, status badge (Optimal/Degraded/Critical), gauge bar -32 to -8 dBm, ONT model, upstream PON, warning box for critical.
- Falls back to hardcoded `-21.45 dBm`, Huawei HG8546M, OLT-DHK-01/PON-4 when diagnostics API missing.

### B.4 Screens disconnected from Laravel backend
| Screen | Disconnected element | Evidence |
|---|---|---|
| DashboardScreen | Entire dashboard degrades to hardcoded fallbacks when API unreachable | `.catch(() => null)` + fallback literals (DashboardScreen#L112-132) |
| QuickPayCard | No actual payment API call; simulated alert | `Linking.openURL` + Alert only (QuickPayCard#L31-40) |
| All | Auth token never set; calls unauthenticated | `api = new SelfCareApiClient()` with no token (api.ts#L92; App.tsx) |

---

## C. Android B — Kotlin Jetpack Compose Architect Console (`app/`)

### C.1 Navigation & structure
- `MainActivity.kt` (`app/src/main/java/com/example/MainActivity.kt`): `enableEdgeToEdge()`, `MainAppScaffold(viewModel)`, `BottomNavigation`/tabs via `AppNavTab`, `cloudState`, `showCloudConfigDialog`.
- ViewModel `IspArchitectViewModel` exposes `currentTab`, `cloudRunState`, `isCloudConfigDialogOpen`, `coaResult`, `isKicking`, `benchmarkResult`, `subscribers`, `consoleLogs`, `mfsWebhookEvents`, `paymentResult`, `isProcessingPayment`.
- `CloudRunApiClient` (`data/network/CloudRunApiClient.kt`): probes `https://` Cloud Run URL, 12s connect / 15s read timeouts, `BackendConnectionStatus` enum = `MOCK_LOCAL | CONNECTING | CONNECTED | ERROR`. Default `MOCK_LOCAL`, `statusMessage = "Using interactive local mock state"`. Saves base URL + `useCloud` flag in `SharedPreferences` **plaintext** (no encryption) — security finding.
- `CarrierModels.kt`: `NocTelemetry.sourceLabel = "Local Mock State"`; `WebhookSignatureStatus.VERIFIED_MOCK / DUPLICATE_LOCKED` explicit mock states; `CoaActionType` maps RFC 5176 codes (40 PoD, 43 CoA).

### C.2 Key screens

| Screen | Visual function | Backend connection | Assessment |
|---|---|---|---|
| NocCommandCenterScreen | NOC telemetry, shard health, throughput charts | `NocTelemetry.sourceLabel = "Local Mock State"` | **Mock data** |
| FreeRadiusCoaScreen | CoA/PoD vendor selector (MikroTik/Huawei/Juniper), rate-limit input, target user/IP, VSA preview, console logs | `coaResult`, `isKicking` local ViewModel state; no HTTP call visible | **Local simulation** |
| MfsWebhookMonitorScreen | gateway bKash/nagad, username, amount, sim mode, event list, latency gauge | `MfsSimulationMode`, `WebhookSignatureStatus.VERIFIED_MOCK` | **Mock simulation** |
| SubscriberConsoleScreen | subscriber directory | — | not fully inspected |
| AiArchitectScreen | Gemini copilot chat | `GeminiService.kt` | requires GEMINI_API_KEY (empty in `.env`) |
| PowerShellVaultScreen | PowerShell script vault | — | local |
| CarrierOpsToolsScreen / ToolkitHubScreen | tools | — | local |
| StageMatrixScreen | 5-stage deployment matrix | — | local |

### C.3 Secure credential handling
- `AndroidManifest.xml`: only `INTERNET` and `ACCESS_NETWORK_STATE` permissions. No biometric/encrypted-storage usage evident.
- `CloudRunApiClient.saveConfig` writes base URL + useCloud boolean to `SharedPreferences` (MODE_PRIVATE) in plaintext — **credentials/endpoints not encrypted at rest**.
- No FCM token encryption, no keychain/keystore usage found in inspected files.

### C.4 Responsive / layout
- Compose Material3 theme (`Theme.kt`, `Color.kt`, `Type.kt`). Edge-to-edge enabled. No visible fold/split behavior for tablets; portrait not locked in manifest (no `screenOrientation`), unlike Android A which locks portrait.

---

## D. API Error Handling & Loading Indicators (both codebases)

| Aspect | Android A (Expo RN) | Android B (Compose) |
|---|---|---|
| Loading indicator | `ActivityIndicator` (Dashboard); SpeedBoost card indicator | `isKicking`/`isProcessingPayment`/`isBenchmarking` flags |
| Error handling | try/catch → generic string alerts; offline banner | try/catch → console logs; `CloudRunProbeResult.message` |
| Offline state | Static "Operating in offline mode" banner (no retry/queue) | None evident |
| Secure credential storage | Plain JS variable `authToken` | Plaintext SharedPreferences |
| API base | `http://localhost:8000` (not production) | `BuildConfig.CLOUD_RUN_BASE_URL` + saved prefs |
| Auth | Bearer supported, never populated | BackendConnectionStatus.MOCK_LOCAL default |

---

## E. Summary Findings

1. **Two unrelated Android implementations** in one repo (`mobile/` Expo RN vs `app/` Kotlin Compose) — duplicate effort, no shared navigation.
2. **Android A has exactly one screen** (`DashboardScreen`); no login, navigation, settings, or notifications.
3. **Android A payment is disconnected** — `Linking.openURL` + simulated alert, no HTTP call to Laravel `/api/v1/billing/pay/{gateway}`.
4. **Android A auth token never set** — all self-care API calls unauthenticated.
5. **Android B default is mock/local** — NOC, CoA, MFS screens use `Local Mock State` / `VERIFIED_MOCK`; no live Laravel backend connection by default.
6. **Plaintext credential storage** in Android B `SharedPreferences` (no encryption/keystore).
7. **No offline queue/retry** in either codebase.
8. **Android A locks portrait**; Android B does not constrain orientation.

**Suggested verification tests:** AV-01 launch Android A, confirm dashboard shows hardcoded fallbacks with network disabled; AV-02 tap bKash 1-Click, confirm no outbound HTTP to `localhost:8000`; AV-03 inspect SharedPreferences on Android B device, confirm base URL stored plaintext; AV-04 call mobile self-care API without Bearer token, confirm 401/403.
