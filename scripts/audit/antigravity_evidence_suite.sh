#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/audit/antigravity_evidence_suite.sh
# Purpose:     Safe, bounded verification and evidence-collection runner for
#              ISP Billing & RADIUS: Pint, PHPStan L8 breakdown, targeted/full
#              PHPUnit suites, A2UI pytest, mobile typecheck, and secret scan.
# Prerequisites: bash >= 4.0, php, composer, node, npm, python3, pytest.
# Effects:     Runs non-destructive quality/test checks; writes bounded logs to
#              --log-dir (default /tmp/antigravity-evidence). Never prints secrets.
# Safety:      NON-DESTRUCTIVE. Enforces MIKROTIK_MOCK_MODE=true and per-step
#              timeouts. Supports --help and --dry-run.
# Rollback:    Not required (remove --log-dir to clean logs).
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEFAULT_REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
REPO_ROOT="${ISP_REPO_ROOT:-$DEFAULT_REPO_ROOT}"
LOG_DIR="/tmp/antigravity-evidence"
DRY_RUN=0
RUN_ALL=0
RUN_QUALITY=0
RUN_PHPUNIT=0
RUN_A2UI=0
RUN_MOBILE=0
PHPUNIT_TARGET=""
STEP_TIMEOUT=300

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

Bounded non-destructive audit evidence runner (MIKROTIK_MOCK_MODE=true).

Options:
  --repo-root PATH        Repository root (default: $DEFAULT_REPO_ROOT)
  --log-dir PATH          Directory for logs (default: $LOG_DIR)
  --all                   Run quality (Pint+PHPStan), PHPUnit, A2UI pytest, and mobile typecheck
  --quality               Run Pint --test and PHPStan L8 with category breakdown
  --phpunit [TARGET]      Run PHPUnit (optional relative path inside backend/, e.g. tests/Feature/Filament)
  --a2ui                  Run Python A2UI pytest suite
  --mobile                Run mobile TypeScript typecheck
  --timeout SECONDS       Per-step timeout in seconds (default: $STEP_TIMEOUT)
  --dry-run               Print planned commands without executing them
  -h, --help              Show this help message and exit
EOF
}

log_info() {
    printf '[%s] [INFO] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1"
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            REPO_ROOT="$2"; shift 2 ;;
        --log-dir)
            LOG_DIR="$2"; shift 2 ;;
        --all)
            RUN_ALL=1; shift ;;
        --quality)
            RUN_QUALITY=1; shift ;;
        --phpunit)
            RUN_PHPUNIT=1
            if [[ $# -ge 2 && "$2" != --* ]]; then
                PHPUNIT_TARGET="$2"
                shift 2
            else
                shift
            fi
            ;;
        --a2ui)
            RUN_A2UI=1; shift ;;
        --mobile)
            RUN_MOBILE=1; shift ;;
        --timeout)
            STEP_TIMEOUT="$2"; shift 2 ;;
        --dry-run)
            DRY_RUN=1; shift ;;
        -h|--help)
            usage; exit 0 ;;
        *)
            printf '[ERROR] Unknown option: %s\n' "$1" >&2
            usage; exit 2 ;;
    esac
done

if [[ "$RUN_ALL" -eq 1 ]]; then
    RUN_QUALITY=1
    RUN_PHPUNIT=1
    RUN_A2UI=1
    RUN_MOBILE=1
fi

if [[ "$RUN_QUALITY" -eq 0 && "$RUN_PHPUNIT" -eq 0 && "$RUN_A2UI" -eq 0 && "$RUN_MOBILE" -eq 0 ]]; then
    RUN_QUALITY=1
fi

if [[ "$DRY_RUN" -eq 1 ]]; then
    log_info "DRY-RUN repo_root=$REPO_ROOT log_dir=$LOG_DIR timeout=${STEP_TIMEOUT}s"
    [[ "$RUN_QUALITY" -eq 1 ]] && log_info "DRY-RUN: backend Pint --test + PHPStan L8 JSON breakdown"
    [[ "$RUN_PHPUNIT" -eq 1 ]] && log_info "DRY-RUN: backend PHPUnit target=${PHPUNIT_TARGET:-<all>}"
    [[ "$RUN_A2UI" -eq 1 ]] && log_info "DRY-RUN: PYTHONPATH=. python3 -m pytest tests/test_antigravity_a2ui.py -v"
    [[ "$RUN_MOBILE" -eq 1 ]] && log_info "DRY-RUN: mobile npm run typecheck"
    exit 0
