#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/deployment/pre_deploy_gate.sh
# Purpose:     Read-only Part 19 pre-deployment gate. Verifies Git branch/SHA
#              and clean tree, `composer validate --no-check-publish`,
#              `vendor/bin/pint --test`, `vendor/bin/phpstan analyse
#              --memory-limit=1G`, and `bash -n` across scripts/**/*.sh.
#              Supports --help and --dry-run. Never mutates code, DBs, or
#              containers and never pushes or publishes.
# Prerequisites: bash >= 4.0, git. Optional: composer, php, vendor/bin/pint,
#               vendor/bin/phpstan.
# Effects:     Read-only verification only.
# Safety:      Category A — Read-Only / Non-Destructive.
# Rollback:    Not required (read-only).
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
DRY_RUN=0
LOG_DIR=""
failures=0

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

Read-only Part 19 pre-deployment gate.

Options:
  --repo-root PATH   Repository directory (default: $REPO_ROOT)
  --log-dir PATH     Optional directory to save bounded tool logs
  --dry-run          Print what would be checked without invoking tools
  -h, --help         Show this help message and exit
EOF
}

log_line() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1"
}

# Run a check without aborting on failure; records failures for final summary.
check() {
    local name="$1"; shift
    if [[ "$DRY_RUN" -eq 1 ]]; then
        log_line "[DRY-RUN] Would run: $*"
        return 0
    fi
    log_line "[INFO] Running: $*"
    local out_file="${LOG_DIR:-/tmp}/gate_${name//[^A-Za-z0-9_-]/_}.log"
    if "$@" > "$out_file" 2>&1; then
        log_line "[OK]   $name: PASS"
        return 0
    else
        local rc=$?
        log_line "[FAIL] $name: exit=$rc (log: $out_file)"
        failures=$((failures + 1))
        return 0
    fi
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            [[ $# -ge 2 ]] || { log_line "[ERROR] --repo-root requires a path" >&2; exit 2; }
            REPO_ROOT="$2"
            shift 2
            ;;
        --log-dir)
            [[ $# -ge 2 ]] || { log_line "[ERROR] --log-dir requires a path" >&2; exit 2; }
            LOG_DIR="$2"
            shift 2
            ;;
        --dry-run)
            DRY_RUN=1
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            log_line "[ERROR] Unknown option: $1" >&2
            usage
            exit 2
            ;;
    esac
done

if [[ ! -d "$REPO_ROOT" ]]; then
    log_line "[ERROR] Repository root does not exist: $REPO_ROOT" >&2
    exit 1
fi
cd "$REPO_ROOT"

if [[ -n "$LOG_DIR" ]]; then
    mkdir -p "$LOG_DIR"
fi

log_line "[INFO] Part 19 pre-deployment gate on $REPO_ROOT"
log_line "[INFO] HEAD=$(git rev-parse HEAD 2>/dev/null || echo unknown)"
log_line "[INFO] Branch=$(git branch --show-current 2>/dev/null || echo unknown)"

# 1. Git branch / SHA / clean tree
log_line "[INFO] === Gate 1: Git branch, SHA, and clean tree ==="
current_branch="$(git branch --show-current 2>/dev/null || echo unknown)"
current_sha="$(git rev-parse HEAD 2>/dev/null || echo unknown)"
log_line "[INFO] Branch: $current_branch"
log_line "[INFO] SHA: $current_sha"
if [[ -n "$(git status --porcelain 2>/dev/null)" ]]; then
    log_line "[FAIL] Working tree is not clean (uncommitted changes present)"
    failures=$((failures + 1))
else
    log_line "[OK]   Working tree: clean"
fi

# 2. composer validate --no-check-publish
log_line "[INFO] === Gate 2: composer validate --no-check-publish ==="
if command -v composer >/dev/null 2>&1; then
    check "composer-validate" composer validate --no-check-publish --no-interaction
else
    log_line "[WARN] composer not installed; skipping composer validate"
fi

# 3. vendor/bin/pint --test
log_line "[INFO] === Gate 3: vendor/bin/pint --test ==="
if [[ -x "vendor/bin/pint" ]]; then
    check "pint-test" vendor/bin/pint --test
else
    log_line "[WARN] vendor/bin/pint not found; skipping pint --test"
fi

# 4. vendor/bin/phpstan analyse --memory-limit=1G
log_line "[INFO] === Gate 4: vendor/bin/phpstan analyse --memory-limit=1G ==="
if [[ -x "vendor/bin/phpstan" ]]; then
    check "phpstan" timeout 300 vendor/bin/phpstan analyse --memory-limit=1G --no-progress
else
    log_line "[WARN] vendor/bin/phpstan not found; skipping phpstan"
fi

# 5. bash -n across scripts/**/*.sh
log_line "[INFO] === Gate 5: bash -n across scripts/**/*.sh ==="
shopt -s globstar nullglob
bash_fail=0
sh_count=0
for f in scripts/**/*.sh; do
    sh_count=$((sh_count + 1))
    if [[ "$DRY_RUN" -eq 1 ]]; then
        log_line "[DRY-RUN] Would run: bash -n $f"
        continue
    fi
    if ! bash -n "$f" >/dev/null 2>&1; then
        log_line "[FAIL] bash -n $f"
        bash_fail=$((bash_fail + 1))
    fi
done
if [[ "$DRY_RUN" -eq 0 ]]; then
    if [[ "$bash_fail" -eq 0 ]]; then
        log_line "[OK]   bash -n across scripts/**/*.sh: PASS ($sh_count file(s) checked)"
    else
        log_line "[FAIL] bash -n across scripts/**/*.sh: $bash_fail file(s) failed"
        failures=$((failures + bash_fail))
    fi
fi

log_line "[INFO] === Pre-deployment gate summary ==="
if [[ "$failures" -eq 0 ]]; then
    log_line "[RESULT] PASS — all applicable read-only checks succeeded."
    exit 0
else
    log_line "[RESULT] FAIL — $failures check(s) failed."
    exit 1
fi
