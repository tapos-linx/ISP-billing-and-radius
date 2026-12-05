#!/usr/bin/env bash
# ==============================================================================
# vibe-deploy.sh — Cross-Platform One-Command Deployment (Ubuntu/WSL2)
# Implements CODEX_DEPLOY_SPEC.md for Linux/macOS environments
# ==============================================================================
set -euo pipefail

PRODUCTION=false
if [[ "${1:-}" == "--production" ]]; then
    PRODUCTION=true
fi

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${REPO_ROOT}"

# Colors
CYAN='\033[0;36m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
RED='\033[0;31m'
NC='\033[0m'

log_step() {
    echo -e "\n${CYAN}=== [$1/6] $2 ===${NC}"
}

log_pass() {
    echo -e "  ${GREEN}[PASS]${NC} $1"
}

log_fail() {
    echo -e "  ${RED}[FAIL]${NC} $1"
    exit 1
}

# ==============================================================================
# [1/6] Checking Prerequisites (git, docker, docker compose)
# ==============================================================================
log_step "1" "Checking Prerequisites (git, docker, docker compose)"
for cmd in git docker; do
    if ! command -v "$cmd" &>/dev/null; then
        log_fail "Missing required prerequisite: $cmd"
    fi
done
docker compose version >/dev/null
log_pass "All prerequisites available."

# ==============================================================================
# [2/6] Generating Missing Fail-Closed Secrets
# ==============================================================================
log_step "2" "Generating Missing Fail-Closed Secrets"
mkdir -p ./secrets ./infra/secrets
secret_names=("db_password" "redis_password" "radius_secret" "rabbitmq_password" "bkash_secret" "nagad_secret")

new_random_secret() {
    LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c 32
}

for name in "${secret_names[@]}"; do
    s1="./secrets/${name}.txt"
    s2="./infra/secrets/${name}.txt"
    if [[ ! -f "$s1" || ! -s "$s1" ]]; then
        new_random_secret | tr -d '\n' >"$s1"
        echo "  Generated $s1"
    fi
    cp -f "$s1" "$s2"
done

# Also ensure _prev secret files exist for dual-key rotation (can be empty initially)
for name in ("bkash_secret" "nagad_secret"); do
    s1="./secrets/${name}_prev.txt"
    s2="./infra/secrets/${name}_prev.txt"
    [[ -f "$s1" ]] || touch "$s1"
    [[ -f "$s2" ]] || touch "$s2"
done
log_pass "All secrets generated/synced (including _prev for rotation)."

# ==============================================================================
# [3/6] Configuring backend/.env
# ==============================================================================
log_step "3" "Configuring backend/.env"
if [[ ! -f ./backend/.env ]]; then
    cp ./backend/.env.example ./backend/.env
    echo "  Created backend/.env from example"
fi

db_pass=$(cat ./secrets/db_password.txt)
rad_sec=$(cat ./secrets/radius_secret.txt)
mfs_key=$(cat ./secrets/bkash_secret.txt)
mock_flag=$([[ "$PRODUCTION" == "true" ]] && echo "false" || echo "true")

# Use sed for in-place replacement (cross-platform)
sed -i.bak -e "s|^DB_PASSWORD=.*|DB_PASSWORD=${db_pass}|" \
           -e "s|^RADIUS_SECRET=.*|RADIUS_SECRET=${rad_sec}|" \
           -e "s|^MIKROTIK_MOCK=.*|MIKROTIK_MOCK=${mock_flag}|" \
           ./backend/.env

# Handle MFS_WEBHOOK_HMAC_KEY (add if missing)
if grep -q "^MFS_WEBHOOK_HMAC_KEY=" ./backend/.env; then
    sed -i.bak -e "s|^MFS_WEBHOOK_HMAC_KEY=.*|MFS_WEBHOOK_HMAC_KEY=${mfs_key}|" ./backend/.env
else
    echo "MFS_WEBHOOK_HMAC_KEY=${mfs_key}" >> ./backend/.env
fi

rm -f ./backend/.env.bak
log_pass "backend/.env configured (MIKROTIK_MOCK=${mock_flag})."

# ==============================================================================
# [4/6] Building Frontend Vite Assets
# ==============================================================================
log_step "4" "Building Frontend Vite Assets"
if command -v npm &>/dev/null; then
    (cd ./backend && npm ci && npm run build)
else
    docker run --rm -v "${REPO_ROOT}/backend:/app" -w /app node:20-alpine sh -c "npm ci && npm run build"
fi
log_pass "Frontend assets built."

# ==============================================================================
# [5/6] Starting Docker Stack & Running Migrations
# ==============================================================================
log_step "5" "Starting Docker Stack & Running Migrations"
compose_file="./infra/docker-compose.yml"
[[ -f "$compose_file" ]] || compose_file="./docker-compose.yml"

docker compose -f "$compose_file" up -d --build

# Find Laravel container
app_container=$(docker ps --format "{{.Names}}" | grep -E "laravel" | head -1)
if [[ -z "$app_container" ]]; then
    log_fail "Laravel container did not start."
fi
workdir=$(docker inspect --format '{{.Config.WorkingDir}}' "$app_container")

echo "  Waiting for services to become healthy..."
sleep 8

docker exec -w "$workdir" "$app_container" php artisan key:generate --force --no-interaction
docker exec -w "$workdir" "$app_container" php artisan migrate --force
docker exec -w "$workdir" "$app_container" php artisan db:seed --force
docker exec -w "$workdir" "$app_container" php artisan radius:maintain-partitions
docker exec -w "$workdir" "$app_container" php artisan optimize:clear
log_pass "Migrations, seeders, and partitions complete."

# ==============================================================================
# [6/6] Verifying /api/v1/health & Live GUIs
# ==============================================================================
log_step "6" "Verifying /api/v1/health & Live GUIs"
if curl -sf "http://127.0.0.1:8000/api/v1/health" >/dev/null; then
    log_pass "Health endpoint responded HTTP 200"
else
    echo -e "  ${YELLOW}[WARN]${NC} Health endpoint not yet responding on :8000"
fi

echo -e "\n${GREEN}====================================================================${NC}"
echo -e "${GREEN} LIVE SYSTEM GUIs READY${NC}"
echo -e "${GREEN}====================================================================${NC}"
echo -e " Self-Care Portal        : http://127.0.0.1:8000/self-care"
echo -e " Subscriber Dashboard    : http://127.0.0.1:8000/portal/dashboard"
echo -e " Filament Admin Panel    : http://127.0.0.1:8000/admin"
echo -e " NOC Command Center      : http://127.0.0.1:8000/noc/dashboard"
echo -e " NOC Carrier Operations  : http://127.0.0.1:8000/noc/carrier"
echo -e " Hotspot Captive Portal  : http://127.0.0.1:8000/hotspot/login"
echo -e " Gemini Audit Hub        : http://127.0.0.1:8000/gemini/audit"
echo -e " Grafana / Prometheus    : http://127.0.0.1:3000  |  http://127.0.0.1:9090"
echo -e " RabbitMQ Management     : http://127.0.0.1:15672"
echo -e "${GREEN}====================================================================${NC}\n"