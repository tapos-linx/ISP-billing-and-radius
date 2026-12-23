#!/usr/bin/env bash
# ==============================================================================
# P0-14 Disposable 3-Node Citus 12.1.3 Distributed-Table RLS Dry-Run Script
# Safety Class: Category A (strictly isolated ephemeral containers & network;
# zero host port bindings, zero shared volumes, zero references to live nodes)
# ==============================================================================
set -Eeuo pipefail
umask 077

CITUS_IMAGE="${CITUS_IMAGE:-citusdata/citus:12.1.3-alpine}"
DRYRUN_NET="${DRYRUN_NET:-p0_14_dryrun_net}"
DRYRUN_MASTER="${DRYRUN_MASTER:-p0_14_dryrun_master}"
DRYRUN_W1="${DRYRUN_W1:-p0_14_dryrun_w1}"
DRYRUN_W2="${DRYRUN_W2:-p0_14_dryrun_w2}"
DRYRUN_DB="${DRYRUN_DB:-p0_14_dryrun_db}"
CMD_TIMEOUT="${CMD_TIMEOUT:-60}"
LOG_FILE="${LOG_FILE:-}"
DRY_RUN=0
PASS_FILE=""

usage() {
    cat <<EOF
Usage: $(basename "$0") [--help] [--dry-run] [--log-file PATH]

Spins up a completely isolated, ephemeral 3-node ${CITUS_IMAGE} cluster
on a private Docker network (${DRYRUN_NET}; zero host port bindings, zero shared
volumes, never touches live cluster nodes) to test fail-closed ENABLE + FORCE
ROW LEVEL SECURITY policy variants across:
  - subscribers_dryrun  (hash-distributed on tenant_id)
  - radcheck_dryrun     (hash-distributed on username, with tenant_id column)
  - ref_dryrun          (Citus reference table, with tenant_id column)

Tests:
  - Exact Citus failure point (ENABLE RLS vs FORCE RLS vs CREATE POLICY)
  - Variant A: nullif(current_setting('app.current_tenant_id', true), '') IS NOT NULL
               AND tenant_id::text = current_setting('app.current_tenant_id', true)
  - Variant B: NULLIF-free current_setting IS NOT NULL AND <> '' AND tenant_id::text = ...
  - Variant C1: COALESCE(NULLIF(current_setting(...), '')::integer, -1)
  - Variant C2: simple tenant_id = current_setting(...)::integer (+ run_command_on_shards)
  - End-to-end isp_app (NOSUPERUSER NOBYPASSRLS) SELECT/INSERT(42501)/UPDATE/DELETE
    isolation proofs and worker shard pg_class / pg_policies verification.

An EXIT trap ALWAYS removes all p0_14_dryrun_* containers, network, and temp files.

Environment overrides:
  CITUS_IMAGE   (default: citusdata/citus:12.1.3-alpine)
  CMD_TIMEOUT   (default: 60 seconds)
  LOG_FILE      (optional output log path; written with umask 077)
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

for bin in docker openssl timeout; do
    if ! command -v "$bin" >/dev/null 2>&1; then
        echo "FATAL: Required dependency '$bin' is not installed." >&2
        exit 4
    fi
done

if [[ "$DRY_RUN" -eq 1 ]]; then
    cat <<EOF
[DRY-RUN] Would create isolated Docker network '${DRYRUN_NET}' (no host ports, no shared volumes).
[DRY-RUN] Would launch 3 ephemeral '${CITUS_IMAGE}' containers:
          ${DRYRUN_MASTER}, ${DRYRUN_W1}, ${DRYRUN_W2} (DB: ${DRYRUN_DB}).
[DRY-RUN] Would create non-super/non-BYPASSRLS role 'isp_app' + pg_dist_authinfo,
          seed subscribers_dryrun (tenant_id), radcheck_dryrun (username), ref_dryrun (reference).
[DRY-RUN] Would test ENABLE RLS, FORCE RLS, and CREATE POLICY Variants A, B, C1, C2
          (+ manual shard propagation if auto-propagation fails), verify isp_app worker
          isolation (unset=0, GUC=1, cross-tenant INSERT 42501, scoped UPDATE/DELETE),
          and remove all p0_14_dryrun_* containers/network via EXIT trap.
[DRY-RUN] Log file: ${LOG_FILE:-<stdout only>}
EOF
    exit 0
fi

cleanup() {
    local rc=$?
    set +e
    docker rm -f "$DRYRUN_MASTER" "$DRYRUN_W1" "$DRYRUN_W2" >/dev/null 2>&1 || true
    docker network rm "$DRYRUN_NET" >/dev/null 2>&1 || true
    if [[ -n "$PASS_FILE" && -f "$PASS_FILE" ]]; then
        rm -f "$PASS_FILE"
    fi
    exit "$rc"
}
trap cleanup EXIT

if [[ -n "$LOG_FILE" ]]; then
    mkdir -p "$(dirname "$LOG_FILE")"
    touch "$LOG_FILE"
    chmod 600 "$LOG_FILE"
    exec > >(tee "$LOG_FILE") 2>&1
fi

log() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*"
}

