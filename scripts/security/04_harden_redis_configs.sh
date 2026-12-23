#!/usr/bin/env bash
# ==============================================================================
# Script:      scripts/security/04_harden_redis_configs.sh
# Purpose:     Batch 4 (P0-3): Remove plaintext --requirepass / --masterauth
#              CLI flags from Redis startup commands across Compose and Helm
#              templates by writing a 0600 runtime config file (/tmp/redis-auth.conf),
#              and switch stage1/docker-compose.yml from allkeys-lru to noeviction.
# Prerequisites: bash >= 4.0, python3.
# Effects:     Default --dry-run prints proposed matches only.
#              With --apply: creates backups in /tmp/redis-hardening-bak-* first.
# Safety:      DRY-RUN by default. Never restarts live containers or prints secrets.
# Rollback:    Restore from /tmp/redis-hardening-bak-* or `git checkout -- <file>`.
# ==============================================================================
set -Eeuo pipefail

REPO_ROOT="${ISP_REPO_ROOT:-/root/projects/ISP-billing-and-radius}"
APPLY=0

usage() {
    cat <<EOF
Usage: $(basename "$0") [--dry-run | --apply] [--repo-root PATH]

Defaults to --dry-run. Pass --apply to write changes (with backups).
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --apply) APPLY=1; shift ;;
        --dry-run) APPLY=0; shift ;;
        --repo-root) REPO_ROOT="$2"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) printf '[ERROR] Unknown option: %s\n' "$1" >&2; exit 2 ;;
    esac
done

cd "$REPO_ROOT"

python3 - "$APPLY" <<'PY'
from pathlib import Path
import shutil, sys, time

apply_changes = sys.argv[1] == "1"
bak_dir = Path(f"/tmp/redis-hardening-bak-{int(time.time())}")

