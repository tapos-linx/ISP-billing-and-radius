#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/audit/01_repo_recon.sh
# Purpose:     Non-destructive repository reconnaissance for Phase 0 / Batch 0.
#              Collects Git branch, HEAD SHA vs expected audit SHA, working-tree
#              status, Laravel/Filament/PHP versions, inventory counts, and
#              optionally writes docs/enterprise-gui/GEMINI_RECONNAISSANCE.md.
# Prerequisites: bash >= 4.0, git, coreutils, find, grep. Optional: jq, php.
# Effects:     Read-only unless --write-report is passed (which writes only
#              the reconnaissance Markdown file inside --repo-root).
# Safety:      READ-ONLY by default. Supports --dry-run. Safe to rerun.
# Rollback:    If --write-report was used, remove or restore the generated
#              Markdown file via git checkout/rm.
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
EXPECTED_AUDIT_SHA="5baa672de68db51a7828facc41819a79b61fce72"
BASELINE_MAIN_SHA="9b917288418c9ef8377efd42cf5b943281e82e23"
TARGET_BRANCH="feat/enterprise-gui-completion"
WRITE_REPORT=0
DRY_RUN=0
TMP_REPORT=""

cleanup() {
    if [[ -n "$TMP_REPORT" && -f "$TMP_REPORT" ]]; then
        rm -f "$TMP_REPORT"
    fi
}
trap cleanup EXIT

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

Non-destructive Phase 0 repository reconnaissance script.

Options:
  --repo-root PATH    Repository directory (default: $REPO_ROOT)
  --write-report      Write docs/enterprise-gui/GEMINI_RECONNAISSANCE.md
  --dry-run           Generate preview to stdout without modifying files
  -h, --help          Show this help message and exit
EOF
}

require_cmd() {
    command -v "$1" >/dev/null 2>&1 || {
        printf '[ERROR] Required command not found: %s\n' "$1" >&2
        exit 127
    }
}

count_files() {
    local rel_dir="$1"
    local pattern="$2"
    if [[ -d "$REPO_ROOT/$rel_dir" ]]; then
        find "$REPO_ROOT/$rel_dir" -type f -name "$pattern" 2>/dev/null | wc -l | tr -d ' '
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
        --write-report)
            WRITE_REPORT=1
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
            printf '[ERROR] Unknown option: %s\n' "$1" >&2
            usage
            exit 2
            ;;
    esac
done

require_cmd "git"
require_cmd "find"

if [[ ! -d "$REPO_ROOT/.git" ]]; then
    printf '[ERROR] Not a Git repository: %s\n' "$REPO_ROOT" >&2
    exit 1
fi

cd "$REPO_ROOT"

NOW_UTC="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
ACTUAL_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
ACTUAL_SHA="$(git rev-parse HEAD)"
SHORT_STATUS="$(git status --short)"
DIRTY_COUNT="$(printf '%s\n' "$SHORT_STATUS" | sed '/^$/d' | wc -l | tr -d ' ')"
REMOTE_URL="$(git remote get-url origin 2>/dev/null | sed -E 's#(https?://)[^/@]+@#\1***@#' || echo "none")"

SHA_MATCH="DIFFERENT — treat actual SHA as new audit baseline"
if [[ "$ACTUAL_SHA" == "$EXPECTED_AUDIT_SHA" ]]; then
    SHA_MATCH="MATCHES supplied audit SHA"
fi

BRANCH_MATCH="NO (expected $TARGET_BRANCH)"
if [[ "$ACTUAL_BRANCH" == "$TARGET_BRANCH" ]]; then
    BRANCH_MATCH="YES"
fi

MAIN_EXISTS="NO"
if git cat-file -e "${BASELINE_MAIN_SHA}^{commit}" 2>/dev/null; then
    MAIN_EXISTS="YES"
fi

PHP_REQ="unknown"
LARAVEL_VER="unknown"
FILAMENT_VER="unknown"
if command -v jq >/dev/null 2>&1; then
    if [[ -f composer.json ]]; then
        PHP_REQ="$(jq -r '.require.php // "not_specified"' composer.json 2>/dev/null || echo "parse_error")"
    fi
    if [[ -f composer.lock ]]; then
        LARAVEL_VER="$(jq -r '(.packages[] | select(.name=="laravel/framework") | .version) // "not_found"' composer.lock 2>/dev/null || echo "parse_error")"
        FILAMENT_VER="$(jq -r '(.packages[] | select(.name=="filament/filament") | .version) // "not_found"' composer.lock 2>/dev/null || echo "parse_error")"
    fi
