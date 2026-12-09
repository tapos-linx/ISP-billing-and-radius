# VISUAL SECURITY FINDINGS — Authorization & Sensitive-Data Exposure (Stage 4B Visual Inspection)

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
| Screenshots found | `screenshots/desktop-preview.png` (358,291 bytes; declared 1920×1080 wide) and `screenshots/mobile-preview.png` (517,291 bytes; declared 1080×2400 narrow). |
| Pixel inspection | **Not possible.** `read_image` returned: `model "nvidia/nemotron-3.5-super-vl-120b-a12b" does not declare image input`. AWS Textract OCR failed: `InvalidSignatureException: Signature expired` (session AWS credentials expired). All security findings below are inferred from source code that renders each screen/UI element, not from pixels. Findings depending on pixels are `SCREENSHOT UNAVAILABLE` or `UNVERIFIED` with Confidence `LOW`/`MEDIUM`. |
| Access-control tests executed | **None.** A screenshot cannot prove backend authorization. All authorization findings are `UNVERIFIED` unless backed by independent access-control test evidence; none was executed in-session. `backend/tests/Feature/TenantRbacPolicyTest.php` exists but was not run. |
| Secret handling | Per the task constraints, plaintext credentials are described as findings but **not reproduced verbatim** in this report (e.g., plaintext SharedPreferences base-URL storage is summarized, not quoted in full). |

## 2. Classification definitions

| Classification | Meaning in this report |
|---|---|
| REGRESSION | Authorization/security defect introduced between baseline `3cc9be4` and current HEAD `de177d3`, confirmed by before/after evidence. |
| PRE-EXISTING DEFECT | Defect present in source at baseline and still present at HEAD; not introduced by Stage 3/4. |
| ACCEPTABLE CHANGE | Intentional Stage 3/4 change that renders correctly per source; no security defect. |
| IMPROVEMENT | Visible/security improvement over baseline supported by source/diff. |
| UNVERIFIED | Cannot be confirmed or refuted from available evidence (requires pixel inspection, runtime, or access-control test evidence). |
| SCREENSHOT UNAVAILABLE | Finding depends on screenshot pixels that cannot be inspected in this session. |

---

## 3. Visual security findings (S-01 … S-08)

### S-01 — No login/auth entry point anywhere (Critical — exposed app surface)
| Field | Value |
|---|---|
| Finding ID | S-01 |
| Screen / workflow | Web GUI — Login/auth entry point; `index.html` SPA (only logout icon) |
| Screenshot / evidence | B-01 `screenshots/desktop-preview.png` (pixels unverifiable); `index.html` (logout icon only); `stage5/.../TwoFactorChallenge.vue` (unreachable without preceding login); `openapi.yaml#L154-168` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Critical |
| Confidence | LOW (screen absence source-verified; pixels unavailable) |
| Expected behavior | App presents a login/auth entry point (username + password or SSO) before any subscriber/billing data is shown; sessions enforced |
| Observed behavior | No login screen, login form, `/login` route, or auth entry point exists anywhere in the repository. `index.html` shows only a logout icon; top bar shows "Citus Cluster Healthy" and a clock. The 2FA challenge exists but is unreachable without a preceding login/password flow |
| Visual-security impact | Any role (including unauthorized/unauthenticated) can open the app and reach subscriber, billing, NOC, and tenant UIs because there is no auth gate at the entry point |
| Reproduction | Open the app; search all HTML/Vue/TSX/Kotlin for login/password forms; confirm no `/login` route renders |
| Recommended correction | Implement a real login/auth entry point with session management before exposing any subscriber/billing/NOC UI |
| Independent access-control evidence | None executed → **UNVERIFIED** from runtime standpoint (screen absence source-verified) |

### S-02 — SubscriberResource has no authorization gate (High — subscriber CRUD reachable without role checks)
| Field | Value |
|---|---|
| Finding ID | S-02 |
| Screen / workflow | Filament admin — Subscribers Directory (`SubscriberResource`), route `/filament/resources/subscribers` |
| Screenshot / evidence | B-01 (pixels unverifiable); `backend/app/Filament/Resources/SubscriberResource.php` (no Gate); contrast `InvoiceResource.php#L33-51` (gates all 4 actions) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | HIGH (source-verified absence of Gate) |
| Expected behavior | Subscriber create/read/update/delete gated by `canViewAny`/`canCreate`/`canEdit`/`canDelete` Gate policies (as InvoiceResource does) |
| Observed behavior | `SubscriberResource` declares **no** `canViewAny`/`canCreate`/`canEdit`/`canDelete` and no Policy class; subscriber CRUD is reachable without role checks |
| Visual-security impact | A non-admin role viewing the subscribers directory can reach subscriber create/edit/delete without a 403; subscriber PII (names, IDs, ONT, connection status) exposed to unauthorized roles |
| Reproduction | Attempt subscriber CRUD without admin role; expect 403 if gated — confirm no 403 currently |
| Recommended correction | Add Gate policies / Policy class to `SubscriberResource` matching `InvoiceResource`; enforce on view actions |
| Independent access-control evidence | None executed → **UNVERIFIED** at runtime |

