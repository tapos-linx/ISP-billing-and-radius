# Resume Instructions — 6-Step Session Start Checklist

Run this checklist at the start of every new agent or supervisor session on `billing-t-d`:

1. **Read canonical governance rules:** Open `AGENTS.md` (and `GEMINI.md` for Gemini/Antigravity sessions) plus `docs/governance/SECURITY_BOUNDARIES.md`.
2. **Load current checkpoint & blockers:** Read `docs/audit/supervisor/STATUS.md`, `docs/audit/supervisor/PROGRESS.json`, `docs/audit/supervisor/BLOCKERS.md`, and `docs/audit/supervisor/NEXT_ACTION.md`.
3. **Verify exact worktree, branch, and HEAD (read-only first):**
   - Primary Phase 2A worktree: `/home/codexdev/worktrees/crimson-obsidian-gui` (`feat/crimson-obsidian-gui` @ `e4def9b7f335510d053110e3beeaf51dae2cad50`).
   - Docs governance worktree: `/home/codexdev/worktrees/gov-docs` (`docs/persistent-governance`).
   - Run `git status -sb` and `git rev-parse HEAD` before any edit.
4. **Verify model & tool routing (never use Ollama):** Read `/home/codexdev/.config/ready-isp/model-registry.json` (`0600`) and `docs/governance/MODEL_ROUTING_POLICY.md`. Do not probe Desktop-only tools (`Local Mistral`, `FreeLLMAPI / Claude Opus 5.2 IDE`) on Ubuntu.
5. **Confirm scope & single-writer lock:** Verify the assigned file allowlist, confirm no other writer is active in the target worktree, and check whether explicit owner approval exists before starting any new phase or merge/commit/push.
6. **Execute, verify, and update supervisor state:** Run required quality gates (`php -l`, `pint --test`, `phpstan`, PHPUnit on ephemeral Citus 12.1 as `isp_test`), clean up disposable containers (`docker rm -fv`), record exact exit codes/checksums, and update `docs/audit/supervisor/{STATUS.md,PROGRESS.json,AGENT_ACTIVITY.md,NEXT_ACTION.md}`.
