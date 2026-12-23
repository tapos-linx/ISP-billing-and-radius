#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/testing/01_bounded_suite_runner.sh
# Purpose:     Runs PHPUnit/Pest test suites inside backend/ in bounded batches
#              with per-suite timeouts to pinpoint slow/hanging tests without
#              hitting a 1,200s monolithic timeout.
# Prerequisites: bash >= 4.0, php, backend/vendor/bin/phpunit or artisan test.
# Effects:     Runs test suites only; saves full logs under --log-dir.
# Safety:      Bounded per-suite timeout (default 120s). Safe to rerun.
# Rollback:    Not required.
# ==============================================================================
set -Eeuo pipefail

REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
LOG_DIR="/tmp/isp-test-suites"
SUITE_TIMEOUT=120
MODE="inventory"

usage() {
    cat <<EOF
Usage: $(basename "$0") [--inventory | --run] [--timeout SECONDS] [--log-dir DIR]
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --inventory) MODE="inventory"; shift ;;
        --run) MODE="run"; shift ;;
        --timeout) SUITE_TIMEOUT="$2"; shift 2 ;;
        --log-dir) LOG_DIR="$2"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) printf '[ERROR] Unknown option: %s\n' "$1" >&2; exit 2 ;;
    esac
done

cd "$REPO_ROOT/backend"
mkdir -p "$LOG_DIR"

printf '=== Unit + Feature Sub-Suites ===\n'
for target in tests/Unit $(find tests/Feature -mindepth 1 -maxdepth 1 -type d | sort); do
    cnt="$(find "$target" -type f -name '*Test.php' | wc -l | tr -d ' ')"
    if [[ "$MODE" == "inventory" ]]; then
        printf '[INVENTORY] %-35s %3s test file(s)\n' "$target" "$cnt"
    else
        slug="$(printf '%s' "$target" | tr '/' '_')"
        log="$LOG_DIR/${slug}.log"
        start_s="$(date +%s)"
        rc=0
        timeout "$SUITE_TIMEOUT" php artisan test "$target" > "$log" 2>&1 || rc=$?
        dur="$(( $(date +%s) - start_s ))"
        summary="$(grep -E '^Tests:' "$log" | tail -n 1 || echo "no_summary")"
        if [[ "$rc" -eq 0 ]]; then
            printf '[PASS]    %-32s (%3ss) %s\n' "$target" "$dur" "$summary"
        elif [[ "$rc" -eq 124 ]]; then
            printf '[TIMEOUT] %-32s (%3ss) exceeded %ss limit\n' "$target" "$dur" "$SUITE_TIMEOUT"
        else
            printf '[FAIL]    %-32s (%3ss) rc=%d %s\n' "$target" "$dur" "$rc" "$summary"
        fi
    fi
done
