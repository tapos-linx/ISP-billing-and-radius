# FINAL VISUAL QA REPORT — Stage 4B (Independent Visual & GUI Regression QA)

**ISP Billing & RADIUS — Carrier BSS/OSS**
**Stage:** 4 — Independent Visual and GUI Regression QA (Stage 4B)
**Repository:** `Z:\dev\repos\ISP-billing-and-radius`
**Branch:** `audit/enterprise-p0-remediation`
**Current HEAD:** `de177d3b9f4a154b9d1a23c379ca9c6237c3997c` (short `de177d3`)
**Stage-4 baseline SHA:** `3cc9be4e309406b370d4df72cf8c58182c7ba8b1` (6 commits behind HEAD; working tree has uncommitted changes)
**Audit date:** 2026-12-09 Asia/Dhaka
**Mode:** READ-ONLY visual inspection. No source-code changes, no production deployment, no real payments, no MikroTik/OLT access, no production subscriber data, no secrets exposed.
**Intended recipients:** Stage 4 acceptance reviewer; engineering owner. No fixes are applied during this stage.

---

## 1. Purpose and scope

This is the consolidated Stage 4B visual QA report for the ISP Billing & RADIUS platform. It reviews visual and GUI evidence across:

- **Web / Filament GUI:** login/auth, dashboard/navigation, subscriber management, package & bandwidth management, invoices & payments, RADIUS/session management, NAS/BNG, OLT/GenieACS, CGNAT inspector, tenant management, 2FA, health endpoint, error/loading/empty states, tenant-specific views, user permissions/access restrictions.
- **Android:** login/session states, subscriber info, package & payment workflows, payment success/failure states, API connection failures, offline & retry behavior, navigation & screen consistency (both Android codebases).
- **Visual security:** sensitive subscriber info exposed to unauthorized roles, payment details in inappropriate contexts, secrets/internal config displayed, tenant data in wrong context, admin actions to unauthorized roles.

Per the task constraints, every authorization finding is marked `UNVERIFIED` unless backed by independent access-control test evidence; screenshots alone cannot prove backend authorization.

---

## 2. Evidence inventory and critical limitation

| Item | Detail |
|---|---|
| Screenshots in repository | `screenshots/desktop-preview.png` (358,291 bytes; declared 1920×1080 wide; label "ISP Telecom BSS/OSS Architect Console") and `screenshots/mobile-preview.png` (517,291 bytes; declared 1080×2400 narrow; label "ISP Billing Customer Self-Care & Real-Time Usage"). |
| Screen recordings / other screenshots | None found. |
| Baseline screenshots declared | B-01 = `screenshots/desktop-preview.png`; B-02 = `screenshots/mobile-preview.png` (manifest `manifest.json#L117-131`). |
| UI screen inventory | 18 web screens T1-01…T1-18 (`audit/GUI_VISUAL_INSPECTION.csv`) plus mobile rows T1-13m…T1-18m. Baseline layout/nav/function inferred from source: `audit/SCREENSHOT_BASELINE_INDEX.md` (VB-01…VB-04). Stage 1 audit: `audit/VISUAL_REPOSITORY_AUDIT.md` (V-01…V-08). Defect register: `audit/VISUAL_DEFECT_REGISTER.md` (D-01…D-20). Test scenarios: `audit/reports/visual/STAGE_4_TEST_SCENARIOS.csv` (V-01…V-18). |
| Pixel inspection | **Not possible.** `read_image` returned: `model "nvidia/nemotron-3.5-super-vl-120b-a12b" does not declare image input; switch to an image-capable model to read images`. AWS Textract OCR failed: `InvalidSignatureException: Signature expired` (session AWS credentials expired). Both failures are documented in `audit/VISUAL_REPOSITORY_AUDIT.md §0` and `audit/SCREENSHOT_BASELINE_INDEX.md`. |
| Before/after comparison | **Not possible.** Only baseline screenshots exist (both at baseline SHA `3cc9be4`); no "after" screenshots at HEAD `de177d3`; no identifiable per-screenshot Git revision; viewports cannot be confirmed comparable; data/state not comparable. No REGRESSION classification can be assigned to any visual finding. |
| Runtime verification | **Not possible in-session** — requires Docker + PostgreSQL 16 + Citus 12.1 + FreeRADIUS 3.2 environment. Access-control tests not executed (`backend/tests/Feature/TenantRbacPolicyTest.php` exists but was not run). |
| Evidence basis for all findings | Source-code UI-intent inference (verified rendering code), not verified pixels. Findings are labeled `PRE-EXISTING DEFECT` (source-verified at baseline and HEAD), `ACCEPTABLE CHANGE`, `UNVERIFIED`, or `SCREENSHOT UNAVAILABLE`. No source was modified. |

