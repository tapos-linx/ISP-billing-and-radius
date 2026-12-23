# Capacity Benchmark Plan — Reconciling 1K–10K vs 1M–10M Scale Claims

**Document Version:** 1.0  
**Status:** NOT VERIFIED — All benchmarks below are planned, unexecuted, and carry no measured numbers.  
**Owner:** Tapos (N M Hedyetullah Tapos)  
**Date:** 12 December 2026

---

## 1. Conflicting Scale Claims Audit

| Source Document | Claimed Scale | Evidence Status |
|-----------------|---------------|-----------------|
| `BASELINE_AND_RULES.md`, `PRD.md` (NFR-002), `STAGE_1_DISCOVERY_RESEARCH.md` (ASM-02), `openapi.yaml`, `architecture/DATA_FLOW.md` | **1M–10M subscribers** | DESIGNED ONLY — No load test evidence |
| `01_PRD.md` | **5M–10M subscribers** ("Up to 10,000,000 active sessions") | DESIGNED ONLY — No load test evidence |
| `AUTHORITATIVE_ARCHITECTURE.md` (Profile Matrix → Production) | **50,000+ concurrent** | DESIGNED ONLY — No load test evidence |
| `PERFORMANCE_BENCHMARK.md` (v2.2.1) | **1,000–5,000+ active subscriber concurrency** (tested 2,500 peak, 5,000 stress) | **IMPLEMENTED & TESTED** — Only verified scale |
| `NBR_BTRC_REGULATORY_COMPLIANCE_PACK.md` | **10M scale storage: ~28 TB / 2 years** | DESIGNED ONLY — Calculated, not measured |

**Conclusion:** The only empirically verified scale is **5,000 concurrent subscribers**. All 1M–10M claims are DESIGNED ONLY with zero benchmark evidence.

---

## 2. Synthetic Load Test Suite — Tooling & Configs

### 2.1 API / Webhook Layer — k6

**File:** `bench/k6/api_webhook_load.js`

```javascript
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Rate } from 'k6/metrics';

const errorRate = new Rate('errors');
const BASE_URL = __ENV.BASE_URL || 'http://127.0.0.1:8000';
const TENANT_TOKEN = __ENV.TENANT_TOKEN || '';

export const options = {
  scenarios: {
    // Ramp to target concurrency over 5m, hold 10m, ramp down 2m
    api_mixed: {
      executor: 'ramping-vus',
      stages: [
        { duration: '5m', target: __ENV.TARGET_VUS || 100 },
        { duration: '10m', target: __ENV.TARGET_VUS || 100 },
        { duration: '2m', target: 0 },
      ],
      gracefulRampDown: '30s',
    },
    // Burst: 1st-of-month renewal spike (10x baseline for 60s)
    webhook_burst: {
      executor: 'ramping-arrival-rate',
      startRate: 10,
      timeUnit: '1s',
      preAllocatedVUs: 500,
      maxVUs: 2000,
      stages: [
        { duration: '30s', target: 100 },   // warmup
        { duration: '60s', target: 1000 },  // burst peak
        { duration: '30s', target: 10 },    // cooldown
      ],
    },
  },
  thresholds: {
    'http_req_duration{name:api_p99}': ['p(99)<80'],      // NFR-001 API P99 < 80ms
    'http_req_duration{name:webhook_p99}': ['p(99)<3000'], // NFR-001 MFS unblock < 3s
    'errors': ['rate<0.001'],                              // <0.1% error rate
  },
};

const headers = {
  'Content-Type': 'application/json',
  'Authorization': `Bearer ${TENANT_TOKEN}`,
  'X-Tenant-ID': __ENV.TENANT_ID || '1',
};

function apiMix() {
  const endpoints = [
    { name: 'subscribers_list', url: '/api/v1/subscribers?per_page=50', weight: 30 },
    { name: 'subscriber_detail', url: `/api/v1/subscribers/${randomSubscriberId()}`, weight: 25 },
    { name: 'invoices_list', url: '/api/v1/invoices?status=unpaid', weight: 15 },
    { name: 'tariffs_list', url: '/api/v1/tariffs', weight: 10 },
    { name: 'nas_list', url: '/api/v1/nas', weight: 10 },
    { name: 'cognac_status', url: '/api/v1/noc/telemetry', weight: 10 },
  ];
  const pick = weightedRandom(endpoints);
  const res = http.get(`${BASE_URL}${pick.url}`, { headers, tags: { name: `api_${pick.name}` } });
  check(res, { 'status 200': (r) => r.status === 200 });
  errorRate.add(res.status !== 200);
  sleep(Math.random() * 0.5 + 0.1);
}

function webhookBurst() {
  const payload = JSON.stringify({
    trx_id: `BENCH_${Date.now()}_${Math.random().toString(36).slice(2)}`,
    subscriber_id: randomSubscriberId(),
    amount_bdt: 500,
    status: 'PAID',
    signature: generateHmac('BENCH_SECRET', payload), // placeholder
  });
  const res = http.post(`${BASE_URL}/api/v1/webhooks/bkash`, payload, {
    headers: { ...headers, 'X-Signature': payload.signature },
    tags: { name: 'webhook_bkash' },
  });
  check(res, { 'status 200': (r) => r.status === 200 });
  errorRate.add(res.status !== 200);
}

export default function () {
  if (__ENV.SCENARIO === 'webhook_burst') {
    webhookBurst();
  } else {
    apiMix();
  }
}

function randomSubscriberId() { /* returns UUID from pre-seeded pool */ }
function weightedRandom(arr) { /* weighted pick */ }
function generateHmac(secret, payload) { /* HMAC-SHA256 */ }
```

