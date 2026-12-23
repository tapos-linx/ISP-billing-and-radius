#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/audit/02_p0_readonly_checks.sh
# Purpose:     Strictly non-destructive inspection of P0-1 through P0-8 audit
#              findings on the target repository and running Docker services.
#              Distinguishes verified evidence from [NOT VERIFIED] items and
#              never prints passwords, API keys, tokens, or shared secrets.
# Prerequisites: bash >= 4.0, git, grep, sed. Optional: docker, php, composer.
# Effects:     Read-only inspection. Optional flags --run-phpstan and
#              --run-rls-test execute bounded, non-destructive verification.
# Safety:      READ-ONLY / NON-DESTRUCTIVE. Never modifies DB, containers, or code.
# Rollback:    Not required.
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
DRY_RUN=0
RUN_PHPSTAN=0
RUN_RLS_TEST=0
LOG_DIR=""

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

Non-destructive P0-1 to P0-8 evidence inspection script.

Options:
  --repo-root PATH   Repository directory (default: $REPO_ROOT)
  --log-dir PATH     Optional directory to save full bounded tool logs
  --run-phpstan      Also run bounded PHPStan Level 8 check (timeout 300s)
  --run-rls-test     Also run PostgresRlsIsolationTest only (timeout 180s)
  --dry-run          Print what would be checked without invoking Docker/PHP
  -h, --help         Show this help message and exit
EOF
}

log_line() {
    printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$1"
}

mask_secrets() {
    sed -E \
        -e 's/(--requirepass[=[:space:]]+)[^[:space:]"]*/\1[REDACTED]/g' \
        -e 's/(PASSWORD|SECRET|TOKEN|API_KEY)=[^[:space:]"]*/\1=[REDACTED]/gi'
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
        --run-phpstan)
            RUN_PHPSTAN=1
            shift
            ;;
        --run-rls-test)
            RUN_RLS_TEST=1
            shift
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

if [[ -n "$LOG_DIR" && "$DRY_RUN" -eq 0 ]]; then
    mkdir -p "$LOG_DIR"
fi

log_line "[INFO] P0 Read-Only Audit on HEAD=$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"

# --- P0-1: PostgreSQL RLS isolation test ---
log_line "[INFO] === P0-1: PostgreSQL RLS Isolation Test ==="
RLS_TEST="tests/Feature/Security/PostgresRlsIsolationTest.php"
if [[ -f "$RLS_TEST" ]]; then
    log_line "[INFO] FOUND $RLS_TEST ($(wc -l < "$RLS_TEST" | tr -d ' ') lines)"
    if [[ "$DRY_RUN" -eq 0 && "$RUN_RLS_TEST" -eq 1 ]]; then
        if command -v php >/dev/null 2>&1; then
            log_line "[INFO] Running $RLS_TEST (timeout 180s)..."
            rls_out="${LOG_DIR:-/tmp}/p0_1_rls_test.log"
            if timeout 180 php artisan test "$RLS_TEST" > "$rls_out" 2>&1; then
                log_line "[INFO] P0-1 RESULT: PASS (log: $rls_out)"
            else
                log_line "[WARN] P0-1 RESULT: FAIL (inspect first exception before 25P02 in $rls_out)"
            fi
        else
            log_line "[WARN] php not installed; skipping --run-rls-test"
        fi
    else
        log_line "[INFO] P0-1 TEST EXECUTION: SKIPPED (pass --run-rls-test to run)"
    fi
else
    log_line "[WARN] MISSING $RLS_TEST"
fi

# --- P0-2: FreeRADIUS PostgreSQL auth & image hygiene ---
log_line "[INFO] === P0-2: FreeRADIUS Config & Container Check ==="
grep -rn --include='Dockerfile*' --include='*.yml' --include='*.yaml' \
    -E '(apk add|alpine:3\.13|freeradius)' . 2>/dev/null | head -n 25 | mask_secrets || true

if [[ "$DRY_RUN" -eq 0 ]] && command -v docker >/dev/null 2>&1; then
    if docker inspect freeradius_aaa >/dev/null 2>&1; then
        log_line "[INFO] freeradius_aaa container exists; recent auth errors (redacted):"
        timeout 10 docker logs --tail 50 freeradius_aaa 2>&1 | grep -iE '(password authentication failed|sql|error)' | tail -n 10 | mask_secrets || true
    else
        log_line "[INFO] freeradius_aaa container not found locally"
    fi
fi