### Classification definitions (applied throughout)

| Classification | Meaning |
|---|---|
| REGRESSION | Defect introduced between baseline `3cc9be4` and HEAD `de177d3`, confirmed by a comparable before/after screenshot pair. **(None assigned — comparison not possible.)** |
| PRE-EXISTING DEFECT | Defect present in source at baseline and still present at HEAD; not introduced by Stage 3/4. |
| ACCEPTABLE CHANGE | Intentional Stage 3/4 change rendering correctly per source; no visual defect. |
| IMPROVEMENT | Visible improvement over baseline supported by source/diff. **(None assigned.)** |
| UNVERIFIED | Cannot be confirmed/refuted from available evidence (requires pixel inspection, runtime, or access-control test evidence). |
| SCREENSHOT UNAVAILABLE | Finding depends on screenshot pixels that cannot be inspected in this session. |

---

## 3. Sibling reports (companion deliverables)

| Report | Path | Contents |
|---|---|---|
| GUI Regression Report (Web / Filament) | `audit/reports/visual/GUI_REGRESSION_REPORT.md` | Findings G-01…G-19 mapping to T1-01…T1-18; before/after not possible; severity/confidence summary. |
| Android Regression Report | `audit/reports/visual/ANDROID_REGRESSION_REPORT.md` | Findings A-01…A-09 covering both Android codebases (Expo RN `mobile/`, Kotlin Compose `app/`); duplicate-codebase defect A-04. |
| Visual Security Findings | `audit/reports/visual/VISUAL_SECURITY_FINDINGS.md` | Findings S-01…S-08 (authorization, sensitive data, secrets, tenant context); authorization disclaimer. |
| Visual Acceptance Matrix | `audit/reports/visual/VISUAL_ACCEPTANCE_MATRIX.csv` | Machine-readable matrix: screen/area, Stage-3 impact, test action, expected result, evidence ref, SHA, classification, severity, confidence, screenshot status, reproduction, correction. |

---

## 4. Consolidated findings summary

### 4.1 By classification

| Classification | GUI (G) | Android (A) | Security (S) | Total |
|---|---|---|---|---|
| PRE-EXISTING DEFECT | 13 (G-01…G-09, G-12…G-17) | 9 (A-01…A-09) | 7 (S-01…S-07) | 29 |
| ACCEPTABLE CHANGE | 5 (G-10, G-11, G-18, G-19 + 1) | 0 | 0 | 5 |
| UNVERIFIED (runtime) | subsumed | subsumed | S-01, S-02, S-03, S-05, S-06 | 5 |
| SCREENSHOT UNAVAILABLE | noted per B-01/B-02 finding | noted per B-02 finding | S-08 | 1 standalone |
| REGRESSION | 0 | 0 | 0 | 0 |
| IMPROVEMENT | 0 | 0 | 0 | 0 |

### 4.2 By severity (all reports combined)

| Severity | Count | IDs |
|---|---|---|
| Critical | 2 | G-12 / S-01 (no login/auth entry point — web), plus Android A-01 unauthenticated self-care to localhost |
| High | 14 | G-01, G-04, G-05, G-12, G-13, G-14; A-01, A-02, A-05, A-09; S-02, S-03 (plus S-01 Critical) |
| Medium | 13 | G-02, G-03, G-06, G-07, G-08, G-09; A-03, A-04, A-06, A-07; S-04, S-05, S-06 |
| Low | 8 | G-10, G-11, G-15, G-16, G-17; A-08; S-06, S-07 |
| Info | 3 | G-18, G-19; S-08 |

> **Note:** IDs overlap across reports (e.g., G-12 ≡ S-01 ≡ missing login). Counts are per-report for clarity.

### 4.3 Most significant findings (top priority for Stage 5)

1. **Critical — No login/auth entry point exists anywhere** (G-12 / S-01). `index.html` shows only a logout icon; no `/login` route, no username/password form, 2FA challenge unreachable. Any role can reach subscriber/billing/NOC/tenant UI without authentication. **Must be fixed before Stage 5 acceptance.**
2. **High — SubscriberResource has no authorization gate** (G-02/S-02). Unlike `InvoiceResource`, `SubscriberResource` declares no `canViewAny`/`canCreate`/`canEdit`/`canDelete` Gate; subscriber CRUD reachable without role checks. Runtime enforcement UNVERIFIED (tests not executed).
3. **High — Android self-care unauthenticated to localhost** (A-01 / S-03). Bearer token supported but never set; base URL `http://localhost:8000`; all self-care API calls unauthenticated.
4. **High — Payment disconnected / simulated success** (G-04 / A-02 / S-05). `handleMfsPay`/`payWith` build a pay URL then `Linking.openURL` / simulated alert; no real HTTP payment call; `/api/v1/billing/pay/{gateway}` route does not exist.
5. **High — NOC "500k Storm" is a frontend-only mock** (G-01 / S-07). Hardcoded stat cards; button pushes mock log lines; no backend load generated.
6. **Medium — Plaintext SharedPreferences in Android B** (A-06 / S-04). Base URL + cloud flag stored plaintext (`MODE_PRIVATE`, no Keystore).