**Run command:**
```bash
k6 run --env BASE_URL=http://127.0.0.1:8000 \
  --env TENANT_TOKEN=<token> --env TENANT_ID=1 \
  --env TARGET_VUS=500 \
  bench/k6/api_webhook_load.js --out json=bench/results/k6_api_$(date +%s).json
```

---

### 2.2 FreeRADIUS AAA — radperf / radclient

**File:** `bench/radius/aaa_load_test.sh`

```bash
#!/usr/bin/env bash
# FreeRADIUS Auth + Acct + CoA load generator
# Target: 900s interim interval = ~7,800 packets/sec @ 7M sessions
#   (7,000,000 sessions / 900s = 7,778 acct-interim/sec)
#   + 1:1 auth:acct ratio ≈ 15,555 pps aggregate

set -euo pipefail

RADIUS_HOST="${RADIUS_HOST:-127.0.0.1}"
AUTH_PORT="${AUTH_PORT:-1816}"
ACCT_PORT="${ACCT_PORT:-1817}"
COA_PORT="${COA_PORT:-3801}"
SECRET="${RADIUS_SECRET:-testing123}"
DURATION="${DURATION:-600}"  # 10 minutes
CONCURRENCY="${CONCURRENCY:-100}"  # parallel radclient workers
RATE_PPS="${RATE_PPS:-8000}"       # target packets/sec

# Pre-generate subscriber credentials (username = sub_<ID>@isp, password = secret)
# Seeded into Citus radcheck + Redis fast-path before test
SUBSCRIBER_POOL="/tmp/subscriber_pool_${RATE_PPS}.txt"
if [[ ! -f "$SUBSCRIBER_POOL" ]]; then
  python3 -c "
import sys
n = int(sys.argv[1])
with open(sys.argv[2], 'w') as f:
    for i in range(n):
        f.write(f'sub_{i:07d}@isp\tsecret_{i:07d}\n')
  " "$((RATE_PPS * 2))" "$SUBSCRIBER_POOL"
fi

# radperf is preferred (multi-threaded, UDP async); fallback to radclient loop
if command -v radperf &>/dev/null; then
  echo "Using radperf (preferred)"
  radperf -h "$RADIUS_HOST" -p "$AUTH_PORT" -s "$SECRET" \
    -u "$SUBSCRIBER_POOL" -n "$CONCURRENCY" -r "$RATE_PPS" -t "$DURATION" \
    -o "bench/results/radperf_auth_$(date +%s).csv"
  radperf -h "$RADIUS_HOST" -p "$ACCT_PORT" -s "$SECRET" \
    -u "$SUBSCRIBER_POOL" -n "$CONCURRENCY" -r "$RATE_PPS" -t "$DURATION" \
    -o "bench/results/radperf_acct_$(date +%s).csv"
else
  echo "radperf not found; using radclient loop (slower)"
  # radclient cannot sustain high pps; this is a BEST-EFFORT fallback
  for ((i=0; i<CONCURRENCY; i++)); do
    (
      while true; do
        read -r user pass < <(shuf -n 1 "$SUBSCRIBER_POOL")
        echo "User-Name=$user,User-Password=$pass,NAS-IP-Address=10.250.10.1" \
          | radclient -x -r 2 -t 5 "$RADIUS_HOST:$AUTH_PORT" auth "$SECRET" >/dev/null 2>&1
        sleep 0.001
      done
    ) &
  done
  wait
fi

# CoA/PoD burst test (simulate fleet speed change / expiry kick)
bench/radius/coa_burst_test.sh "$RADIUS_HOST" "$COA_PORT" "$SECRET" "$SUBSCRIBER_POOL"
```

