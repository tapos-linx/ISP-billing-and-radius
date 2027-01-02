# Engineering Rules — ISP Billing & FreeRADIUS

1. **Strict Allowlist Discipline:** Every work package defines an explicit file allowlist. Do not modify files outside the approved allowlist.
2. **Tenant Isolation First:** Every DB query, Eloquent scope, cache key, lock key, and Filament select option must enforce tenant boundaries (`tenant_id`, `TenantScope`, `FORCE RLS`). Never accept cross-tenant IDs without explicit equality validation against `$record->tenant_id` (especially when downstream services use `withoutGlobalScopes()`).
3. **Exact Monetary Arithmetic:** Use PostgreSQL `numeric(14,2)::text` and PHP BCMath (`scale = 2`, `numeric-string`). Do not introduce PHP `float` math or `round()` for BDT values.
4. **Honest Four-State KPIs:** Operational projections must explicitly distinguish `ok`, `stale`, `unavailable`, and `forbidden`. Never cache failed queries as zero.
5. **Fail-Closed Authorization:** Check authentication, tenant context, and per-entity/per-KPI policies **before** any cache read (fresh or stale) or DB mutation.
6. **Zero Fake Green Gates:** Never weaken tests, delete assertions, disable `FORCE RLS`, or add blanket PHPStan ignores/casts.
7. **Quality Gates Required Per Code WP:**
   - `php -l` on every modified/created PHP file
   - `./vendor/bin/pint --test` (use `PHPRC=/home/codexdev/.config/php-clean/php.ini` on host CLI)
   - `./vendor/bin/phpstan analyse -c phpstan.neon --no-progress` (Level 8, 0 errors)
   - Targeted + relevant PHPUnit suites against `citusdata/citus:12.1` as non-superuser `isp_test` (`NOSUPERUSER NOBYPASSRLS`)
   - Clean removal of any ephemeral test containers (`docker rm -fv`)
8. **Shell Script Standard:** All scripts under `scripts/` must use `#!/usr/bin/env bash`, `set -Eeuo pipefail`, `--help`, `--dry-run`, timeouts, `bash -n`, and `shellcheck -S error`.
9. **Evidence Integrity:** Record exact commands, exit codes, timestamps (`Asia/Dhaka` / UTC), and SHA-256 checksums for sealed audit artifacts. Mark unverified items `[NOT VERIFIED]` or `[BLOCKED]`.
10. **Exact Paths Only:** Every prompt, script, and handoff must use exact absolute paths and branch names.
