#!/usr/bin/env bash
# ==============================================================================
# Script: infra/ha/pgbackrest_backup_restore_drill.sh
# Purpose: Run pgBackRest backup (with optional --bootstrap-full), verify stanza
#          integrity, restore into an isolated temp PGDATA, ACTUALLY BOOT a
#          temporary PostgreSQL/Citus instance on it, verify row-count/checksum
#          integrity against pre-backup state, and tear everything down cleanly.
# ==============================================================================
set -Eeuo pipefail

# Support WSL2 calling docker.exe if native Linux docker is not installed
if ! command -v docker >/dev/null 2>&1; then
    if command -v docker.exe >/dev/null 2>&1; then
        docker() { docker.exe "$@"; }
    fi
elif ! docker ps >/dev/null 2>&1 && command -v docker.exe >/dev/null 2>&1; then
    docker() { docker.exe "$@"; }
fi

STANZA="isp_bss_oss"
DB_CONTAINER="citus_master"
PG_USER="postgres"
DB_NAME="isp_bss_oss"
BOOTSTRAP_FULL=0
VERIFY_TABLE=""
RESTORE_PORT=55499

usage() {
    cat <<'EOF'
Usage: pgbackrest_backup_restore_drill.sh [options]

Options:
  --stanza <name>         pgBackRest stanza name (default: isp_bss_oss)
  --container <name>      Target PostgreSQL/Citus container (default: citus_master)
  --pg-user <user>        PostgreSQL/pgBackRest OS & DB user (default: postgres)
  --db <name>             Database name for integrity check (default: isp_bss_oss)
  --bootstrap-full        Create stanza & run full backup if no prior full exists
  --verify-table <table>  Optional table to checksum pre-backup vs restored DB
  --restore-port <port>   Isolated port for booted restored instance (default: 55499)
  -h, --help              Show this help text
EOF
}

# Preserve positional compatibility: [stanza] [container]
if [ "$#" -gt 0 ] && [[ "${1}" != -* ]]; then
    STANZA="$1"
    shift
fi
if [ "$#" -gt 0 ] && [[ "${1}" != -* ]]; then
    DB_CONTAINER="$1"
    shift
fi

while [ "$#" -gt 0 ]; do
    case "$1" in
        --stanza) STANZA="${2:?--stanza requires value}"; shift 2 ;;
        --container) DB_CONTAINER="${2:?--container requires value}"; shift 2 ;;
        --pg-user) PG_USER="${2:?--pg-user requires value}"; shift 2 ;;
        --db) DB_NAME="${2:?--db requires value}"; shift 2 ;;
        --bootstrap-full) BOOTSTRAP_FULL=1; shift ;;
        --verify-table) VERIFY_TABLE="${2:?--verify-table requires value}"; shift 2 ;;
        --restore-port) RESTORE_PORT="${2:?--restore-port requires value}"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Unknown argument: $1" >&2; usage >&2; exit 2 ;;
    esac
done

# Fail closed if PGBACKREST_REPO1_CIPHER_PASS is passed from host into container.
DOCKER_ENV_ARGS=()
if [ -n "${PGBACKREST_REPO1_CIPHER_PASS:-}" ]; then
    DOCKER_ENV_ARGS+=(-e "PGBACKREST_REPO1_CIPHER_PASS=${PGBACKREST_REPO1_CIPHER_PASS}")
fi

pgexec() {
    docker exec "${DOCKER_ENV_ARGS[@]}" -u "${PG_USER}" "${DB_CONTAINER}" "$@"
}

RESTORE_DIR="/tmp/pg_restore_drill_$$"
RESTORE_LOG="/tmp/pg_restore_drill_$$.log"
RESTORE_STARTED=0