**CoA Burst Test:** `bench/radius/coa_burst_test.sh`

```bash
#!/usr/bin/env bash
# RFC 5176 CoA/PoD burst — measure DLQ drain rate
# Target: 10,000 CoA requests in 60s, measure ACK latency P99 < 500ms
# DLQ drain: failed CoA → failed_coa_jobs table → retry worker → measure drain time

RADIUS_HOST="$1"; COA_PORT="$2"; SECRET="$3"; POOL="$4"
DURATION=60
TARGET_COA=10000

echo "Starting CoA burst: $TARGET_COA requests over ${DURATION}s"
start=$(date +%s%3N)
for i in $(seq 1 $TARGET_COA); do
  read -r user _ < <(shuf -n 1 "$POOL")
  # CoA-Request with Mikrotik-Rate-Limit change
  printf 'User-Name=%s\nMikrotik-Rate-Limit=50M/50M 60M/60M 30M/30M 10/10 8 10M/10M\n' "$user" \
    | radclient -x -r 1 -t 3 "$RADIUS_HOST:$COA_PORT" coa "$SECRET" >> "bench/results/coa_burst_$(date +%s).log" 2>&1 &
  # Rate limit to target
  if (( i % 167 == 0 )); then sleep 1; fi
done
wait
end=$(date +%s%3N)
echo "CoA burst completed in $((end-start)) ms"
# Post-process: extract ACK latency P50/P95/P99 from log, compute DLQ entries
python3 bench/radius/parse_coa_results.py "bench/results/coa_burst_$(date +%s).log"
```

---

### 2.3 Citus Distributed SQL — pgbench

**File:** `bench/citus/pgbench_citus.sh`

