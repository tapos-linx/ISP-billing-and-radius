# ISP Billing & FreeRADIUS — Antigravity & Multi-Agent Workspace Rules

> **Persistent Governance Index:** Start every session with [RESUME_INSTRUCTIONS.md](docs/governance/RESUME_INSTRUCTIONS.md) and check [STATUS.md](docs/audit/supervisor/STATUS.md).  
> **Supervisor Policy Source:** `/home/codexdev/audit-runs/PROJECT_SUPERVISOR_POLICY.md` (incorporated below and expanded under `docs/governance/`).

## Non-Negotiable Safety Constraints
- **Development-first directive:** Ready ISP is ready for ISP use only after development is complete **AND** the owner gives explicit approval.
- **No live ISP / Ready ISP hardware access and no live payments.**
- **NO local Ollama models ever.** Do not start, install, configure, probe, or fall back to Ollama.
- **NO edits, merges, or pushes to `main`.**
- **NO changes to `/opt/isp-billing`, production DBs, or live containers.**
- **NEVER run destructive DB/Docker/Git commands** (`migrate:fresh`, `db:wipe`, `DROP DATABASE`, `TRUNCATE`, `docker compose down -v`, `git push --force`).
- **NEVER expose secrets, API keys, tokens, passwords, `.env`, or `/opt/isp-billing/infra/secrets/*`** in commits, scripts, docs, or logs.
- **NEVER fake green gates** (no weakening tests, disabling RLS, or blanket PHPStan ignores/casts).
- **Exact workspace names are required** in every script and prompt. Do not use vague paths or aliases.
- **NO multi-round PuTTY bash debugging.** Delegate single-shot tasks to agents and use persistent job runners (`tmux`/`systemd-run`) when needed.
- Shell scripts under `scripts/` must use `#!/usr/bin/env bash`, `set -Eeuo pipefail`, `--help`, `--dry-run`, timeouts, and `bash -n` validation.
- Mark unverified items `[NOT VERIFIED]` / `[BLOCKED]`; no release `GO` while P0 or required visual/audit gates remain open.

## Runtime & Container Map
- Repo: `tapos-linx/ISP-billing-and-radius` | App root: `backend/`
- Primary Phase 2A worktree (DO NOT MODIFY from docs worktree): `/home/codexdev/worktrees/crimson-obsidian-gui` (`feat/crimson-obsidian-gui` @ `e4def9b7f335510d053110e3beeaf51dae2cad50`)
- Docs governance worktree: `/home/codexdev/worktrees/gov-docs` (`docs/persistent-governance`)
- `laravel_bss_oss`: PHP 8.3.37 (host CLI on `billing-t-d` is PHP 8.5.4)
- `isp_test_citus` (`127.0.0.1:55432`): test DB `isp_bss_oss`, user `isp_admin` (non-super/non-bypassrls; container superuser is `isp_test`)
- `citus_master` (`127.0.0.1:5432`): FreeRADIUS DB | `freeradius_aaa`: FreeRADIUS 3.2.3-alpine
- `isp_test_redis` (`127.0.0.1:56379`) & `redis_cluster`: `noeviction`

## Historical Verified Baseline (2026-12-23, HEAD `2376bd22`, preserved)
All P0-01..P0-14 CLOSED; no open P0 gates. Verified truth:
- `46/46` tenant tables with live `FORCE RLS` (grown to `161` in Phase 2A evidence); `50` policies; `freeradius_aaa` healthy on `freeradius_app` role.
- PHPStan Level 8 `0` errors; Pint `PASS`. PHPUnit suite present (`759` tests at `2376bd22`; `961` Feature + `97` Unit + `18` Phase 2A at `8495df64`/`e4def9b7`).
- PR #3 (`22104b93`): both GitHub Actions workflows 100% GREEN — `CI Quality and Test` #79 + `Carrier BSS/OSS CI/CD Pipeline` #125 (incl. 3-node Citus + E2E).
- `scripts/` tree complete: 11 subdirs, `32/32` `.sh` PASS `bash -n` & `shellcheck -S error` (commit `2898fa86`).
- Part 10 isolated-lab benchmarks recorded `[BLOCKED]` in `docs/audit/CAPACITY_BENCHMARK_PLAN.md` (commit `2376bd22`) — no fabricated numbers.
- Production remains `CONDITIONAL GO` / **NOT AUTHORIZED** pending external/lab gates and owner approval.

## Current Phase 2A Checkpoint (2027-01-02, HEAD `e4def9b7f335510d053110e3beeaf51dae2cad50`)
- Codex V3 verdict: **`PASS_WITH_NON_BLOCKING_NOTES`** (B-01..B-05 CLOSED, N-02 CLOSED, 13/13 allowlist, 5/5 recorded quality gates PASS).
- Sealed archive: `/home/codexdev/audit-runs/crimson-obsidian-phase2a-evidence-8495df64.tar.gz` (SHA-256 `9429c4981431d236498c616c04caaff622df2ddc0ea79b74cb90827bf7df3698`).
- Remaining non-blocking items: `N-01`, `N-03`, `N-04` (`[PENDING SEPARATE VISUAL GATE]`).
- Phase 2B pre-flight catches documented in [BLOCKERS.md](docs/audit/supervisor/BLOCKERS.md) and [PROJECT_MEMORY.md](docs/governance/PROJECT_MEMORY.md).

## Governance Documents
- [PROJECT_CONTEXT.md](docs/governance/PROJECT_CONTEXT.md)
- [ENGINEERING_RULES.md](docs/governance/ENGINEERING_RULES.md)
- [AGENT_REGISTRY.md](docs/governance/AGENT_REGISTRY.md)
- [MODEL_ROUTING_POLICY.md](docs/governance/MODEL_ROUTING_POLICY.md)
- [MODEL_FALLBACK_POLICY.md](docs/governance/MODEL_FALLBACK_POLICY.md)
- [EXECUTION_POLICY.md](docs/governance/EXECUTION_POLICY.md)
- [SECURITY_BOUNDARIES.md](docs/governance/SECURITY_BOUNDARIES.md)
- [PROJECT_MEMORY.md](docs/governance/PROJECT_MEMORY.md)
- [RESUME_INSTRUCTIONS.md](docs/governance/RESUME_INSTRUCTIONS.md)
- Supervisor state: `docs/audit/supervisor/{STATUS.md,PROGRESS.json,BLOCKERS.md,AGENT_ACTIVITY.md,NEXT_ACTION.md,DECISIONS.md}`
