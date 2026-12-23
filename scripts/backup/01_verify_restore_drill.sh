#!/usr/bin/env bash
# ==============================================================================
# Isolated Schema Backup & Restore Drill (Part 19 #17)
# Dumps schema-only (read-only pg_dump) from citus_master, restores into a
# disposable DB (isp_restore_drill) on isp_test_citus ONLY, verifies table and
# RLS policy/flag parity, and cleanly drops ONLY isp_restore_drill.
# ==============================================================================
set -Eeuo pipefail

SOURCE_CONTAINER="${SOURCE_CONTAINER:-citus_master}"
SOURCE_USER="${SOURCE_USER:-isp_admin}"
SOURCE_DB="${SOURCE_DB:-isp_bss_oss}"

TARGET_CONTAINER="${TARGET_CONTAINER:-isp_test_citus}"
TARGET_SUPERUSER="${TARGET_SUPERUSER:-isp_test}"
readonly DRILL_DB="isp_restore_drill"

CMD_TIMEOUT="${CMD_TIMEOUT:-120}"
DRY_RUN=0
TS="$(date -u +%Y%m%d_%H%M%S)"
DUMP_FILE="/tmp/restore_drill_${TS}.sql"
DB_CREATED=0

usage() {
    cat <<EOF
Usage: $(basename "$0") [--help] [--dry-run]

Runs a non-destructive schema-only backup & restore drill:
  1. Read-only pg_dump --schema-only --no-owner --no-acl from ${SOURCE_CONTAINER}/${SOURCE_DB}
     to /tmp/restore_drill_<ts>.sql (chmod 600).
  2. Creates disposable DB '${DRILL_DB}' on ${TARGET_CONTAINER} ONLY.
  3. Restores schema dump into '${DRILL_DB}' and compares public table count,
     RLS policy count, relrowsecurity count, and relforcerowsecurity count.
  4. Cleanly drops ONLY '${DRILL_DB}' on exit (never touches isp_bss_oss or ${SOURCE_CONTAINER}).

Environment overrides:
  SOURCE_CONTAINER (default: citus_master)
  SOURCE_USER      (default: isp_admin)
  SOURCE_DB        (default: isp_bss_oss)
  TARGET_CONTAINER (default: isp_test_citus)
  TARGET_SUPERUSER (default: isp_test)
  CMD_TIMEOUT      (default: 120 seconds)
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        -h|--help)
            usage
            exit 0
            ;;
        --dry-run)
            DRY_RUN=1
            shift
            ;;
        *)
            echo "ERROR: Unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

# Safety guards: refuse unsafe target/DB combinations.
if [[ "$DRILL_DB" != "isp_restore_drill" ]]; then
    echo "FATAL: Refusing to operate on non-drill database name." >&2
    exit 3
fi
if [[ "$TARGET_CONTAINER" == "$SOURCE_CONTAINER" ]]; then
    echo "FATAL: TARGET_CONTAINER must not equal SOURCE_CONTAINER (${SOURCE_CONTAINER})." >&2
    exit 3
fi
if ! command -v docker >/dev/null 2>&1; then
    echo "FATAL: docker CLI is required." >&2
    exit 4
fi
if ! command -v timeout >/dev/null 2>&1; then
    echo "FATAL: timeout utility is required." >&2
    exit 4
fi

cleanup() {
    local rc=$?
    if [[ "$DRY_RUN" -eq 0 && "$DB_CREATED" -eq 1 ]]; then
        timeout "$CMD_TIMEOUT" docker exec "$TARGET_CONTAINER" \
            psql -U "$TARGET_SUPERUSER" -d postgres -v ON_ERROR_STOP=1 -q \
            -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '${DRILL_DB}' AND pid <> pg_backend_pid();" \
            >/dev/null 2>&1 || true
        timeout "$CMD_TIMEOUT" docker exec "$TARGET_CONTAINER" \
            psql -U "$TARGET_SUPERUSER" -d postgres -v ON_ERROR_STOP=1 -q \
            -c "DROP DATABASE IF EXISTS ${DRILL_DB};" \
            >/dev/null 2>&1 || true
        echo "CLEANUP: Dropped disposable DB '${DRILL_DB}' on ${TARGET_CONTAINER}."
    fi
    return "$rc"
}
trap cleanup EXIT

query_counts() {
    local container="$1"
    local user="$2"
    local db="$3"
    timeout "$CMD_TIMEOUT" docker exec "$container" \
        psql -U "$user" -d "$db" -tAq -v ON_ERROR_STOP=1 -c "
        SELECT
            (SELECT count(*) FROM pg_tables WHERE schemaname = 'public') || '|' ||
            (SELECT count(*) FROM pg_policies WHERE schemaname = 'public') || '|' ||
            (SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relrowsecurity) || '|' ||
            (SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relforcerowsecurity);
        "
}