```bash#!/usr/bin/env bash
# pgbench against Citus coordinator (distributed queries) and workers (local shard queries)
# Tests: subscriber lookup (PK), radcheck/radreply join, invoice insert, CoA job enqueue

set -euo pipefail

CITUS_HOST="${CITUS_HOST:-127.0.0.1}"
CITUS_PORT="${CITUS_PORT:-5435}"
DB_NAME="${DB_NAME:-isp_bss_oss}"
DB_USER="${DB_USER:-isp_admin}"
DURATION="${DURATION:-300}"  # 5 minutes
CLIENTS="${CLIENTS:-64}"
JOBS="${JOBS:-8}"

# Custom script: simulates real workload mix
cat > /tmp/pgbench_citus.sql <<'SQL'
\set subscriber_id random(1, 10000000)
\set nas_id random(1, 100)

-- 1. Subscriber PK lookup (distributed, routes to single shard)
SELECT s.*, r.attribute, r.op, r.value
FROM subscribers s
JOIN radcheck r ON r.username = s.username
WHERE s.subscriber_id = :subscriber_id;

-- 2. Invoice insert (distributed, co-located on subscriber_id)
INSERT INTO invoices (subscriber_id, amount_bdt, status, period_start, period_end, due_date)
VALUES (:subscriber_id, 500, 'unpaid', NOW() - INTERVAL '30 days', NOW(), NOW() + INTERVAL '7 days')
ON CONFLICT DO NOTHING;

-- 3. CoA job enqueue (distributed)
INSERT INTO coa_jobs (subscriber_id, nas_id, request_type, attributes, status)
VALUES (:subscriber_id, :nas_id, 'coa', '{"Mikrotik-Rate-Limit":"100M/100M"}', 'pending');

-- 4. Reference table join (tariffs - replicated, local on every worker)
SELECT t.* FROM tariffs t WHERE t.tariff_id = (SELECT tariff_id FROM subscribers WHERE subscriber_id = :subscriber_id);
SQL

# Run against coordinator (distributed planner)
pgbench -h "$CITUS_HOST" -p "$CITUS_PORT" -U "$DB_USER" -d "$DB_NAME" \
  -f /tmp/pgbench_citus.sql -c "$CLIENTS" -j "$JOBS" -T "$DURATION" \
  -r --log --progress=10 \
  > "bench/results/pgbench_citus_coord_$(date +%s).log" 2>&1

# Run against worker 1 (local shard queries - bypass coordinator)
# Requires direct worker connection; reveals shard-local performance
pgbench -h citus_worker_1 -p 5432 -U "$DB_USER" -d "$DB_NAME" \
  -f /tmp/pgbench_citus.sql -c "$CLIENTS" -j "$JOBS" -T "$DURATION" \
  > "bench/results/pgbench_citus_worker1_$(date +%s).log" 2>&1
```

---

### 2.4 ClickHouse IPDR Ingestion — clickhouse-benchmark

**File:** `bench/clickhouse/ipdr_ingest.sh`

```bash
#!/usr/bin/env bash
# ClickHouse IPDR bulk ingestion + forensic query benchmark
# Target: >25,000 rows/sec sustained ingestion; sub-100ms forensic query

CLICKHOUSE_HOST="${CLICKHOUSE_HOST:-127.0.0.1}"
CLICKHOUSE_PORT="${CLICKHOUSE_PORT:-8124}"
DURATION="${DURATION:-300}"

# Generate 10M synthetic IPDR rows (CSV) — ~2 years at 10M subs
python3 -c "
import csv, random, time
from datetime import datetime, timedelta
start = datetime(2025, 1, 1)
with open('/tmp/ipdr_10m.csv', 'w') as f:
    w = csv.writer(f)
    w.writerow(['event_time','framed_ip','subscriber_id','nas_id','bytes_up','bytes_down','acct_session_id'])
    for i in range(10_000_000):
        t = start + timedelta(seconds=random.randint(0, 63072000))  # 2 years
        w.writerow([
            t.isoformat(),
            f'100.64.{random.randint(0,255)}.{random.randint(1,254)}',
            random.randint(1, 10_000_000),
            random.randint(1, 100),
            random.randint(1000, 10_000_000),
            random.randint(1000, 10_000_000),
            f'{random.getrandbits(64):016x}'
        ])
"

# Ingestion benchmark
clickhouse-client --host "$CLICKHOUSE_HOST" --port "$CLICKHOUSE_PORT" \
  --query "INSERT INTO ipdr FORMAT CSV" < /tmp/ipdr_10m.csv \
  2> "bench/results/clickhouse_ingest_$(date +%s).log"

# Forensic query benchmark (BTRC audit: all ports for a CGNAT IP over 7 days)
clickhouse-client --host "$CLICKHOUSE_HOST" --port "$CLICKHOUSE_PORT" \
  --query "
    SELECT framed_ip, subscriber_id, count(*) as sessions, sum(bytes_up+bytes_down) as total_bytes
    FROM ipdr
    WHERE framed_ip = '100.64.123.45' AND event_time >= now() - INTERVAL 7 DAY
    GROUP BY framed_ip, subscriber_id
    ORDER BY total_bytes DESC
  " --format JSONEachRow \
  > "bench/results/clickhouse_forensic_$(date +%s).json" 2>&1
```

