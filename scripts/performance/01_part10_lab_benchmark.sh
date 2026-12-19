#!/usr/bin/env bash
# ==============================================================================
# [ISOLATED LAB BENCHMARK — NOT PRODUCTION]
# Part 10 Category A Non-Destructive Lab Benchmark Harness
#
# Measures:
#   1. Local RADIUS Access-Accept P50/P95/P99 latency (read-only; never inserts
#      or deletes rows in citus_master; never prints passwords or shared secrets).
#   2. Local MFS webhook idempotency & reconnect/dunning timing via isolated
#      PHPUnit (WebhookSecurityTest + DunningLifecycleAndWalledGardenTest against
#      isp_test_citus / isp_test_redis).
#
# Existing heavy/mutating lab scripts (do NOT duplicate):
#   - scripts/benchmarks/run-carrier-benchmark.sh
#   - scripts/benchmark_reconnect_storm.py
# ==============================================================================
set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
BACKEND_DIR="${REPO_ROOT}/backend"

RADIUS_HOST="127.0.0.1"
RADIUS_PORT="1812"
RADIUS_CONTAINER="freeradius_aaa"
SAMPLES="20"
USERNAME=""
PASSWORD_FILE=""
SECRET_FILE=""
PHP_IMAGE="infra-laravel_app:latest"
CMD_TIMEOUT="120"
DRY_RUN=0
SKIP_RADIUS=0
SKIP_PHPUNIT=0

TS="$(date -u +%Y%m%d_%H%M%S)"
LOG_FILE="/tmp/part10_benchmark_${TS}.log"

usage() {
    cat <<EOF
[ISOLATED LAB BENCHMARK — NOT PRODUCTION]
Usage: $(basename "$0") [options]

Category A non-destructive lab benchmark:
  - Never inserts/deletes rows in citus_master
  - Never modifies .env files or live container configs
  - Never accepts/prints secrets on CLI argv or stdout/logs

Options:
  -h, --help                Show this help and exit
      --dry-run             Print planned actions without sending traffic or running tests
      --host HOST           RADIUS host (default: 127.0.0.1)
      --port PORT           RADIUS auth UDP port (default: 1812; inside container uses 1812)
      --radius-container N  Container hosting /opt/bin/radclient (default: freeradius_aaa)
      --samples N           Number of RADIUS Access-Request samples (default: 20)
      --username USER       Existing lab RADIUS username (optional; omitted => skipped)
      --password-file PATH  Path to 0600 file containing test user password (optional)
      --secret-file PATH    Path to 0600 file containing RADIUS shared secret (optional)
      --php-image IMAGE     PHP 8.3 container image for PHPUnit (default: infra-laravel_app:latest)
      --skip-radius         Skip RADIUS latency probe
      --skip-phpunit        Skip isolated PHPUnit webhook/dunning timing
      --timeout SECS        Per-command timeout in seconds (default: 120)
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
        --host)
            RADIUS_HOST="${2:?missing value for --host}"
            shift 2
            ;;
        --port)
            RADIUS_PORT="${2:?missing value for --port}"
            shift 2
            ;;
        --radius-container)
            RADIUS_CONTAINER="${2:?missing value for --radius-container}"
            shift 2
            ;;
        --samples)
            SAMPLES="${2:?missing value for --samples}"
            shift 2
            ;;
        --username)
            USERNAME="${2:?missing value for --username}"
            shift 2
            ;;
        --password-file)
            PASSWORD_FILE="${2:?missing value for --password-file}"
            shift 2
            ;;
        --secret-file)
            SECRET_FILE="${2:?missing value for --secret-file}"
            shift 2
            ;;
        --php-image)
            PHP_IMAGE="${2:?missing value for --php-image}"
            shift 2
            ;;
        --skip-radius)
            SKIP_RADIUS=1
            shift
            ;;
        --skip-phpunit)
            SKIP_PHPUNIT=1
            shift
            ;;
        --timeout)
            CMD_TIMEOUT="${2:?missing value for --timeout}"
            shift 2
            ;;
        *)
            echo "ERROR: Unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

if ! [[ "$SAMPLES" =~ ^[1-9][0-9]*$ ]]; then
    echo "ERROR: --samples must be a positive integer." >&2
    exit 2
fi
if ! [[ "$RADIUS_PORT" =~ ^[1-9][0-9]*$ ]]; then
    echo "ERROR: --port must be a positive integer." >&2
    exit 2
fi
if ! [[ "$CMD_TIMEOUT" =~ ^[1-9][0-9]*$ ]]; then
    echo "ERROR: --timeout must be a positive integer." >&2
    exit 2
