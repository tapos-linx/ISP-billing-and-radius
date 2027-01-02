# Execution Policy — Autonomous Server Execution & Concurrency

## 1. No Multi-Round PuTTY Debug Loops
- Do **not** run interactive multi-round bash debugging sessions over PuTTY.
- Package every engineering task as a bounded, single-shot directive with exact worktree path, branch, baseline commit, file allowlist, and verification commands.

## 2. Single-Writer Worktree Concurrency
- **Exactly one writing agent** may hold a given git worktree at a time.
- Read-only auditors (`codex-cli`) may inspect a worktree concurrently without modifying files or git index/locks.
- Never run parallel writers inside `/home/codexdev/worktrees/crimson-obsidian-gui` or `/home/codexdev/worktrees/gov-docs`.
- Separate concerns into dedicated worktrees (e.g., `gov-docs` for governance docs, `crimson-obsidian-gui` for Phase 2A/2B code).

## 3. Persistent Job Runner Capabilities (`billing-t-d`)
Verified available on `billing-t-d`:
- `tmux` (`/usr/bin/tmux`) — detached persistent sessions for long-running verification or agent tasks.
- `systemd-run` (`/usr/bin/systemd-run`, `systemd 259`) — supervised transient units with clean exit tracking and journal logging.
- `docker` (`29.10.2`) — disposable Citus 12.1 / Redis / Playwright containers only (always remove with `docker rm -fv` via `EXIT` trap).

## 4. Persistent Job Runner State Schema
Long-running or detached server jobs write a sanitized JSON status file under `/home/codexdev/audit-runs/jobs/<job_id>.json`:

```json
{
  "job_id": "string",
  "work_package": "string",
  "worktree": "/home/codexdev/worktrees/...",
  "branch": "string",
  "agent": "opencode | freebuff | codex | antigravity",
  "model_id": "string",
  "runner": "tmux | systemd-run | foreground",
  "status": "queued | running | succeeded | failed | blocked | cancelled",
  "started_at_dhaka": "ISO-8601+06:00",
  "updated_at_dhaka": "ISO-8601+06:00",
  "finished_at_dhaka": "ISO-8601+06:00 or null",
  "exit_code": 0,
  "log_path": "/home/codexdev/audit-runs/...",
  "artifact_sha256": "hex or null",
  "error_category": "none | rate_limit | quota_exhausted | auth_error | test_failure | infra_error"
}
```

## 5. Stop & Checkpoint Triggers
- Stop immediately on: `401`/`403` auth errors, unexpected file edits outside allowlist, destructive command requests, or missing owner approval.
- Update `docs/audit/supervisor/{STATUS.md,PROGRESS.json,NEXT_ACTION.md}` at the end of every work package checkpoint.
