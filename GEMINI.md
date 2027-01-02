# GEMINI.md — Persistent Governance Instructions for Gemini / Antigravity

> Canonical rules live in [AGENTS.md](AGENTS.md) and `docs/governance/*`. This file ensures Gemini/Antigravity sessions on `billing-t-d` (SSH) load the exact same safety boundaries, checkpoint state, and routing rules automatically.

## Mandatory Startup Sequence
1. Read [RESUME_INSTRUCTIONS.md](docs/governance/RESUME_INSTRUCTIONS.md) and follow the 6-step checklist.
2. Read [STATUS.md](docs/audit/supervisor/STATUS.md) and [PROGRESS.json](docs/audit/supervisor/PROGRESS.json).
3. Verify exact worktree path and branch before touching any file (`git status -sb`, `git rev-parse HEAD`).

## Hard Constraints (Non-Negotiable)
- **Ready ISP Development-First:** Not ready for ISP deployment until development completes and the owner gives explicit approval.
- **No local Ollama models ever** (banned/excluded from routing, fallback, and probing).
- **No `main` edits, merges, or force-pushes.**
- **No `/opt/isp-billing` edits, production DB access, live ISP hardware, or live payments.**
- **No secrets/API keys/tokens/passwords** in repo files, docs, logs, or `/home/codexdev/.config/ready-isp/model-registry.json`.
- **No fabricated test results or invented model context limits.** Mark unverified values `UNVERIFIED`, `[NOT VERIFIED]`, or `[BLOCKED]`.
- **Exact workspace names:** Always pass exact absolute paths (`/home/codexdev/worktrees/crimson-obsidian-gui`, `/home/codexdev/worktrees/gov-docs`).
- **No multi-round PuTTY bash debugging.** Use single-shot agent delegations and persistent server job runners (`tmux` / `systemd-run`).

## Tooling & Model Registry
- Ubuntu server host: `billing-t-d` (`codexdev` user).
- Machine-readable registry: `/home/codexdev/.config/ready-isp/model-registry.json` (`codexdev:codexdev`, `0600`, zero secrets).
- Desktop-only tools (Local Mistral, FreeLLMAPI / Claude Opus 5.2 IDE) MUST NOT be probed on Ubuntu.
- Routing & fallback: [MODEL_ROUTING_POLICY.md](docs/governance/MODEL_ROUTING_POLICY.md) and [MODEL_FALLBACK_POLICY.md](docs/governance/MODEL_FALLBACK_POLICY.md).

## Current Checkpoint
- Primary worktree (DO NOT MODIFY from docs worktree): `/home/codexdev/worktrees/crimson-obsidian-gui` on `feat/crimson-obsidian-gui` @ `e4def9b7f335510d053110e3beeaf51dae2cad50`.
- Phase 2A Codex V3 verdict: `PASS_WITH_NON_BLOCKING_NOTES`.
- Next engineering actions: `N-04` authenticated visual gate and owner approval for `WP-2B-01`.