fi

log() {
    local msg="$1"
    if [[ "$DRY_RUN" -eq 1 ]]; then
        printf '%s\n' "$msg"
    else
        printf '%s\n' "$msg" | tee -a "$LOG_FILE"
    fi
}

print_banner() {
    log "================================================================================"
    log "[ISOLATED LAB BENCHMARK — NOT PRODUCTION]"
    log "Timestamp (UTC): $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    log "Log file:        ${LOG_FILE}"
    log "RADIUS target:   ${RADIUS_HOST}:${RADIUS_PORT} (samples=${SAMPLES}, container=${RADIUS_CONTAINER})"
    log "PHPUnit tests:   WebhookSecurityTest + DunningLifecycleAndWalledGardenTest"
    log "================================================================================"
}

if [[ "$DRY_RUN" -eq 1 ]]; then
    print_banner
    if [[ "$SKIP_RADIUS" -eq 0 ]]; then
        if [[ -n "$USERNAME" && -n "$SECRET_FILE" && -n "$PASSWORD_FILE" ]]; then
            echo "[DRY-RUN] Would send ${SAMPLES} read-only RADIUS Access-Requests to ${RADIUS_HOST}:${RADIUS_PORT} using --username and secret/password files (values never printed) and compute P50/P95/P99 latency."
        else
            echo "[DRY-RUN] RADIUS probe would SKIP (provide --username, --password-file, and --secret-file for live Access-Accept timing)."
        fi
    else
        echo "[DRY-RUN] RADIUS probe skipped (--skip-radius)."
    fi
    if [[ "$SKIP_PHPUNIT" -eq 0 ]]; then
        echo "[DRY-RUN] Would run PHPUnit (WebhookSecurityTest + DunningLifecycleAndWalledGardenTest) in ${PHP_IMAGE} (-d memory_limit=1G, --network host) against isp_test_citus / isp_test_redis and record wall-clock timing."
    else
        echo "[DRY-RUN] PHPUnit benchmark skipped (--skip-phpunit)."
    fi
    exit 0
fi

(
    umask 077
    : > "$LOG_FILE"
)
chmod 600 "$LOG_FILE"

print_banner

OVERALL_RC=0

# ==============================================================================
# 1. Local RADIUS Access-Accept Latency (P50/P95/P99)
# ==============================================================================
if [[ "$SKIP_RADIUS" -eq 1 ]]; then
    log "[RADIUS] SKIPPED (--skip-radius)"
elif [[ -z "$USERNAME" || -z "$PASSWORD_FILE" || -z "$SECRET_FILE" ]]; then
    log "[RADIUS] SKIPPED — provide --username, --password-file, and --secret-file for live read-only latency sampling."
else
    if [[ ! -r "$PASSWORD_FILE" || ! -r "$SECRET_FILE" ]]; then
        echo "ERROR: --password-file and --secret-file must be readable files." >&2
        exit 3
    fi
    if ! command -v python3 >/dev/null 2>&1; then
        echo "ERROR: python3 is required for percentile calculation." >&2
        exit 4
    fi
    if ! command -v timeout >/dev/null 2>&1; then
        echo "ERROR: timeout utility is required." >&2
        exit 4
    fi

    USE_LOCAL_RADCLIENT=0
    if command -v radclient >/dev/null 2>&1; then
        USE_LOCAL_RADCLIENT=1
    elif ! command -v docker >/dev/null 2>&1; then
        echo "ERROR: Neither host radclient nor docker is available." >&2
        exit 4
    fi

    LAT_FILE="$(mktemp)"
    trap 'rm -f "$LAT_FILE"' EXIT
    ACCEPT_COUNT=0
    FAIL_COUNT=0

    log "[RADIUS] Running ${SAMPLES} read-only Access-Request samples..."
    for ((i = 1; i <= SAMPLES; i++)); do
        t0="$(date +%s%N)"
        out=""
        if [[ "$USE_LOCAL_RADCLIENT" -eq 1 ]]; then
            out="$(
                {
                    printf 'User-Name = "%s"\nUser-Password = "%s"\nNAS-IP-Address = 127.0.0.1\n' \
                        "$USERNAME" "$(tr -d '\r\n' < "$PASSWORD_FILE")"
                } | timeout 10 radclient -x -r 1 -t 2 "${RADIUS_HOST}:${RADIUS_PORT}" auth "$(tr -d '\r\n' < "$SECRET_FILE")" 2>&1 || true
            )"
        else
            # Pass secret & password over stdin into container so neither appears in ps argv.
            out="$(
                {
                    tr -d '\r\n' < "$SECRET_FILE"
                    printf '\n'
                    tr -d '\r\n' < "$PASSWORD_FILE"
                    printf '\n'
                } | timeout 15 docker exec -i "$RADIUS_CONTAINER" sh -c '
                    IFS= read -r sec
                    IFS= read -r pw
                    printf "User-Name = \"%s\"\nUser-Password = \"%s\"\nNAS-IP-Address = 127.0.0.1\n" "$1" "$pw" \
                        | /opt/bin/radclient -r 1 -t 2 "127.0.0.1:1812" auth "$sec" 2>&1
                ' _ "$USERNAME" || true
            )"
        fi
        t1="$(date +%s%N)"
        ms="$(python3 -c "print(f'{($t1 - $t0) / 1_000_000:.2f}')")"
        if printf '%s\n' "$out" | grep -q "Access-Accept"; then
            ACCEPT_COUNT=$((ACCEPT_COUNT + 1))
            printf '%s\n' "$ms" >> "$LAT_FILE"
        else
            FAIL_COUNT=$((FAIL_COUNT + 1))
        fi
    done

    log "[RADIUS] Access-Accept: ${ACCEPT_COUNT}/${SAMPLES} (non-accept/error: ${FAIL_COUNT})"
    if [[ "$ACCEPT_COUNT" -gt 0 ]]; then
        SUMMARY="$(python3 - "$LAT_FILE" <<'PY'