fi

MIGRATIONS_CNT="$(count_files "database/migrations" "*.php")"
MODELS_CNT="$(count_files "app/Models" "*.php")"
POLICIES_CNT="$(count_files "app/Policies" "*.php")"
FILAMENT_RES_CNT="$(count_files "app/Filament" "*Resource.php")"
FILAMENT_PAGES_CNT="$(count_files "app/Filament" "*.php")"
SERVICES_CNT="$(count_files "app/Services" "*.php")"
JOBS_CNT="$(count_files "app/Jobs" "*.php")"
TESTS_FEATURE_CNT="$(count_files "tests/Feature" "*Test.php")"
TESTS_UNIT_CNT="$(count_files "tests/Unit" "*Test.php")"
CI_WORKFLOWS_CNT="$(count_files ".github/workflows" "*.y*ml")"

TMP_REPORT="$(mktemp)"
cat > "$TMP_REPORT" <<EOF
# GEMINI Reconnaissance Report (Batch 0)

- **Generated (UTC):** $NOW_UTC
- **Repository:** \`$REPO_ROOT\`
- **Origin (redacted):** \`$REMOTE_URL\`
- **Actual Branch:** \`$ACTUAL_BRANCH\` (Matches target: $BRANCH_MATCH)
- **Actual HEAD SHA:** \`$ACTUAL_SHA\`
- **Supplied Audit SHA:** \`$EXPECTED_AUDIT_SHA\` ($SHA_MATCH)
- **Baseline \`main\` SHA present locally:** \`$BASELINE_MAIN_SHA\` ($MAIN_EXISTS)
- **Uncommitted / Untracked entries:** $DIRTY_COUNT

## Stack Versions (from composer.json / composer.lock)

- **PHP constraint (\`composer.json\`):** \`$PHP_REQ\`
- **\`laravel/framework\` (\`composer.lock\`):** \`$LARAVEL_VER\`
- **\`filament/filament\` (\`composer.lock\`):** \`$FILAMENT_VER\`

## Repository Inventory Counts

| Area | Count | Classification |
|---|---:|---|
| Migrations (\`database/migrations\`) | $MIGRATIONS_CNT | [NOT VERIFIED] |
| Models (\`app/Models\`) | $MODELS_CNT | [NOT VERIFIED] |
| Policies (\`app/Policies\`) | $POLICIES_CNT | [NOT VERIFIED] |
| Filament Resources (\`*Resource.php\`) | $FILAMENT_RES_CNT | [NOT VERIFIED] |
| All Filament PHP files | $FILAMENT_PAGES_CNT | [NOT VERIFIED] |
| Services (\`app/Services\`) | $SERVICES_CNT | [NOT VERIFIED] |
| Jobs (\`app/Jobs\`) | $JOBS_CNT | [NOT VERIFIED] |
| Feature Tests (\`tests/Feature\`) | $TESTS_FEATURE_CNT | [NOT VERIFIED] |
| Unit Tests (\`tests/Unit\`) | $TESTS_UNIT_CNT | [NOT VERIFIED] |
| GitHub Workflows | $CI_WORKFLOWS_CNT | [NOT VERIFIED] |

## Git Working-Tree Status

\`\`\`text
${SHORT_STATUS:-<clean>}
\`\`\`

## Top-Level Files & Directories

\`\`\`text
$(ls -1A | head -n 60)
\`\`\`
EOF

if [[ "$WRITE_REPORT" -eq 1 && "$DRY_RUN" -eq 0 ]]; then
    mkdir -p "$REPO_ROOT/docs/enterprise-gui"
    cp "$TMP_REPORT" "$REPO_ROOT/docs/enterprise-gui/GEMINI_RECONNAISSANCE.md"
    printf '[%s] [INFO] Wrote %s/docs/enterprise-gui/GEMINI_RECONNAISSANCE.md\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$REPO_ROOT"
else
    cat "$TMP_REPORT"
fi
