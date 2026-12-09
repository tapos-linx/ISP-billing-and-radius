# STAGE 2 — CI/CD ROOT-CAUSE REPORT

**HEAD SHA:** 3cc9be4e309406b370d4df72cf8c58182c7ba8b1
**Workflows Analyzed:** `.github/workflows/ci.yml`, `.github/workflows/ci-quality-and-test.yml`

---

## Executive Summary

**CI/CD is fundamentally broken.** Two overlapping workflows run on identical triggers, PHPStan failures are explicitly suppressed, artifact upload steps are detached from jobs (YAML structure error), E2E infrastructure uses non-authoritative docker-compose, and no workflow validates the production Citus+FreeRADIUS stack.

---

## Root Cause Analysis

### RC-001: Dual Workflow Conflict (P0)

**Symptoms:** Both workflows trigger on `push` to `main`, `master`, `release/**` and `pull_request` to `main`, `master`.

**Evidence:**
```yaml
# ci.yml:3-8
on:
  push:
    branches: [main, master, 'release/**']
  pull_request:
    branches: [main, master]
  workflow_dispatch:

# ci-quality-and-test.yml:3-8 — IDENTICAL
on:
  push:
    branches: [main, master, 'release/**']
  pull_request:
    branches: [main, master]
  workflow_dispatch:
```

**Concurrency:** Both use `concurrency: group: ${{ github.workflow }}-${{ github.ref }}` — different group names, so **both run simultaneously**.

**Resource Contention:** Each workflow spins up:
- `ci.yml`: PostgreSQL (5432), Redis (6379), ClickHouse (8123)
- `ci-quality-and-test.yml`: PostgreSQL (5432), Redis (6379), ClickHouse (8123)

**Result:** Port conflicts, OOM kills, flaky tests, 2x CI minutes consumed.

**Fix:** Consolidate into **single workflow** with sequential jobs. Keep `ci-quality-and-test.yml` jobs as stages in `ci.yml`.

---

### RC-002: PHPStan Failure Suppression (P0)

**Location:** `ci.yml:74`
```yaml
- name: PHPStan Static Analysis (Level 6)
  working-directory: backend
  run: vendor/bin/phpstan analyse --configuration=phpstan.neon --memory-limit=1G --error-format=json > phpstan-report.json || true
```

**Root Cause:** `|| true` forces exit code 0 regardless of PHPStan errors.

**Impact:** 
- Type errors, undefined properties, unsafe casts **never fail the build**
- `phpstan-report.json` generated but never checked for errors
- `ci-quality-and-test.yml:42` runs PHPStan **without** `|| true` but this workflow is redundant (RC-001)

**Fix:** Remove `|| true`. Add step to parse `phpstan-report.json` and fail if errors exist:
```yaml
- name: Check PHPStan Results
  run: |
    if [ -f backend/phpstan-report.json ]; then
      ERROR_COUNT=$(jq '[.totals.errors // 0] | add' backend/phpstan-report.json)
      if [ "$ERROR_COUNT" -gt 0 ]; then
        echo "PHPStan found $ERROR_COUNT errors"
        cat backend/phpstan-report.json
        exit 1
      fi
    fi
```

---

### RC-003: Artifact Upload Steps Detached from Jobs (P0)

**Location:** `ci.yml:179-193`
```yaml
- name: Upload PHPUnit Test Evidence
  uses: actions/upload-artifact@v4
  if: always()
  with:
    name: phpunit-test-evidence
    path: backend/coverage.xml
    retention-days: 30

- name: Upload PHPStan Analysis Evidence
  uses: actions/upload-artifact@v4
  if: always()
  with:
    name: phpstan-evidence
    path: backend/phpstan-report.json
    retention-days: 30
```

**Root Cause:** These steps are at **top-level YAML**, sibling to `jobs:`, not nested under any job. GitHub Actions ignores them.

**Evidence:** YAML structure:
```yaml
jobs:
  secret-scan: ...
  lint-and-static-analysis: ...
  a2ui-copilot-test: ...
  unit-and-feature-tests: ...  # artifacts should be here
  container-vulnerability-scan: ...
  e2e-integration-test: ...

# THESE ARE ORPHANS:
- name: Upload PHPUnit Test Evidence  # <-- no parent job
- name: Upload PHPStan Analysis Evidence
```

**Impact:** Zero artifacts uploaded. Test evidence, coverage reports, PHPStan results **lost on every run**.

**Fix:** Move inside `unit-and-feature-tests` job (after PHPUnit run) and `lint-and-static-analysis` job (after PHPStan run).

---

### RC-004: E2E Test Uses Non-Authoritative Stack (P1)

**Location:** `ci.yml:217-290` (`e2e-integration-test` job)

**Evidence:**
```yaml
- name: Spin Up Docker Compose Infrastructure
  run: |
    docker compose -f infra/docker-compose.yml up -d
    docker compose -f infra/monitoring/docker-compose.monitoring.yml up -d prometheus grafana loki promtail
```

