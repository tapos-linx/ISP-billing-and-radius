# Model Routing Policy (Groups A–F)

Machine-readable registry: `/home/codexdev/.config/ready-isp/model-registry.json` (`codexdev:codexdev`, `0600`, zero secrets).

> **Honesty Note:** Context windows not returned directly by provider CLIs are recorded as `UNVERIFIED` in `model-registry.json`. Never invent context window sizes.

## Verified Models Currently Listed by `opencode models` on `billing-t-d`
1. `opencode/big-pickle`
2. `opencode/crux-alpha-free`
3. `opencode/deepseek-v4.1-flash-free`
4. `opencode/flint-v1.1-free`
5. `opencode/hy4-flash-free`
6. `opencode/iceman-free`
7. `opencode/mimo-v2.6-flash-free`
8. `opencode/muse-ember-1.1-free`
9. `opencode/nemotron-3.5-lightning-free`
10. `opencode/nemotron-3.5-super-vl-free` (vision-capable candidate)

Policy target providers referenced in `PROJECT_SUPERVISOR_POLICY.md` (`orcarouter/*`, Google Gemini API, NVIDIA NIM) are currently marked `POLICY_TARGET_NOT_LISTED_BY_OPENCODE_MODELS` in `model-registry.json` until configured with credentials outside the repository.

## Routing Groups (Job-Based)

| Group | Task Class | Primary Route (Server) | Secondary / Policy Target Route | Hard Constraints |
|---|---|---|---|---|
| **A — Small Edits / Triage / Boilerplate** | Single-file diffs, Pint/lint fixes, doc updates | `opencode/deepseek-v4.1-flash-free` → `opencode/crux-alpha-free` → `opencode/iceman-free` | `orcarouter/orcarouter/free` → `orcarouter/z-ai/glm-5.3-flash-free` (when configured) | Load relevant ECC plugins & repo skills automatically |
| **B — Fast Debug / Test Fixes** | Failing unit/feature tests, PHPStan fixes | `opencode/deepseek-v4.1-flash-free` → `opencode/nemotron-3.5-lightning-free` → `opencode/mimo-v2.6-flash-free` | `orcarouter/z-ai/glm-5.3-flash` → `orcarouter/qwen/qwen3.7-flash` → `orcarouter/openai/gpt-5.4-mini-fast` | Single-shot bounded scope; no PuTTY bash loops |
| **C — Feature Implementation** | Multi-file WP inside strict allowlist | `opencode/big-pickle` → `freebuff` (`0.2.40`) → Antigravity (SSH `billing-t-d`) | Desktop `freellmapi` / Claude Opus 5.2 IDE (manual handoff only) | One writer per worktree |
| **D — Large-Context / Repo-Wide Analysis** | Cross-module audits, multi-file refactor plans | Antigravity (SSH `billing-t-d`) | Gemini API → NVIDIA NIM → `orcarouter/openai/gpt-5.5-fast` / `gpt-5.6-sol` (when configured) | Keep effective context `< 70%` |
| **E — Independent Gate Audit** | Read-only security, RLS, allowlist, delta audits | `codex` (`codex-cli 0.180.0`) | None (never self-audit with writer agent) | Strictly read-only |
| **F — Visual / Screenshot Review** | Playwright captures (`N-04`), UI theme/contrast checks | `mcr.microsoft.com/playwright:v1.52.0-noble` + `opencode/nemotron-3.5-super-vl-free` | Antigravity multimodal review | Never fabricate visual passes |

## Automatic ECC Plugins & Repository Skills
When running OpenCode or Antigravity sessions, automatically load any applicable ECC plugins and repository skills matching the active work package (e.g., Filament, Laravel security, PostgreSQL/Citus RLS, Playwright visual QA).

## Hard Exclusions
- **Local Ollama:** `BANNED_EXCLUDED` across all routing groups.
- **Desktop-only tools (`Local Mistral`, `FreeLLMAPI / Claude Opus 5.2 IDE`):** Never invoked or probed from Ubuntu server scripts.