if [[ "$DRY_RUN" -eq 1 ]]; then
    echo "[DRY-RUN] Would dump schema-only from ${SOURCE_CONTAINER} (${SOURCE_USER}/${SOURCE_DB}) -> ${DUMP_FILE} (0600)"
    echo "[DRY-RUN] Would CREATE DATABASE ${DRILL_DB} on ${TARGET_CONTAINER} (as ${TARGET_SUPERUSER})"
    echo "[DRY-RUN] Would restore dump into ${DRILL_DB} and compare table/RLS/policy counts"
    echo "[DRY-RUN] Would DROP DATABASE IF EXISTS ${DRILL_DB} on ${TARGET_CONTAINER} (isp_bss_oss untouched)"
    exit 0
fi

START_EPOCH="$(date +%s)"

echo "[1/4] Dumping schema-only (read-only) from ${SOURCE_CONTAINER}/${SOURCE_DB} -> ${DUMP_FILE}"
(
    umask 077
    timeout "$CMD_TIMEOUT" docker exec "$SOURCE_CONTAINER" \
        pg_dump -U "$SOURCE_USER" -d "$SOURCE_DB" \
        --schema-only --no-owner --no-acl --no-comments \
        > "$DUMP_FILE"
)
chmod 600 "$DUMP_FILE"
DUMP_BYTES="$(wc -c < "$DUMP_FILE")"
echo "      Dump size: ${DUMP_BYTES} bytes"

SRC_COUNTS="$(query_counts "$SOURCE_CONTAINER" "$SOURCE_USER" "$SOURCE_DB")"
IFS='|' read -r SRC_TABLES SRC_POLICIES SRC_RLS_EN SRC_RLS_FORCE <<< "$SRC_COUNTS"
echo "      Source (${SOURCE_CONTAINER}): tables=${SRC_TABLES} rls_policies=${SRC_POLICIES} rls_enabled=${SRC_RLS_EN} rls_forced=${SRC_RLS_FORCE}"

echo "[2/4] Creating disposable DB '${DRILL_DB}' on ${TARGET_CONTAINER}"
timeout "$CMD_TIMEOUT" docker exec "$TARGET_CONTAINER" \
    psql -U "$TARGET_SUPERUSER" -d postgres -v ON_ERROR_STOP=1 -q \
    -c "DROP DATABASE IF EXISTS ${DRILL_DB};" \
    -c "CREATE DATABASE ${DRILL_DB};"
DB_CREATED=1

# Ensure policy-referenced app roles exist as NOLOGIN stubs on the isolated drill target only.
timeout "$CMD_TIMEOUT" docker exec "$TARGET_CONTAINER" \
    psql -U "$TARGET_SUPERUSER" -d "$DRILL_DB" -v ON_ERROR_STOP=1 -q \
    -c "DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'isp_app') THEN CREATE ROLE isp_app NOLOGIN NOSUPERUSER NOBYPASSRLS; END IF; IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'freeradius_app') THEN CREATE ROLE freeradius_app NOLOGIN NOSUPERUSER NOBYPASSRLS; END IF; END \$\$;"

echo "[3/4] Restoring schema dump into ${TARGET_CONTAINER}/${DRILL_DB}"
RESTORE_LOG="/tmp/restore_drill_${TS}.log"
if ! (
    umask 077
    timeout "$CMD_TIMEOUT" docker exec -i "$TARGET_CONTAINER" \
        psql -U "$TARGET_SUPERUSER" -d "$DRILL_DB" -v ON_ERROR_STOP=1 -q \
        < "$DUMP_FILE" > "$RESTORE_LOG" 2>&1
); then
    chmod 600 "$RESTORE_LOG" 2>/dev/null || true
    echo "FAIL: Restore failed (log: ${RESTORE_LOG}):" >&2
    tail -n 15 "$RESTORE_LOG" >&2 || true
    exit 1
fi
chmod 600 "$RESTORE_LOG"

echo "[4/4] Verifying table and RLS counts"
DST_COUNTS="$(query_counts "$TARGET_CONTAINER" "$TARGET_SUPERUSER" "$DRILL_DB")"
IFS='|' read -r DST_TABLES DST_POLICIES DST_RLS_EN DST_RLS_FORCE <<< "$DST_COUNTS"
echo "      Restored (${DRILL_DB}): tables=${DST_TABLES} rls_policies=${DST_POLICIES} rls_enabled=${DST_RLS_EN} rls_forced=${DST_RLS_FORCE}"

END_EPOCH="$(date +%s)"
ELAPSED="$((END_EPOCH - START_EPOCH))"

if [[ "$SRC_COUNTS" != "$DST_COUNTS" ]]; then
    echo "FAIL: Parity mismatch! source=${SRC_COUNTS} restored=${DST_COUNTS} elapsed=${ELAPSED}s" >&2
    exit 1
fi

echo "PASS: Backup & restore drill verified (tables=${DST_TABLES}, rls_policies=${DST_POLICIES}, rls_enabled=${DST_RLS_EN}, rls_forced=${DST_RLS_FORCE}, elapsed=${ELAPSED}s, dump=${DUMP_FILE})"
