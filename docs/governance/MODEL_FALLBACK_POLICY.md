# Model Fallback Policy

## 1. Effective Context Budget (`< 70%`)
- Always keep prompt + file context + tool outputs **below 70%** of the model's effective context window.
- When a model's `verified_context_window` is `UNVERIFIED`, keep prompts compact, pass only allowlisted files/diffs, and checkpoint before large tool outputs accumulate.
- Split multi-module work into bounded single-shot work packages instead of expanding context indefinitely.

## 2. Failure Handling Matrix

| Failure Category | Immediate Action | Registry Update | Next Step |
|---|---|---|---|
| **Rate limit (`429`)** | Exponential backoff (bounded, e.g., 15s → 30s → 60s, max 3 tries) | Set `rate_limit_status=LIMITED`, `last_failure_category=rate_limit`, `cooldown_expiry` | Fall back to next eligible model in same routing group |
| **Quota exhaustion** | Stop retrying exhausted model immediately | Set `cooldown_expiry`, `last_failure_category=quota_exhausted` | Checkpoint progress to `PROGRESS.json` & `NEXT_ACTION.md`, then switch provider |
| **Tool-call failure / malformed args** | Retry once with simplified schema/explicit instructions | Record `last_failure_category=tool_call_error` | Fall back to a tool-capable agent (`freebuff` or Antigravity SSH) |
| **Authentication / permission failure (`401`/`403`)** | **FAIL-STOP immediately** (do NOT loop or bypass auth) | Record `last_failure_category=auth_error` | Report exact provider/error to owner; wait for credential renewal outside repo |
| **Provider timeout / `5xx`** | Retry once with shorter scope | Record `last_failure_category=upstream_error` | Fall back to next eligible model or `freebuff` / Antigravity SSH |

## 3. Ordered Server Fallback Chain
1. Primary `opencode` model for the assigned Routing Group (A–F).
2. Next available `opencode` model in the same Routing Group (skipping models in active cooldown).
3. Configured policy target providers (`orcarouter/*`, Gemini API, NVIDIA NIM) **only if actually configured** on `billing-t-d`.
4. `freebuff` (`/usr/local/bin/freebuff`, `0.2.40`).
5. Antigravity over SSH (`billing-t-d`).
6. **STOP and escalate to owner** with checkpointed state.

## 4. Hard Ban on Local Ollama
- **NEVER** start, install, probe, configure, or fall back to local Ollama under any failure condition.
- If all approved cloud/server agents are unavailable, pause cleanly, write a checkpoint in `docs/audit/supervisor/STATUS.md` and `PROGRESS.json`, and await owner direction.
