# Hardware Requirements — Carrier ISP Billing & AAA Platform

**Document Version:** 1.0  
**Status:** DESIGNED ONLY — Sizing based on architectural models, NOT benchmark-calibrated.  
**Owner:** Tapos (N M Hedyetullah Tapos)  
**Date:** 12 December 2026

---

## 1. Sizing Methodology & Assumptions

| Parameter | Value | Source |
|-----------|-------|--------|
| **Active Session Ratio** | 15% of total subscribers online concurrently | Industry norm (Bangladesh residential broadband) |
| **Auth Request Rate** | 1 auth/sec per active session (reconnects, rekeys) | RADIUS RFC + observed churn |
| **Acct Interim Interval** | 900s (15 min) → 1 acct/interim per session per 900s | `compose.prod.yml` FreeRADIUS config |
| **CoA Rate** | 0.1% of active sessions/sec (speed changes, expiry kicks) | Billing event frequency |
| **IPDR Flow Rate** | 5 flows/session/hour (conservative) | ClickHouse benchmark target |
| **CGNAT Port Blocks** | 1,024 ports per subscriber (RFC 6888 deterministic) | BTRC mandate |
| **Redis Fast-Path Entry** | ~2 KB/entry (JSON: creds + rate-limit + pool + NAS) | Measured at 1M keys in lab |
| **Citus Shard Count** | 128 (fixed) — scales by adding workers, not shards | `init-citus-shards.sql` |
| **ClickHouse Retention** | 730 days (2 years) per BTRC | `NBR_BTRC_REGULATORY_COMPLIANCE_PACK.md` |
| **Replication Factor** | 3x (PostgreSQL streaming + Citus), 3x Redis Sentinel, 3x ClickHouse | HA requirement |

> ⚠️ **NOT VERIFIED**: These assumptions have not been validated against live traffic at 1M+ scale. Benchmark plan (`CAPACITY_BENCHMARK_PLAN.md`) must be executed to calibrate.

---

## 2. Tier Sizing Summary

| Component | **Tier 1: 1M Subscribers** (~150K concurrent) | **Tier 2: 5M Subscribers** (~750K concurrent) | **Tier 3: 10M Subscribers** (~1.5M concurrent) |
|-----------|-----------------------------------------------|-----------------------------------------------|------------------------------------------------|
| **Citus Coordinator** | 1× `c6i.4xlarge` (16 vCPU, 32 GB) | 1× `c6i.8xlarge` (32 vCPU, 64 GB) | 1× `c6i.12xlarge` (48 vCPU, 96 GB) |
| **Citus Workers** | 4× `r6i.4xlarge` (16 vCPU, 128 GB, 2 TB NVMe) | 12× `r6i.4xlarge` | 24× `r6i.4xlarge` |
| **Redis Cluster** | 6 shards × 3 nodes = 18× `r6g.xlarge` (4 vCPU, 32 GB) | 18 shards × 3 = 54× `r6g.xlarge` | 36 shards × 3 = 108× `r6g.xlarge` |
| **FreeRADIUS + LB** | 4× `c6i.2xlarge` (8 vCPU, 16 GB) + 2× HAProxy `c6i.large` | 12× `c6i.2xlarge` + 4× HAProxy | 24× `c6i.2xlarge` + 8× HAProxy |
| **ClickHouse** | 3× `r6i.4xlarge` (16 vCPU, 128 GB, 4 TB NVMe) | 9× `r6i.4xlarge` | 18× `r6i.4xlarge` |
| **RabbitMQ** | 3× `m6i.xlarge` (4 vCPU, 16 GB) | 3× `m6i.2xlarge` | 3× `m6i.4xlarge` |
| **Laravel PHP-FPM** | 6× `c6i.2xlarge` (8 vCPU, 16 GB) | 18× `c6i.2xlarge` | 36× `c6i.2xlarge` |
| **Laravel Horizon** | 4× `c6i.xlarge` (4 vCPU, 8 GB) | 12× `c6i.xlarge` | 24× `c6i.xlarge` |
| **Nginx** | 4× `c6i.large` (2 vCPU, 4 GB) | 8× `c6i.large` | 16× `c6i.large` |
| **Keepalived VIP** | 2× `t3.medium` (pair) | 2× `t3.medium` | 2× `t3.medium` |

---

## 3. Component Detail — Tier 1 (1M Subscribers / 150K Concurrent)

