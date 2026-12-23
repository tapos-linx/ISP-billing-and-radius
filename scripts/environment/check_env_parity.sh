#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/environment/check_env_parity.sh
# Purpose:     Read-only environment parity audit. Reports installed runtimes
#              (PHP, Composer, Docker, Node), the current Git SHA/branch, and
#              the availability of audit tools (shellcheck, gitleaks, trivy,
#              radtest, ollama, opencode). Never prints .env contents or
#              secret values. Safe to run on any host.
# Prerequisites: bash >= 4.0, git. Optional: php, composer, docker, node
#               and the audit tools shellcheck, gitleaks, trivy, radtest,
#               ollama, and opencode.
# Effects:     Read-only inspection only. Never mutates code, DBs, containers,
#              or secrets.
# Safety:      Category A — Read-Only / Non-Destructive.
# Rollback:    Not required (read-only).
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
DRY_RUN=0

on_error() {
    local exit_code=$?
    printf '[%s] [ERROR] %s failed at line %s (exit=%d)\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$SCRIPT_NAME" "$1" "$exit_code" >&2
    exit "$exit_code"
}
trap 'on_error $LINENO' ERR

usage() {
    cat <<EOF
Usage: $SCRIPT_NAME [OPTIONS]

Read-only environment parity audit for the ISP BSS/OSS repository.

Options:
  --repo-root PATH   Repository directory (default: $REPO_ROOT)
  --dry-run          Print what would be checked without invoking tools
  -h, --help         Show this help message and exit
EOF
}

log_line() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1"
}

tool_status() {
    # $1 = tool name, $2 = resolved path or empty
    if [[ -n "$2" && -x "$2" ]]; then
        printf '  [OK]   %-12s %s\n' "$1" "$2"
    else
        printf '  [MISS] %-12s not found on PATH\n' "$1"
    fi
    return 0
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            [[ $# -ge 2 ]] || { log_line "[ERROR] --repo-root requires a path" >&2; exit 2; }
            REPO_ROOT="$2"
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
            log_line "[ERROR] Unknown option: $1" >&2
            usage
            exit 2
            ;;
    esac
done

if [[ ! -d "$REPO_ROOT" ]]; then
    log_line "[ERROR] Repository root does not exist: $REPO_ROOT" >&2
    exit 1
fi
cd "$REPO_ROOT"

log_line "[INFO] Environment parity audit on $REPO_ROOT"
log_line "[INFO] HEAD=$(git rev-parse HEAD 2>/dev/null || echo unknown)"
log_line "[INFO] Branch=$(git branch --show-current 2>/dev/null || echo unknown)"
log_line "[INFO] Working tree clean: $([[ -z "$(git status --porcelain 2>/dev/null)" ]] && echo yes || echo no)"

log_line "[INFO] === Runtimes ==="
if [[ "$DRY_RUN" -eq 0 ]]; then
    tool_status "php" "$(command -v php 2>/dev/null || true)"
    tool_status "composer" "$(command -v composer 2>/dev/null || true)"
    tool_status "docker" "$(command -v docker 2>/dev/null || true)"
    tool_status "node" "$(command -v node 2>/dev/null || true)"
    if command -v php >/dev/null 2>&1; then
        printf '  [INFO] PHP version: %s\n' "$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)"
    fi
    if command -v composer >/dev/null 2>&1; then
        printf '  [INFO] Composer version: %s\n' "$(composer --version 2>/dev/null | head -n 1 || echo unknown)"
    fi
    if command -v docker >/dev/null 2>&1; then
        printf '  [INFO] Docker version: %s\n' "$(docker version --format '{{.Server.Version}}' 2>/dev/null || echo unknown)"
    fi
    if command -v node >/dev/null 2>&1; then
        printf '  [INFO] Node version: %s\n' "$(node --version 2>/dev/null || echo unknown)"
    fi
else
    log_line "[INFO] DRY-RUN: would check php, composer, docker, node"
fi

log_line "[INFO] === Audit tools ==="
if [[ "$DRY_RUN" -eq 0 ]]; then
    tool_status "shellcheck" "$(command -v shellcheck 2>/dev/null || true)"
    tool_status "gitleaks" "$(command -v gitleaks 2>/dev/null || true)"
    tool_status "trivy" "$(command -v trivy 2>/dev/null || true)"
    tool_status "radtest" "$(command -v radtest 2>/dev/null || true)"
    tool_status "ollama" "$(command -v ollama 2>/dev/null || true)"
    tool_status "opencode" "$(command -v opencode 2>/dev/null || true)"
else
    log_line "[INFO] DRY-RUN: would check shellcheck, gitleaks, trivy, radtest, ollama, opencode"
fi

log_line "[INFO] Environment parity audit completed (exit 0)."
exit 0
