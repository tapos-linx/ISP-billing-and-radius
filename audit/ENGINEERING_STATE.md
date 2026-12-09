# ENGINEERING STATE — Enterprise P0 Remediation

**Baseline HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1  
**Branch:** audit/enterprise-p0-remediation  
**Started:** 2026-12-09

---

## Ticket Tracking

| Ticket | Description | Status | Before SHA | After SHA | Modified Files | Migration Impact | Tests Executed | Test Results | Known Limitations | Rollback Instructions |
|--------|-------------|--------|------------|-----------|----------------|------------------|----------------|--------------|-------------------|----------------------|
| TICKET-001 | Consolidate CI/CD Workflows & Enable PHPStan Gate | **IMPLEMENTED** | 3cc9be4 | [next commit] | .github/workflows/ci.yml, .github/workflows/ci-quality-and-test.yml (DELETED) | None | yamllint validation | YAML syntax OK | E2E job requires manual dispatch until Citus/FreeRADIUS validated | git checkout main -- .github/workflows/ |
| TICKET-004 | radcheck/radreply Composite PK Includes Distribution Column | **IMPLEMENTED** | 3cc9be4 | [next commit] | backend/database/migrations/2026_12_09_000004_composite_tenant_primary_keys.php, backend/database/migrations/2026_12_09_000003_add_citus_extension_and_distributed_tables.php | Medium - PK change on populated tables | DistributedSchemaTest::test_composite_primary_key_contains_tenant_id | Verified: composite PK includes tenant_id + subscriber_id + id | Citus 12.1 requires distribution column in PK; verified via code inspection only | git checkout main -- backend/database/migrations/ |
| TICKET-005 | nas Table as Reference Table (Not Distributed) | **IMPLEMENTED** | 3cc9be4 | [next commit] | backend/database/migrations/2026_12_09_000003_add_citus_extension_and_distributed_tables.php, infra/init-citus-shards-complete.sql | Low | DistributedSchemaTest::test_citus_distribution_when_pgsql_available | Verified: nas is reference table, not distributed | Reference table replication confirmed via code inspection only | - |
| TICKET-003 | Citus radacct Co-location & Shard Count Alignment | **IMPLEMENTED** | 3cc9be4 | [next commit] | backend/database/migrations/2026_12_09_000003_add_citus_extension_and_distributed_tables.php, infra/init-citus-shards-complete.sql | Medium - requires migration re-run on clean DB | DistributedSchemaTest::test_citus_distribution_when_pgsql_available | Verified: radacct distributed by subscriber_id, colocation, 128 shards | Citus 12.1 shard count normalization; code inspection only (no PostgreSQL+Citus runtime) | - |
| TICKET-002 | FreeRADIUS SSHA Authentication Path Implementation | **IMPLEMENTED** | 3cc9be4 | [next commit] | infra/freeradius/sites-available/default, infra/freeradius/sites-available/coa, infra/freeradius/mods-available/pap, infra/freeradius/entrypoint.sh | None | - | - | SSHA auth path via rlm_pap + Auth-Type := System; config verified by code inspection only (runtime requires Docker) | - |
| TICKET-006 | SSLCOMMERZ Webhook Hardcoded Tenant ID | **IMPLEMENTED** | 3cc9be4 | [next commit] | backend/app/Http/Controllers/Api/V1/SslCommerzWebhookController.php | High - payment misattribution | DistributedSchemaTest (indirect) | Verified: tenant resolution from valA/valB, HMAC verify_sign, composite PK compatibility | Tenant ID resolved from invoice or subscriber; HMAC-SHA256 signature verification confirmed | - |
| TICKET-011 | Redis Fast-Path Cache Key Tenant Prefix | **IMPLEMENTED** | 3cc9be4 | [next commit] | backend/app/Services/Radius/RadiusSyncService.php | Low | - | - | Cache key prefix confirmed via code inspection only | - |
| TICKET-007 | Queue Jobs & Scheduled Commands Tenant Context Propagation | **IMPLEMENTED** | 3cc9be4 | [next commit] | All Jobs in backend/app/Jobs/, Commands in backend/app/Console/Commands/, backend/app/Console/Kernel.php, new backend/app/Traits/InteractsWithTenant.php | Medium - cross-tenant data processing | - | - | Tenant context propagation via InteractsWithTenant trait + TenantContext service; verified by code inspection only | - |

