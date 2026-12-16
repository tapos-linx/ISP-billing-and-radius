#!/usr/bin/env bash
set -euo pipefail

REPO="/root/projects/ISP-billing-and-radius"
BACKEND="$REPO/backend"
BRANCH="feat/enterprise-p1-hardening"
OPENCODE_MODEL="${OPENCODE_MODEL:-nvidia/nemotron-3.5-lightning-30b-a3b}"
PER_FILE_TIMEOUT="${PER_FILE_TIMEOUT:-180s}"

cd "$REPO"

echo "=== 0. Ensure branch: $BRANCH ==="
git checkout "$BRANCH" 2>/dev/null || git checkout -b "$BRANCH"

# ---------------------------------------------------------------------------
# 1. PHPStan per-file audit & fix loop (1 file per OpenCode call)
# ---------------------------------------------------------------------------
echo "=== 1. Auditing PHPStan errors (--error-format=json) ==="
cd "$BACKEND"

PHPSTAN_JSON=$(mktemp /tmp/phpstan_XXXXXX.json)
./vendor/bin/phpstan analyse --error-format=json --no-progress > "$PHPSTAN_JSON" || true

FAILING_FILES=$(python3 - "$PHPSTAN_JSON" << 'PY'
import json, sys

with open(sys.argv[1], "r", encoding="utf-8") as f:
    raw = f.read().strip()

# Strip any leading non-JSON warning lines if present
idx = raw.find("{")
if idx == -1:
    sys.exit(0)
data = json.loads(raw[idx:])

files = data.get("files", {})
for filepath, info in files.items():
    msgs = info.get("messages", [])
    if msgs:
        print(filepath)
PY
)

if [[ -z "$FAILING_FILES" ]]; then
  echo "[OK] PHPStan: 0 errors."
else
  while IFS= read -r FILE; do
    [[ -z "$FILE" ]] && continue
    echo "--- Fixing PHPStan errors in: $FILE ---"

    FILE_ERRORS=$(python3 - "$PHPSTAN_JSON" "$FILE" << 'PY'
import json, sys

with open(sys.argv[1], "r", encoding="utf-8") as f:
    raw = f.read()
data = json.loads(raw[raw.find("{"):])
msgs = data.get("files", {}).get(sys.argv[2], {}).get("messages", [])
for m in msgs:
    print(f"Line {m.get('line')}: {m.get('message')}")
PY
)

    PROMPT="Fix ONLY the PHPStan errors in $FILE. Do not modify unrelated files.
Errors:
$FILE_ERRORS

After editing, run: ./vendor/bin/phpstan analyse $FILE
Ensure 0 errors."

    timeout "$PER_FILE_TIMEOUT" opencode run --model "$OPENCODE_MODEL" "$PROMPT" || {
      echo "[WARN] OpenCode timed out or exited non-zero on $FILE"
    }

    echo "--- Re-checking $FILE ---"
    ./vendor/bin/phpstan analyse --no-progress "$FILE"
  done <<< "$FAILING_FILES"

  echo "=== Re-running full PHPStan ==="
  ./vendor/bin/phpstan analyse --no-progress
fi
rm -f "$PHPSTAN_JSON"

# ---------------------------------------------------------------------------
# 2. PHPUnit audit & per-file fix loop (starting with PostgresRlsIsolationTest)
# ---------------------------------------------------------------------------
echo "=== 2. Running PHPUnit test suite ==="
TEST_LOG=$(mktemp /tmp/phpunit_XXXXXX.log)
if ! php artisan test > "$TEST_LOG" 2>&1; then
  cat "$TEST_LOG"
  FAILED_TESTS=$(grep -oE 'tests/[^[:space:]:]+\.php' "$TEST_LOG" | sort -u || true)

  for TFILE in $FAILED_TESTS; do
    echo "--- Fixing failing test file: $TFILE ---"
    TERR=$(grep -A 15 -F "$TFILE" "$TEST_LOG" | head -n 40)

    PROMPT="Fix the failing PHPUnit test in $TFILE (or the exact source file it tests).
