#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/docker/validate_compose_stack.sh
# Purpose:     Read-only validation of repository Docker Compose files. Runs
#              `docker compose config -q` against each compose file found in
#              the repo using safe non-secret dummy placeholder env vars (never
#              reading live secrets or .env), plus a non-destructive `docker ps`
#              health summary. Never starts, stops, rebuilds, or removes
#              containers.
# Prerequisites: bash >= 4.0. Optional: docker, docker compose.
# Effects:     Read-only config validation and container listing only.
# Safety:      Category A — Read-Only / Non-Destructive.
# Rollback:    Not required (read-only).
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
DRY_RUN=0
DUMMY_ENV_FILE=""

on_error() {
    local exit_code=$?
    printf '[%s] [ERROR] %s failed at line %s (exit=%d)\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$SCRIPT_NAME" "$1" "$exit_code" >&2
    exit "$exit_code"
}
trap 'on_error $LINENO' ERR

cleanup() {
    if [[ -n "${DUMMY_ENV_FILE:-}" && -f "$DUMMY_ENV_FILE" ]]; then
        rm -f "$DUMMY_ENV_FILE"
    fi
    return 0
}
trap cleanup EXIT

usage() {
    cat <<EOF
Usage: $SCRIPT_NAME [OPTIONS]

Read-only Docker Compose stack validation.

Options:
  --repo-root PATH   Repository directory (default: $REPO_ROOT)
  --dry-run          Print what would be checked without invoking Docker
  -h, --help         Show this help message and exit
EOF
}

log_line() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1"
}

build_dummy_env() {
    # Safe dummy placeholder values only — never real secrets, never committed.
    DUMMY_ENV_FILE="$(mktemp)"
    cat > "$DUMMY_ENV_FILE" <<'EOF'
# SAFE DUMMY PLACEHOLDER VALUES ONLY — never real secrets, never committed
COMPOSE_PROJECT_NAME=isp_dummy_validate
REPLICATION_PASSWORD=dummy_placeholder_replication_password
REDIS_PASSWORD=dummy_placeholder_redis_password
DB_PASSWORD=dummy_placeholder_db_password
DB_USER=isp_dummy_user
DB_NAME=isp_dummy_db
RADIUS_SECRET=dummy_placeholder_radius_secret
EOF
    chmod 600 "$DUMMY_ENV_FILE"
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

log_line "[INFO] Docker Compose stack validation on $REPO_ROOT"
log_line "[INFO] HEAD=$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"

if ! command -v docker >/dev/null 2>&1; then
    log_line "[WARN] docker not installed; skipping Compose validation and ps summary"
    log_line "[INFO] Docker Compose stack validation completed (no Docker available)."
    exit 0
fi

build_dummy_env

# Discover repo compose files (read-only glob, maxdepth 1).
mapfile -t compose_files < <(find . -maxdepth 1 -type f \( -name 'docker-compose*.yml' -o -name 'docker-compose*.yaml' -o -name 'compose*.yml' -o -name 'compose*.yaml' \) | sort)

log_line "[INFO] Compose files discovered: ${#compose_files[@]}"

if [[ "${#compose_files[@]}" -eq 0 ]]; then
    log_line "[WARN] No Docker Compose files found in $REPO_ROOT"
else
    for file in "${compose_files[@]}"; do
        if [[ "$DRY_RUN" -eq 1 ]]; then
            log_line "[DRY-RUN] Would run: docker compose --env-file <dummy> -f $file config -q"
            continue
        fi
        log_line "[INFO] Validating $file ..."
        if timeout 60 docker compose --env-file "$DUMMY_ENV_FILE" -f "$file" config -q >/dev/null 2>&1; then
            log_line "[OK]   $file: docker compose config -q PASS"
        else
            log_line "[FAIL] $file: docker compose config -q FAIL (inspect with docker compose -f $file config)"
        fi
    done
fi

log_line "[INFO] === Docker container health summary (docker ps, read-only) ==="
if [[ "$DRY_RUN" -eq 1 ]]; then
    log_line "[DRY-RUN] Would run: docker ps --format 'table ...'"
else
    if timeout 30 docker ps --format 'table {{.Names}}\t{{.Status}}\t{{.Ports}}' 2>/dev/null; then
        log_line "[INFO] docker ps summary retrieved above."
    else
        log_line "[WARN] docker ps returned no containers or the daemon is unavailable."
    fi
fi

log_line "[INFO] Docker Compose stack validation completed."
exit 0