**Problems:**
1. Uses `infra/docker-compose.yml` (Citus stack) but **CI validates `stage1/docker-compose.yml` at `ci.yml:60-62`**
2. `infra/docker-compose.yml` has **no healthcheck for Laravel app** — `ci.yml:248` checks `http://127.0.0.1:8000/api/v1/health` but Laravel port in `infra/docker-compose.yml:192` is `8001` (mapped to container 8000)
3. `infra/docker-compose.yml` Laravel service depends on `citus_master` healthcheck (10s interval) — **30s wait loop at `ci.yml:247-253` may timeout**
4. FreeRADIUS in `infra/docker-compose.yml` uses ports 1816/1817/3801 — **E2E test scripts expect standard ports?**
5. No database migration step — `infra/init-citus-shards-complete.sql` runs at container init but Laravel migrations not applied

**Result:** E2E test likely **never passes** in CI — infrastructure mismatch.

---

### RC-005: PHPUnit Uses Wrong Database (P1)

**Location:** `ci.yml:155-177` (`unit-and-feature-tests` job)

**Evidence:**
```yaml
- name: Initialize Database Schema, Seeders & Multi-Tenancy
  env:
    PGPASSWORD: ${DB_PASSWORD}
  run: |
    for f in $(ls stage1/sql/*.sql | sort); do
      echo "Applying schema: $f"
      psql -h 127.0.0.1 -U isp_admin -d isp_bss_oss -f "$f"
    done
```

**Problems:**
1. Applies **`stage1/sql/*.sql`** (non-Citus, single PostgreSQL schema) — includes `radacct` partitioning, not Citus distribution
2. Then runs **Laravel migrations** (`php artisan migrate --force` in `ci-quality-and-test.yml:120`) — **double schema application**
3. `ci.yml` does **NOT run Laravel migrations** — tests run against raw SQL schema only
4. `ci-quality-and-test.yml` runs migrations **AFTER** stage1 SQL — conflicts on table creation

**Result:** Schema mismatch between test runs; Citus-specific migrations (composite PKs, distribution) never tested.

---

### RC-006: Missing Citus Integration Test (P1)

**Gap:** No workflow job:
- Starts `infra/docker-compose.yml` (Citus master + workers)
- Runs `2026_12_09_000003` and `2026_12_09_000004` migrations
- Verifies `create_distributed_table` succeeded
- Runs `DistributedSchemaTest` against real Citus
- Runs `radtest` against FreeRADIUS with SSHA credentials

**Current:** `DistributedSchemaTest::test_citus_distribution_when_pgsql_available()` **skips on SQLite** (line 91-93) and only runs on PostgreSQL — but CI never provisions Citus.

---

### RC-007: FreeRADIUS Protocol Test Missing (P0)

**Gap:** No `radtest` in any workflow.
- `ci.yml:269` runs `php artisan carrier:clab-drill` (Containerlab) — requires nested virtualization, not available in GitHub Actions
- `ci.yml:257` runs `python3 scripts/test_e2e_mfs_settlement.py` — tests Laravel webhook → ledger → CoA dispatch, **not FreeRADIUS auth**

**Required:** 
```yaml
- name: Test FreeRADIUS Auth with SSHA
  run: |
    # Wait for FreeRADIUS
    until nc -z 127.0.0.1 1812; do sleep 1; done
    # Insert test user with SSHA-Password
    psql -h 127.0.0.1 -U isp_admin -d isp_bss_oss -c "
      INSERT INTO radcheck (subscriber_id, username, attribute, op, value) 
      VALUES ('00000000-0000-0000-0000-000000000001', 'testuser', 'SSHA-Password', ':=', '{SSHA}...');
    "
    # Test authentication
    radtest testuser 'plaintext_password' 127.0.0.1:1812 0 testing123
```

---

### RC-008: Secret Interpolation Issues (P2)

**Location:** Multiple workflows use `${DB_PASSWORD}`, `${RADIUS_SECRET}` without defining them in `env:` or repository secrets.

**Evidence:**
- `ci.yml:110` `POSTGRES_PASSWORD: ${DB_PASSWORD}` — `${DB_PASSWORD}` is **not a GitHub secret reference** (should be `${{ secrets.DB_PASSWORD }}`)
- `ci.yml:233-237` generates secrets from `${DB_PASSWORD}`, `${RADIUS_SECRET}` — same issue
- `ci-quality-and-test.yml:57` same pattern

**Impact:** If secrets not set in repository settings, containers start with empty passwords → auth failures.

**Fix:** Use `${{ secrets.SECRET_NAME }}` syntax consistently; document required secrets in `README.md` or workflow comments.

---

### RC-009: Cleanup Safety (P2)

