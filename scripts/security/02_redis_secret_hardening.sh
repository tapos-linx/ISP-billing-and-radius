#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/security/02_redis_secret_hardening.sh
# Purpose:     Inspects live Redis container memory policy & CLI secret exposure
#              safely (no secret output). In --apply-secret-file mode, creates a
#              permission-restricted (0600) random Redis secret file under
#              secrets/redis_password (ensuring gitignored).
# Prerequisites: bash >= 4.0, openssl (for --apply-secret-file). Optional: docker.
# Effects:     Default mode (--dry-run) is strictly READ-ONLY.
#              With --apply-secret-file: creates secrets/redis_password (0600)
#              only if missing, verifies .gitignore, never overwrites existing.
# Safety:      DRY-RUN by default. Never restarts or modifies live containers.
# Rollback:    Remove newly created secrets/redis_password if unused.
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
APPLY_SECRET_FILE=0
DRY_RUN=1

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

Redis credential hardening & effective memory-policy audit helper.

Options:
  --repo-root PATH      Repository directory (default: $REPO_ROOT)
  --apply-secret-file   Create gitignored secrets/redis_password (0600) if missing
  --dry-run             Read-only audit mode (default)
  -h, --help            Show this help message and exit
EOF
}

log_msg() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1"
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            [[ $# -ge 2 ]] || { log_msg "[ERROR] --repo-root requires a path" >&2; exit 2; }
            REPO_ROOT="$2"
            shift 2
            ;;
        --apply-secret-file)
            APPLY_SECRET_FILE=1
            DRY_RUN=0
            shift
            ;;
        --dry-run)
            DRY_RUN=1
            APPLY_SECRET_FILE=0
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            log_msg "[ERROR] Unknown option: $1" >&2
            usage
            exit 2
            ;;
    esac
done

[[ -d "$REPO_ROOT" ]] || { log_msg "[ERROR] Missing repo root: $REPO_ROOT" >&2; exit 1; }
cd "$REPO_ROOT"

log_msg "[INFO] === 1. Live Redis Effective Policy Check ==="
if command -v docker >/dev/null 2>&1; then
    redis_c="$(docker ps --format '{{.Names}}' 2>/dev/null | grep -i redis | head -n 1 || true)"
    if [[ -n "$redis_c" ]]; then
        cmd_redacted="$(docker inspect --format '{{json .Config.Cmd}}' "$redis_c" 2>/dev/null | sed -E 's/(--requirepass[=[:space:]",]+)[^[:space:]"]*/\1[REDACTED]/g' || echo unavailable)"
        log_msg "[INFO] Running Redis container: $redis_c"
        log_msg "[INFO] Config.Cmd (redacted): $cmd_redacted"
        eff_policy="$(timeout 5 docker exec "$redis_c" redis-cli CONFIG GET maxmemory-policy 2>/dev/null | tr '\n' ' ' || echo "AUTH_REQUIRED_OR_UNAVAILABLE")"
        log_msg "[INFO] Effective CONFIG GET maxmemory-policy: $eff_policy"
    else
        log_msg "[INFO] No running Redis container found."
    fi
else
    log_msg "[INFO] docker CLI not available."
fi

log_msg "[INFO] === 2. Target Files Requiring Remediation ==="
for f in \
    "compose.prod.yml" \
    "compose.demo.yml" \
    "stage1/docker-compose.yml" \
    "infra/docker-compose.yml" \
    "helm/isp-carrier-stack/templates/redis-sentinel.yaml"; do
    if [[ -f "$f" ]]; then
        hits="$(grep -nE '(--requirepass|allkeys-lru)' "$f" | cut -d: -f1 | paste -sd ',' - || true)"
        log_msg "[INFO] FILE [$f]: flagged line(s) = ${hits:-none}"
    fi
done

SECRET_DIR="$REPO_ROOT/secrets"
SECRET_FILE="$SECRET_DIR/redis_password"

log_msg "[INFO] === 3. Restricted Secret File Check ==="
if [[ "$DRY_RUN" -eq 1 ]]; then
    if [[ -f "$SECRET_FILE" ]]; then
        log_msg "[INFO] $SECRET_FILE already exists (mode=$(stat -c '%a' "$SECRET_FILE"))."
    else
        log_msg "[INFO] DRY-RUN: would create $SECRET_FILE (mode 0600) after verifying .gitignore."
    fi
    log_msg "[INFO] Re-run with --apply-secret-file to generate the rotated secret file safely."
    exit 0
fi

if [[ "$APPLY_SECRET_FILE" -eq 1 ]]; then
    command -v openssl >/dev/null 2>&1 || { log_msg "[ERROR] openssl is required" >&2; exit 127; }
    mkdir -p "$SECRET_DIR"
    chmod 700 "$SECRET_DIR"
    if [[ -f .gitignore ]] && ! grep -qxF 'secrets/' .gitignore && ! grep -qxF '/secrets/' .gitignore; then
        log_msg "[WARN] secrets/ is NOT listed in .gitignore — add 'secrets/' before committing anything."
    fi
    if [[ -f "$SECRET_FILE" ]]; then
        log_msg "[INFO] $SECRET_FILE already exists; refusing to overwrite (mode=$(stat -c '%a' "$SECRET_FILE"))."
    else
        umask 077
        openssl rand -base64 36 | tr -d '\n' > "$SECRET_FILE"
        chmod 600 "$SECRET_FILE"
        log_msg "[INFO] Created $SECRET_FILE (mode=0600, value NOT printed)."
    fi
fi