psql_node() {
    local node="$1"
    local user="$2"
    shift 2
    timeout "$CMD_TIMEOUT" docker exec "$node" psql -U "$user" -d "$DRYRUN_DB" -X -At -v ON_ERROR_STOP=1 "$@" </dev/null
}

psql_node_stdin() {
    local node="$1"
    local user="$2"
    shift 2
    timeout "$CMD_TIMEOUT" docker exec -i "$node" psql -U "$user" -d "$DRYRUN_DB" -X -At -v ON_ERROR_STOP=1 "$@"
}

psql_node_allow_err() {
    local node="$1"
    local user="$2"
    shift 2
    timeout "$CMD_TIMEOUT" docker exec "$node" psql -U "$user" -d "$DRYRUN_DB" -X -At "$@" </dev/null 2>&1 || true
}

psql_node_stdin_allow_err() {
    local node="$1"
    local user="$2"
    shift 2
    timeout "$CMD_TIMEOUT" docker exec -i "$node" psql -U "$user" -d "$DRYRUN_DB" -X -At "$@" 2>&1 || true
}

wait_pg_ready() {
    local node="$1"
    local i
    for i in $(seq 1 40); do
        if docker exec "$node" pg_isready -U postgres -d "$DRYRUN_DB" >/dev/null 2>&1 \
            && docker exec "$node" psql -U postgres -d "$DRYRUN_DB" -X -Atc "SELECT 1;" >/dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    log "FATAL: Timed out waiting for ${node} PostgreSQL readiness."
    exit 5
}

# Ephemeral credentials (never printed or logged)
SUPER_PASS="$(openssl rand -hex 16)"
APP_PASS="$(openssl rand -hex 16)"
PASS_FILE="$(mktemp)"
chmod 600 "$PASS_FILE"
printf 'POSTGRES_PASSWORD=%s\n' "$SUPER_PASS" > "$PASS_FILE"

log "=== P0-14 Disposable 3-Node Citus 12.1.3 Distributed-RLS Dry-Run ==="
log "Image: ${CITUS_IMAGE} | Network: ${DRYRUN_NET} (internal-only, zero host ports)"

# Defensive pre-clean of any stale dry-run leftovers only
docker rm -f "$DRYRUN_MASTER" "$DRYRUN_W1" "$DRYRUN_W2" >/dev/null 2>&1 || true
docker network rm "$DRYRUN_NET" >/dev/null 2>&1 || true

docker network create --internal "$DRYRUN_NET" >/dev/null

for node in "$DRYRUN_MASTER" "$DRYRUN_W1" "$DRYRUN_W2"; do
    docker run -d \
        --name "$node" \
        --network "$DRYRUN_NET" \
        --env-file "$PASS_FILE" \
        -e "POSTGRES_DB=${DRYRUN_DB}" \
        -e "POSTGRES_HOST_AUTH_METHOD=trust" \
        --tmpfs /var/lib/postgresql/data:rw,size=512m \
        "$CITUS_IMAGE" >/dev/null
done

