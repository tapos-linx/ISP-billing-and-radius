# ODD Task: Fix exact step-9 failures in both CI workflows

## Objective
Fix the root causes of step-9 failures in two GitHub Actions workflows so both reproduce green locally (exit 0): `ci.yml` step 9 "Run Citus Migrations (000003, 000004)" and `ci-quality-and-test.yml` step 9 "Execute PHPUnit Test Suite" (759/759 OK, 0 errors, 0 failures, 0 risky). Commit on `feat/enterprise-gui-completion`; do NOT push.

## Specs
S1: `.github/workflows/ci.yml` step 9 `Run Citus Migrations (000003, 000004)` must exit 0 against a disposable `citusdata/citus:12.1` container using CI's exact command and DB credentials.
S2: `.github/workflows/ci.yml` must have no bare `${{ secrets.* }}` without fallback in/around step 9 (steps 8 and 9 `DB_PASSWORD`/`PGPASSWORD`) that can fail when the secret is unset.
S3: `.github/workflows/ci-quality-and-test.yml` `lint-and-test` steps 1-9 must reproduce faithfully with a clean `.env` (real `backend/.env` left untouched) and exit 0: 759/759 OK, 0 errors, 0 failures, 0 risky.
S4: PHPStan Level 8 = 0 errors; Laravel Pint `--test` = PASS.
S5: All temporary Docker containers and temp `.env` copies removed before commit.
S6: Commit cleanly on `feat/enterprise-gui-completion`; STOP before `git push`; print `git show --stat HEAD` and exact root cause of both step-9 failures.

## Routes / evidence
- ci.yml step 9 root cause: bare `${{ secrets.DB_PASSWORD }}` (no `|| 'ci_test_password' fallback)` in steps 8 and 9; when the secret is unset, auth to Citus fails. Service containers already have the fallback (commit 835c55ae) but steps 8/9 do not.
- ci-quality-and-test step 9 root cause (fresh DB, no polluted local `backend/.env`):
  - Error: `UniqueConstraintViolationException` on `tariffs_pkey` key `(tariff_id)=(1)`. Seed migration `2026_11_30_070024_align_test_schema_and_seed_tariffs` inserts explicit `tariff_id=1,101` without advancing `tariffs_tariff_id_seq`, so on a fresh Citus DB the sequence is still at 1 and the first auto-increment `Tariff::firstOrCreate()->create()` collides. Locally the polluted `isp_test_citus` (55432) has an advanced sequence, masking it.
  - Failure: `AccountingGuiTest::test_ledger_entries_are_tenant_scoped` `assertNotEquals($tenant1Entries->count(), $tenant2Entries->count())` → "Failed asserting that 5 is not equal to 5". Both tenants undergo identical operations so counts are deterministically equal; the assertion is fragile/incorrect (the real per-entry tenant checks follow via `assertSame`).

## Tasks
- T1 (inline): Fix ci.yml bare-secret fallbacks in steps 8 and 9.
- T2 (inline): Fix seed migration to advance `tariffs_tariff_id_seq` after fixed-ID inserts.
- T3 (inline): Fix fragile `assertNotEquals(count, count)` assertion in AccountingGuiTest.
- T4: Verify ci.yml step 9 commands exit 0 on disposable citus:12.1.
- T5: Verify ci-quality-and-test steps 1-9 reproduce exit 0 (759/759 OK).
- T6: Run PHPStan Level 8 (0 errors) and Pint `--test` (PASS).
- T7: Remove all temporary Docker containers and temp `.env` copies.
- T8: Commit on `feat/enterprise-gui-completion`, no push; print `git show --stat HEAD` + root causes.

## Risk
Risk: item 1 (data/irreversible effects) — migrations write to a disposable Citus container only, never live `citus_master` or `/opt/isp-billing`. No `.env` overwrite; temp `.env` moved aside and restored. Risk: item 6 (no test would catch regression) — mitigated by full PHPUnit suite re-run. Item 3 (public contracts) not touched.

## Log
L1: User request to fix exact step-9 failures in both CI workflows (ci.yml Run #119, ci-quality-and-test.yml Run #73).
Reproduced ci-quality-and-test step 9 on fresh disposable citus:12.1 (port 5441): exit 2, 1 error (tariffs duplicate key tariff_id=1), 1 failure (ledger assertNotEquals 5==5).
Reproduced ci.yml step 9 migrations 000003/000004 on disposable citus:12.1 (port 5439): exit 0 with valid DB_PASSWORD; confirmed bare `${{ secrets.DB_PASSWORD }}` lacks fallback.