# --- P0-3: Redis credential exposure & memory policy ---
log_line "[INFO] === P0-3: Redis Config & Policy Check ==="
grep -rn --include='*.yml' --include='*.yaml' --include='Dockerfile*' \
    -E '(--requirepass|maxmemory-policy)' . 2>/dev/null | head -n 25 | mask_secrets || true

if [[ "$DRY_RUN" -eq 0 ]] && command -v docker >/dev/null 2>&1; then
    redis_container="$(docker ps -a --format '{{.Names}}' 2>/dev/null | grep -i redis | head -n 1 || true)"
    if [[ -n "$redis_container" ]]; then
        cmd_redacted="$(docker inspect --format '{{json .Config.Cmd}}' "$redis_container" 2>/dev/null | mask_secrets || echo unavailable)"
        log_line "[INFO] Redis container [$redis_container] Config.Cmd (redacted): $cmd_redacted"
    else
        log_line "[INFO] No Redis container found locally"
    fi
fi

# --- P0-4: PHP Host vs Docker Parity ---
log_line "[INFO] === P0-4: PHP Host vs Docker Parity ==="
if [[ "$DRY_RUN" -eq 0 ]] && command -v php >/dev/null 2>&1; then
    log_line "[INFO] Host PHP: $(php -r 'echo PHP_VERSION;')"
fi
if [[ "$DRY_RUN" -eq 0 ]] && command -v composer >/dev/null 2>&1; then
    if timeout 30 composer check-platform-reqs --no-interaction >/dev/null 2>&1; then
        log_line "[INFO] composer check-platform-reqs: PASS"
    else
        log_line "[WARN] composer check-platform-reqs: FAIL (run directly to view missing/mismatched extensions)"
    fi
fi

# --- P0-5: Demo Seeder & compose.demo.yml ---
log_line "[INFO] === P0-5: Demo Seeder & Compose Config ==="
if [[ -f "database/seeders/DemoSeeder.php" ]]; then
    log_line "[INFO] database/seeders/DemoSeeder.php: PRESENT"
else
    log_line "[WARN] database/seeders/DemoSeeder.php: MISSING"
fi
if [[ -f "compose.demo.yml" ]]; then
    if [[ "$DRY_RUN" -eq 0 ]] && command -v docker >/dev/null 2>&1; then
        if timeout 20 docker compose -f compose.demo.yml config --quiet 2>/dev/null; then
            log_line "[INFO] compose.demo.yml validation: PASS"
        else
            log_line "[WARN] compose.demo.yml validation: FAIL (likely missing env var such as REPLICATION_PASSWORD)"
        fi
    fi
else
    log_line "[INFO] compose.demo.yml: NOT PRESENT"
fi

# --- P0-6: PHPStan Level 8 ---
log_line "[INFO] === P0-6: PHPStan Level 8 ==="
if [[ -x "vendor/bin/phpstan" ]]; then
    log_line "[INFO] vendor/bin/phpstan: PRESENT"
    if [[ "$DRY_RUN" -eq 0 && "$RUN_PHPSTAN" -eq 1 ]]; then
        phpstan_out="${LOG_DIR:-/tmp}/p0_6_phpstan.log"
        if timeout 300 vendor/bin/phpstan analyse --level=8 --no-progress > "$phpstan_out" 2>&1; then
            log_line "[INFO] P0-6 RESULT: PASS (log: $phpstan_out)"
        else
            log_line "[WARN] P0-6 RESULT: FAIL (inspect error count and categories in $phpstan_out)"
        fi
    else
        log_line "[INFO] P0-6 EXECUTION: SKIPPED (pass --run-phpstan to run)"
    fi
else
    log_line "[WARN] vendor/bin/phpstan: NOT FOUND"
fi

# --- P0-7: Feature Test Suite Inventory ---
log_line "[INFO] === P0-7: Feature Test Suite Inventory ==="
if [[ -d "tests/Feature" ]]; then
    find tests/Feature -maxdepth 2 -type d | sort | while read -r d; do
        cnt="$(find "$d" -type f -name '*Test.php' | wc -l | tr -d ' ')"
        log_line "[INFO] Suite [$d]: $cnt test file(s)"
    done
fi

# --- P0-8: Independent Review Docs ---
log_line "[INFO] === P0-8: Review Reports Presence ==="
for doc in docs/audit/FINAL_CODE_REVIEW.md docs/audit/FINAL_SECURITY_AUDIT.md; do
    if [[ -f "$doc" ]]; then
        log_line "[INFO] $doc: PRESENT"
    else
        log_line "[INFO] $doc: MISSING"
    fi
done

log_line "[INFO] P0 read-only checks completed."
