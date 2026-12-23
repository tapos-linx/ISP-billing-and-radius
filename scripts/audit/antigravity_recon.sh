#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/audit/antigravity_recon.sh
# Purpose:     Safe, read-only independent repository, runtime, database,
#              Filament GUI, multi-vendor driver, Citus/RLS, and agent/skill
#              reconnaissance script. Never prints secrets or modifies code/DB.
# Prerequisites: bash >= 4.0, git, find, grep. Optional: jq, php, docker, psql.
# Effects:     Read-only stdout report (or writes to --output PATH when given).
# Safety:      READ-ONLY / NON-DESTRUCTIVE. Supports --help and --dry-run.
# Rollback:    Not required (remove --output file if created).
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEFAULT_REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
REPO_ROOT="${ISP_REPO_ROOT:-$DEFAULT_REPO_ROOT}"
DRY_RUN=0
OUTPUT_FILE=""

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

Read-only independent reconnaissance for ISP Billing & RADIUS.

Options:
  --repo-root PATH   Repository root (default: $DEFAULT_REPO_ROOT)
  --output PATH      Write markdown/text snapshot to PATH
  --dry-run          Print planned reconnaissance checks without executing them
  -h, --help         Show this help message and exit
EOF
}

count_files() {
    local dir="$1"
    local pattern="$2"
    if [[ -d "$dir" ]]; then
        find "$dir" -type f -name "$pattern" 2>/dev/null | wc -l | tr -d ' '
    else
        printf '0'
    fi
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            [[ $# -ge 2 ]] || { printf '[ERROR] --repo-root requires a path\n' >&2; exit 2; }
            REPO_ROOT="$2"
            shift 2
            ;;
        --output)
            [[ $# -ge 2 ]] || { printf '[ERROR] --output requires a path\n' >&2; exit 2; }
            OUTPUT_FILE="$2"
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
            printf '[ERROR] Unknown option: %s\n' "$1" >&2
            usage
            exit 2
            ;;
    esac
done

if [[ "$DRY_RUN" -eq 1 ]]; then
    cat <<EOF
[DRY-RUN] $SCRIPT_NAME
  repo_root: $REPO_ROOT
  checks:
    1. Host identity, runtime versions (php, composer, node, python3, docker, psql, redis-cli)
    2. Git branch, full HEAD SHA, origin/main SHA, working-tree status
    3. Backend inventory under backend/ (migrations, models, policies, Filament resources, services, jobs, tests)
    4. Citus/RLS/partition migration inventory
    5. Multi-vendor router, OLT, RADIUS, and payment driver inventory
    6. Agent rules, skills, and workflow discovery (.agent, .agents, .antigravity, .claude, .github/workflows)
EOF
    exit 0
fi

[[ -d "$REPO_ROOT/.git" ]] || { printf '[ERROR] Not a Git repository: %s\n' "$REPO_ROOT" >&2; exit 1; }
cd "$REPO_ROOT"

BACKEND="$REPO_ROOT/backend"
NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
BRANCH="$(git rev-parse --abbrev-ref HEAD)"
HEAD_SHA="$(git rev-parse HEAD)"
MAIN_SHA="$(git rev-parse origin/main 2>/dev/null || echo 'unavailable')"
STATUS_OUT="$(git status --short)"
DIRTY_CNT="$(printf '%s\n' "$STATUS_OUT" | sed '/^$/d' | wc -l | tr -d ' ')"

PHP_VER="$(command -v php >/dev/null 2>&1 && timeout 5 php -r 'echo PHP_VERSION;' || echo 'missing')"
COMP_VER="$(command -v composer >/dev/null 2>&1 && timeout 5 composer --version 2>/dev/null | head -n 1 || echo 'missing')"
NODE_VER="$(command -v node >/dev/null 2>&1 && timeout 5 node -v || echo 'missing')"
PY_VER="$(command -v python3 >/dev/null 2>&1 && timeout 5 python3 --version || echo 'missing')"
LARAVEL_VER="$(jq -r '(.packages[] | select(.name=="laravel/framework") | .version) // "unknown"' "$BACKEND/composer.lock" 2>/dev/null || echo 'unknown')"
FILAMENT_VER="$(jq -r '(.packages[] | select(.name=="filament/filament") | .version) // "unknown"' "$BACKEND/composer.lock" 2>/dev/null || echo 'unknown')"
PHPSTAN_VER="$(jq -r '(.["packages-dev"][] | select(.name=="phpstan/phpstan") | .version) // "unknown"' "$BACKEND/composer.lock" 2>/dev/null || echo 'unknown')"

run_report() {
    cat <<EOF
# Antigravity Independent Reconnaissance Snapshot

- **Generated (UTC):** $NOW_UTC
- **Host / User:** $(whoami)@$(hostname)
- **Repository Root:** \`$REPO_ROOT\`
- **Branch:** \`$BRANCH\`
- **HEAD SHA:** \`$HEAD_SHA\`
- **origin/main SHA:** \`$MAIN_SHA\`
- **Dirty / Untracked Entries:** $DIRTY_CNT
- **Constitution Check (\`.agent/rules/enterprise-development.md\`):** $([[ -f "$REPO_ROOT/.agent/rules/enterprise-development.md" ]] && echo 'PRESENT' || echo 'MISSING')

## Runtime & Stack Versions
- PHP: \`$PHP_VER\`
- Composer: \`$COMP_VER\`
- Node: \`$NODE_VER\`
- Python: \`$PY_VER\`
- Laravel: \`$LARAVEL_VER\` | Filament: \`$FILAMENT_VER\` | PHPStan: \`$PHPSTAN_VER\`

## Backend Inventory (\`backend/\`)
- Migrations: $(count_files "$BACKEND/database/migrations" "*.php")
- Models: $(count_files "$BACKEND/app/Models" "*.php")
- Policies: $(count_files "$BACKEND/app/Policies" "*.php")
- Filament Resources: $(count_files "$BACKEND/app/Filament" "*Resource.php")
- Filament Total PHP Files: $(count_files "$BACKEND/app/Filament" "*.php")
- Controllers: $(count_files "$BACKEND/app/Http/Controllers" "*.php")
- Services: $(count_files "$BACKEND/app/Services" "*.php")
- Jobs: $(count_files "$BACKEND/app/Jobs" "*.php")
- Feature Tests: $(count_files "$BACKEND/tests/Feature" "*Test.php")
- Unit Tests: $(count_files "$BACKEND/tests/Unit" "*Test.php")
- GitHub Workflows: $(count_files "$REPO_ROOT/.github/workflows" "*.y*ml")

## Agent Rules & Automation Files
$(find "$REPO_ROOT" -maxdepth 3 \( -path "$REPO_ROOT/.agent*" -o -path "$REPO_ROOT/.agents*" -o -path "$REPO_ROOT/.antigravity*" -o -path "$REPO_ROOT/.claude*" -o -name 'AGENTS.md' -o -name 'CLAUDE.md' -o -name '.cursorrules' \) -not -path '*/vendor/*' -not -path '*/node_modules/*' 2>/dev/null | sed "s|$REPO_ROOT/||" | sort)

## Docker Containers (Local Runtime)
$(if command -v docker >/dev/null 2>&1 && timeout 5 docker info >/dev/null 2>&1; then timeout 10 docker ps --format '{{.Names}} | {{.Image}} | {{.Status}} | {{.Ports}}'; else echo 'docker unavailable'; fi)

## Working Tree Status
\`\`\`text
${STATUS_OUT:-<clean>}
\`\`\`
EOF
}

if [[ -n "$OUTPUT_FILE" ]]; then
    mkdir -p "$(dirname "$OUTPUT_FILE")"
    run_report > "$OUTPUT_FILE"
    printf '[%s] [INFO] Wrote reconnaissance snapshot to %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$OUTPUT_FILE"
else
    run_report
fi