**Location:** `ci.yml:286-290`
```yaml
- name: Tear Down Docker Compose Stack
  if: always()
  run: |
    docker compose -f infra/monitoring/docker-compose.monitoring.yml down -v --remove-orphans || true
    docker compose -f infra/docker-compose.yml down -v --remove-orphans || true
```

**Issue:** `-v` **removes volumes** — destroys Citus data, Redis data, ClickHouse data. `|| true` hides failures.

**Risk:** If E2E test runs on self-hosted runner with persistent volumes, **data loss**.

**Fix:** Remove `-v` for CI ephemeral runners; only use `--remove-orphans`. Document volume preservation policy.

---

### RC-010: Workflow Overlap — ci-quality-and-test.yml Redundant (P1)

**Analysis:** `ci-quality-and-test.yml` duplicates:
- `code-quality-and-static-analysis` ≈ `ci.yml:lint-and-static-analysis` (but without `|| true`)
- `lint-and-test` ≈ `ci.yml:unit-and-feature-tests` (but runs migrations)
- `a2ui-copilot-test` identical

**Difference:** `ci-quality-and-test.yml` runs Laravel migrations; `ci.yml` runs stage1 SQL only.

**Recommendation:** **Delete `ci-quality-and-test.yml`** and merge its migration step into `ci.yml`'s `unit-and-feature-tests` job (after fixing database to use Citus).

---

## Proposed Fixed Workflow Architecture

```yaml
# .github/workflows/ci.yml (SINGLE WORKFLOW)
name: Carrier BSS/OSS CI/CD Pipeline

on:
  push:
    branches: [main, master, 'release/**']
  pull_request:
    branches: [main, master]
  workflow_dispatch:

concurrency:
  group: ci-${{ github.ref }}
  cancel-in-progress: true

jobs:
  # 1. Secret Scanning (independent)
  secret-scan: ...

  # 2. Code Quality (independent)
  lint-and-static-analysis:
    steps:
      - PHP Syntax Check
      - Shell Script Validation
      - Docker Compose Config Validation (ALL 3 files)
      - Composer Install
      - Pint
      - PHPStan (NO || true)
      - Upload PHPStan Evidence (INSIDE THIS JOB)

  # 3. A2UI Tests (independent)
  a2ui-copilot-test: ...

  # 4. Unit/Feature Tests with CITUS (needs 2, 3)
  unit-and-feature-tests:
    needs: [lint-and-static-analysis, a2ui-copilot-test]
    services:
      citus_master:  # Citus coordinator
        image: citusdata/citus:12.1.3-alpine
        ...
      citus_worker_1: ...
      citus_worker_2: ...
      redis: ...
      clickhouse: ...
    steps:
      - Composer Install
      - Run Citus Migrations (000003, 000004)
      - Run Laravel Migrations
      - Run PHPUnit
      - Upload Coverage Evidence (INSIDE THIS JOB)

  # 5. Container Scan (independent)
  container-vulnerability-scan: ...

  # 6. E2E Integration (needs 4) — OPTIONAL, manual dispatch
  e2e-integration-test:
    needs: [unit-and-feature-tests]
    if: github.event_name == 'workflow_dispatch'  # manual only until stable
    steps:
      - Spin up infra/docker-compose.yml (authoritative)
      - Run migrations
      - radtest against FreeRADIUS (SSHA)
      - Python E2E tests
      - Tear down (no -v)
```

---

## Verification Commands for Fixes

```bash
# 1. Validate YAML syntax
yamllint .github/workflows/ci.yml

# 2. Test PHPStan locally (must fail on errors)
cd backend && vendor/bin/phpstan analyse --configuration=phpstan.neon --memory-limit=1G

# 3. Test artifact upload locally (simulate)
cd backend && vendor/bin/phpunit --coverage-clover=coverage.xml
ls -la coverage.xml

# 4. Test Citus migration locally
docker run --rm -e POSTGRES_PASSWORD=test citusdata/citus:12.1.3-alpine pg_isready

# 5. Test radtest against local FreeRADIUS
radtest testuser password 127.0.0.1:1812 0 testing123
```

---

## Acceptance Criteria for CI/CD Fix

- [ ] Single workflow file (delete `ci-quality-and-test.yml`)
- [ ] PHPStan failures block merge (no `|| true`)
- [ ] Artifact uploads inside jobs (coverage.xml, phpstan-report.json)
- [ ] Citus provisioned in `unit-and-feature-tests` services
- [ ] Laravel migrations run against Citus
- [ ] `DistributedSchemaTest` runs against real Citus (not skipped)
- [ ] `radtest` validates SSHA authentication in E2E job
- [ ] Secret references use `${{ secrets.NAME }}` syntax
- [ ] Cleanup without `-v` flag
- [ ] E2E job uses authoritative `infra/docker-compose.yml` with correct ports
- [ ] Documentation updated: required secrets, local CI reproduction steps