# Note: POSTGRES_HOST_AUTH_METHOD=trust is strictly scoped to this --internal
# ephemeral network with zero host ports so tests never pass passwords via argv.
for node in "$DRYRUN_MASTER" "$DRYRUN_W1" "$DRYRUN_W2"; do
    wait_pg_ready "$node"
done

log "All 3 disposable nodes ready."

# Initialize Citus extension, version check, and topology
for node in "$DRYRUN_MASTER" "$DRYRUN_W1" "$DRYRUN_W2"; do
    psql_node "$node" postgres -c "CREATE EXTENSION IF NOT EXISTS citus;" >/dev/null
    log "Node ${node}: $(psql_node "$node" postgres -c "SELECT current_setting('server_version') || ' | ' || citus_version();")"
done

psql_node_stdin "$DRYRUN_MASTER" postgres <<SQL >/dev/null
SELECT citus_set_coordinator_host('${DRYRUN_MASTER}', 5432);
SELECT citus_add_node('${DRYRUN_W1}', 5432);
SELECT citus_add_node('${DRYRUN_W2}', 5432);
SQL

log "Active cluster nodes:"
psql_node "$DRYRUN_MASTER" postgres -c "SELECT nodeid, nodename, nodeport, noderole, isactive FROM pg_dist_node ORDER BY nodeid;"

# Create non-superuser, non-BYPASSRLS role isp_app on coordinator (Citus auto-propagates to workers) + pg_dist_authinfo
printf "CREATE ROLE isp_app LOGIN NOSUPERUSER NOBYPASSRLS PASSWORD '%s';\n" "$APP_PASS" \
    | psql_node_stdin "$DRYRUN_MASTER" postgres >/dev/null

for node in "$DRYRUN_W1" "$DRYRUN_W2"; do
    log "Worker ${node} isp_app role: $(psql_node "$node" postgres -c "SELECT rolname, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = 'isp_app';")"
done

printf "INSERT INTO pg_dist_authinfo (nodeid, rolename, authinfo) VALUES (0, 'isp_app', 'password=%s') ON CONFLICT (nodeid, rolename) DO UPDATE SET authinfo = EXCLUDED.authinfo;\n" "$APP_PASS" \
    | psql_node_stdin "$DRYRUN_MASTER" postgres >/dev/null

unset SUPER_PASS APP_PASS

# Create representative tables & seed tenant 1 and tenant 2 rows
psql_node_stdin "$DRYRUN_MASTER" postgres <<SQL >/dev/null
SET citus.shard_count = 4;

CREATE TABLE public.subscribers_dryrun (
    id bigserial NOT NULL,
    tenant_id integer NOT NULL,
    username text NOT NULL,
    status text NOT NULL DEFAULT 'active',
    PRIMARY KEY (tenant_id, id)
);
SELECT create_distributed_table('public.subscribers_dryrun', 'tenant_id');

CREATE TABLE public.radcheck_dryrun (
    id bigserial NOT NULL,
    tenant_id integer NOT NULL,
    username text NOT NULL,
    attribute text NOT NULL DEFAULT 'Cleartext-Password',
    value text NOT NULL,
    PRIMARY KEY (username, id)
);
SELECT create_distributed_table('public.radcheck_dryrun', 'username');

CREATE TABLE public.ref_dryrun (
    id serial PRIMARY KEY,
    tenant_id integer NOT NULL,
    name text NOT NULL
);
SELECT create_reference_table('public.ref_dryrun');

INSERT INTO public.subscribers_dryrun (tenant_id, username, status) VALUES
    (1, 't1_alice', 'active'),
    (1, 't1_bob', 'active'),
    (2, 't2_carol', 'active'),
    (2, 't2_dave', 'active');

INSERT INTO public.radcheck_dryrun (tenant_id, username, value) VALUES
    (1, 't1_alice', 'redacted_1'),
    (1, 't1_bob', 'redacted_2'),
    (2, 't2_carol', 'redacted_3'),
    (2, 't2_dave', 'redacted_4');

INSERT INTO public.ref_dryrun (tenant_id, name) VALUES
    (1, 't1_plan_a'),
    (2, 't2_plan_b');

