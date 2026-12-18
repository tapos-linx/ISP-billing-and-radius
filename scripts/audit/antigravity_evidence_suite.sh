#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/audit/antigravity_evidence_suite.sh
# Purpose:     Constitution Part 15 reproducible quality-gate & evidence runner.
#              Evaluates composer validate, composer check-platform-reqs,
#              composer audit, Pint, PHPStan L8, ShellCheck + bash -n, secret
#              scan, bounded PHPUnit, A2UI pytest, and mobile typecheck.
#              Explicitly distinguishes PASS | FAIL | BLOCKED | SKIPPED |
#              TIMEOUT | NOT RUN — never converts unavailable tools into PASS.
# Prerequisites: bash >= 4.0, php, composer, node, npm, python3, pytest.
#                Optional: shellcheck, gitleaks, trivy, semgrep.
# Effects:     Runs non-destructive checks; saves logs under --log-dir.
#              Never prints secret values or mutates repository files.
# Safety:      NON-DESTRUCTIVE. Enforces MIKROTIK_MOCK_MODE=true and timeouts.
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
RUN_COMPOSER=0
RUN_SHELL=0
RUN_SECRETS=0
RUN_PHPUNIT=0
RUN_A2UI=0
RUN_MOBILE=0
PHPUNIT_TARGET=""
STEP_TIMEOUT=300

# shellcheck disable=SC2317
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

Constitution Part 15 bounded non-destructive quality-gate runner.

Options:
  --repo-root PATH        Repository root (default: $DEFAULT_REPO_ROOT)
  --log-dir PATH          Directory for logs (default: $LOG_DIR)
  --all                   Run all non-destructive Part 15 gates
  --composer              Run composer validate, check-platform-reqs, and audit
  --quality               Run Pint --test and PHPStan L8 JSON breakdown
  --shell                 Run bash -n and shellcheck on Antigravity audit scripts
  --secrets               Run read-only secret scan and report scanner availability
  --phpunit [TARGET]      Run PHPUnit (optional relative path inside backend/)
  --a2ui                  Run Python A2UI pytest suite
  --mobile                Run mobile TypeScript typecheck
  --timeout SECONDS       Per-step timeout in seconds (default: $STEP_TIMEOUT)
  --dry-run               Print planned gates without executing them
  -h, --help              Show this help message and exit
EOF
}

log_gate() {
    local gate="$1"
    local status="$2"
    local detail="$3"
    printf '[%s] [GATE:%-24s] [%-7s] %s\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$gate" "$status" "$detail"
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            REPO_ROOT="$2"; shift 2 ;;
        --log-dir)
            LOG_DIR="$2"; shift 2 ;;
        --all)
            RUN_ALL=1; shift ;;
        --composer)
            RUN_COMPOSER=1; shift ;;
        --quality)
            RUN_QUALITY=1; shift ;;
        --shell)
            RUN_SHELL=1; shift ;;
        --secrets)
            RUN_SECRETS=1; shift ;;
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
    RUN_COMPOSER=1
    RUN_QUALITY=1
    RUN_SHELL=1
    RUN_SECRETS=1
    RUN_PHPUNIT=1
    RUN_A2UI=1
    RUN_MOBILE=1
fi

if [[ "$RUN_COMPOSER" -eq 0 && "$RUN_QUALITY" -eq 0 && "$RUN_SHELL" -eq 0 && "$RUN_SECRETS" -eq 0 && "$RUN_PHPUNIT" -eq 0 && "$RUN_A2UI" -eq 0 && "$RUN_MOBILE" -eq 0 ]]; then
    RUN_COMPOSER=1
    RUN_QUALITY=1
    RUN_SHELL=1
    RUN_SECRETS=1
fi

