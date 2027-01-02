#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Ensure non-interactive bash shells (via BASH_ENV) evaluate ~/.bashrc exports.
sed -i '/case \$- in/,/esac/d' "${HOME}/.bashrc" 2>/dev/null || true

# 1. System packages: PHP 8.3 PostgreSQL/Redis extensions + CLI clients.
need_apt=()
php -m | grep -qx 'pgsql' || need_apt+=(php8.3-pgsql)
php -m | grep -qx 'redis' || need_apt+=(php8.3-redis)
command -v psql >/dev/null 2>&1 || need_apt+=(postgresql-client)
command -v redis-cli >/dev/null 2>&1 || need_apt+=(redis-tools)

if [ "${#need_apt[@]}" -gt 0 ]; then
  sudo DEBIAN_FRONTEND=noninteractive apt-get update -qq
  sudo DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${need_apt[@]}"
fi

# 2. Ensure Laravel writable directories exist without modifying tracked .gitkeep modes.
for dir in \
  "${REPO_ROOT}/backend/bootstrap/cache" \
  "${REPO_ROOT}/backend/storage/framework/cache/data" \
  "${REPO_ROOT}/backend/storage/framework/sessions" \
  "${REPO_ROOT}/backend/storage/framework/views" \
  "${REPO_ROOT}/backend/storage/logs"
do
  mkdir -p "${dir}"
  chmod 775 "${dir}"
done

# 3. Prepare local backend/.env (safe isolated mock mode, no hardcoded secrets).
if [ ! -f "${REPO_ROOT}/backend/.env" ]; then
  cp "${REPO_ROOT}/backend/.env.example" "${REPO_ROOT}/backend/.env"
fi

python3 - "${REPO_ROOT}/backend/.env" <<'PY'
import sys
from pathlib import Path

env_path = Path(sys.argv[1])
updates = {
    "DB_CONNECTION": "pgsql",
    "DB_HOST": "127.0.0.1",
    "DB_PORT": "5432",
    "DB_DATABASE": "isp_bss_oss",
    "DB_USERNAME": "isp_admin",
    "DB_PASSWORD": "",
    "REDIS_HOST": "127.0.0.1",
    "REDIS_PORT": "6379",
    "REDIS_PASSWORD": "",
    "CLICKHOUSE_HOST": "127.0.0.1",
    "CLICKHOUSE_PORT": "8123",
    "MIKROTIK_MOCK_MODE": "true",
}
lines = env_path.read_text().splitlines()
seen = set()
new_lines = []
for line in lines:
    stripped = line.lstrip("# ").strip()
    key = stripped.split("=", 1)[0] if "=" in stripped else None
    if key in updates and key not in seen:
        new_lines.append(f"{key}={updates[key]}")
        seen.add(key)
    else:
        new_lines.append(line)
for k, v in updates.items():
    if k not in seen:
        new_lines.append(f"{k}={v}")
env_path.write_text("\n".join(new_lines) + "\n")
PY

# 4. Install backend PHP + Node dependencies and build Vite assets.
(
  cd "${REPO_ROOT}/backend"
  composer install --prefer-dist --no-progress --no-interaction
  grep -q '^APP_KEY=base64:' .env || php artisan key:generate --no-interaction --ansi
  npm ci --no-audit --no-fund
  npm run build
)

# 5. Install mobile TypeScript/Expo dependencies.
(
  cd "${REPO_ROOT}/mobile"
  npm ci --no-audit --no-fund
)

# 6. Install Python A2UI Copilot dependencies.
(
  cd "${REPO_ROOT}"
  python3 -m pip install --no-input -r ai_agent/requirements.txt
)

# 7. Start isolated local Citus PostgreSQL, Redis, and ClickHouse test/dev services (127.0.0.1 only).
ensure_container() {
  local name="$1"
  shift
  if docker ps --format '{{.Names}}' | grep -qx "${name}"; then
    return 0
  elif docker ps -a --format '{{.Names}}' | grep -qx "${name}"; then
    docker start "${name}" >/dev/null
  else
    docker run -d --name "${name}" "$@" >/dev/null
  fi
}

if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
  ensure_container isp-citus \
    -p 127.0.0.1:5432:5432 \
    -e POSTGRES_DB=isp_bss_oss \
    -e POSTGRES_USER=isp_admin \
    -e POSTGRES_HOST_AUTH_METHOD=trust \
    citusdata/citus:12.1

  ensure_container isp-redis \
    -p 127.0.0.1:6379:6379 \
    redis:7-alpine

  ensure_container isp-clickhouse \
    -p 127.0.0.1:8123:8123 \
    clickhouse/clickhouse-server:24.3-alpine

  for _ in $(seq 1 30); do
    if pg_isready -h 127.0.0.1 -p 5432 -U isp_admin -d isp_bss_oss >/dev/null 2>&1 \
      && redis-cli -h 127.0.0.1 -p 6379 ping 2>/dev/null | grep -q PONG \
      && curl -sf http://127.0.0.1:8123/ping >/dev/null 2>&1; then
      break
    fi
    sleep 1
  done

  (
    cd "${REPO_ROOT}/backend"
    php artisan migrate --force --no-interaction
  )
fi