---

### 2.5 Redis Fast-Path — redis-benchmark + custom Lua

**File:** `bench/redis/fastpath_bench.sh`

```bash
#!/usr/bin/env bash
# Redis fast-path: GET/SET latency at 10M keys, noeviction pressure test

REDIS_HOST="${REDIS_HOST:-127.0.0.1}"
REDIS_PORT="${REDIS_PORT:-6381}"
AUTH="${REDIS_PASSWORD:-}"

# Pre-populate 1M keys (sample of 10M) — radius:auth:{username} → JSON blob
python3 -c "
import redis, json, sys
r = redis.Redis(host=sys.argv[1], port=int(sys.argv[2]), password=sys.argv[3] or None, decode_responses=True)
pipe = r.pipeline()
for i in range(1_000_000):
    key = f'radius:auth:sub_{i:07d}@isp'
    val = json.dumps({'username': f'sub_{i:07d}@isp', 'password': f'secret_{i:07d}', 'rate_limit': '20M/20M', 'pool': 'pool_1', 'nas_id': 1})
    pipe.set(key, val)
    if i % 50000 == 0: pipe.execute(); pipe = r.pipeline()
pipe.execute()
print('Populated 1M keys')
" "$REDIS_HOST" "$REDIS_PORT" "$AUTH"

# Benchmark GET (fast-path hit) — target P99 < 0.4ms
redis-benchmark -h "$REDIS_HOST" -p "$REDIS_PORT" -a "$AUTH" \
  -t get -n 1000000 -c 100 -P 10 \
  --csv > "bench/results/redis_get_$(date +%s).csv"

# Benchmark SET (cache populate on miss) — target P99 < 1ms
redis-benchmark -h "$REDIS_HOST" -p "$REDIS_PORT" -a "$AUTH" \
  -t set -n 100000 -c 50 -P 10 \
  --csv > "bench/results/redis_set_$(date +%s).csv"

# Memory footprint at 10M keys (extrapolate from 1M)
redis-cli -h "$REDIS_HOST" -p "$REDIS_PORT" -a "$AUTH" INFO memory \
  > "bench/results/redis_memory_$(date +%s).txt"
```

---

## 3. Explicit Pass/Fail SLOs