if [[ "$DRY_RUN" -eq 1 ]]; then
    log_gate "dry-run" "NOT RUN" "repo_root=$REPO_ROOT log_dir=$LOG_DIR timeout=${STEP_TIMEOUT}s"
    [[ "$RUN_COMPOSER" -eq 1 ]] && log_gate "composer" "NOT RUN" "validate + check-platform-reqs + audit"
    [[ "$RUN_QUALITY" -eq 1 ]] && log_gate "quality" "NOT RUN" "pint --test + phpstan --level=8"
    [[ "$RUN_SHELL" -eq 1 ]] && log_gate "shell" "NOT RUN" "bash -n + shellcheck on scripts/audit/antigravity_*.sh"
    [[ "$RUN_SECRETS" -eq 1 ]] && log_gate "secrets" "NOT RUN" "01_secret_scan.sh + gitleaks/trivy/semgrep check"
    [[ "$RUN_PHPUNIT" -eq 1 ]] && log_gate "phpunit" "NOT RUN" "target=${PHPUNIT_TARGET:-<all>}"
    [[ "$RUN_A2UI" -eq 1 ]] && log_gate "a2ui-pytest" "NOT RUN" "pytest tests/test_antigravity_a2ui.py -v"
    [[ "$RUN_MOBILE" -eq 1 ]] && log_gate "mobile-typecheck" "NOT RUN" "npm run typecheck"
    exit 0
fi

[[ -d "$REPO_ROOT/backend" ]] || { printf '[ERROR] Missing backend/ under %s\n' "$REPO_ROOT" >&2; exit 1; }
mkdir -p "$LOG_DIR"
export MIKROTIK_MOCK_MODE=true
BACKEND="$REPO_ROOT/backend"
OVERALL_RC=0

if [[ "$RUN_COMPOSER" -eq 1 ]]; then
    if ! command -v composer >/dev/null 2>&1; then
        log_gate "composer" "BLOCKED" "composer CLI not installed"
        OVERALL_RC=1
    else
        rc=0
        (cd "$BACKEND" && timeout "$STEP_TIMEOUT" composer validate --no-interaction) > "$LOG_DIR/composer_validate.log" 2>&1 || rc=$?
        if [[ "$rc" -eq 0 ]]; then
            log_gate "composer-validate" "PASS" "composer.json valid (see $LOG_DIR/composer_validate.log)"
        else
            log_gate "composer-validate" "FAIL" "rc=$rc (see $LOG_DIR/composer_validate.log)"
            OVERALL_RC=1
        fi

        rc=0
        (cd "$BACKEND" && timeout "$STEP_TIMEOUT" composer check-platform-reqs --no-interaction) > "$LOG_DIR/composer_platform.log" 2>&1 || rc=$?
        if [[ "$rc" -eq 0 ]]; then
            log_gate "composer-platform" "PASS" "all PHP platform requirements satisfied"
        else
            log_gate "composer-platform" "FAIL" "rc=$rc (see $LOG_DIR/composer_platform.log)"
            OVERALL_RC=1
        fi

        rc=0
        (cd "$BACKEND" && timeout "$STEP_TIMEOUT" composer audit --no-interaction --format=json) > "$LOG_DIR/composer_audit.json" 2> "$LOG_DIR/composer_audit.stderr.log" || rc=$?
        if [[ "$rc" -eq 0 ]]; then
            log_gate "composer-audit" "PASS" "0 security advisories"
        elif [[ "$rc" -eq 124 ]]; then
            log_gate "composer-audit" "TIMEOUT" "exceeded ${STEP_TIMEOUT}s"
            OVERALL_RC=1
        else
            summary="$(python3 - "$LOG_DIR/composer_audit.json" <<'PY' 2>/dev/null || echo "see log"
import json, sys
try:
    d = json.load(open(sys.argv[1]))
    advs = d.get("advisories", {})
    print(f"{sum(len(v) for v in advs.values())} advisories across {len(advs)} packages")
except Exception:
    print("unable to parse JSON")
PY
)"
            log_gate "composer-audit" "FAIL" "$summary (rc=$rc, log: $LOG_DIR/composer_audit.json)"
            OVERALL_RC=1
        fi
    fi
fi

