# ISP Billing & FreeRADIUS — Antigravity Workspace Rules

## Non-Negotiable Safety Constraints
- No live ISP hardware access.
- NEVER run destructive DB/Docker/Git commands (`migrate:fresh`, `db:wipe`, `DROP DATABASE`, `TRUNCATE`, `docker compose down -v`, `git push --force`).
- NEVER expose secrets, tokens, `.env`, or `/opt/isp-billing/infra/secrets/*` in commits, scripts, or logs.
- NEVER fake green gates (no weakening tests, disabling RLS, or blanket PHPStan ignores/casts).
- Shell scripts under `scripts/` must use `#!/usr/bin/env bash`, `set -Eeuo pipefail`, `--help`, `--dry-run`, timeouts, and `bash -n` validation.
- Mark unverified items `[NOT VERIFIED]` / `[BLOCKED]`; no release `GO` while P0 gates remain open.

## Runtime & Container Map
- Repo: `tapos-linx/ISP-billing-and-radius` | Branch: `feat/enterprise-gui-completion` (`HEAD` `2376bd22`) | App root: `backend/`
- `laravel_bss_oss`: PHP 8.3.37 (host CLI is PHP 8.5.4)
- `isp_test_citus` (`127.0.0.1:55432`): test DB `isp_bss_oss`, user `isp_admin` (non-super/non-bypassrls; container superuser is `isp_test`)
- `citus_master` (`127.0.0.1:5432`): FreeRADIUS DB | `freeradius_aaa`: FreeRADIUS 3.2.3-alpine
- `isp_test_redis` (`127.0.0.1:56379`) & `redis_cluster`: `noeviction`

## Verified Current State (2026-12-23, HEAD `2376bd22`)

All P0-01..P0-14 CLOSED; no open P0 gates. Verified truth:
- `46/46` tenant tables with live `FORCE RLS`; `50` policies; `freeradius_aaa` healthy on `freeradius_app` role.
- PHPStan Level 8 `0` errors (verified here); Pint `PASS` (verified here). PHPUnit suite present (`759` tests) but not runnable in this sandbox — all runs block on `connection refused` to `127.0.0.1:55432` (citus) and Redis (no containers); previously verified green on `infra-laravel_app:latest` with the container stack (see `docs/audit/RELEASE_READINESS.md`).
- PR #3 (`22104b93`): both GitHub Actions workflows 100% GREEN — `CI Quality and Test` #79 + `Carrier BSS/OSS CI/CD Pipeline` #125 (incl. 3-node Citus + E2E).
- `scripts/` tree complete: 11 subdirs, `32/32` `.sh` PASS `bash -n` & `shellcheck -S error` (commit `2898fa86`).
- Part 10 isolated-lab benchmarks recorded `[BLOCKED]` in `docs/audit/CAPACITY_BENCHMARK_PLAN.md` (commit `2376bd22`) — no fabricated numbers; RADIUS/CoA/MFS probes blocked by secret access and unreachable test services.
- Production remains `CONDITIONAL GO` pending external/lab gates: live OLT/ONU, live bank BEFTN, physical mobile E2E, `M2M_INGEST_SECRET`, isolated-lab Part 10 benchmarks `[BLOCKED]` (see `docs/audit/RELEASE_READINESS.md`).
