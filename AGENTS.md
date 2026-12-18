# ISP Billing & FreeRADIUS — Antigravity Workspace Rules

## Non-Negotiable Safety Constraints
- No live ISP hardware access.
- NEVER run destructive DB/Docker/Git commands (`migrate:fresh`, `db:wipe`, `DROP DATABASE`, `TRUNCATE`, `docker compose down -v`, `git push --force`).
- NEVER expose secrets, tokens, `.env`, or `/opt/isp-billing/infra/secrets/*` in commits, scripts, or logs.
- NEVER fake green gates (no weakening tests, disabling RLS, or blanket PHPStan ignores/casts).
- Shell scripts under `scripts/` must use `#!/usr/bin/env bash`, `set -Eeuo pipefail`, `--help`, `--dry-run`, timeouts, and `bash -n` validation.
- Mark unverified items `[NOT VERIFIED]` / `[BLOCKED]`; no release `GO` while P0 gates remain open.

## Runtime & Container Map
- Repo: `tapos-linx/ISP-billing-and-radius` | Branch: `feat/enterprise-gui-completion` (`HEAD` `b3c7fac`) | App root: `backend/`
- `laravel_bss_oss`: PHP 8.3.37 (host CLI is PHP 8.5.4)
- `isp_test_citus` (`127.0.0.1:55432`): test DB `isp_bss_oss`, user `isp_admin` (non-super/non-bypassrls; container superuser is `isp_test`)
- `citus_master` (`127.0.0.1:5432`): FreeRADIUS DB | `freeradius_aaa`: FreeRADIUS 3.2.3-alpine
- `isp_test_redis` (`127.0.0.1:56379`) & `redis_cluster`: `noeviction`

## Immediate Next Task & Open P0 Gates
1. Finish & commit 5 uncommitted files (`AgentResource.php`, `AgentPolicy.php`, `AgentCommissionPolicy.php`, `AgentResourceTest.php`, `AgentCommissionResourceTest.php`) — fix `AgentResource::canEdit($victimAgent)` returning `true` for `TenantAdmin` (`16/18` -> `17/18` suites green).
2. PHPStan Level 8 cleanup: `123` -> `0` errors (top buckets: `argument.type` 38, `return.type` 23).
3. Rebuild/redeploy `freeradius_aaa` from `infra/freeradius/Dockerfile`; clean duplicate `local-bras-test` row in `nas`.
4. Redeploy Redis from commit `6ea8bfd` configs; sync `backend/.env` `REDIS_PASSWORD` (never commit `.env`).
5. Align PHP 8.3.37 vs 8.5.4; document Citus 12.1 distributed-table RLS constraint.
6. Install/run `shellcheck`, `gitleaks`, `trivy`, `semgrep`; write `docs/audit/FINAL_CODE_REVIEW.md` and `FINAL_SECURITY_AUDIT.md`.
