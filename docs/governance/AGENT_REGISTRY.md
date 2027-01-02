# Agent Registry — Server (`billing-t-d`) & Desktop Tools

> **Rule:** Never search Ubuntu (`billing-t-d`) for Desktop-only tools. Never use local Ollama models anywhere.

## Ubuntu Server Agents & Tools (`billing-t-d`, verified 2027-01-02)

| Tool / Binary | Path | Verified Version | Primary Role | Allowed Write Scope |
|---|---|---|---|---|
| `codex` | `/home/codexdev/.local/bin/codex` | `codex-cli 0.180.0` | Fresh read-only gate auditor (V1/V2/V3 delta audits) | Read-only (no repo edits) |
| `opencode` | `/home/codexdev/.local/bin/opencode` | `1.19.6` | Multi-provider coding agent + ECC plugins/skills | Single assigned worktree only |
| `freebuff` | `/usr/local/bin/freebuff` | `0.2.40` | Coding agent / handoff fallback | Single assigned worktree only |
| Antigravity (SSH) | SSH to `billing-t-d` | Active session | Orchestration, single-shot implementation, verification | Single assigned worktree only |
| `docker` | `/usr/bin/docker` | `29.10.2` (`build 57d3ebd`) | Disposable Citus/Redis/Playwright containers only | Ephemeral containers only |
| `git` | `/usr/bin/git` | `2.53.0` | Worktree/branch inspection and diffs | Never `main`, never force-push |
| `php` | `/home/codexdev/.local/bin/php` | `8.5.4` (cli) | `php -l`, Pint, PHPStan, PHPUnit host runner | Assigned worktree only |
| `composer` | `/usr/local/bin/composer` | `2.11.4` | Read-only/vendor checks (no unapproved lockfile changes) | Assigned worktree only |
| `node` / `npm` | `/usr/bin/node`, `/usr/bin/npm` | `v22.22.1` / `9.2.0` | Vite builds & frontend tooling | Assigned worktree only |
| `tmux` | `/usr/bin/tmux` | Present (`--version` empty) | Persistent detached job sessions | Job logs under `/home/codexdev/audit-runs/` |
| `systemd-run` | `/usr/bin/systemd-run` | `systemd 259` | Transient supervised server jobs | Job logs under `/home/codexdev/audit-runs/` |
| Playwright image | `mcr.microsoft.com/playwright:v1.52.0-noble` | `v1.52.0-noble` (`3.59GB`) | Separate authenticated visual verification gate (`N-04`) | Disposable container only |

### OpenCode Plugins & Codex Skills Directory State (Verified)
- `/home/codexdev/.config/opencode/opencode.jsonc`: present (`{"$schema": "https://opencode.ai/config.json"}`, no secrets stored).
- `/home/codexdev/.codex/plugins/`: present (cache + staging dirs).
- `/home/codexdev/.codex/skills/`: present (`.system`).

## Desktop / Workstation Tools (NOT on Ubuntu Server)

| Tool | Location | Role | Server Probe Status |
|---|---|---|---|
| Claude Opus 5.2 IDE (`freellmapi`) | Desktop workstation | Deep architecture, IDE review | `DESKTOP_ONLY_NOT_PROBED_ON_SERVER` |
| Local Mistral | Desktop workstation | Offline/local desktop drafting | `DESKTOP_ONLY_NOT_PROBED_ON_SERVER` |
| Antigravity (WSL Ubuntu) | Desktop workstation | Local orchestration | `DESKTOP_ONLY_NOT_PROBED_ON_SERVER` |
| Windows PowerShell | Desktop workstation | Desktop shell | `DESKTOP_ONLY_NOT_PROBED_ON_SERVER` |

## Explicitly Banned
- **Local Ollama models:** `BANNED_EXCLUDED`. Do not install, start, probe, or configure as fallback.