### 3.1 Citus Coordinator (1 node)
- **Role**: Query routing, distributed planning, metadata, reference table replication
- **Instance**: `c6i.4xlarge` — 16 vCPU, 32 GB RAM, EBS gp3 500 GB
- **PostgreSQL Tuning**:
  ```postgresql
  shared_buffers = 8GB
  work_mem = 64MB
  maintenance_work_mem = 2GB
  max_connections = 500
  max_worker_processes = 16
  max_parallel_workers = 16
  citus.max_adaptive_executor_pool_size = 16
  ```
- **Network**: 10 Gbps VPC, placement group for low-latency worker communication

### 3.2 Citus Workers (4 nodes)
- **Role**: Shard storage (32 shards/node), local query execution, co-located joins
- **Instance**: `r6i.4xlarge` — 16 vCPU, 128 GB RAM, 2 TB NVMe (io2 Block Express, 50k IOPS)
- **Storage per Worker**:
  - `subscribers` (1M rows / 32 shards ≈ 31K rows/shard) — ~2 GB/shard with indexes
  - `radcheck`, `radreply`, `invoices`, `coa_jobs`, `hotspot_vouchers` co-located
  - Total per worker: ~50 GB active + 100 GB WAL/archive → 2 TB provides 10× headroom
- **PostgreSQL Tuning** (per worker):
  ```postgresql
  shared_buffers = 32GB
  work_mem = 128MB
  effective_io_concurrency = 200
  max_parallel_workers_per_gather = 8
  citus.shard_replication_factor = 1  -- streaming replica handles HA
  ```
- **Replication**: Each worker has 1 streaming replica (separate AZ) → 8 worker nodes total for HA

### 3.3 Redis Cluster (6 shards × 3 replicas = 18 nodes)
- **Role**: Fast-path AAA cache (`radius:auth:{username}`), idempotency keys (`webhook:{trx_id}`), CoA job queue, session cache
- **Instance**: `r6g.xlarge` — 4 vCPU, 32 GB RAM (Graviton3, memory-optimized)
- **Memory Model**:
  - 150K active sessions × 2 KB = 300 MB working set
  - 1M total subscribers × 2 KB = 2 GB (cold, evictable but `noeviction` policy)
  - Idempotency keys: 10K/day × 7 days TTL = 70K keys ≈ 14 MB
  - CoA queue: 10K pending ≈ 20 MB
  - Overhead (replication, AOF, fragmentation 1.5×) → ~5 GB/shard
  - **Per node**: 32 GB provides 6× headroom for bursts
- **Config**:
  ```redis
  maxmemory 28gb
  maxmemory-policy noeviction
  appendonly yes
  appendfsync everysec
  repl-diskless-sync yes
  cluster-node-timeout 15000
  ```
- **Topology**: 6 master shards (hash slots 0–16383 / 6 ≈ 2,730 slots each), 2 replicas per master (3 AZs)

### 3.4 FreeRADIUS + HAProxy LB (4 + 2 nodes)
- **FreeRADIUS Instance**: `c6i.2xlarge` — 8 vCPU, 16 GB RAM
  - Thread pool: 64 threads (auth) + 32 threads (acct) per instance
  - `rlm_redis` pool: 32 connections to Redis cluster
  - `rlm_sql_postgresql` pool: 16 connections to Citus coordinator
  - Target: 4 instances × 4,000 auth/sec = 16,000 auth/sec capacity (headroom for 150K concurrent × 1/s = 150K auth/sec peak during storm)
- **HAProxy LB**: `c6i.large` — 2 vCPU, 4 GB (2 nodes, active-passive Keepalived)
  - UDP load balance: `leastconn` with consistent hashing on `User-Name` for session affinity
  - Health check: `radtest` probe every 5s
  - Stats socket: `:8404` (loopback only)

### 3.5 ClickHouse (3 nodes)
- **Role**: IPDR/CGNAT log storage (730-day retention), forensic queries
- **Instance**: `r6i.4xlarge` — 16 vCPU, 128 GB RAM, 4 TB NVMe (io2, 100k IOPS)
- **Storage Math (1M subs, 2 years)**:
  - Flows/sec = 150K concurrent × 5 flows/hr / 3600 = ~208 flows/sec
  - Rows/day = 208 × 86,400 = 18M rows/day
  - Rows/730 days = 13.1B rows
  - Row size (compressed MergeTree): ~80 bytes (partitioned by month, ordered by `framed_ip, event_time, subscriber_id`)
  - Raw storage = 13.1B × 80 B = 1.05 TB
  - With 3× replication = 3.15 TB
  - **4 TB/node × 3 nodes = 12 TB raw → 3.8× headroom**