GRANT SELECT, INSERT, UPDATE, DELETE ON public.subscribers_dryrun, public.radcheck_dryrun, public.ref_dryrun TO isp_app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO isp_app;
SQL

log "Baseline table distribution & propagate_set_commands:"
psql_node "$DRYRUN_MASTER" postgres -c "SELECT table_name, citus_table_type, distribution_column, shard_count FROM citus_tables ORDER BY table_name;"
log "citus.propagate_set_commands = $(psql_node "$DRYRUN_MASTER" postgres -c "SHOW citus.propagate_set_commands;")"

run_isolation_proof() {
    local tbl="$1"
    local variant="$2"
    local insert_sql=""
    case "$tbl" in
        subscribers_dryrun)
            insert_sql="INSERT INTO public.subscribers_dryrun (tenant_id, username, status) VALUES (2, 't2_evil', 'active');"
            ;;
        radcheck_dryrun)
            insert_sql="INSERT INTO public.radcheck_dryrun (tenant_id, username, value) VALUES (2, 't2_evil', 'redacted');"
            ;;
        ref_dryrun)
            insert_sql="INSERT INTO public.ref_dryrun (tenant_id, name) VALUES (2, 't2_evil');"
            ;;
    esac

    log "--- Isolation proof [${variant}] on ${tbl} as isp_app ---"
    log "  GUC unset SELECT count: $(psql_node_allow_err "$DRYRUN_MASTER" isp_app -c "SELECT count(*) FROM public.${tbl};")"

    local guc1_out
    guc1_out="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" isp_app <<SQL
BEGIN;
SELECT set_config('app.current_tenant_id', '1', true);
SELECT 't1_visible=' || count(*) FROM public.${tbl};
SELECT 'leaked=' || count(*) FILTER (WHERE tenant_id <> 1) FROM public.${tbl};
ROLLBACK;
SQL
)"
    log "  GUC='1' SELECT (via set_config): $(printf '%s' "$guc1_out" | tr '\n' ' ')"

    local guc1_setlocal
    guc1_setlocal="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" isp_app <<SQL
BEGIN;
SET LOCAL app.current_tenant_id = '1';
SELECT 't1_visible=' || count(*) FROM public.${tbl};
ROLLBACK;
SQL
)"
    log "  GUC='1' SELECT (SET LOCAL, propagate=none): $(printf '%s' "$guc1_setlocal" | tr '\n' ' ')"

    local guc1_prop_setlocal
    guc1_prop_setlocal="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" isp_app <<SQL
BEGIN;
SET LOCAL citus.propagate_set_commands = 'local';
SET LOCAL app.current_tenant_id = '1';
SELECT 't1_visible=' || count(*) FROM public.${tbl};
SELECT 'leaked=' || count(*) FILTER (WHERE tenant_id <> 1) FROM public.${tbl};
ROLLBACK;
SQL
)"
    log "  GUC='1' SELECT (SET LOCAL, propagate=local): $(printf '%s' "$guc1_prop_setlocal" | tr '\n' ' ')"

    local guc1_prop_setcfg
    guc1_prop_setcfg="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" isp_app <<SQL
BEGIN;
SELECT set_config('citus.propagate_set_commands', 'local', true);
SELECT set_config('app.current_tenant_id', '1', true);
SELECT 't1_visible=' || count(*) FROM public.${tbl};
SELECT 'leaked=' || count(*) FILTER (WHERE tenant_id <> 1) FROM public.${tbl};
ROLLBACK;
SQL
)"
    log "  GUC='1' SELECT (set_config, propagate=local): $(printf '%s' "$guc1_prop_setcfg" | tr '\n' ' ')"

    local insert_out
    insert_out="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" isp_app <<SQL