### S-03 — Android self-care calls unauthenticated to localhost (High — unauthenticated subscriber data)
| Field | Value |
|---|---|
| Finding ID | S-03 |
| Screen / workflow | Android A — `mobile/services/api.ts` (`SelfCareApiClient`) + `mobile/App.tsx` |
| Screenshot / evidence | B-02 `screenshots/mobile-preview.png` (pixels unverifiable); `mobile/services/api.ts#L19-55,#92`; `mobile/App.tsx` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | High |
| Confidence | MEDIUM |
| Expected behavior | All self-care API calls carry a valid Bearer token to a production base URL; unauthenticated calls rejected 401/403 |
| Observed behavior | `SelfCareApiClient` supports Bearer token via `setAuthToken` but `App.tsx` never populates it; base URL is `http://localhost:8000/api/v1/mobile/selfcare` (not production). **All self-care API calls go unauthenticated to localhost** |
| Visual-security impact | Subscriber profile/usage/billing data can be read without authentication; localhost base URL is not a production trust boundary |
| Reproduction | Call mobile API without Bearer token; confirm 401/403 |
| Recommended correction | Populate auth token; switch base URL to production; enforce authentication middleware on mobile self-care endpoints |
| Independent access-control evidence | None executed → **UNVERIFIED** at runtime |

### S-04 — Plaintext credential storage in Android B SharedPreferences (Medium — secret/internal config exposed)
| Field | Value |
|---|---|
| Finding ID | S-04 |
| Screen / workflow | Android B — `CloudRunApiClient.saveConfig` (base URL + useCloud flag) |
| Screenshot / evidence | `app/src/main/.../CloudRunApiClient.kt#L49-57`; `audit/ANDROID_VISUAL_AUDIT.md` §B.6 |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | HIGH |
| Expected behavior | Base URL / cloud flag stored encrypted (Keystore / EncryptedSharedPreferences) |
| Observed behavior | `saveConfig` writes base URL + useCloud flag to `SharedPreferences` in plaintext (`MODE_PRIVATE`, no encryption/keystore) |
| Visual-security impact | Internal API endpoint configuration stored plaintext on the device; any app with shared UID or rooted device can read it |
| Reproduction | Inspect app `SharedPreferences` on device; confirm plaintext endpoint storage |
| Recommended correction | Migrate to `EncryptedSharedPreferences` / Android Keystore |
| Independent access-control evidence | None needed (source-verified) |

### S-05 — Payment details may display in inappropriate contexts (Medium — simulated payment flow)
| Field | Value |
|---|---|
| Finding ID | S-05 |
| Screen / workflow | Web + Android payment — Quick Pay / bKash-Nagad (`stage5/.../Dashboard.vue#L51-53`, `mobile/components/QuickPayCard.tsx#L26-46`) |
| Screenshot / evidence | B-01 / B-02 (pixels unverifiable); OpenAPI `/self-care/pay/{gateway}`; no `/api/v1/billing/pay` route |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Medium |
| Confidence | MEDIUM |
| Expected behavior | Payment triggered only via authenticated gateway call to `/self-care/pay/{gateway}`; no simulated success presented as real |
| Observed behavior | `handleMfsPay`/`payWith` builds a pay URL then calls `Linking.openURL` (mobile) / shows a simulated "Payment Success" alert (web) — no actual HTTP payment call. A user may see a "Payment Success" screen while no payment was actually initiated |
| Visual-security impact | Presenting a simulated payment success as real can mislead subscribers and expose the app to replay/fraud claims; payment details entered in a context that never reaches the gateway |
| Reproduction | Tap bKash/Nagad 1-Click; capture network — no outbound payment request; simulated alert only |
| Recommended correction | Implement real gateway payment call; remove simulated success alert |
| Independent access-control evidence | None executed → **UNVERIFIED** at runtime |

### S-06 — Tenant data in wrong context: InvoiceResource tenant column hidden by default (Low — reseller multi-tenancy context obscured)
| Field | Value |
|---|---|
| Finding ID | S-06 |
| Screen / workflow | Filament admin — Invoices table (`InvoiceResource`), route `/filament/resources/invoices` |
| Screenshot / evidence | B-01 (pixels unverifiable); `backend/app/Filament/Resources/InvoiceResource.php#L165-169` (`toggleable(isToggledHiddenByDefault: true)`) |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Low |
| Confidence | MEDIUM |
| Expected behavior | Tenant context visible by default in a carrier reseller model so admins see which tenant an invoice belongs to |
| Observed behavior | Tenant column hidden by default; may hide multi-tenancy context from admins/resellers, risking tenant data being viewed in the wrong tenant context |
| Reproduction | View invoice list as reseller admin; confirm tenant column is hidden unless toggled |
| Recommended correction | Show tenant column by default for reseller/admin views |
| Independent access-control evidence | None executed → **UNVERIFIED** at runtime |