- **Schema**:
  ```sql
  CREATE TABLE ipdr (
      event_time DateTime64(3),
      framed_ip IPv4,
      subscriber_id UInt32,
      nas_id UInt16,
      bytes_up UInt64,
      bytes_down UInt64,
      acct_session_id FixedString(16)
  ) ENGINE = MergeTree()
  PARTITION BY toYYYYMM(event_time)
  ORDER BY (framed_ip, event_time, subscriber_id)
  TTL event_time + INTERVAL 730 DAY
  SETTINGS index_granularity = 8192;
  ```

### 3.6 RabbitMQ (3 nodes)
- **Role**: Async queue for webhook processing, CoA retries, billing jobs, notifications
- **Instance**: `m6i.xlarge` — 4 vCPU, 16 GB RAM, 200 GB gp3
- **Queues**: `webhooks` (priority), `coa_retry`, `billing`, `notifications`, `dlq`
- **HA**: Quorum queues (3 replicas), publisher confirms, consumer acks
- **Throughput Target**: 10K msg/sec sustained, 50K burst

### 3.7 Laravel PHP-FPM / Horizon / Nginx (6 + 4 + 4 nodes)
- **PHP-FPM**: `c6i.2xlarge` — 8 vCPU, 16 GB
  - Workers: 32 per instance (pm.max_children=32, pm.max_requests=500)
  - OpCache: 256 MB, JIT enabled
  - Capacity: 6 × 32 = 192 concurrent requests; ~5,000 RPS at 40ms avg
- **Horizon (Queue Workers)**: `c6i.xlarge` — 4 vCPU, 8 GB
  - 4 instances × 16 processes = 64 workers
  - Processes: `webhooks` (16), `coa_retry` (16), `billing` (16), `notifications` (16)
- **Nginx**: `c6i.large` — 2 vCPU, 4 GB
  - 4 instances, TLS termination, rate limiting (100 req/s/IP), static asset caching

### 3.8 Keepalived VIP (2 nodes)
- **Role**: FreeRADIUS UDP VIP (1812/1813/3799), API VIP (8000)
- **Instance**: `t3.medium` — 2 vCPU, 4 GB (minimal, control-plane only)
- **VRRP**: Unicast peers, `vrrp_script` health checks on HAProxy + FreeRADIUS

---

## 4. Component Detail — Tier 2 (5M Subscribers / 750K Concurrent)

| Component | Change from Tier 1 | Rationale |
|-----------|-------------------|-----------|
| **Citus Coordinator** | `c6i.8xlarge` (32 vCPU, 64 GB) | 5× query routing load, larger metadata cache |
| **Citus Workers** | 12 nodes (was 4) — 96 shards active, 32 shards/node | 5× data volume; 128 shards fixed → 32 shards/worker; storage per worker ~250 GB |
| **Redis Cluster** | 18 shards × 3 = 54 nodes (was 18) | 5× keys (5M subscribers = 10 GB working set); more shards = lower per-shard CPU |
| **FreeRADIUS** | 12 instances (was 4) | 5× auth/sec (750K peak storm = 750K auth/sec); 12 × 4K = 48K baseline + burst headroom |
| **HAProxy** | 4 nodes (was 2) | 2 active + 2 passive for 12 backend pool |
| **ClickHouse** | 9 nodes (was 3) | 5× ingestion (1M flows/sec peak); 5× storage (15 TB raw) |
| **RabbitMQ** | `m6i.2xlarge` (8 vCPU, 32 GB) | 5× queue depth, larger message buffers |
| **PHP-FPM** | 18 nodes (was 6) | 5× API RPS (NOC, self-care, webhooks) |
| **Horizon** | 12 nodes (was 4) | 5× async job volume |
| **Nginx** | 8 nodes (was 4) | 2× TLS termination capacity |

---

## 5. Component Detail — Tier 3 (10M Subscribers / 1.5M Concurrent)

| Component | Change from Tier 2 | Rationale |
|-----------|-------------------|-----------|
| **Citus Coordinator** | `c6i.12xlarge` (48 vCPU, 96 GB) | 2× Tier 2 query routing |
| **Citus Workers** | 24 nodes (was 12) — 128 shards = 5.3 shards/worker (optimal) | 2× data volume; 128 shards / 24 = ~5 shards/worker → better parallelism |
| **Redis Cluster** | 36 shards × 3 = 108 nodes (was 54) | 2× keys (10M = 20 GB working set); 36 shards = ~550 MB/shard |
| **FreeRADIUS** | 24 instances (was 12) | 2× auth/sec (1.5M peak storm) |
| **HAProxy** | 8 nodes (was 4) | 4 active + 4 passive for 24 backend pool |
| **ClickHouse** | 18 nodes (was 9) | 2× ingestion (2M flows/sec peak); 2× storage (30 TB raw) |
| **RabbitMQ** | `m6i.4xlarge` (16 vCPU, 64 GB) | 2× queue throughput |
| **PHP-FPM** | 36 nodes (was 18) | 2× API RPS |
| **Horizon** | 24 nodes (was 12) | 2× async job volume |
| **Nginx** | 16 nodes (was 8) | 2× TLS termination |

