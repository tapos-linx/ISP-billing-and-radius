#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/security/03_check_ai_providers.sh
# Purpose:     Standalone read-only discovery of AI provider env vars (presence
#              only, never values), local Ollama models, OpenCode config keys,
#              and installed ECC skills/plugins.
# Prerequisites: bash >= 4.0, coreutils. Optional: jq, ollama.
# Effects:     Read-only inspection. Writes nothing unless redirected.
# Safety:      READ-ONLY / NON-DESTRUCTIVE. Safe to rerun.
# Rollback:    Not required.
# ==============================================================================
set -Eeuo pipefail

REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"

if [[ "${1:-}" == "-h" || "${1:-}" == "--help" ]]; then
    echo "Usage: $(basename "$0") [--repo-root PATH]"
    exit 0
fi
if [[ "${1:-}" == "--repo-root" && -n "${2:-}" ]]; then
    REPO_ROOT="$2"
fi

check_env() {
    local v="$1"
    if [[ -n "${!v+x}" && -n "${!v}" ]]; then
        val="${!v}"; printf '[INFO] ENV [%s]: SET (redacted, len=%d)\n' "$v" "${#val}"
    else
        printf '[INFO] ENV [%s]: NOT SET\n' "$v"
    fi
}

printf '=== AI Provider Env Vars (Redacted) ===\n'
for var in GEMINI_API_KEY GOOGLE_API_KEY NVIDIA_API_KEY NVIDIA_NIM_API_KEY OLLAMA_HOST OPENAI_API_KEY; do
    check_env "$var"
done

printf '=== Local Ollama Models ===\n'
if command -v ollama >/dev/null 2>&1; then
    timeout 5 ollama list 2>&1 || printf '[WARN] ollama daemon not reachable\n'
else
    printf '[INFO] ollama CLI not installed\n'
fi

printf '=== OpenCode Configs (Top-Level Keys Only) ===\n'
found_cfg=0
for cfg in \
    "$HOME/.config/opencode/opencode.json" \
    "$HOME/.config/opencode/config.json" \
    "$REPO_ROOT/opencode.json" \
    "$REPO_ROOT/.opencode/config.json"; do
    if [[ -f "$cfg" ]]; then
        found_cfg=1
        if command -v jq >/dev/null 2>&1; then
            keys="$(jq -r 'if type=="object" then keys | join(", ") else type end' "$cfg" 2>/dev/null || echo parse_error)"
            printf '[INFO] %s -> keys: %s\n' "$cfg" "$keys"
        else
            printf '[INFO] %s (jq missing)\n' "$cfg"
        fi
    fi
done
[[ "$found_cfg" -eq 0 ]] && printf '[INFO] No OpenCode config JSON found in standard paths\n'

printf '=== ECC Skills / Plugins / Agents ===\n'
found_ecc=0
for dir in \
    "$HOME/.config/opencode/skills" \
    "$HOME/.config/opencode/plugins" \
    "$HOME/.config/opencode/agents" \
    "$HOME/.opencode/skills" \
    "$HOME/.opencode/plugins" \
    "$REPO_ROOT/.opencode/skills" \
    "$REPO_ROOT/.opencode/plugins" \
    "$REPO_ROOT/.ecc"; do
    if [[ -d "$dir" ]]; then
        found_ecc=1
        entries="$(find "$dir" -maxdepth 2 -mindepth 1 -printf '%P\n' 2>/dev/null | sort | paste -sd ', ' - || true)"
        printf '[INFO] %s -> %s\n' "$dir" "${entries:-<empty>}"
    fi
done
[[ "$found_ecc" -eq 0 ]] && printf '[INFO] No ECC skill/plugin directories found in standard paths\n'
