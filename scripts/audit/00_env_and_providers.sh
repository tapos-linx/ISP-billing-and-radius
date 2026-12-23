#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/audit/00_env_and_providers.sh
# Purpose:     Non-destructive reconnaissance of the Ubuntu host runtime,
#              container tooling, AI provider availability (Gemini, NVIDIA NIM,
#              Ollama), OpenCode configuration (redacted), and ECC skills/plugins.
# Prerequisites: bash >= 4.0, coreutils. Optional: php, composer, docker,
#              node, curl, jq, opencode, ollama, shellcheck, gitleaks, trivy, semgrep.
# Effects:     Read-only inspection. Writes a structured log under /tmp (or
#              --log-file) with no secret values.
# Safety:      READ-ONLY / NON-DESTRUCTIVE. Safe to rerun.
# Rollback:    Not required (no system or repository files are modified).
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
DRY_RUN=0
LOG_FILE=""
TIMESTAMP_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"

on_error() {
    local exit_code=$?
    local line_no=$1
    printf '[%s] [ERROR] %s failed at line %s (exit=%d)\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$SCRIPT_NAME" "$line_no" "$exit_code" >&2
    exit "$exit_code"
}
trap 'on_error $LINENO' ERR

usage() {
    cat <<EOF
Usage: $SCRIPT_NAME [OPTIONS]

Non-destructive host, runtime, AI provider, and ECC capability audit.

Options:
  --repo-root PATH   Repository root to validate (default: $REPO_ROOT)
  --log-file PATH    Optional path to write structured audit log
  --dry-run          Print planned checks without writing log files
  -h, --help         Show this help message and exit
EOF
}

log_info() {
    local msg="$1"
    local line
    line="[$(date -u +%Y-%m-%dT%H:%M:%SZ)] [INFO] $msg"
    printf '%s\n' "$line"
    if [[ "$DRY_RUN" -eq 0 && -n "$LOG_FILE" ]]; then
        printf '%s\n' "$line" >> "$LOG_FILE"
    fi
}

log_warn() {
    local msg="$1"
    local line
    line="[$(date -u +%Y-%m-%dT%H:%M:%SZ)] [WARN] $msg"
    printf '%s\n' "$line" >&2
    if [[ "$DRY_RUN" -eq 0 && -n "$LOG_FILE" ]]; then
        printf '%s\n' "$line" >> "$LOG_FILE"
    fi
}

check_cmd() {
    local cmd="$1"
    local version_args="${2:---version}"
    if command -v "$cmd" >/dev/null 2>&1; then
        local ver
        ver="$(timeout 5 "$cmd" $version_args 2>&1 | head -n 1 || echo "version_unavailable")"
        log_info "TOOL [$cmd]: PRESENT — $ver"
    else
        log_info "TOOL [$cmd]: MISSING"
    fi
}