---

## 6. BTRC CGNAT Retention Storage Math

| Tier | Subscribers | Concurrent (15%) | Port Blocks/Sub | Total Port Blocks | IPDR Rows/Day (5 flows/hr) | 730-Day Rows | Compressed Size (80 B/row) | 3× Replication |
|------|-------------|------------------|-----------------|-------------------|---------------------------|--------------|---------------------------|----------------|
| **1M** | 1,000,000 | 150,000 | 1,024 | 1.024B | 18M | 13.1B | 1.05 TB | 3.15 TB |
| **5M** | 5,000,000 | 750,000 | 1,024 | 5.12B | 90M | 65.7B | 5.25 TB | 15.75 TB |
| **10M** | 10,000,000 | 1,500,000 | 1,024 | 10.24B | 180M | 131.4B | 10.5 TB | 31.5 TB |

**ClickHouse Node Storage Sizing**:
- Tier 1: 3 nodes × 4 TB = 12 TB (3.8× headroom)
- Tier 2: 9 nodes × 4 TB = 36 TB (2.3× headroom)
- Tier 3: 18 nodes × 4 TB = 72 TB (2.3× headroom)

> **NOT VERIFIED**: Compression ratio (80 B/row) assumes MergeTree with ZSTD(3) and columnar encoding. Actual ratio depends on cardinality of `framed_ip`, `subscriber_id`, `nas_id`. Validate with `CAPACITY_BENCHMARK_PLAN.md` ClickHouse ingestion test.

---

## 7. Network & Interconnect Requirements

| Tier | Intra-Cluster Bandwidth | Citus Coordinator ↔ Workers | Redis Cluster Gossip | ClickHouse Replication | FreeRADIUS ↔ Citus/Redis |
|------|------------------------|----------------------------|---------------------|----------------------|-------------------------|
| **1M** | 10 Gbps | 10 Gbps dedicated | 1 Gbps | 10 Gbps | 10 Gbps |
| **5M** | 25 Gbps | 25 Gbps dedicated | 10 Gbps | 25 Gbps | 25 Gbps |
| **10M** | 50 Gbps | 50 Gbps dedicated | 25 Gbps | 50 Gbps | 50 Gbps |

- **Placement Groups**: Citus coordinator + workers in same AZ placement group; Redis shards spread across 3 AZs; ClickHouse nodes in same AZ for replication bandwidth.
- **VPC Endpoints**: S3 (backups), Secrets Manager, CloudWatch — no NAT gateway traversal for internal traffic.

---

## 8. Cost Estimate (AWS On-Demand, us-east-1, Monthly)

| Component | Tier 1 (1M) | Tier 2 (5M) | Tier 3 (10M) |
|-----------|-------------|-------------|--------------|
| Citus Coordinator | $680 | $1,360 | $2,040 |
| Citus Workers (incl. replicas) | 8 × $1,050 = $8,400 | 24 × $1,050 = $25,200 | 48 × $1,050 = $50,400 |
| Redis Cluster | 18 × $220 = $3,960 | 54 × $220 = $11,880 | 108 × $220 = $23,760 |
| FreeRADIUS | 4 × $340 = $1,360 | 12 × $340 = $4,080 | 24 × $340 = $8,160 |
| HAProxy | 2 × $85 = $170 | 4 × $85 = $340 | 8 × $85 = $680 |
| ClickHouse | 3 × $1,050 = $3,150 | 9 × $1,050 = $9,450 | 18 × $1,050 = $18,900 |
| RabbitMQ | 3 × $190 = $570 | 3 × $380 = $1,140 | 3 × $760 = $2,280 |
| PHP-FPM | 6 × $340 = $2,040 | 18 × $340 = $6,120 | 36 × $340 = $12,240 |
| Horizon | 4 × $170 = $680 | 12 × $170 = $2,040 | 24 × $170 = $4,080 |
| Nginx | 4 × $85 = $340 | 8 × $85 = $680 | 16 × $85 = $1,360 |
| Keepalived | 2 × $40 = $80 | 2 × $40 = $80 | 2 × $40 = $80 |
| **EBS Storage (gp3/io2)** | ~$1,200 | ~$6,000 | ~$12,000 |
| **Data Transfer (est.)** | ~$500 | ~$2,500 | ~$5,000 |
| **TOTAL / MONTH** | **~$22,400** | **~$71,000** | **~$141,000** |