\set VERBOSITY verbose
BEGIN;
SET LOCAL citus.propagate_set_commands = 'local';
SET LOCAL app.current_tenant_id = '1';
${insert_sql}
ROLLBACK;
SQL
)"
    log "  GUC='1' cross-tenant INSERT(tenant_id=2): $(printf '%s' "$insert_out" | grep -E 'ERROR:|42501|SQLSTATE' | tr '\n' ' ' || printf '%s' "$insert_out" | tr '\n' ' ')"

    local upd_del_out=""
    if [[ "$tbl" == "subscribers_dryrun" ]]; then
        upd_del_out="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" isp_app <<SQL
BEGIN;
SET LOCAL citus.propagate_set_commands = 'local';
SET LOCAL app.current_tenant_id = '1';
UPDATE public.${tbl} SET status = 'tampered' WHERE tenant_id = 2;
DELETE FROM public.${tbl} WHERE tenant_id = 2;
ROLLBACK;
SQL
)"
    else
        upd_del_out="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" isp_app <<SQL
BEGIN;
SET LOCAL citus.propagate_set_commands = 'local';
SET LOCAL app.current_tenant_id = '1';
UPDATE public.${tbl} SET tenant_id = 1 WHERE tenant_id = 2;
DELETE FROM public.${tbl} WHERE tenant_id = 2;
ROLLBACK;
SQL
)"
    fi
    log "  GUC='1' cross-tenant UPDATE/DELETE: $(printf '%s' "$upd_del_out" | tr '\n' ' ')"

    # Verify tenant 2 rows remain completely untouched
    log "  Post-proof isp_admin total/t2 rows: $(psql_node "$DRYRUN_MASTER" postgres -c "SELECT count(*) || '/' || count(*) FILTER (WHERE tenant_id = 2) FROM public.${tbl};")"

    # Check shard flags & policies across all nodes (table relkind 'r'/'p' only)
    local node_info
    for cnode in "$DRYRUN_MASTER" "$DRYRUN_W1" "$DRYRUN_W2"; do
        node_info="$(psql_node_allow_err "$cnode" postgres -c "SELECT c.relname, c.relrowsecurity, c.relforcerowsecurity, (SELECT count(*) FROM pg_policies p WHERE p.schemaname = 'public' AND p.tablename = c.relname) AS pols FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind IN ('r','p') AND c.relname ~ '^${tbl}_[0-9]+$' ORDER BY c.relname;")"
        log "  Node ${cnode} shards (${tbl}): $(printf '%s' "${node_info:-<none>}" | tr '\n' ' ')"
    done
}