---

## 5. BEFORE / AFTER comparison — not possible (formal statement)

A BEFORE/AFTER visual regression comparison requires all of: (a) the same screen, (b) comparable viewports, (c) identifiable Git revisions for each screenshot, and (d) comparable data/state. None is satisfiable:

- Only baseline screenshots B-01 and B-02 exist; no "after" screenshots at HEAD `de177d3`.
- Both screenshots are tied to baseline SHA `3cc9be4`; no per-screenshot Git revision is identifiable.
- Pixels of both screenshots are unverifiable (`read_image` unsupported; Textract credentials expired).
- Viewport comparability cannot be confirmed (declared resolutions only: 1920×1080 and 1080×2400).

**Result:** Zero findings are classified REGRESSION. All UI defects are PRE-EXISTING DEFECT (source-verified at baseline and HEAD), ACCEPTABLE CHANGE, UNVERIFIED, or SCREENSHOT UNAVAILABLE.

---

## 6. Stage 3 change impact (visual/regression lens)

Stage 3 changes under review (baseline `3cc9be4` → HEAD `de177d3`):

| Stage 3 change | Visual impact | Classification |
|---|---|---|
| Composite tenant-scoped PKs `[tenant_id, X, id]` (radcheck, radreply, invoices) | Subscriber/invoice tables now tenant-scoped; tenant column hidden by default on invoices (T1-17/G-17) | PRE-EXISTING DEFECT (column hidden by default); ACCEPTABLE CHANGE (composite-PK contract present, T1-17/G-19) |
| Citus distribution; `nas` as reference table (replicated across 128 shards) | NAS table reference-table status confirmed by code only (T1-06/G-06); runtime not verifiable | PRE-EXISTING DEFECT (placeholder "Test CoA"/"VSA Sync" hover buttons) |
| FreeRADIUS SSHA auth path | CoA/PoD SSHA config verified by code inspection only; runtime requires Docker (T1-05/G-05) | PRE-EXISTING DEFECT (mobile CoA is local mock) |
| CI consolidation | NOC storm sim still counts `radcheck` rows; no visual change | PRE-EXISTING DEFECT (G-01) |
| SslCommerz webhook tenant fix (TICKET-006) | Tenant resolution fixed in webhook controller; payment UI still disconnected/simulated (T1-04/G-04) | ACCEPTABLE CHANGE (webhook fix); PRE-EXISTING DEFECT (UI payment flow) |

No Stage 3 change introduced a new visual defect visible in source; all UI defects pre-date Stage 3/4 (pre-existing), but none can be pixel-confirmed.

---

## 7. Unverified findings register

The following findings could not be confirmed or refuted from available evidence and remain `UNVERIFIED` pending image-capable inspection, runtime, or access-control testing:

| ID | Finding | Why unverified | Required to confirm |
|---|---|---|---|
| S-01 | No login/auth entry point (runtime enforcement) | Screen absence source-verified; runtime auth not tested | Image-capable OCR of B-01 + runtime access-control test |
| S-02 | SubscriberResource gate absent | Source-verified HIGH; runtime 403 not tested | `backend/tests/Feature/TenantRbacPolicyTest.php` execution |
| S-03 | Android self-care unauthenticated | Source-verified MEDIUM; runtime 401/403 not tested | Call mobile API without Bearer token |
| S-05 | Payment details in inappropriate contexts | Source-verified MEDIUM; runtime payment flow not tested | Network capture of bKash/Nagad 1-Click |
| S-06 | Tenant column hidden by default | Source-verified MEDIUM; runtime role-based view not tested | Role-based invoice-list view test |
| G-05/G-06/G-07 | CoA/NAS/ACS real backend calls | Source-verified; runtime requires Docker+Citus+FreeRADIUS | Runtime CoA/NAS/ACS test against mock NAS |
| G-19 | Subscribers API atomic create | Source-verified HIGH; runtime Citus not available | Runtime subscriber create against PostgreSQL 16 + Citus 12.1 |
| All pixel-dependent findings | Any claim about rendered pixels | `read_image` unsupported; Textract creds expired | Image-capable model or refreshed Textract credentials; OCR both PNGs |

---

## 8. Outstanding defects carried to Stage 5