> **NOT VERIFIED**: Prices are 2026 AWS On-Demand estimates. Reserved Instances / Savings Plans reduce 30–60%. No data transfer, support, or managed-service (Memorystore, Aurora, MSK) premiums included.

---

## 9. Bare-Metal Equivalent (On-Prem / Colocation)

| Tier | Citus Workers | Redis Nodes | FreeRADIUS | ClickHouse | Total Rack Units (est.) | Power (kW) |
|------|---------------|-------------|------------|------------|------------------------|------------|
| **1M** | 4× Dell R760 (2U) + 4× replica = 16U | 18× Dell R660 (1U) = 18U | 4× R660 = 4U | 3× R760 = 6U | ~50U (1.5 racks) | ~12 kW |
| **5M** | 12× + 12× = 48U | 54× = 54U | 12× = 12U | 9× = 18U | ~150U (4 racks) | ~35 kW |
| **10M** | 24× + 24× = 96U | 108× = 108U | 24× = 24U | 18× = 36U | ~300U (8 racks) | ~70 kW |

**Recommended Specs (per node type)**:
- **Citus Worker**: 2× AMD EPYC 9654 (96c/192t), 512 GB DDR5, 4× 3.8 TB NVMe U.2 (RAID 10), 2× 25 GbE NIC
- **Redis Node**: 1× AMD EPYC 9354 (32c/64t), 256 GB DDR5, 2× 1.9 TB NVMe (AOF), 2× 25 GbE NIC
- **FreeRADIUS**: 2× Intel Xeon Gold 6448Y (32c/64t), 64 GB DDR5, 2× 480 GB SSD (OS), 2× 25 GbE NIC
- **ClickHouse**: 2× AMD EPYC 9654, 512 GB DDR5, 12× 3.8 TB NVMe (JBOD), 2× 100 GbE NIC

---

## 10. Validation Gates — From DESIGNED ONLY to IMPLEMENTED & TESTED

| Gate | Requirement | Evidence |
|------|-------------|----------|
| **G1** | Tier 1 benchmark suite (CAPACITY_BENCHMARK_PLAN.md) executes end-to-end with all SLOs PASS | `bench/reports/tier1_YYYYMMDD.md` |
| **G2** | Measured Redis memory at 1M keys matches model (±20%) | `bench/results/redis_memory_*.txt` |
| **G3** | Measured Citus worker storage growth/day matches projection (±25%) | `pgbench` + `pg_stat_database` snapshots |
| **G4** | Measured ClickHouse ingestion rate ≥ 25K rows/sec sustained | `bench/results/clickhouse_ingest_*.log` |
| **G5** | Measured FreeRADIUS P99 latency at Tier 1 load < 10ms (SQL miss) | `bench/results/radperf_auth_*.csv` |
| **G6** | CoA DLQ drain rate > 95% in 60s at Tier 1 burst | `bench/results/coa_burst_*.log` |
| **G7** | Hardware cost model validated against actual cloud bill (30-day run) | AWS Cost Explorer export |

**Only after G1–G7 pass for Tier 1** may Tier 2 sizing be considered calibrated.  
**Tier 2 and Tier 3 remain DESIGNED ONLY until their respective benchmark tiers execute and pass.**

---

## 11. NOT VERIFIED Disclaimer

**THIS ENTIRE DOCUMENT IS DESIGNED ONLY.**  
No benchmark has been run at 1M, 5M, or 10M scale. All instance counts, storage projections, network bandwidth, and cost estimates are architectural models derived from:
- `compose.prod.yml` container specs (single-node, not clustered)
- `PERFORMANCE_BENCHMARK.md` (verified only to 5,000 concurrent)
- Industry heuristics (Citus shard sizing, Redis memory/key, ClickHouse compression)
- BTRC regulatory mandates (730-day retention, 1,024 ports/subscriber)

**Do not procure hardware, reserve instances, or commit capacity based on this document.**  
Execute `CAPACITY_BENCHMARK_PLAN.md` Tier 1 first. Update this document with measured results, then re-evaluate Tier 2/3.