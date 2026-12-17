#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/security/01_secret_scan.sh
# Purpose:     Read-only secret & credential-leak audit of the repository,
#              Git history (filenames), and .env ignore rules.
#              NEVER prints matched secret values — only file, line, rule name.
# Prerequisites: bash >= 4.0, git, grep. Optional: gitleaks.
# Effects:     Read-only inspection. Writes summary log if --log-file given.
# Safety:      READ-ONLY / NON-DESTRUCTIVE. Safe to rerun.
# Rollback:    Not required.
# ==============================================================================
set -Eeuo pipefail

SCRIPT_NAME="$(basename "$0")"
REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
LOG_FILE=""
DRY_RUN=0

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

Read-only secret exposure scan (never prints matched secret values).

Options:
  --repo-root PATH   Repository directory (default: $REPO_ROOT)
  --log-file PATH    Optional log file path
  --dry-run          Print scan plan only
  -h, --help         Show this help message and exit
EOF
}

log_msg() {
    local line
    line="[$(date -u +%Y-%m-%dT%H:%M:%SZ)] $1"
    printf '%s\n' "$line"
    if [[ "$DRY_RUN" -eq 0 && -n "$LOG_FILE" ]]; then
        printf '%s\n' "$line" >> "$LOG_FILE"
    fi
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --repo-root)
            [[ $# -ge 2 ]] || { log_msg "[ERROR] --repo-root requires a path" >&2; exit 2; }
            REPO_ROOT="$2"
            shift 2
            ;;
        --log-file)
            [[ $# -ge 2 ]] || { log_msg "[ERROR] --log-file requires a path" >&2; exit 2; }
            LOG_FILE="$2"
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
            log_msg "[ERROR] Unknown option: $1" >&2
            usage
            exit 2
            ;;
    esac
done

command -v git >/dev/null 2>&1 || { log_msg "[ERROR] git is required" >&2; exit 127; }
[[ -d "$REPO_ROOT/.git" ]] || { log_msg "[ERROR] Not a Git repo: $REPO_ROOT" >&2; exit 1; }
cd "$REPO_ROOT"

if [[ "$DRY_RUN" -eq 0 && -n "$LOG_FILE" ]]; then
    mkdir -p "$(dirname "$LOG_FILE")"
    : > "$LOG_FILE"
fi

log_msg "[INFO] Starting read-only secret scan on HEAD=$(git rev-parse --short HEAD)"

if [[ "$DRY_RUN" -eq 1 ]]; then
    log_msg "[INFO] DRY-RUN: would check tracked .env files, git history filenames, and pattern rules (values redacted)."
    exit 0
fi

log_msg "[INFO] === 1. Tracked Sensitive Filenames ==="
tracked_sens="$(git ls-files | grep -E '(^|/)\.env($|\.(?!example|sample|template))|\.pem$|\.key$|id_rsa|id_ed25519' -P 2>/dev/null || git ls-files | grep -E '\.pem$|\.key$|id_rsa|id_ed25519|(^|/)\.env$' || true)"
if [[ -n "$tracked_sens" ]]; then
    while IFS= read -r f; do
        log_msg "[WARN] TRACKED_SENSITIVE_FILE: $f"
    done <<< "$tracked_sens"
else
    log_msg "[INFO] No tracked .env or private-key filenames found."
fi

log_msg "[INFO] === 2. Local .env* Ignore Status ==="
find . -maxdepth 3 -name '.env*' -not -path './.git/*' 2>/dev/null | sort | while IFS= read -r envf; do
    if git check-ignore -q "$envf" 2>/dev/null; then
        log_msg "[INFO] IGNORED: $envf"
    else
        log_msg "[WARN] NOT_IGNORED: $envf"
    fi
done

log_msg "[INFO] === 3. Git History Sensitive File Names ==="
hist_sens="$(git log --all --name-only --pretty=format: 2>/dev/null | sort -u | grep -E '(^|/)\.env$|\.pem$|\.key$|id_rsa|id_ed25519' || true)"
if [[ -n "$hist_sens" ]]; then
    while IFS= read -r hf; do
        log_msg "[WARN] HISTORY_SENSITIVE_FILE: $hf"
    done <<< "$hist_sens"
else
    log_msg "[INFO] No .env or private-key filenames found in git history."
fi

log_msg "[INFO] === 4. High-Signal Secret Pattern Scan (Values Never Printed) ==="
scan_rule() {
    local rule_name="$1"
    local regex="$2"
    local hits
    hits="$(git grep -nI -E "$regex" -- ':!*.md' ':!scripts/security/01_secret_scan.sh' ':!*.lock' 2>/dev/null | cut -d: -f1,2 | head -n 20 || true)"
    if [[ -n "$hits" ]]; then
        while IFS= read -r loc; do
            log_msg "[WARN] RULE [$rule_name]: $loc"
        done <<< "$hits"
    else
        log_msg "[INFO] RULE [$rule_name]: 0 hits"
    fi
}

scan_rule "GOOGLE_API_KEY" 'AIza[0-9A-Za-z_-]{35}'
scan_rule "NVIDIA_API_KEY" 'nvapi-[0-9A-Za-z_-]{20,}'
scan_rule "GITHUB_TOKEN" '(ghp|gho|ghu|ghs|ghr)_[0-9A-Za-z]{36}'
scan_rule "PRIVATE_KEY_HEADER" '-----BEGIN (RSA|EC|OPENSSH|DSA|PGP)? ?PRIVATE KEY-----'
scan_rule "REDIS_CLI_REQUIREPASS" '--requirepass[[:space:]]+[^[:space:]]'

if command -v gitleaks >/dev/null 2>&1; then
    log_msg "[INFO] === 5. Gitleaks (redact=100%) ==="
    if timeout 120 gitleaks detect --source "$REPO_ROOT" --redact --no-banner 2>&1 | tail -n 10; then
        log_msg "[INFO] gitleaks: PASS (no leaks reported)"
    else
        log_msg "[WARN] gitleaks: FINDINGS DETECTED (run with --report-path for redacted JSON)"
    fi
else
    log_msg "[INFO] === 5. Gitleaks: NOT INSTALLED (deterministic pattern scan used above) ==="
fi

log_msg "[INFO] Read-only secret scan complete."