import sys
vals = sorted(float(line.strip()) for line in open(sys.argv[1]) if line.strip())
def pct(p):
    idx = min(len(vals) - 1, max(0, int(round((p / 100.0) * (len(vals) - 1)))))
    return vals[idx]
print(f"min={vals[0]:.2f}ms avg={sum(vals)/len(vals):.2f}ms p50={pct(50):.2f}ms p95={pct(95):.2f}ms p99={pct(99):.2f}ms max={vals[-1]:.2f}ms")
PY
)"
        log "[RADIUS] Latency: ${SUMMARY}"
    else
        log "[RADIUS] WARN: 0 Access-Accept responses received."
        OVERALL_RC=1
    fi
fi

# ==============================================================================
# 2. Local MFS Webhook Idempotency & Reconnect/Dunning Timing (Isolated PHPUnit)
# ==============================================================================
if [[ "$SKIP_PHPUNIT" -eq 1 ]]; then
    log "[PHPUNIT] SKIPPED (--skip-phpunit)"
else
    if [[ ! -d "$BACKEND_DIR" ]]; then
        echo "ERROR: backend directory not found: ${BACKEND_DIR}" >&2
        exit 4
    fi
    log "[PHPUNIT] Running WebhookSecurityTest + DunningLifecycleAndWalledGardenTest against isp_test_citus / isp_test_redis..."
    t0="$(date +%s%N)"
    set +e
    if command -v docker >/dev/null 2>&1 && docker image inspect "$PHP_IMAGE" >/dev/null 2>&1; then
        timeout "$CMD_TIMEOUT" docker run --rm --network host \
            -v "${BACKEND_DIR}:/app" \
            -w /app "$PHP_IMAGE" \
            php -d memory_limit=1G ./vendor/bin/phpunit \
            tests/Feature/Security/WebhookSecurityTest.php \
            tests/Feature/Billing/DunningLifecycleAndWalledGardenTest.php \
            2>&1 | tee -a "$LOG_FILE"
        PU_RC=${PIPESTATUS[0]}
    else
        (
            cd "$BACKEND_DIR"
            timeout "$CMD_TIMEOUT" php -d memory_limit=1G ./vendor/bin/phpunit \
                tests/Feature/Security/WebhookSecurityTest.php \
                tests/Feature/Billing/DunningLifecycleAndWalledGardenTest.php
        ) 2>&1 | tee -a "$LOG_FILE"
        PU_RC=${PIPESTATUS[0]}
    fi
    set -e
    t1="$(date +%s%N)"
    elapsed_ms="$(python3 -c "print(f'{($t1 - $t0) / 1_000_000:.0f}')")"
    if [[ "$PU_RC" -eq 0 ]]; then
        log "[PHPUNIT] PASS (exit=0, wall_clock=${elapsed_ms}ms)"
    else
        log "[PHPUNIT] FAIL (exit=${PU_RC}, wall_clock=${elapsed_ms}ms)"
        OVERALL_RC=1
    fi
fi

log "[DONE] Log written to ${LOG_FILE} (exit=${OVERALL_RC})"
exit "$OVERALL_RC"