check_env_var_presence() {
    local var_name="$1"
    if [[ -n "${!var_name+x}" && -n "${!var_name}" ]]; then
        log_info "ENV [$var_name]: SET (value redacted, len=${#!var_name})"
    else
        log_info "ENV [$var_name]: NOT SET in current shell"
    fi
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            [[ $# -ge 2 ]] || { log_warn "--repo-root requires a path"; exit 2; }
            REPO_ROOT="$2"
            shift 2
            ;;
        --log-file)
            [[ $# -ge 2 ]] || { log_warn "--log-file requires a path"; exit 2; }
            LOG_FILE="$2"
            shift 2
            ;;
        --dry-run)
            DRY_RUN=1
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            log_warn "Unknown option: $1"
            usage
            exit 2
            ;;
    esac
done

if [[ "$DRY_RUN" -eq 0 && -n "$LOG_FILE" ]]; then
    mkdir -p "$(dirname "$LOG_FILE")"
    : > "$LOG_FILE"
fi

log_info "Starting environment & provider audit at $TIMESTAMP_UTC"
log_info "Target repo root: $REPO_ROOT"

if [[ -d "$REPO_ROOT" ]]; then
    log_info "REPO_DIR: EXISTS"
else
    log_warn "REPO_DIR: NOT FOUND at $REPO_ROOT (continuing host-only checks)"
fi

if [[ -f /etc/os-release ]]; then
    os_pretty="$(grep -E '^PRETTY_NAME=' /etc/os-release | cut -d= -f2- | tr -d '"')"
    log_info "OS: ${os_pretty:-unknown}"
fi
log_info "KERNEL: $(uname -srm)"
log_info "USER: $(id -un)"

log_info "--- Core Runtime & Security Toolchain ---"
check_cmd "bash" "--version"
check_cmd "git" "--version"
check_cmd "php" "-v"
check_cmd "composer" "--version"
check_cmd "node" "--version"
check_cmd "npm" "--version"
check_cmd "docker" "--version"
check_cmd "shellcheck" "--version"
check_cmd "jq" "--version"
check_cmd "gitleaks" "version"
check_cmd "trivy" "--version"
check_cmd "semgrep" "--version"
check_cmd "psql" "--version"
check_cmd "redis-cli" "--version"
check_cmd "radtest" "-v"
check_cmd "opencode" "--version"
check_cmd "ollama" "--version"

log_info "--- PHP Modules (if php installed) ---"
if command -v php >/dev/null 2>&1; then
    php_mods="$(timeout 5 php -m 2>/dev/null | tr '\n' ' ' | sed 's/  */ /g' || echo "unavailable")"
    log_info "PHP_MODULES: $php_mods"
fi

log_info "--- Docker Compose Availability ---"
if command -v docker >/dev/null 2>&1; then
    dc_ver="$(timeout 5 docker compose version 2>&1 || echo "unavailable")"
    log_info "DOCKER_COMPOSE: $dc_ver"
fi

log_info "--- AI Provider Env Var Presence (Values Never Printed) ---"
check_env_var_presence "GEMINI_API_KEY"
check_env_var_presence "GOOGLE_API_KEY"
check_env_var_presence "NVIDIA_API_KEY"
check_env_var_presence "NVIDIA_NIM_API_KEY"
check_env_var_presence "OLLAMA_HOST"
check_env_var_presence "OPENAI_API_KEY"

log_info "--- Local Ollama Models (if running) ---"
if command -v ollama >/dev/null 2>&1; then
    ollama_models="$(timeout 5 ollama list 2>&1 | sed 's/^/  /' || echo "ollama_not_reachable")"
    log_info "OLLAMA_LIST:\n$ollama_models"
else
    log_info "OLLAMA_LIST: ollama CLI not installed"
fi

log_info "--- OpenCode Configuration Paths (Keys Redacted) ---"
for cfg in \
    "$HOME/.config/opencode/opencode.json" \
    "$HOME/.config/opencode/config.json" \
    "$REPO_ROOT/opencode.json" \
    "$REPO_ROOT/.opencode/config.json"; do
    if [[ -f "$cfg" ]]; then
        log_info "OPENCODE_CONFIG: FOUND $cfg"
        if command -v jq >/dev/null 2>&1; then
            keys_summary="$(jq -r 'if type=="object" then keys | join(", ") else type end' "$cfg" 2>/dev/null || echo "parse_failed")"
            log_info "OPENCODE_CONFIG_TOP_KEYS [$cfg]: $keys_summary"
        else
            log_info "OPENCODE_CONFIG_TOP_KEYS [$cfg]: jq not installed; skipping structural parse"
        fi
    fi
done

log_info "--- ECC Skills & Plugins Discovery ---"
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
        entries="$(find "$dir" -maxdepth 2 -mindepth 1 -printf '%P\n' 2>/dev/null | sort | paste -sd ', ' - || true)"
        log_info "ECC_DIR [$dir]: ${entries:-<empty>}"
    fi
done

log_info "Environment & provider audit completed successfully."