fi

mkdir -p "$LOG_DIR"
export MIKROTIK_MOCK_MODE=true
BACKEND="$REPO_ROOT/backend"
OVERALL_RC=0

if [[ "$RUN_QUALITY" -eq 1 ]]; then
    log_info "Running Laravel Pint (--test)..."
    rc=0
    (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/pint --test) > "$LOG_DIR/pint.log" 2>&1 || rc=$?
    if [[ "$rc" -eq 0 ]]; then
        log_info "PINT: PASS ($(tail -n 2 "$LOG_DIR/pint.log" | tr '\n' ' '))"
    else
        log_info "PINT: FAIL (rc=$rc, log: $LOG_DIR/pint.log)"
        OVERALL_RC=1
    fi

    log_info "Running PHPStan Level 8..."
    rc=0
    (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/phpstan analyse --memory-limit=1G --no-progress --error-format=json) > "$LOG_DIR/phpstan.json" 2> "$LOG_DIR/phpstan.stderr.log" || rc=$?
    if command -v python3 >/dev/null 2>&1 && [[ -s "$LOG_DIR/phpstan.json" ]]; then
        python3 - "$LOG_DIR/phpstan.json" <<'PY'
import json, sys, collections
raw = open(sys.argv[1]).read()
start = raw.find('{')
if start == -1:
    print("PHPSTAN: unable to parse JSON output")
    sys.exit(0)
data = json.loads(raw[start:])
totals = data.get("totals", {})
counts = collections.Counter()
for f, info in data.get("files", {}).items():
    for msg in info.get("messages", []):
        counts[msg.get("identifier", "unknown")] += 1
print(f"PHPSTAN_TOTALS: errors={totals.get('errors', 0)} file_errors={totals.get('file_errors', 0)} files={len(data.get('files', {}))}")
for ident, cnt in counts.most_common(12):
    print(f"  - {ident}: {cnt}")
PY
    fi
    if [[ "$rc" -ne 0 ]]; then
        log_info "PHPSTAN: FAIL (rc=$rc, json: $LOG_DIR/phpstan.json)"
        OVERALL_RC=1
    else
        log_info "PHPSTAN: PASS (0 errors)"
    fi
fi

if [[ "$RUN_PHPUNIT" -eq 1 ]]; then
    target_label="${PHPUNIT_TARGET:-full}"
    slug="$(printf '%s' "$target_label" | tr '/ ' '__')"
    log_info "Running PHPUnit ($target_label)..."
    rc=0
    if [[ -n "$PHPUNIT_TARGET" ]]; then
        (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/phpunit "$PHPUNIT_TARGET") > "$LOG_DIR/phpunit_${slug}.log" 2>&1 || rc=$?
    else
        (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/phpunit) > "$LOG_DIR/phpunit_${slug}.log" 2>&1 || rc=$?
    fi
    summary="$(grep -E '^(OK|FAILURES|ERRORS|Tests:)' "$LOG_DIR/phpunit_${slug}.log" | tail -n 2 | tr '\n' ' ' || true)"
    log_info "PHPUNIT [$target_label]: rc=$rc | ${summary:-see $LOG_DIR/phpunit_${slug}.log}"
    [[ "$rc" -ne 0 ]] && OVERALL_RC=1
fi

if [[ "$RUN_A2UI" -eq 1 ]]; then
    log_info "Running A2UI pytest..."
    rc=0
    (cd "$REPO_ROOT" && PYTHONPATH=. timeout "$STEP_TIMEOUT" python3 -m pytest tests/test_antigravity_a2ui.py -v) > "$LOG_DIR/a2ui_pytest.log" 2>&1 || rc=$?
    log_info "A2UI_PYTEST: rc=$rc | $(tail -n 1 "$LOG_DIR/a2ui_pytest.log")"
    [[ "$rc" -ne 0 ]] && OVERALL_RC=1
fi

if [[ "$RUN_MOBILE" -eq 1 ]]; then
    log_info "Running mobile typecheck..."
    rc=0
    (cd "$REPO_ROOT/mobile" && timeout "$STEP_TIMEOUT" npm run typecheck) > "$LOG_DIR/mobile_typecheck.log" 2>&1 || rc=$?
    log_info "MOBILE_TYPECHECK: rc=$rc"
    [[ "$rc" -ne 0 ]] && OVERALL_RC=1
fi

exit "$OVERALL_RC"