### S-07 — NOC "500k Storm" mock presented as real (Low — misleading operational data)
| Field | Value |
|---|---|
| Finding ID | S-07 |
| Screen / workflow | Web GUI — NOC Command Center (`index.html` NOCDashboard) |
| Screenshot / evidence | B-01 (pixels unverifiable); `index.html#L167-275`; `backend/app/Filament/Pages/NocCommandCenter.php#L44-56` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | PRE-EXISTING DEFECT |
| Severity | Low |
| Confidence | MEDIUM |
| Expected behavior | Storm simulation triggers real reconnect load; stat cards reflect live metrics; simulated data labeled "mock" |
| Observed behavior | Button runs frontend-only `setTimeout` pushing mock log lines; stat cards hardcoded (8,241,092 sessions, 450 Gbps, 0.38 ms, 42 LOS alarms); Filament backend only counts `radcheck` rows and writes a cache key — no storm generated |
| Visual-security impact | NOC operators may act on fake cluster health / load data; not a direct data leak but misleading operational presentation |
| Reproduction | Click "Run 500k Storm"; confirm no backend load, only cache write `noc.last_storm_latency_ms` |
| Recommended correction | Back button with real dispatched job; label simulated data as mock |
| Independent access-control evidence | Not applicable (no authorization boundary crossed) |

### S-08 — Screenshot evidence unavailable for visual security confirmation (SCREENSHOT UNAVAILABLE)
| Field | Value |
|---|---|
| Finding ID | S-08 |
| Screen / workflow | Both screenshots B-01 / B-02 |
| Screenshot / evidence | `screenshots/desktop-preview.png`, `screenshots/mobile-preview.png` |
| Git SHA | Baseline `3cc9be4`; HEAD `de177d3` |
| Classification | SCREENSHOT UNAVAILABLE |
| Severity | Info |
| Confidence | LOW |
| Expected behavior | Pixel-level confirmation that no sensitive subscriber info is exposed to unauthorized roles, no payment details in inappropriate contexts, no secrets displayed |
| Observed behavior | Pixels cannot be inspected (`read_image` unsupported; Textract credentials expired). Source inference says authorization gates are missing (S-01/S-02) but pixels cannot confirm what is actually rendered |
| Reproduction | Obtain image-capable model or refreshed AWS Textract credentials; OCR both PNGs |
| Recommended correction | Re-render screenshots and OCR before treating any screenshot-dependent security item as confirmed |

---

## 4. BEFORE / AFTER comparison — not possible

No before/after screenshot pair exists (only baseline screenshots at SHA `3cc9be4`; pixels unverifiable). No REGRESSION classification can be assigned to any security finding. All security defects are PRE-EXISTING DEFECT (source-verified at baseline and HEAD), UNVERIFIED (runtime access-control not executed), or SCREENSHOT UNAVAILABLE (pixel evidence missing).

---

## 5. Findings summary (visual security)

| Classification | Count | IDs |
|---|---|---|
| PRE-EXISTING DEFECT | 7 | S-01, S-02, S-03, S-04, S-05, S-06, S-07 |
| SCREENSHOT UNAVAILABLE | 1 | S-08 |
| UNVERIFIED (runtime) | — | S-01, S-02, S-03, S-05, S-06 (access-control tests not executed) |
| Critical | 1 | S-01 (no login/auth entry point) |
| High | 3 | S-02, S-03 (+ S-01 counted as Critical) |
| Medium | 2 | S-04, S-05 |
| Low | 2 | S-06, S-07 |
| Info | 1 | S-08 |

---

## 6. Authorization disclaimer (per task constraints)

Every authorization finding in this report is `UNVERIFIED` unless backed by independent access-control test evidence. No access-control tests were executed in-session (runtime requires Docker + PostgreSQL 16 + Citus 12.1 + FreeRADIUS 3.2). `backend/tests/Feature/TenantRbacPolicyTest.php` exists but was not run. Source-code absence of Gate policies (S-02) is source-verified HIGH confidence; runtime enforcement is UNVERIFIED.

---

## 7. Recommendations

1. Obtain an image-capable model or refreshed AWS Textract credentials; OCR both PNGs to confirm/refute source-inferred security claims (especially S-01, S-02, S-05).
2. Capture "after" screenshots at HEAD `de177d3` to enable before/after comparison for Stage 5.
3. Fix Critical S-01 (no login/auth entry point) before exposing any subscriber/billing UI.
4. Add Gate policies to `SubscriberResource` (S-02); enforce authentication on mobile self-care API (S-03); migrate Android SharedPreferences to encrypted storage (S-04); implement real payment flow (S-05); show tenant column by default (S-06); label NOC mock data (S-07).
5. Execute access-control tests (`TenantRbacPolicyTest.php`) in a target environment before Stage 5 acceptance.
6. All findings are read-only; no source was modified. Return to the engineering owner and Stage 5 final acceptance reviewer.