replacements = {
    "compose.prod.yml": [
        (
            'exec redis-server --appendonly yes --maxmemory 4gb --maxmemory-policy noeviction --requirepass "$$AUTH_PASS"',
            'umask 077 && printf "appendonly yes\\nmaxmemory 4gb\\nmaxmemory-policy noeviction\\nrequirepass %s\\n" "$$AUTH_PASS" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
    ],
    "compose.demo.yml": [
        (
            'exec redis-server --requirepass "$$AUTH_PASS" --masterauth "$$AUTH_PASS" --appendonly yes --maxmemory 512mb --maxmemory-policy noeviction',
            'umask 077 && printf "appendonly yes\\nmaxmemory 512mb\\nmaxmemory-policy noeviction\\nrequirepass %s\\nmasterauth %s\\n" "$$AUTH_PASS" "$$AUTH_PASS" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
        (
            'exec redis-server --replicaof redis_master 6379 --requirepass "$$AUTH_PASS" --masterauth "$$AUTH_PASS" --appendonly yes --maxmemory 512mb --maxmemory-policy noeviction',
            'umask 077 && printf "replicaof redis_master 6379\\nappendonly yes\\nmaxmemory 512mb\\nmaxmemory-policy noeviction\\nrequirepass %s\\nmasterauth %s\\n" "$$AUTH_PASS" "$$AUTH_PASS" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
    ],
    "stage1/docker-compose.yml": [
        (
            'exec redis-server --requirepass "$${REDIS_PASSWORD}" --appendonly yes --maxmemory 512mb --maxmemory-policy allkeys-lru',
            'umask 077 && printf "appendonly yes\\nmaxmemory 512mb\\nmaxmemory-policy noeviction\\nrequirepass %s\\n" "$${REDIS_PASSWORD}" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
        (
            'exec redis-server --appendonly yes --maxmemory 512mb --maxmemory-policy allkeys-lru',
            'exec redis-server --appendonly yes --maxmemory 512mb --maxmemory-policy noeviction',
        ),
    ],
    "infra/docker-compose.yml": [
        (
            'exec redis-server --requirepass "$$AUTH_PASS" --masterauth "$$AUTH_PASS" --appendonly yes --maxmemory 512mb --maxmemory-policy noeviction',
            'umask 077 && printf "appendonly yes\\nmaxmemory 512mb\\nmaxmemory-policy noeviction\\nrequirepass %s\\nmasterauth %s\\n" "$$AUTH_PASS" "$$AUTH_PASS" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
        (
            'exec redis-server --replicaof redis_master 6379 --requirepass "$$AUTH_PASS" --masterauth "$$AUTH_PASS" --appendonly yes --maxmemory 512mb --maxmemory-policy noeviction',
            'umask 077 && printf "replicaof redis_master 6379\\nappendonly yes\\nmaxmemory 512mb\\nmaxmemory-policy noeviction\\nrequirepass %s\\nmasterauth %s\\n" "$$AUTH_PASS" "$$AUTH_PASS" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
        (
            'exec redis-server --appendonly yes --maxmemory 4gb --maxmemory-policy noeviction --requirepass "$$AUTH_PASS"',
            'umask 077 && printf "appendonly yes\\nmaxmemory 4gb\\nmaxmemory-policy noeviction\\nrequirepass %s\\n" "$$AUTH_PASS" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
    ],
    "helm/isp-carrier-stack/templates/redis-sentinel.yaml": [
        (
            'exec redis-server --requirepass "$AUTH_PASS" --masterauth "$AUTH_PASS" --appendonly yes --maxmemory {{ .Values.redis.maxmemory }} --maxmemory-policy {{ .Values.redis.maxmemoryPolicy }}',
            'umask 077 && printf "appendonly yes\\nmaxmemory {{ .Values.redis.maxmemory }}\\nmaxmemory-policy {{ .Values.redis.maxmemoryPolicy }}\\nrequirepass %s\\nmasterauth %s\\n" "$AUTH_PASS" "$AUTH_PASS" > /tmp/redis-auth.conf && exec redis-server /tmp/redis-auth.conf',
        ),
    ],
}

total_hits = 0
for rel, pairs in replacements.items():
    p = Path(rel)
    if not p.exists():
        print(f"[SKIP] missing: {rel}")
        continue
    src = p.read_text()
    updated = src
    file_hits = 0
    for old, new in pairs:
        if old in updated:
            updated = updated.replace(old, new)
            file_hits += 1
        elif old.replace('"$$AUTH_PASS"', '\\"$$AUTH_PASS\\"') in updated:
            alt_old = old.replace('"$$AUTH_PASS"', '\\"$$AUTH_PASS\\"')
            updated = updated.replace(alt_old, new.replace('"$$AUTH_PASS"', '\\"$$AUTH_PASS\\"'))
            file_hits += 1
        elif old.replace('"$${REDIS_PASSWORD}"', '\\"$${REDIS_PASSWORD}\\"') in updated:
            alt_old = old.replace('"$${REDIS_PASSWORD}"', '\\"$${REDIS_PASSWORD}\\"')
            updated = updated.replace(alt_old, new.replace('"$${REDIS_PASSWORD}"', '\\"$${REDIS_PASSWORD}\\"'))
            file_hits += 1
    if file_hits > 0:
        total_hits += file_hits
        if apply_changes:
            bak_dir.mkdir(parents=True, exist_ok=True)
            bak_target = bak_dir / rel.replace("/", "__")
            shutil.copy2(p, bak_target)
            p.write_text(updated)
            print(f"[APPLIED] {rel} ({file_hits} replacement(s), backup={bak_target})")
        else:
            print(f"[DRY-RUN] {rel}: {file_hits} replacement(s) matched")
    else:
        print(f"[NO-MATCH] {rel}: check quoting manually")

print(f"Total matched replacement blocks: {total_hits}")
if not apply_changes:
    print("Re-run with --apply to write changes safely.")
PY
