#!/usr/bin/env bash
# ==============================================================================
# P0-14 Read-Only Citus 12.1 Distributed-Table RLS & Sharding Audit Script
# Safety Class: Category A (strictly read-only SQL; zero DDL/DML/writes)
# ==============================================================================
set -Eeuo pipefail

SOURCE_CONTAINER="${SOURCE_CONTAINER:-citus_master}"
SOURCE_USER="${SOURCE_USER:-isp_admin}"
SOURCE_DB="${SOURCE_DB:-isp_bss_oss}"
CMD_TIMEOUT="${CMD_TIMEOUT:-60}"
LOG_FILE="${LOG_FILE:-}"
DRY_RUN=0

usage() {
    cat <<EOF
Usage: $(basename "$0") [--help] [--dry-run] [--log-file PATH]

Runs a strictly read-only Citus RLS, sharding, and legacy shadow-table audit
against ${SOURCE_CONTAINER}/${SOURCE_DB} (zero DDL, zero DML, zero secrets printed):
  1. Reports Citus version and active worker nodes (pg_dist_node).
  2. Summarizes public tables by type (distributed / reference / local_non_citus)
     with RLS enable, FORCE RLS, and policy counts.
  3. Lists every public table with partmethod, distribution column, colocation_id,
     shard count, RLS flags, policy count, total size, and estimated rows.
  4. Highlights local_non_citus tables that carry tenant_id without FORCE RLS.
  5. Reports exact row counts for radcheck/radreply/radpostauth (+ *_old) and
     billing_audit_logs.

Environment overrides:
  SOURCE_CONTAINER (default: citus_master)
  SOURCE_USER      (default: isp_admin)
  SOURCE_DB        (default: isp_bss_oss)
  CMD_TIMEOUT      (default: 60 seconds)
  LOG_FILE         (optional output log path; written with umask 077)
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
        --log-file)
            if [[ $# -lt 2 ]]; then
                echo "ERROR: --log-file requires a path argument." >&2
                exit 2
            fi
            LOG_FILE="$2"
            shift 2
            ;;
        *)
            echo "ERROR: Unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

for bin in docker timeout; do
    if ! command -v "$bin" >/dev/null 2>&1; then
        echo "FATAL: Required dependency '$bin' is not installed." >&2
        exit 4
    fi
done

if [[ "$DRY_RUN" -eq 1 ]]; then
    cat <<EOF
[DRY-RUN] Would run read-only psql audit inside container '${SOURCE_CONTAINER}'
          as user '${SOURCE_USER}' on database '${SOURCE_DB}' (timeout: ${CMD_TIMEOUT}s).
          SQL queries: SELECT-only against pg_dist_node, pg_class, pg_dist_partition,
          citus_tables, pg_policies, information_schema.columns, and COUNT(*) on
          radcheck/radreply/radpostauth (+ *_old) and billing_audit_logs.
          Log file: ${LOG_FILE:-<stdout only>}
          Zero DDL/DML/writes performed.
EOF
    exit 0
fi

# Verify container is running before invoking psql.
if ! timeout 10 docker inspect -f '{{.State.Running}}' "$SOURCE_CONTAINER" 2>/dev/null | grep -qx 'true'; then
    echo "FATAL: Container '${SOURCE_CONTAINER}' is not running." >&2
    exit 5
fi

# Sanity check psql receives a strictly read-only transaction.
run_audit() {
    echo "=== P0-14 Read-Only Citus RLS Audit ==="
    echo "Timestamp (UTC): $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "Target: ${SOURCE_CONTAINER} / ${SOURCE_DB} (user: ${SOURCE_USER}, mode: READ ONLY)"
    echo ""

    timeout "$CMD_TIMEOUT" docker exec -i "$SOURCE_CONTAINER" \
        psql -U "$SOURCE_USER" -d "$SOURCE_DB" -X -v ON_ERROR_STOP=1 -P pager=off <<'SQL'
SET default_transaction_read_only = on;

\echo '--- 1. Citus Version & Active Nodes ---'
SELECT citus_version();
SELECT nodeid, nodename, nodeport, isactive, shouldhaveshards
FROM pg_dist_node
ORDER BY nodeid;

\echo ''
\echo '--- 2. Summary by Citus Table Type ---'
SELECT
  COALESCE(ct.citus_table_type, 'local_non_citus') AS citus_type,
  count(*) AS table_count,
  count(*) FILTER (WHERE c.relrowsecurity) AS rls_on,
  count(*) FILTER (WHERE c.relforcerowsecurity) AS rls_force,
  COALESCE(sum(pol.cnt), 0)::int AS policy_count
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace
LEFT JOIN citus_tables ct ON ct.table_name = c.oid::regclass
LEFT JOIN (
  SELECT schemaname, tablename, count(*)::int AS cnt
  FROM pg_policies
  GROUP BY schemaname, tablename
) pol ON pol.schemaname = n.nspname AND pol.tablename = c.relname
WHERE n.nspname = 'public' AND c.relkind = 'r'
GROUP BY citus_type
ORDER BY citus_type;

\echo ''
\echo '--- 3. Full Public Table Inventory ---'
SELECT
  c.relname AS table_name,
  COALESCE(p.partmethod::text, 'local') AS partmethod,
  COALESCE(ct.citus_table_type, 'local_non_citus') AS citus_type,
  COALESCE(ct.distribution_column, '<none>') AS dist_col,
  COALESCE(ct.colocation_id::text, '-') AS coloc_id,
  COALESCE(ct.shard_count::text, '0') AS shards,
  c.relrowsecurity AS rls_on,
  c.relforcerowsecurity AS rls_force,
  COALESCE(pol.cnt, 0) AS policies,
  pg_size_pretty(pg_total_relation_size(c.oid)) AS total_size,
  c.reltuples::bigint AS est_rows
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace
LEFT JOIN pg_dist_partition p ON p.logicalrelid = c.oid
LEFT JOIN citus_tables ct ON ct.table_name = c.oid::regclass
LEFT JOIN (
  SELECT schemaname, tablename, count(*)::int AS cnt
  FROM pg_policies
  GROUP BY schemaname, tablename
) pol ON pol.schemaname = n.nspname AND pol.tablename = c.relname
WHERE n.nspname = 'public' AND c.relkind = 'r'
ORDER BY citus_type, c.relname;

\echo ''
\echo '--- 4. Local Non-Citus Tenant Tables Missing FORCE RLS ---'
SELECT
  c.relname AS table_name,
  c.relrowsecurity AS rls_on,
  c.relforcerowsecurity AS rls_force
FROM pg_class c
JOIN pg_namespace n ON n.oid = c.relnamespace
LEFT JOIN citus_tables ct ON ct.table_name = c.oid::regclass
WHERE n.nspname = 'public'
  AND c.relkind = 'r'
  AND ct.table_name IS NULL
  AND (NOT c.relrowsecurity OR NOT c.relforcerowsecurity)
  AND EXISTS (
    SELECT 1 FROM information_schema.columns col
    WHERE col.table_schema = 'public'
      AND col.table_name = c.relname
      AND col.column_name = 'tenant_id'
  )
ORDER BY c.relname;

\echo ''
\echo '--- 5. Exact Counts: AAA Shadow Tables & billing_audit_logs ---'
SELECT 'radcheck' AS table_name, count(*) AS exact_rows FROM radcheck
UNION ALL SELECT 'radcheck_old', count(*) FROM radcheck_old
UNION ALL SELECT 'radreply', count(*) FROM radreply
UNION ALL SELECT 'radreply_old', count(*) FROM radreply_old
UNION ALL SELECT 'radpostauth', count(*) FROM radpostauth
UNION ALL SELECT 'radpostauth_old', count(*) FROM radpostauth_old
UNION ALL SELECT 'billing_audit_logs', count(*) FROM billing_audit_logs;
SQL
}

if [[ -n "$LOG_FILE" ]]; then
    (
        umask 077
        run_audit | tee "$LOG_FILE"
    )
else
    run_audit
fi