if [[ "$RUN_QUALITY" -eq 1 ]]; then
    rc=0
    (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/pint --test) > "$LOG_DIR/pint.log" 2>&1 || rc=$?
    if [[ "$rc" -eq 0 ]]; then
        log_gate "pint" "PASS" "$(tail -n 2 "$LOG_DIR/pint.log" | tr '\n' ' ')"
    elif [[ "$rc" -eq 124 ]]; then
        log_gate "pint" "TIMEOUT" "exceeded ${STEP_TIMEOUT}s"
        OVERALL_RC=1
    else
        log_gate "pint" "FAIL" "rc=$rc (log: $LOG_DIR/pint.log)"
        OVERALL_RC=1
    fi

    rc=0
    (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/phpstan analyse --level=8 --memory-limit=1G --no-progress --error-format=json) > "$LOG_DIR/phpstan.json" 2> "$LOG_DIR/phpstan.stderr.log" || rc=$?
    if [[ "$rc" -eq 0 ]]; then
        log_gate "phpstan-l8" "PASS" "0 errors"
    elif [[ "$rc" -eq 124 ]]; then
        log_gate "phpstan-l8" "TIMEOUT" "exceeded ${STEP_TIMEOUT}s"
        OVERALL_RC=1
    else
        summary="$(python3 - "$LOG_DIR/phpstan.json" <<'PY' 2>/dev/null || echo "parse_error"
import json, sys, collections
raw = open(sys.argv[1]).read()
start = raw.find('{')
if start == -1:
    print("no_json")
    sys.exit(0)
data = json.loads(raw[start:])
totals = data.get("totals", {})
counts = collections.Counter()
for info in data.get("files", {}).values():
    for msg in info.get("messages", []):
        counts[msg.get("identifier", "unknown")] += 1
top = ", ".join(f"{k}={v}" for k, v in counts.most_common(5))
print(f"errors={totals.get('file_errors', 0)} files={len(data.get('files', {}))} ({top})")
PY
)"
        log_gate "phpstan-l8" "FAIL" "$summary (json: $LOG_DIR/phpstan.json)"
        OVERALL_RC=1
    fi
fi

if [[ "$RUN_SHELL" -eq 1 ]]; then
    shell_targets=("$REPO_ROOT/scripts/audit/antigravity_recon.sh" "$REPO_ROOT/scripts/audit/antigravity_evidence_suite.sh")
    rc=0
    bash -n "${shell_targets[@]}" > "$LOG_DIR/bash_n.log" 2>&1 || rc=$?
    if [[ "$rc" -eq 0 ]]; then
        log_gate "bash-syntax" "PASS" "${#shell_targets[@]} Antigravity scripts valid"
    else
        log_gate "bash-syntax" "FAIL" "rc=$rc (log: $LOG_DIR/bash_n.log)"
        OVERALL_RC=1
    fi

    if command -v shellcheck >/dev/null 2>&1; then
        rc=0
        shellcheck "${shell_targets[@]}" > "$LOG_DIR/shellcheck.log" 2>&1 || rc=$?
        if [[ "$rc" -eq 0 ]]; then
            log_gate "shellcheck" "PASS" "0 warnings on ${#shell_targets[@]} Antigravity scripts"
        else
            log_gate "shellcheck" "FAIL" "rc=$rc (log: $LOG_DIR/shellcheck.log)"
            OVERALL_RC=1
        fi
    else
        log_gate "shellcheck" "BLOCKED" "shellcheck not installed"
        OVERALL_RC=1
    fi
fi

