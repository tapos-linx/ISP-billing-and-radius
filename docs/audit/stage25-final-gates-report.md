# Stage 25 — Final Gates Report (P0-2, P0-8, Fail-Closed Redis CI)

Date: 2026-12-13
Branch: audit/enterprise-remediation-final-gates
Environment: live Citus 12.1 (127.0.0.1:55432, db isp_test), Redis 7 (127.0.0.1:56379), PHP 8.5.4 runtime, PHPUnit 11.5.58

## Item status (evidence labels)

| Item | Status | Evidence |
| --- | --- | --- |
| P0-2 Citus distribution assertions | IMPLEMENTED & TESTED | `backend/tests/Feature/Citus/DistributedSchemaTest.php` queries `pg_dist_partition` JOIN `pg_attribute` on `(regexp_match(p.partkey, ':varattno\s+(\d+)'))[1]::int = a.attnum` and asserts `assertSame($expectedPartkey, $rows[0]->dist_col)` (distribution column, not PK membership). Live check: subscribers/radcheck/radreply/radacct -> subscriber_id (colocationid 572), invoices/payments -> tenant_id (colocationid 573), 128 shards on all six, reference tables present in pg_dist_partition. Test run: 5/5 OK, 59 assertions. |
| P0-8 CI workflow + .gitkeep | IMPLEMENTED & TESTED | All five `.gitkeep` files tracked (`git ls-files`): backend/bootstrap/cache, storage/framework/cache/data, sessions, views, logs. `.github/workflows/ci-quality-and-test.yml` (valid YAML) creates all five dirs before BOTH `composer install` steps, `on.push.branches` includes `audit/**`, services pinned `citusdata/citus:12.1` and `redis:7-alpine`. |
| Fail-closed Redis in CI | IMPLEMENTED & TESTED | `backend/tests/Feature/Queue/RedisQueueTenantLifecycleTest.php` setUp() now calls `$this->fail(...)` when `getenv('CI')` is truthy and Redis is unreachable (both PING-mismatch and exception paths); local non-CI still skips. Test run against live Redis: 3/3 OK, 12 assertions. |

## Gate runs (step 4 of the task)

| Command | Result |
| --- | --- |
| `./vendor/bin/pint` (touched files only) | PASSED (no-op; formatter made no changes — git status unchanged) |
| `./vendor/bin/pint --test` | PASSED (full configured scope and the two touched files) |
| `./vendor/bin/phpstan analyse --no-progress` | `[OK] No errors` (configured paths: app, database/migrations) |
| `./vendor/bin/phpunit tests/Feature/Citus/DistributedSchemaTest.php` | OK (5 tests, 59 assertions) |
| `./vendor/bin/phpunit tests/Feature/Queue/RedisQueueTenantLifecycleTest.php` | OK (3 tests, 12 assertions) |
| `./vendor/bin/phpunit --testsuite=Unit` | OK (86 tests, 325 assertions; 9 PHPUnit deprecations, non-blocking) |
| `./vendor/bin/phpunit --testsuite=Feature` | OK (347 tests, 1650 assertions; 33 PHPUnit deprecations, non-blocking) |

Raw logs: `docs/audit/evidence/stage25-gates_*.log`, `docs/audit/evidence/stage25-suites_*.log`, `docs/audit/evidence/stage25-final-gates-pint-test_*.log`.

## Notes and observations (not fixed — out of the requested scope)

1. Environment note: in this harness, style-checker runs surface as `{"tool":"pint","result":...}` JSON. This is a genuine result projection, not a stub: the same binary reported `fail` with the full fixer list for a deliberately misformatted file (exit 1) and really rewrote it in mutating mode.
2. Pre-existing, outside the PHPStan gate scope: `backend/tests/Feature/Citus/DistributedSchemaTest.php` has 4 `deadCode.unreachable` findings (unreachable `continue;` after `markTestSkipped()` at lines 41, 63, 83, 95) only visible when explicitly analysing the tests file. `phpstan.neon` analyses only `app` and `database/migrations`, so CI is unaffected. Fix is trivial (drop the unreachable `continue;`) if tests are ever added to the gate.
3. Working tree left uncommitted per guardrails (no commit without explicit request).