| Benchmark | Metric | Pass Threshold | Fail Threshold | Status |
|-----------|--------|----------------|----------------|--------|
| **k6 API** | P99 latency (subscriber CRUD) | < 80 ms | ≥ 80 ms | NOT VERIFIED |
| **k6 API** | P99 latency (MFS webhook → unblock) | < 3,000 ms | ≥ 3,000 ms | NOT VERIFIED |
| **k6 API** | Error rate (all endpoints) | < 0.1% | ≥ 0.1% | NOT VERIFIED |
| **radperf Auth** | P99 Access-Accept latency (Redis hit) | < 0.4 ms | ≥ 0.4 ms | NOT VERIFIED |
| **radperf Auth** | P99 Access-Accept latency (Citus miss) | < 10 ms | ≥ 10 ms | NOT VERIFIED |
| **radperf Acct** | P99 Accounting-Response latency | < 15 ms | ≥ 15 ms | NOT VERIFIED |
| **radperf Throughput** | Sustained pps (auth+acct) @ 7M sessions | ≥ 15,555 pps | < 15,555 pps | NOT VERIFIED |
| **CoA Burst** | P99 CoA-ACK latency | < 500 ms | ≥ 500 ms | NOT VERIFIED |
| **CoA Burst** | DLQ drain rate (failed → retried → success) | > 95% in 60s | ≤ 95% in 60s | NOT VERIFIED |
| **pgbench Coordinator** | TPS (distributed subscriber lookup + write mix) | ≥ 5,000 TPS | < 5,000 TPS | NOT VERIFIED |
| **pgbench Worker** | TPS (local shard query) | ≥ 20,000 TPS | < 20,000 TPS | NOT VERIFIED |
| **ClickHouse Ingest** | Sustained ingestion rate | ≥ 25,000 rows/sec | < 25,000 rows/sec | NOT VERIFIED |
| **ClickHouse Query** | Forensic audit (7-day CGNAT IP) P99 | < 100 ms | ≥ 100 ms | NOT VERIFIED |
| **Redis GET** | P99 latency (1M keys, fast-path hit) | < 0.4 ms | ≥ 0.4 ms | NOT VERIFIED |
| **Redis Memory** | RSS at 10M keys (extrapolated) | < 8 GB | ≥ 8 GB | NOT VERIFIED |

---

## 4. Execution Matrix — Scale Tiers

| Tier | Subscriber Count | k6 VUs | radperf pps | pgbench Clients | ClickHouse Rows | Redis Keys | Duration | Purpose |
|------|------------------|--------|-------------|-----------------|-----------------|------------|----------|---------|
| **Baseline (Verified)** | 5,000 | 50 | 1,000 | 16 | 500K | 50K | 10m | Regression gate — MUST PASS before higher tiers |
| **Tier 1** | 100,000 | 200 | 10,000 | 32 | 10M | 1M | 15m | First distributed scale test |
| **Tier 2** | 1,000,000 | 500 | 50,000 | 64 | 100M | 10M | 20m | 1M milestone |
| **Tier 3** | 5,000,000 | 1,000 | 150,000 | 128 | 500M | 50M | 30m | 5M milestone |
| **Tier 4** | 10,000,000 | 2,000 | 300,000 | 256 | 1B | 100M | 30m | 10M ceiling |

**Gate Rule:** No tier runs until all SLOs in prior tier PASS. All results logged to `bench/results/` with timestamp. Any FAIL blocks progression.

---

## 5. Evidence & Artifact Locations

| Artifact | Path |
|----------|------|
| k6 scripts | `bench/k6/` |
| radperf/radclient scripts | `bench/radius/` |
| pgbench scripts | `bench/citus/` |
| ClickHouse scripts | `bench/clickhouse/` |
| Redis scripts | `bench/redis/` |
| Raw results (JSON/CSV/log) | `bench/results/` |
| Parsed SLO reports (auto-generated) | `bench/reports/` |
| This plan | `docs/audit/CAPACITY_BENCHMARK_PLAN.md` |

---

## 6. NOT VERIFIED Disclaimer

**ALL NUMBERS IN THIS DOCUMENT ARE PLAN TARGETS, NOT MEASURED RESULTS.**  
No benchmark has been executed at 1M, 5M, or 10M scale. The only verified scale remains **5,000 concurrent subscribers** (per `PERFORMANCE_BENCHMARK.md` v2.2.1).  
Do not cite any threshold, throughput, or latency figure from this plan as evidence of system capability.  
Execute the suite, collect evidence, then update this document with measured results and change status to `IMPLEMENTED & TESTED` per tier.

---

## 7. Next Steps

