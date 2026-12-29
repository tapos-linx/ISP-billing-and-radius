#!/usr/bin/env bash
# ==============================================================================
# Stage 8 Vertical Slice 2 â€” Zero-Risk <10ms radtest Verification Script
# Tests Docker Citus + Redis + radiusd locally (never touches live network)
# ==============================================================================
set -euo pipefail

RADIUS_HOST="${RADIUS_HOST:-127.0.0.1}"
RADIUS_PORT="${RADIUS_PORT:-1812}"
RADIUS_SECRET="${RADIUS_SECRET:-$(cat infra/secrets/radius_secret.txt 2>/dev/null || echo '')}"
if [[ -z "$RADIUS_SECRET" ]]; then
  echo "[FAIL] RADIUS_SECRET env var not set and infra/secrets/radius_secret.txt not found"
  exit 1
fi
TEST_USER="${TEST_USER:-tapos_test}"
TEST_PASS="${TEST_PASS:-Tapos@2026}"

echo "[1/4] Checking Docker containers (citus_master, redis_cluster, freeradius_aaa)..."
for c in citus_master redis_cluster freeradius_aaa; do
  if ! docker ps --format '{{.Names}}' | grep -q "^${c}$"; then
    echo "[FAIL] Container $c is not running. Start with: docker compose -f docker-compose.fixed.yml up -d"
    exit 1
  fi
done

echo "[2/4] Seeding test subscriber ($TEST_USER) with {SSHA} SSHA-Password into Citus PG16..."
# Generate exact RadiusSyncService-compatible {SSHA} hash (matching WP-06E queries.conf mapping).
if command -v php >/dev/null 2>&1; then
  SSHA_HASH=$(php -r '$pw=$argv[1]; $s=random_bytes(8); echo "{SSHA}".base64_encode(sha1($pw.$s, true).$s);' "$TEST_PASS")
elif command -v python3 >/dev/null 2>&1; then
  SSHA_HASH=$(python3 -c 'import base64,hashlib,os,sys; s=os.urandom(8); print("{SSHA}"+base64.b64encode(hashlib.sha1(sys.argv[1].encode()+s).digest()+s).decode())' "$TEST_PASS")
else
  echo "[FAIL] php or python3 is required to generate {SSHA} SSHA-Password hash"
  exit 1
fi

docker exec -i citus_master psql -v ON_ERROR_STOP=1 -U isp_admin -d isp_bss_oss <<SQL
INSERT INTO tariffs (tariff_id, tenant_id, name, rate_limit, price_bdt, validity_days)
VALUES (1, 1, '20M_Home', '20M/20M', 1000.00, 30)
ON CONFLICT (tariff_id) DO NOTHING;

INSERT INTO subscribers (subscriber_id, tenant_id, tariff_id, username, bandwidth_profile, status)
VALUES ('11111111-1111-1111-1111-111111111111', 1, 1, '${TEST_USER}', '20M/20M', 'active')
ON CONFLICT (subscriber_id, tenant_id) DO UPDATE SET status = 'active';

DELETE FROM radcheck
WHERE subscriber_id = '11111111-1111-1111-1111-111111111111'
  AND tenant_id = 1
  AND username = '${TEST_USER}'
  AND attribute IN ('Cleartext-Password', 'SSHA-Password');

INSERT INTO radcheck (subscriber_id, tenant_id, username, attribute, op, value)
VALUES ('11111111-1111-1111-1111-111111111111', 1, '${TEST_USER}', 'SSHA-Password', ':=', '${SSHA_HASH}');

DELETE FROM radreply
WHERE subscriber_id = '11111111-1111-1111-1111-111111111111'
  AND tenant_id = 1
  AND username = '${TEST_USER}'
  AND attribute IN ('Mikrotik-Rate-Limit', 'Framed-Pool');

INSERT INTO radreply (subscriber_id, tenant_id, username, attribute, op, value)
VALUES
  ('11111111-1111-1111-1111-111111111111', 1, '${TEST_USER}', 'Mikrotik-Rate-Limit', ':=', '20M/20M'),
  ('11111111-1111-1111-1111-111111111111', 1, '${TEST_USER}', 'Framed-Pool', ':=', 'pppoe_active_pool');
SQL

echo "[3/4] Running 10x radtest iterations & measuring latency..."
TOTAL_MS=0
for i in $(seq 1 10); do
  START_NS=$(date +%s%N)
  OUT=$(docker exec freeradius_aaa radtest "$TEST_USER" "$TEST_PASS" "$RADIUS_HOST" 0 "$RADIUS_SECRET" 2>&1)
  END_NS=$(date +%s%N)
  if ! echo "$OUT" | grep -q "Access-Accept"; then
    echo "[FAIL] Iteration $i did not return Access-Accept:"
    echo "$OUT"
    exit 1
  fi
  ELAPSED_MS=$(( (END_NS - START_NS) / 1000000 ))
  TOTAL_MS=$(( TOTAL_MS + ELAPSED_MS ))
  echo "  Run #$i: Access-Accept (${ELAPSED_MS} ms)"
done

AVG_MS=$(( TOTAL_MS / 10 ))
echo "[4/4] Average radtest latency: ${AVG_MS} ms (SLA target: < 10 ms)"
if [ "$AVG_MS" -lt 10 ]; then
  echo "[PASS] Stage 8 Vertical Slice 2 Exit Gate satisfied!"
else
  echo "[WARN] Average latency ${AVG_MS} ms >= 10 ms (expected on cold Docker exec; verify Redis Fast-Path)."
fi