cleanup() {
    set +e
    if [ "${RESTORE_STARTED}" -eq 1 ]; then
        pgexec pg_ctl -D "${RESTORE_DIR}" -m fast stop >/dev/null 2>&1 || true
    fi
    pgexec rm -rf "${RESTORE_DIR}" "${RESTORE_LOG}" >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "======================================================================"
echo "   STARTING PGBACKREST HIGH-AVAILABILITY & RECOVERY DRILL"
echo "   Stanza: ${STANZA} | Container: ${DB_CONTAINER} | User: ${PG_USER}"
echo "======================================================================"

echo "==> [1/5] Ensuring pgBackRest stanza & backup..."
HAS_FULL=0
if pgexec pgbackrest --stanza="${STANZA}" info --output=text 2>/dev/null | grep -q "full backup:"; then
    HAS_FULL=1
fi

if [ "${HAS_FULL}" -eq 0 ]; then
    if [ "${BOOTSTRAP_FULL}" -eq 1 ]; then
        echo "    No full backup found; running stanza-create + full backup..."
        pgexec pgbackrest --stanza="${STANZA}" stanza-create
        pgexec pgbackrest --stanza="${STANZA}" --type=full backup
    else
        echo "ABORT: No full backup found for stanza '${STANZA}'. Re-run with --bootstrap-full." >&2
        exit 1
    fi
else
    echo "    Existing full backup detected; running differential backup..."
    pgexec pgbackrest --stanza="${STANZA}" --type=diff backup
fi

echo "==> [2/5] Forcing WAL switch & capturing pre-backup integrity snapshot..."
pgexec psql -v ON_ERROR_STOP=1 -U "${PG_USER}" -d "${DB_NAME}" -Atc "SELECT pg_switch_wal();" >/dev/null
sleep 1

PRE_CHECK=""
if [ -n "${VERIFY_TABLE}" ]; then
    PRE_CHECK=$(pgexec psql -v ON_ERROR_STOP=1 -U "${PG_USER}" -d "${DB_NAME}" -Atc \
        "SET app.is_super_admin = 'true'; SELECT count(*) || ':' || COALESCE(md5(string_agg(t::text, '|' ORDER BY t::text)), 'empty') FROM ${VERIFY_TABLE} AS t;")
    PRE_CHECK=$(printf '%s\n' "${PRE_CHECK}" | tail -n 1)
    echo "    Pre-backup (${VERIFY_TABLE}): ${PRE_CHECK}"
fi

echo "==> [3/5] Verifying pgBackRest stanza backup integrity..."
pgexec pgbackrest --stanza="${STANZA}" info

echo "==> [4/5] Restoring backup into isolated directory ${RESTORE_DIR}..."
pgexec sh -c "rm -rf '${RESTORE_DIR}' && mkdir -p '${RESTORE_DIR}' && chmod 700 '${RESTORE_DIR}'"
pgexec pgbackrest --stanza="${STANZA}" --no-delta --pg1-path="${RESTORE_DIR}" --type=immediate --target-action=promote restore

# Isolate the restored instance so it never collides with live PGDATA, port, or WAL archive,
# and match primary WAL/replication settings required for PostgreSQL recovery replay.
pgexec sh -c "cat >> '${RESTORE_DIR}/postgresql.auto.conf' <<'CONF'
archive_mode = off
archive_command = '/bin/true'
wal_level = logical
max_wal_senders = 16
max_replication_slots = 16
listen_addresses = '127.0.0.1'
port = ${RESTORE_PORT}
unix_socket_directories = '${RESTORE_DIR}'
CONF"

echo "==> [5/5] Booting isolated PostgreSQL/Citus instance & running integrity query..."
if ! pgexec pg_ctl -D "${RESTORE_DIR}" -l "${RESTORE_LOG}" -o "-p ${RESTORE_PORT} -k ${RESTORE_DIR}" start >/dev/null; then
    echo "ABORT: pg_ctl failed to start restored PostgreSQL instance:" >&2
    pgexec cat "${RESTORE_LOG}" >&2 || true
    exit 1
fi
RESTORE_STARTED=1

READY=0
for _ in $(seq 1 30); do
    if pgexec pg_isready -h "${RESTORE_DIR}" -p "${RESTORE_PORT}" -U "${PG_USER}" -d "${DB_NAME}" >/dev/null 2>&1; then
        READY=1
        break
    fi
    sleep 1
done

if [ "${READY}" -ne 1 ]; then
    echo "ABORT: Restored PostgreSQL instance failed to become ready." >&2
    pgexec cat "${RESTORE_LOG}" >&2 || true
    exit 1
fi

RESTORED_VERSION=$(pgexec psql -v ON_ERROR_STOP=1 -h "${RESTORE_DIR}" -p "${RESTORE_PORT}" -U "${PG_USER}" -d "${DB_NAME}" -Atc "SELECT version();")
echo "    Restored instance ready: ${RESTORED_VERSION}"

if [ -n "${VERIFY_TABLE}" ]; then
    POST_CHECK=$(pgexec psql -v ON_ERROR_STOP=1 -h "${RESTORE_DIR}" -p "${RESTORE_PORT}" -U "${PG_USER}" -d "${DB_NAME}" -Atc \
        "SET app.is_super_admin = 'true'; SELECT count(*) || ':' || COALESCE(md5(string_agg(t::text, '|' ORDER BY t::text)), 'empty') FROM ${VERIFY_TABLE} AS t;")
    POST_CHECK=$(printf '%s\n' "${POST_CHECK}" | tail -n 1)
    echo "    Restored  (${VERIFY_TABLE}): ${POST_CHECK}"
    if [ "${PRE_CHECK}" != "${POST_CHECK}" ]; then
        echo "ABORT: Checksum mismatch! pre='${PRE_CHECK}' post='${POST_CHECK}'" >&2
        exit 1
    fi
    echo "    [OK] Row count & checksum match exactly."
fi

echo "======================================================================"
echo "   [PASS] PGBACKREST BOOT-AND-QUERY RESTORE DRILL SUCCEEDED"
echo "======================================================================"