Keep changes minimal and PostgreSQL-compatible (no CREATE ROLE IF NOT EXISTS; use DO \$\$ blocks, FORCE ROW LEVEL SECURITY, and match actual column types in DB).
Failure excerpt:
$TERR

Verify by running: php artisan test $TFILE"

    timeout "$PER_FILE_TIMEOUT" opencode run --model "$OPENCODE_MODEL" "$PROMPT" || {
      echo "[WARN] OpenCode timed out on $TFILE"
    }
    php artisan test "$TFILE"
  done

  echo "=== Re-running full PHPUnit suite ==="
  php artisan test
else
  echo "[OK] All PHPUnit tests passed."
fi
rm -f "$TEST_LOG"

# ---------------------------------------------------------------------------
# 3. Task 4: CLOUD_RUN_BASE_URL check / completion
# ---------------------------------------------------------------------------
echo "=== 3. Checking Task 4 (CLOUD_RUN_BASE_URL) ==="
cd "$REPO"
CLOUD_RUN_HITS=$(grep -rn "CLOUD_RUN_BASE_URL" . --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.git || true)
if [[ -z "$CLOUD_RUN_HITS" ]]; then
  echo "[WARN] CLOUD_RUN_BASE_URL not found in repo; invoking OpenCode for Task 4..."
  timeout "$PER_FILE_TIMEOUT" opencode run --model "$OPENCODE_MODEL" \
    "Complete Task 4: configure CLOUD_RUN_BASE_URL in backend/config, .env.example, and any Cloud Run / CI config files cleanly without breaking existing tests."
else
  echo "$CLOUD_RUN_HITS"
fi

# ---------------------------------------------------------------------------
# 4. Run 3-container CI mirror
# ---------------------------------------------------------------------------
echo "=== 4. Running 3-container CI mirror ==="
if [[ -f "$REPO/docker-compose.ci.yml" ]]; then
  docker compose -f "$REPO/docker-compose.ci.yml" up --build --abort-on-container-exit --exit-code-from app
  docker compose -f "$REPO/docker-compose.ci.yml" down -v
elif [[ -f "$REPO/compose.ci.yml" ]]; then
  docker compose -f "$REPO/compose.ci.yml" up --build --abort-on-container-exit --exit-code-from app
  docker compose -f "$REPO/compose.ci.yml" down -v
elif [[ -x "$REPO/scripts/ci-mirror.sh" ]]; then
  "$REPO/scripts/ci-mirror.sh"
else
  echo "[INFO] No docker-compose.ci.yml / compose.ci.yml / scripts/ci-mirror.sh found at repo root. Checking compose files:"
  ls -la "$REPO"/*compose*.yml 2>/dev/null || true
fi

# ---------------------------------------------------------------------------
# 5. Commit, push feat/enterprise-p1-hardening, and poll GitHub Actions
# ---------------------------------------------------------------------------
echo "=== 5. Pushing $BRANCH and polling GitHub Actions ==="
if [[ -n "$(git status --porcelain)" ]]; then
  git add -A
  git commit -m "fix: resolve remaining PHPStan, PostgresRlsIsolationTest, and Task 4 CLOUD_RUN_BASE_URL"
fi

git push -u origin "$BRANCH"

if command -v gh >/dev/null 2>&1; then
  sleep 5
  RUN_ID=$(gh run list --branch "$BRANCH" --limit 1 --json databaseId --jq '.[0].databaseId')
  if [[ -n "${RUN_ID:-}" ]]; then
    echo "Watching GitHub Actions run $RUN_ID..."
    gh run watch "$RUN_ID" --exit-status
  else
    echo "[WARN] No GitHub Actions run found yet for $BRANCH. Check with: gh run list --branch $BRANCH"
  fi
else
  echo "[INFO] 'gh' CLI not installed; check GitHub Actions manually."
fi