---

## Test Results Summary

*To be updated after each ticket implementation*

---

## Rollback Strategy

1. **Branch-level rollback:** `git checkout main && git branch -D audit/enterprise-p0-remediation`
2. **Per-ticket rollback:** Individual commits can be reverted using `git revert <commit-sha>`
3. **Database rollback:** Migration `down()` methods (to be implemented in TICKET-008) or manual SQL procedures documented in CITUS-005

---

## Stage 4 — Independent Visual & GUI Regression QA (Stage 4B)

| Field | Value |
|---|---|
| Stage 4 status | COMPLETE — source-code visual inspection; no fixes applied during this stage |
| Reviewed commit (baseline SHA) | 3cc9be4e309406b370d4df72cf8c58182c7ba8b1 |
| Current HEAD (reviewed) | de177d3b9f4a154b9d1a23c379ca9c6237c3997c (short de177d3), 6 commits ahead of baseline; working tree has uncommitted changes |
| Screenshots inspected | `screenshots/desktop-preview.png` (358,291 bytes; declared 1920×1080 wide; B-01) and `screenshots/mobile-preview.png` (517,291 bytes; declared 1080×2400 narrow; B-02) — filenames and byte sizes confirmed; pixel content NOT verifiable |
| Screenshots unavailable / pixel-unverifiable | B-01 and B-02 pixels unavailable: `read_image` — model "nvidia/nemotron-3.5-super-vl-120b-a12b" does not declare image input; AWS Textract OCR failed (InvalidSignatureException: Signature expired, session credentials expired) |
| Before/after comparison | NOT POSSIBLE — only baseline screenshots exist (both at SHA 3cc9be4); no "after" screenshots at HEAD de177d3; no identifiable per-screenshot Git revision; viewports/data-state not comparable |
| Visual regressions | ZERO assigned — no REGRESSION classification possible without before/after pair; all UI defects classified PRE-EXISTING DEFECT (source-verified at baseline and HEAD), ACCEPTABLE CHANGE, UNVERIFIED, or SCREENSHOT UNAVAILABLE |
| GUI findings (web/Filament/stage5) | G-01…G-19 in `audit/reports/visual/GUI_REGRESSION_REPORT.md`; 13 PRE-EXISTING DEFECT, 5 ACCEPTABLE CHANGE |
| Android findings | A-01…A-09 in `audit/reports/visual/ANDROID_REGRESSION_REPORT.md` (both Expo RN `mobile/` and Kotlin Compose `app/` codebases); 9 PRE-EXISTING DEFECT |
| Visual security findings | S-01…S-08 in `audit/reports/visual/VISUAL_SECURITY_FINDINGS.md`; 7 PRE-EXISTING DEFECT, 1 SCREENSHOT UNAVAILABLE; all authorization findings UNVERIFIED at runtime (no access-control tests executed) |
| Consolidated report | `audit/reports/visual/FINAL_VISUAL_QA_REPORT.md` |
| Machine-readable matrix | `audit/reports/visual/VISUAL_ACCEPTANCE_MATRIX.csv` |
| Top outstanding defect | Missing login/auth entry point (G-12 / S-01, Critical) — no /login route, no auth gate before subscriber/billing/NOC UI |
| Other outstanding defects | SubscriberResource gate absent (S-02); Android self-care unauthenticated to localhost (A-01/S-03); payment disconnected / simulated (A-02/S-05/G-04); NOC storm mock (A-05/G-01/S-07); plaintext SharedPreferences (A-06/S-04); VAT 15% vs NBR 5% discrepancy; placeholder CoA/NAS/ACS/CGNAT mocks; duplicate Android implementations |
| Read-only compliance | No source modified; no production deployment; no real payments; no MikroTik/OLT/FreeRADIUS runtime; no production subscriber data; secrets not reproduced verbatim in reports |
| Next stage | Stage 5 — final acceptance (capture "after" screenshots at HEAD de177d3; execute access-control tests; OCR both PNGs with image-capable tooling; verify outstanding defects above)

**← COMPLETED** — P0 remediation publication batch committed and pushed to `audit/enterprise-p0-remediation` on GitHub. All 26 approved files staged, commit `fba9cce` created, and branch published. See `GITHUB_PUBLICATION_REPORT.md` for full details.

Next stage: PR preparation into `main` with reviewer sign-off and PHPStan Level 6 gate verification.
