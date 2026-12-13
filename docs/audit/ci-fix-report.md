# CI Fix Report: Initialize Containers Failure

## Problem Summary
The CI workflow `ci-quality-and-test.yml` was failing at the "Initialize containers" step, indicating that the PostgreSQL container health check was failing or timing out during service initialization.

## Root Cause Analysis

### Issue 1: Missing `pgcrypto` Extension
**Location**: `stage1/sql/01-init-schema.sql`

The SQL schema files in `stage1/sql/` are applied in alphabetical order before Laravel migrations run. Multiple SQL files use `gen_random_uuid()` for UUID generation:
- `06-hotspot-vouchers.sql`
- `08-payment-tokens.sql`
- `09-olts-and-onus.sql`
- `10-network-monitoring.sql`
- `13-p1-aaa-and-traffic.sql`
- And many others

However, the `pgcrypto` extension (required for `gen_random_uuid()`) was only created in `04-billing-compliance-ledger.sql`, which runs AFTER the files listed above.

**Impact**: When SQL files 06, 08, 09, 10, etc. tried to use `gen_random_uuid()`, PostgreSQL would throw an error: `function gen_random_uuid() does not exist`, causing the entire "Apply Base Carrier Schema" step to fail.

### Issue 2: Incomplete PostgreSQL Health Check
**Location**: `.github/workflows/ci-quality-and-test.yml` lines 71-75

The PostgreSQL service health check was using just `pg_isready` without specifying the database user and database name. This could lead to false positives where the health check passes but the database isn't actually ready for connections with the required credentials.

## Fixes Applied

### Fix 1: Move `pgcrypto` Extension Creation
**File**: `stage1/sql/01-init-schema.sql`

Added `CREATE EXTENSION IF NOT EXISTS "pgcrypto";` immediately after the existing `uuid-ossp` extension creation, ensuring the extension is available for all subsequent SQL files.

```sql
CREATE EXTENSION IF NOT EXISTS "uuid-ossp";
CREATE EXTENSION IF NOT EXISTS "pgcrypto";  -- ADDED
```

### Fix 2: Strengthen PostgreSQL Health Check
**File**: `.github/workflows/ci-quality-and-test.yml`

Updated the health check command to verify the specific database, user, and connection:

```yaml
--health-cmd "pg_isready -U isp_admin -d isp_bss_oss"
--health-retries 10  # Increased from 5 for better reliability
```

## Verification
- YAML syntax validated: `python3 -c 'import yaml; yaml.safe_load(open(".github/workflows/ci-quality-and-test.yml"))'`
- SQL file order verified: `pgcrypto` extension now created in file 01, before any file using `gen_random_uuid()`

## Evidence
- Files modified:
  - `stage1/sql/01-init-schema.sql` (added pgcrypto extension)
  - `.github/workflows/ci-quality-and-test.yml` (improved health check)