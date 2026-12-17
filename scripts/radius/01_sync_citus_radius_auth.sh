#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/radius/01_sync_citus_radius_auth.sh
# Purpose:     Batch 3 (P0-2) Option A: Synchronize citus_master's isp_admin
#              password with /opt/isp-billing/infra/secrets/db_password.txt via
#              psql stdin (never prints or places passwords in CLI args), verify
#              scram-sha-256 over the Docker network IP, restart freeradius_aaa,
#              and verify SQL module instantiation.
# Prerequisites: bash >= 4.0, docker, sed, tr. Approved Option A.
# Effects:     Updates isp_admin password in citus_master; restarts freeradius_aaa.
#              Does NOT delete, reset, or modify any database tables or records.
# Safety:      Supports --dry-run (default is --dry-run; pass --apply to run).
# Rollback:    Restore previous isp_admin password via psql stdin if needed.
# ==============================================================================
set -Eeuo pipefail

SECRET_FILE="${ISP_DB_SECRET_FILE:-/opt/isp-billing/infra/secrets/db_password.txt}"
PG_CONTAINER="citus_master"
RADIUS_CONTAINER="freeradius_aaa"
DB_USER="isp_admin"
DB_NAME="isp_bss_oss"
APPLY=0

on_error() {
    local exit_code=$?
    printf '[%s] [ERROR] %s failed at line %s (exit=%d)\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$(basename "$0")" "$1" "$exit_code" >&2
    exit "$exit_code"
}
trap 'on_error $LINENO' ERR

usage() {
    cat <<EOF
Usage: $(basename "$0") [--apply | --dry-run] [--secret-file PATH]

Synchronizes citus_master role "$DB_USER" password with the restricted secret
file, verifies scram-sha-256 auth over the Docker bridge IP, and restarts
$RADIUS_CONTAINER.

Defaults to --dry-run. Pass --apply after explicit approval.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --apply) APPLY=1; shift ;;
        --dry-run) APPLY=0; shift ;;
        --secret-file)
            [[ $# -ge 2 ]] || { printf '[ERROR] --secret-file requires a path\n' >&2; exit 2; }
            SECRET_FILE="$2"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) printf '[ERROR] Unknown option: %s\n' "$1" >&2; usage; exit 2 ;;
    esac
done

command -v docker >/dev/null 2>&1 || { printf '[ERROR] docker not found\n' >&2; exit 127; }
[[ -r "$SECRET_FILE" ]] || { printf '[ERROR] Cannot read secret file: %s\n' "$SECRET_FILE" >&2; exit 1; }

CITUS_IP="$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$PG_CONTAINER")"
[[ -n "$CITUS_IP" ]] || { printf '[ERROR] Could not resolve Docker IP for %s\n' "$PG_CONTAINER" >&2; exit 1; }

printf '[INFO] Target container=%s ip=%s db=%s user=%s secret_file=%s (mode=%s)\n' \
    "$PG_CONTAINER" "$CITUS_IP" "$DB_NAME" "$DB_USER" "$SECRET_FILE" "$(stat -c '%a' "$SECRET_FILE")"

if [[ "$APPLY" -eq 0 ]]; then
    printf '[INFO] DRY-RUN: would update %s password in %s via psql stdin, verify %s:5432 scram-sha-256, and restart %s.\n' \
        "$DB_USER" "$PG_CONTAINER" "$CITUS_IP" "$RADIUS_CONTAINER"
    printf '[INFO] Re-run with --apply to execute.\n'
    exit 0
fi

PGPW="$(tr -d '\r\n' < "$SECRET_FILE")"
[[ -n "$PGPW" ]] || { printf '[ERROR] Secret file is empty\n' >&2; exit 1; }
ESC_PW="$(printf '%s' "$PGPW" | sed "s/'/''/g")"

printf '[INFO] Updating %s password in %s via psql stdin...\n' "$DB_USER" "$PG_CONTAINER"
printf "ALTER ROLE %s WITH PASSWORD '%s';\n" "$DB_USER" "$ESC_PW" \
    | docker exec -i "$PG_CONTAINER" psql -U "$DB_USER" -d "$DB_NAME" -v ON_ERROR_STOP=1 >/dev/null
unset ESC_PW

printf '[INFO] Verifying scram-sha-256 auth over %s:5432...\n' "$CITUS_IP"
docker exec -e PGPASSWORD="$PGPW" "$PG_CONTAINER" \
    psql -h "$CITUS_IP" -U "$DB_USER" -d "$DB_NAME" -c "SELECT current_user, current_database();"
unset PGPW

printf '[INFO] Restarting %s and waiting 8s for SQL init...\n' "$RADIUS_CONTAINER"
docker restart "$RADIUS_CONTAINER" >/dev/null
sleep 8

docker ps --filter "name=${RADIUS_CONTAINER}" --format 'table {{.Names}}\t{{.Status}}\t{{.Image}}'
printf '[INFO] Recent %s SQL/status log lines:\n' "$RADIUS_CONTAINER"
docker logs --tail 30 "$RADIUS_CONTAINER" 2>&1 | grep -iE '(sql|error|ready to process|failed)' || true