test_policy_variant() {
    local variant="$1"
    local expr="$2"
    local manual_shards="${3:-0}"
    local tbl out

    log ""
    log "=== Testing ${variant} (manual_shards=${manual_shards}) ==="
    log "Expression: ${expr}"

    for tbl in subscribers_dryrun radcheck_dryrun ref_dryrun; do
        # Reset table RLS state cleanly before each variant (separate commands for Citus)
        psql_node "$DRYRUN_MASTER" postgres \
            -c "DROP POLICY IF EXISTS tenant_rls ON public.${tbl};" >/dev/null 2>&1 || true
        psql_node "$DRYRUN_MASTER" postgres \
            -c "ALTER TABLE public.${tbl} NO FORCE ROW LEVEL SECURITY;" >/dev/null 2>&1 || true
        psql_node "$DRYRUN_MASTER" postgres \
            -c "ALTER TABLE public.${tbl} DISABLE ROW LEVEL SECURITY;" >/dev/null 2>&1 || true

        local en_out fr_out pol_out
        en_out="$(psql_node_allow_err "$DRYRUN_MASTER" postgres -c "ALTER TABLE public.${tbl} ENABLE ROW LEVEL SECURITY;")"
        if [[ -n "$en_out" && "$en_out" != "ALTER TABLE" ]]; then
            log "  [${variant}] ${tbl} ENABLE RLS -> ${en_out}"
        else
            log "  [${variant}] ${tbl} ENABLE RLS -> OK"
        fi

        fr_out="$(psql_node_allow_err "$DRYRUN_MASTER" postgres -c "ALTER TABLE public.${tbl} FORCE ROW LEVEL SECURITY;")"
        if [[ -n "$fr_out" && "$fr_out" != "ALTER TABLE" ]]; then
            log "  [${variant}] ${tbl} FORCE RLS -> ${fr_out}"
        else
            log "  [${variant}] ${tbl} FORCE RLS -> OK"
        fi

        if [[ "$manual_shards" -eq 1 ]]; then
            psql_node_stdin "$DRYRUN_MASTER" postgres <<SQL >/dev/null 2>&1 || true
SET citus.enable_ddl_propagation = off;
DROP POLICY IF EXISTS tenant_rls ON public.${tbl};
SELECT run_command_on_shards('public.${tbl}', \$cmd\$DROP POLICY IF EXISTS tenant_rls ON %s\$cmd\$);
SET citus.enable_ddl_propagation = on;
SQL
            pol_out="$(psql_node_stdin_allow_err "$DRYRUN_MASTER" postgres <<SQL
SET citus.enable_ddl_propagation = off;
CREATE POLICY tenant_rls ON public.${tbl} FOR ALL USING (${expr}) WITH CHECK (${expr});
SELECT run_command_on_shards('public.${tbl}', \$cmd\$CREATE POLICY tenant_rls ON %s FOR ALL USING (${expr}) WITH CHECK (${expr})\$cmd\$);
SET citus.enable_ddl_propagation = on;
SQL
)"
            # Capture shard-level failure or success clearly
            if printf '%s' "$pol_out" | grep -q 'ERROR:'; then
                log "  [${variant}] ${tbl} CREATE POLICY (manual shards) -> FAIL: $(printf '%s' "$pol_out" | tr '\n' ' ')"
            else
                log "  [${variant}] ${tbl} CREATE POLICY (manual shards) -> OK: $(printf '%s' "$pol_out" | tr '\n' ' ')"
                run_isolation_proof "$tbl" "$variant"
            fi
        else
            out="$(psql_node_allow_err "$DRYRUN_MASTER" postgres -c "\\set VERBOSITY verbose" -c "CREATE POLICY tenant_rls ON public.${tbl} FOR ALL USING (${expr}) WITH CHECK (${expr});")"
            if printf '%s' "$out" | grep -q 'ERROR:'; then
                log "  [${variant}] ${tbl} CREATE POLICY -> FAIL: $(printf '%s' "$out" | tr '\n' ' ')"
            else
                log "  [${variant}] ${tbl} CREATE POLICY -> OK"
                run_isolation_proof "$tbl" "$variant"
            fi
        fi
    done
}

# Variant A — baseline expression currently used on the 27 local non-Citus tables
test_policy_variant "Variant_A_baseline" \
    "nullif(current_setting('app.current_tenant_id', true), '') IS NOT NULL AND tenant_id::text = current_setting('app.current_tenant_id', true)"

# Variant B — NULLIF-free expression
test_policy_variant "Variant_B_no_nullif" \
    "current_setting('app.current_tenant_id', true) IS NOT NULL AND current_setting('app.current_tenant_id', true) <> '' AND tenant_id::text = current_setting('app.current_tenant_id', true)"

# Variant C1 — COALESCE + NULLIF integer cast
test_policy_variant "Variant_C1_coalesce_int" \
    "tenant_id = COALESCE(NULLIF(current_setting('app.current_tenant_id', true), '')::integer, -1)"

# Variant C2 — Simplest integer equality (with explicit propagation check)
test_policy_variant "Variant_C2_simple_int" \
    "tenant_id = current_setting('app.current_tenant_id', true)::integer"

# Variant C3 — Manual shard propagation with citus.enable_ddl_propagation = off (NULLIF-free)
test_policy_variant "Variant_C3_manual_shards_no_nullif" \
    "current_setting('app.current_tenant_id', true) IS NOT NULL AND current_setting('app.current_tenant_id', true) <> '' AND tenant_id::text = current_setting('app.current_tenant_id', true)" \
    1

# Also check simple equality with manual shard propagation
test_policy_variant "Variant_C4_manual_shards_simple_int" \
    "tenant_id = current_setting('app.current_tenant_id', true)::integer" \
    1

log "=== Dry-Run Complete (EXIT trap will now remove all temporary containers & network) ==="