1. Provision benchmark harness environment (separate from staging/prod).
2. Seed Citus (128 shards), Redis, ClickHouse with synthetic data at Tier 1 scale.
3. Run Tier 1 baseline; publish `bench/reports/tier1_$(date +%Y%m%d).md`.
4. Iterate through tiers; update this document with measured results after each tier.
5. Reconcile hardware requirements (see `HARDWARE_REQUIREMENTS.md`) based on measured bottlenecks.

---

## 8. Isolated-Lab Part 10 Results (Gate 19)

**Date:** 23 December 2026  
**Branch:** `feat/enterprise-gui-completion`  
**SHA:** `2898fa86`  
**Command:** `./scripts/performance/01_part10_lab_benchmark.sh` (no flags)  
**Transient log:** `/tmp/part10_benchmark_20261223_103622.log` (removed after evidence capture)

**Environment:**
- Host: Linux; `bash -n` PASS and `shellcheck -S error` PASS on `scripts/performance/01_part10_lab_benchmark.sh`
- Containers running: `freeradius_aaa` (isp-billing/freeradius:3.2.3-libpq), `laravel_bss_oss` (infra-laravel_app), `citus_master` (citusdata/citus:12.1.3-alpine), `redis_cluster` (redis:7.2-alpine), plus monitoring stack
- FreeRADIUS auth `1812/udp -> 0.0.0.0:1812`; CoA `3799/udp -> 127.0.0.1:3799`; `citus_master:5432 -> 127.0.0.1:5432`
- `isp_test_citus` at `127.0.0.1:55432`: NOT listening on host
- `radtest`: missing on host (script uses a pure-Python RFC 2865 UDP fallback when credentials are provided)
- `radclient`: missing on host

**Measured results (`[ISOLATED LAB]` — isolated-lab measurements only, NOT production capacity proof):**

| # | Benchmark | Target | Measured result | Throughput | Error rate | Status |
|---|-----------|--------|-----------------|------------|------------|--------|
| 1 | Local RADIUS Access-Accept (P50/P95/P99) | < 10 ms | Not measured | N/A | N/A | `[BLOCKED]` |
| 2 | CoA / Disconnect (P99) | < 500 ms | Not measured | N/A | N/A | `[BLOCKED]` |
| 3 | MFS payment → mock reconnection (PHPUnit wall clock) | < 3 s | FAIL — exit=2, 12/12 errors, wall_clock=1216 ms | N/A | 12/12 tests errored | `[BLOCKED]` |

**Blocking reasons (exact; no fabricated or simulated numbers):**

1. **RADIUS auth:** `scripts/performance/01_part10_lab_benchmark.sh` skips the read-only probe unless `--username`, `--password-file`, and `--secret-file` are supplied. The RADIUS shared secret is protected in `infra/secrets/radius_secret.txt` and must not be read or exposed (Category A). No test user is confirmed seeded in `citus_master.radcheck`; seeding one would mutate production RADIUS/subscriber records (prohibited). `radtest` is missing on the host.
2. **CoA/Disconnect:** `01_part10_lab_benchmark.sh` does not implement CoA/Disconnect measurement; no `bench/radius/coa_burst_test.sh` exists despite being referenced by this plan. A safe CoA path would require a NAS client, the shared secret, and an active session — none verified as safe to use.
3. **MFS reconnection:** PHPUnit (`WebhookSecurityTest` + `DunningLifecycleAndWalledGardenTest`) ran against `isp_test_citus` / `isp_test_redis` but all 12 tests errored: `RedisException: Connection refused` and `SQLSTATE[08006] connection to server at "127.0.0.1", port 55432 failed`. The backing test services are not reachable from the isolated lab host, so the `<3 s` payment-to-reconnection latency cannot be measured. No records were inserted (connection refused before any write).

**Disclaimer:** These are isolated-lab measurements only. They do not constitute proof of 1M–10M production capacity. The only empirically verified scale remains 5,000 concurrent subscribers (per `PERFORMANCE_BENCHMARK.md` v2.2.1). All 1M–10M claims in this plan remain DESIGNED ONLY / NOT VERIFIED.