if [[ "$RUN_SECRETS" -eq 1 ]]; then
    if [[ -x "$REPO_ROOT/scripts/security/01_secret_scan.sh" ]]; then
        rc=0
        timeout "$STEP_TIMEOUT" "$REPO_ROOT/scripts/security/01_secret_scan.sh" --repo-root "$REPO_ROOT" > "$LOG_DIR/secret_scan.log" 2>&1 || rc=$?
        if [[ "$rc" -eq 0 ]]; then
            log_gate "secret-scan" "PASS" "deterministic scan clean (log: $LOG_DIR/secret_scan.log)"
        else
            log_gate "secret-scan" "FAIL" "rc=$rc (log: $LOG_DIR/secret_scan.log)"
            OVERALL_RC=1
        fi
    else
        log_gate "secret-scan" "BLOCKED" "scripts/security/01_secret_scan.sh missing"
        OVERALL_RC=1
    fi

    for tool in gitleaks trivy semgrep; do
        if command -v "$tool" >/dev/null 2>&1; then
            log_gate "scanner-$tool" "NOT RUN" "installed (invoke dedicated scan target)"
        else
            log_gate "scanner-$tool" "BLOCKED" "$tool not installed in current environment"
        fi
    done
fi

if [[ "$RUN_PHPUNIT" -eq 1 ]]; then
    target_label="${PHPUNIT_TARGET:-full}"
    slug="$(printf '%s' "$target_label" | tr '/ ' '__')"
    rc=0
    if [[ -n "$PHPUNIT_TARGET" ]]; then
        (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/phpunit "$PHPUNIT_TARGET") > "$LOG_DIR/phpunit_${slug}.log" 2>&1 || rc=$?
    else
        (cd "$BACKEND" && timeout "$STEP_TIMEOUT" ./vendor/bin/phpunit) > "$LOG_DIR/phpunit_${slug}.log" 2>&1 || rc=$?
    fi
    summary="$(grep -E '^(OK|FAILURES|ERRORS|Tests:)' "$LOG_DIR/phpunit_${slug}.log" | tail -n 2 | tr '\n' ' ' || true)"
    if [[ "$rc" -eq 0 ]]; then
        log_gate "phpunit-$slug" "PASS" "${summary:-ok}"
    elif [[ "$rc" -eq 124 ]]; then
        log_gate "phpunit-$slug" "TIMEOUT" "exceeded ${STEP_TIMEOUT}s"
        OVERALL_RC=1
    else
        log_gate "phpunit-$slug" "FAIL" "rc=$rc | ${summary:-see $LOG_DIR/phpunit_${slug}.log}"
        OVERALL_RC=1
    fi
fi

if [[ "$RUN_A2UI" -eq 1 ]]; then
    rc=0
    (cd "$REPO_ROOT" && PYTHONPATH=. timeout "$STEP_TIMEOUT" python3 -m pytest tests/test_antigravity_a2ui.py -v) > "$LOG_DIR/a2ui_pytest.log" 2>&1 || rc=$?
    if [[ "$rc" -eq 0 ]]; then
        log_gate "a2ui-pytest" "PASS" "$(tail -n 1 "$LOG_DIR/a2ui_pytest.log")"
    elif [[ "$rc" -eq 124 ]]; then
        log_gate "a2ui-pytest" "TIMEOUT" "exceeded ${STEP_TIMEOUT}s"
        OVERALL_RC=1
    else
        log_gate "a2ui-pytest" "FAIL" "rc=$rc (log: $LOG_DIR/a2ui_pytest.log)"
        OVERALL_RC=1
    fi
fi

if [[ "$RUN_MOBILE" -eq 1 ]]; then
    rc=0
    (cd "$REPO_ROOT/mobile" && timeout "$STEP_TIMEOUT" npm run typecheck) > "$LOG_DIR/mobile_typecheck.log" 2>&1 || rc=$?
    if [[ "$rc" -eq 0 ]]; then
        log_gate "mobile-typecheck" "PASS" "tsc --noEmit exited 0"
    elif [[ "$rc" -eq 124 ]]; then
        log_gate "mobile-typecheck" "TIMEOUT" "exceeded ${STEP_TIMEOUT}s"
        OVERALL_RC=1
    else
        log_gate "mobile-typecheck" "FAIL" "rc=$rc (log: $LOG_DIR/mobile_typecheck.log)"
        OVERALL_RC=1
    fi
fi

exit "$OVERALL_RC"