| ID | Screen / area | Severity | Classification | Recommended correction |
|---|---|---|---|---|
| G-12 / S-01 | Login/auth entry point (missing) | Critical | PRE-EXISTING | Implement real login/auth + session management before exposing subscriber/billing/NOC UI |
| S-02 / G-02 | SubscriberResource authorization gate | High | PRE-EXISTING | Add Gate policies/Policy class matching InvoiceResource |
| A-01 / S-03 | Android self-care auth | High | PRE-EXISTING | Populate auth token; switch base URL to production; enforce 401/403 |
| G-04 / A-02 / S-05 | Payment disconnected / simulated | High | PRE-EXISTING | Implement real gateway call to `/self-care/pay/{gateway}`; remove simulated alert |
| G-01 / S-07 | NOC storm mock | High | PRE-EXISTING | Back button with real job; label mock data |
| G-05 / A-05 | CoA mobile is local mock | High | PRE-EXISTING | Connect mobile CoA to real CoA API |
| A-04 / G-02 | Duplicate Android implementations | Medium | PRE-EXISTING | Consolidate into one product or separate repos |
| A-06 / S-04 | Plaintext SharedPreferences | Medium | PRE-EXISTING | Migrate to EncryptedSharedPreferences / Keystore |
| G-03 | VAT rate 15% vs NBR 5% | Medium | PRE-EXISTING | Align to single source of truth (PRD NBR 5%) |
| G-06/G-07/G-08/G-09 | Placeholder/mock NOC/NAS/ACS/CGNAT | Medium | PRE-EXISTING | Bind to real backends or label as not implemented |
| S-08 | Screenshot pixel evidence | Info | SCREENSHOT UNAVAILABLE | OCR both PNGs with image-capable model / refreshed Textract |

---

## 9. Recommendations (read-only; no fixes applied in Stage 4)

1. **Obtain image-capable inspection** — get `read_image` working or refresh AWS Textract credentials; OCR `screenshots/desktop-preview.png` and `screenshots/mobile-preview.png` to confirm/refute source-inferred UI claims (especially G-01, G-04, G-07, G-09, S-01, S-02).
2. **Capture "after" screenshots at HEAD `de177d3`** (same viewports as B-01/B-02) to enable true before/after regression comparison for Stage 5 final acceptance.
3. **Fix Critical G-12/S-01** (missing login/auth entry point) before any subscriber or billing UI is exposed.
4. **Add authorization gates** to `SubscriberResource` (S-02); enforce authentication on mobile self-care API (S-03); migrate Android `SharedPreferences` to encrypted storage (S-04).
5. **Implement real payment flow** (G-04/A-02/S-05) to `/self-care/pay/{gateway}`; remove simulated success alerts.
6. **Bind CoA/NAS/ACS buttons** to real backend actions (G-05/G-06/G-07); back CGNAT lookup with real ClickHouse query (G-09); align VAT rate (G-03).
7. **Execute access-control tests** (`backend/tests/Feature/TenantRbacPolicyTest.php`) in a target environment (Docker + PostgreSQL 16 + Citus 12.1 + FreeRADIUS 3.2) before Stage 5 acceptance.
8. **No source was modified** in this stage. All findings are read-only documentation for the Stage 4 acceptance reviewer and engineering owner. Next stage = Stage 5 final acceptance.

---

## 10. File manifest (this stage's deliverables)

| File | Path | Role |
|---|---|---|
| Final Visual QA Report (this file) | `audit/reports/visual/FINAL_VISUAL_QA_REPORT.md` | Consolidated primary report |
| GUI Regression Report | `audit/reports/visual/GUI_REGRESSION_REPORT.md` | Web/Filament/stage5 findings G-01…G-19 |
| Android Regression Report | `audit/reports/visual/ANDROID_REGRESSION_REPORT.md` | Android findings A-01…A-09 (both codebases) |
| Visual Security Findings | `audit/reports/visual/VISUAL_SECURITY_FINDINGS.md` | Authorization/security findings S-01…S-08 |
| Visual Acceptance Matrix | `audit/reports/visual/VISUAL_ACCEPTANCE_MATRIX.csv` | Machine-readable acceptance matrix |
| Source evidence (pre-existing, not created this stage) | `audit/GUI_VISUAL_INSPECTION.csv`, `audit/ANDROID_VISUAL_AUDIT.md`, `audit/VISUAL_DEFECT_REGISTER.md`, `audit/SCREENSHOT_BASELINE_INDEX.md`, `audit/VISUAL_REPOSITORY_AUDIT.md`, `audit/reports/visual/STAGE_4_TEST_SCENARIOS.csv` | Underlying evidence referenced by this report |

**Stage 4 status:** Source-code visual inspection complete; pixel-level regression impossible; no REGRESSION findings assigned; Critical missing-login defect carried to Stage 5. **Next stage = Stage 5 final acceptance.**
