# Hardware & Capacity Plan — ISP Billing & FreeRADIUS (Part 14)

**Document Version:** 1.0  
**Last Updated (UTC):** 2026-12-20  
**Branch / Anchored SHA:** `feat/enterprise-gui-completion` @ `9305aa04`  
**Release Verdict Context:** **Isolated Demo / Staging: `CONDITIONAL GO`** | **Production: `NO-GO (BLOCKED)`** *(pending `P0-11` operator sign-off & `P0-14` Citus 12.1 RLS / offline re-sharding window)*

> **Evidence Classification Rule:** Every quantitative figure in this plan is explicitly tagged as either:
> - **`[BENCHMARK-VERIFIED]`** — directly measured on live `billing-t-d` against SHA `9305aa04` (isolated single-host lab, **NOT** a carrier production load test).
> - **`[ESTIMATED / MODELED]`** — capacity-engineering projection for hardware procurement and load-test target setting; **must NOT be treated as proven 10M-subscriber capacity** until verified by multi-node soak/reconnect-storm testing.

---

## 1. Verified Baseline Evidence (`billing-t-d` Single-Host Lab)

| Metric / Component | Value | Classification | Source / Notes |
|---|---|---|---|
| **Lab Host (`billing-t-d`)** | `16` vCPU, `15 GiB` RAM (`6.2 GiB` used, `8.9 GiB` available), `62 GiB` disk (`37 GiB` used, `23 GiB` free) | `[BENCHMARK-VERIFIED]` | Live `nproc`, `free -h`, `df -h /` (2026-12-20) |
| **Wire RADIUS `Access-Accept` (50 samples)** | **`50/50` (`0` drops)**; `min=2.06ms`, **`p50=3.88ms`**, **`avg=7.76ms`**, **`p95=47.40ms`**, **`p99=56.17ms`**, `max=56.17ms` | `[BENCHMARK-VERIFIED]` | Pure-Python RFC 2865 UDP (`/tmp/part10_benchmark_20261219_182245.log`, `e2e_live_user`, `radcheck`/`radreply`/`radpostauth` colocated on `username`, `128` shards, `Task Count: 1` on `radcheck`/`radreply`) |
| **RADIUS Pre-Colocation Baseline (comparison)** | `p50=393.03ms`, `p95=503.54ms`, `p99=565.55ms` (`20/20`) | `[BENCHMARK-VERIFIED]` | Before `username` shadow-table swap (`128`-shard scatter-gather) |
| **FreeRADIUS `Status-Server` Probe RTT** | `radius_probe_healthy=1`, `rtt=1.984ms` | `[BENCHMARK-VERIFIED]` | Internal-only `:18121` polled by `isp-billing/freeradius-exporter:local` |
| **Laravel `GET /up` Latency (5 samples)** | `35.92ms`, `37.01ms`, `38.12ms`, `51.04ms`, `51.49ms` (`p50=38.12ms`, `max=51.49ms`, all HTTP `200`) | `[BENCHMARK-VERIFIED]` | Live `curl` against `http://127.0.0.1:8001/up` (`laravel_bss_oss`, PHP `8.3.37`, `isp_app`) |
| **Full Automated Test Suite** | **`690 / 690 (100%)`**, `3,582` assertions, `0` failures, `0` errors, `0` skipped, `62` deprecations (`01:35.022`, `171.00 MB`) | `[BENCHMARK-VERIFIED]` | `infra-laravel_app:latest` (`PHP 8.3.38`, `-d memory_limit=1G`, `/tmp/phpunit_post_policy47.log`) |
| **MFS Webhook & Dunning PHPUnit Timing** | `12/12` (`29` assertions), `00:02.392`, wall `2940ms`, `58.50 MB` | `[BENCHMARK-VERIFIED]` | Isolated `isp_test_citus` / `isp_test_redis` |
| **Citus `12.1` Topology** | `1` coordinator (`citus_master:5432`) + `2` active workers (`citus_worker_1:5432`, `citus_worker_2:5432`), `66` public tables, `128` shards on distributed AAA/billing tables | `[BENCHMARK-VERIFIED]` | Live `pg_dist_node` & `citus_tables` |
| **Redis Policy & Hardening** | `maxmemory-policy = noeviction`, `0600` runtime conf, zero `--requirepass` in argv | `[BENCHMARK-VERIFIED]` | Live `redis_cluster` & `isp_test_redis` |
| **Backup & Restore Drill (Schema)** | `tables=66`, `rls_policies=4`, `rls_enabled=4`, `rls_forced=4`, `102,233` bytes, `elapsed=2s`, `EXIT=0` | `[BENCHMARK-VERIFIED]` | `scripts/backup/01_verify_restore_drill.sh` |
| **Loopback Observability (Part 12)** | Prometheus **`4/4 UP`** (`laravel_bss`, `postgresql`, `redis`, `freeradius`), Grafana `200`, Loki `ready` | `[BENCHMARK-VERIFIED]` | `127.0.0.1:9090/3000/3100` |
| **Single-Instance Concurrency Ceiling** | ~`100–250` auth/s *(unloaded single-thread probe extrapolates ~`130` req/s at `7.76ms` avg; FreeRADIUS pool `max=32` caps DB-bound concurrency)* | `[ESTIMATED / MODELED]` | Must be validated via multi-client reconnect-storm benchmark |

---

## 2. Three-Tier Hardware & Capacity Specification

### Tier Summary Matrix

| Dimension | Tier 1: Dev / Isolated Demo | Tier 2: Initial Production (`100K–250K` Subs) | Tier 3: Enterprise (`1M–10M` Subs) |
|---|---|---|---|
| **Target Subscribers** | `<= 1,000` lab/demo `[ESTIMATED / MODELED]` | `100K–250K` `[ESTIMATED / MODELED]` | `1M–10M` `[ESTIMATED / MODELED]` |
| **Peak RADIUS Auth/s** | `< 20` auth/s `[BENCHMARK-VERIFIED]` (50 sequential) | `500–1,500` auth/s *(storm: `5K`/s)* `[ESTIMATED / MODELED]` | `5,000–25,000` auth/s *(storm: `50K–100K`/s)* `[ESTIMATED / MODELED]` |
| **Peak Accounting/s (`radacct`)** | `< 10` acct/s `[ESTIMATED / MODELED]` | `500–1,200` acct/s (`5`-min interim) `[ESTIMATED / MODELED]` | `3,500–35,000` acct/s (`5`-min interim) `[ESTIMATED / MODELED]` |
| **Total Cluster Compute** | `16` vCPU single host `[BENCHMARK-VERIFIED]` | `56–80` vCPU across `6–8` nodes `[ESTIMATED / MODELED]` | `320–960+` vCPU across `24–60+` nodes `[ESTIMATED / MODELED]` |
| **Total Cluster RAM** | `15 GiB` `[BENCHMARK-VERIFIED]` | `192–256 GiB` `[ESTIMATED / MODELED]` | `1.5–6+ TiB` `[ESTIMATED / MODELED]` |
| **Availability Target** | None (lab only) | `99.9%` (`<= 8.7h`/yr) `[ESTIMATED / MODELED]` | `99.99%` (`<= 52m`/yr) `[ESTIMATED / MODELED]` |

---

### Tier 1 — Development / Isolated Demo (Single Host)

Mirrors verified `billing-t-d` topology running all core + monitoring containers on one host with Docker Compose.

- **CPU:** `8–16` vCPU x86_64 *(verified host: `16` vCPU `[BENCHMARK-VERIFIED]`)*
- **RAM:** `16 GiB` *(minimum `8 GiB` without monitoring; verified host: `15 GiB` with `6.2 GiB` active `[BENCHMARK-VERIFIED]`)*
- **Storage:** `64–120 GiB` NVMe/SSD *(verified host: `62 GiB`, `63%` used `[BENCHMARK-VERIFIED]`)*
- **IOPS:** `>= 3,000` random IOPS `[ESTIMATED / MODELED]`
- **Network Interfaces:** `1× 1 Gbps` NIC (all admin/monitoring ports bound loopback-only `127.0.0.1`) `[BENCHMARK-VERIFIED]`
- **Redundancy:** None (single point of failure; Docker Compose `restart: unless-stopped` + manual schema/data dumps)
- **Estimated Capacity:** Up to `1,000` synthetic subscribers, `50/50` sequential `Access-Accept` at `p50=3.88ms` / `avg=7.76ms` `[BENCHMARK-VERIFIED]`; not suitable for real subscriber traffic or SLA commitments `[ESTIMATED / MODELED]`
- **Primary Bottlenecks:**
  1. Single-host contention across PHP-FPM, Citus coordinator + 2 workers, Redis, FreeRADIUS, and Prometheus/Grafana/Loki.
  2. FreeRADIUS P95/P99 tail (`47.40–56.17ms` `[BENCHMARK-VERIFIED]`) from synchronous `radpostauth` write + container bridge hop.
  3. Disk headroom (`23 GiB` free `[BENCHMARK-VERIFIED]`) fills quickly if ClickHouse IPDR or uncompressed logs grow.
- **Expansion Strategy:** Move to Tier 2 dedicated nodes before onboarding real paying subscribers, external payment webhooks, or live BRAS/BNG routers.

---

### Tier 2 — Initial Production (`100K–250K` Subscribers)

Separated control-plane, AAA, database, cache, and observability nodes across **2 availability zones / racks**.

| Role / Node Group | Count | CPU (per node) | RAM (per node) | Storage & IOPS (per node) | NIC | Redundancy |
|---|---:|---|---|---|---|---|
| **Web / API (`laravel_bss_oss` + Nginx + PHP-FPM 8.3)** | `2` | `4–8` vCPU | `8–16 GiB` | `60 GiB` SSD (`3K` IOPS) | `1–10 GbE` | Active-active behind L4/L7 LB |
| **Queue / Scheduler Workers (Horizon / Cron)** | `2` | `4` vCPU | `8 GiB` | `40 GiB` SSD (`3K` IOPS) | `1 GbE` | Active-active (`redis` `noeviction` queue) |
| **FreeRADIUS AAA (`3.2.3-libpq` + `isp_app`)** | `2` | `4–8` vCPU | `8–16 GiB` | `40 GiB` SSD (`3K` IOPS) | `2× 10 GbE` (bonded) | Active-active VRRP/ECMP + dual NAS targets |
| **Citus `12.1+` Coordinator + PgBouncer** | `2` | `8` vCPU | `32 GiB` | `200 GiB` NVMe (`10K` IOPS) | `2× 10 GbE` | Primary + streaming standby (Patroni/pg_auto_failover) |
| **Citus Workers (`128` shards, `username`-colocated AAA)** | `2–4` | `8–16` vCPU | `32–64 GiB` | `1–2 TiB` NVMe RAID-10 (`20K–40K` IOPS) | `2× 10 GbE` | `shard_replication_factor=1` + physical streaming replica per worker |
| **Redis HA (Sessions, Locks, Webhook Nonces, Queues)** | `3` | `2–4` vCPU | `8–16 GiB` | `40 GiB` SSD (`3K` IOPS, AOF `everysec`) | `10 GbE` | 1 primary + 2 replicas + 3 Sentinel (`noeviction`) |
| **ClickHouse (BTRC 2-yr IPDR Analytics)** | `1` *(2 for HA)* | `8` vCPU | `32 GiB` | `2–4 TiB` NVMe (`15K` IOPS, compressed) | `10 GbE` | Daily backup to S3/MinIO (add 2nd node for HA) |
| **Observability (Prometheus, Grafana, Loki, Alertmanager)** | `1` | `4` vCPU | `16 GiB` | `500 GiB` SSD (`5K` IOPS, 30d metrics / 14d logs) | `1 GbE` | Isolated mgmt VLAN; loopback/VPN access only |

*All Tier 2 sizing figures above are `[ESTIMATED / MODELED]`.*

- **Estimated Capacity `[ESTIMATED / MODELED]`:** `100K–250K` active PPPoE/Hotspot subscribers; `500–1,500` steady `Access-Request`/s (`5,000`/s brief BRAS reboot storm); `500–1,200` `radacct`/s at 5-minute interim updates; `~50–150` checkout/webhook req/s.
- **Primary Bottlenecks:**
  1. Synchronous `radpostauth` writes and direct worker connections without PgBouncer transaction pooling during BRAS reconnect storms.
  2. Citus `12.1` single-coordinator metadata/routing CPU and **`pg_dist_partition` RLS limitation (`P0-14`)** (must enforce strict `TenantScope` + `isp_app` until Citus upgrade/RLS resolution).
  3. Single ClickHouse node if BTRC 2-year IPDR retention grows rapidly under high NAT/CGNAT session churn.
  4. `billing_audit_logs` currently configured as a Citus `reference` table (`1` shard replicated to every worker) — monitor write amplification.
- **Expansion Strategy:**
  - Put **PgBouncer** (`transaction` pooling) in front of Citus coordinator and workers before exceeding `100K` subscribers.
  - Scale FreeRADIUS horizontally by adding nodes behind ECMP/BGP; keep `radcheck`/`radreply`/`radpostauth` colocated on `username` (`Task Count: 1`).
  - Scale Citus storage/IOPS by adding worker nodes and running `rebalance_table_shards()` during a scheduled maintenance window.
  - Enable **off-site PITR** (WAL archiving via `pgBackRest` or `WAL-G` to immutable S3/object storage, RPO `<= 5 min`, RTO `<= 30 min`).

---

### Tier 3 — Enterprise (`1M–10M` Subscriber Deployment)

Multi-AZ / Multi-Region carrier-grade architecture targeting regional/national ISPs. **Zero figures below are verified by current single-host lab testing — all require multi-node load & chaos validation before procurement sign-off.**

| Role / Node Group | Count | CPU (per node) | RAM (per node) | Storage & IOPS (per node) | NIC | Redundancy |
|---|---:|---|---|---|---|---|
| **Web / API (`laravel_bss_oss` + Octane/PHP-FPM 8.3)** | `6–16` | `8–16` vCPU | `16–32 GiB` | `100 GiB` NVMe (`5K` IOPS) | `2× 10 GbE` | Multi-AZ active-active behind HAProxy/BGP L4 + WAF |
| **Dedicated Queue Workers (Billing, MFS, CoA, Dunning, IPDR)** | `6–16` | `8` vCPU | `16–32 GiB` | `60 GiB` NVMe (`5K` IOPS) | `2× 10 GbE` | Separate pools per queue priority (CoA/MFS isolated from batch billing) |
| **Anycast FreeRADIUS Cluster (`3.2.3-libpq` + BGP/ECMP)** | `6–16` *(2+ PoPs)* | `16–32` vCPU | `32–64 GiB` | `100 GiB` NVMe (`10K` IOPS, async spool) | `2× 25 GbE` | Anycast BGP/BFD across `>= 2` PoPs; local read-cache/buffered `sql_log` |
| **PgBouncer Pooler Tier (TX pooling)** | `4–8` | `8` vCPU | `16 GiB` | `60 GiB` SSD (`3K` IOPS) | `2× 25 GbE` | Paired per AZ, zero SPOF |
| **Citus Coordinator Cluster** | `3` | `16–32` vCPU | `64–128 GiB` | `500 GiB` NVMe RAID-10 (`30K` IOPS) | `2× 25 GbE` | Patroni HA (`1` leader + `2` sync/async standbys) |
| **Citus Workers (`128–512` shards + Read Replicas)** | `8–24` primary + `8–24` replica | `32–64` vCPU | `128–256 GiB` | `4–16 TiB` NVMe RAID-10 (`60K–150K` IOPS) | `2× 25 GbE` | Active-standby pair per shard group; BI/reporting routed to read replicas |
| **Redis HA / Cluster (Sentinel or 6-node Cluster)** | `6` (`3` primaries + `3` replicas) | `8` vCPU | `32–64 GiB` | `100 GiB` NVMe (`10K` IOPS, AOF) | `2× 25 GbE` | Automatic failover, `noeviction`, separate cluster for sessions vs queues/nonces |
| **ClickHouse Analytics & BTRC 2-yr IPDR Cluster** | `4–8` (`2–4` shards × `2` replicas) + `3` Keeper | `16–32` vCPU | `64–128 GiB` | `16–64 TiB` NVMe/tier to S3 (`50K` IOPS) | `2× 25 GbE` | ReplicatedMergeTree, hot NVMe (30–90d) → cold S3 (2yr BTRC retention) |
| **Observability (HA Prometheus/Thanos + Grafana + Loki)** | `3–5` | `8–16` vCPU | `32–64 GiB` | `2–4 TiB` NVMe + S3 object store | `2× 10 GbE` | Long-term object-backed retention + PagerDuty/Slack alerting |
| **Off-Site Backups & DR Region** | Warm standby | Mirrors core `>= 50%` | Mirrors core `>= 50%` | Immutable S3 WORM (`pgBackRest` WAL + ClickHouse snapshots) | `10–25 GbE` | Geo-redundant DR (`RPO <= 1 min`, `RTO <= 15 min` modeled) |

*All Tier 3 sizing figures above are `[ESTIMATED / MODELED]` — NOT proven by single-host `billing-t-d` tests.*

- **Estimated Capacity `[ESTIMATED / MODELED]`:** `1M–10M` active subscribers; `5,000–25,000` steady `Access-Request`/s (`50K–100K`/s reconnect storm across Anycast PoPs); `3,500–35,000` `radacct`/s (at 5-min interim updates — tune to 10–15 min interim if needed); sub-10ms P99 local PoP `Access-Accept` with async/buffered `radpostauth` and `radacct`.
- **Primary Bottlenecks:**
  1. **Synchronous DB write amplification on `radpostauth` & `radacct`:** At `10K+` auth/s and `35K` acct/s, synchronous SQL post-auth destroys P99 latency; requires `rlm_sql_log` / `buffered-sql` or Kafka/NATS async ingestion to ClickHouse/partitioned Citus `radacct`.
  2. **BRAS Reconnect Storms (PoP power loss):** `100K` subscribers reconnecting simultaneously can overwhelm coordinator locks and TLS/EAP handshakes without Anycast distribution, rate-limiting jitter, and PgBouncer TX pooling.
  3. **Monthly Invoice Batch & Dunning Spikes:** Running `10M` invoices sequentially fails SLA; requires sharded fan-out workers partitioned by `tenant_id` / billing cycle day.
  4. **Citus `12.1` Distributed RLS & `reference` Table Bottlenecks (`P0-14`):** `billing_audit_logs` as a `reference` table replicates writes to every worker (`8–24×` write amplification at Tier 3). Must be partitioned/distributed or moved to append-only object/ClickHouse sink before 1M+ scale.
  5. **Storage Growth (2-year BTRC IPDR compliance):** Raw NAT/IPDR records for `1M–10M` subscribers can reach **`tens to hundreds of TiB`** over 24 months `[ESTIMATED / MODELED]`; requires ClickHouse columnar compression (`5–10×`) + NVMe-to-S3 tiered TTL.
- **Expansion Strategy:**
  - **Sharding headroom:** Start at `128` shards (current `radcheck`/`radreply`/`radpostauth`/`invoices`/`payments`/`radacct` baseline `[BENCHMARK-VERIFIED]`); evaluate `256–512` shards before crossing `2M` subscribers.
  - **Zero-downtime AAA scaling:** Add Anycast FreeRADIUS PoP nodes behind BGP/ECMP; isolate CoA/PoD dispatch workers onto dedicated queues.
  - **Read/Write Separation:** Route Filament BI, accounting reports, and exports exclusively to Citus/PostgreSQL read replicas and ClickHouse.
  - **Disaster Recovery Drills:** Quarterly automated restore + failover drills extending `scripts/backup/01_verify_restore_drill.sh` from schema-only (`66` tables / `4` RLS `[BENCHMARK-VERIFIED]`) to full PITR data restore + Anycast drain/failover.

---

## 3. Pre-Production Capacity Validation Gates (Required Before Tier 2/3 Sign-Off)

Before moving from **Isolated Demo/Staging (`CONDITIONAL GO`)** to **Production (`GO`)**, execute and record these tests on dedicated multi-node staging hardware:

1. **Reconnect Storm Test:** `5K–50K` concurrent RADIUS `Access-Request`/s using `radperf` / distributed generators against Anycast/bonded FreeRADIUS + PgBouncer, verifying `>= 99.95%` `Access-Accept` and `p99 < 25ms` (`p50 < 5ms`).
2. **Interim Accounting Soak (24h):** Sustained `radacct` writes + ClickHouse batch ingestion with zero WAL/queue backlog growth and verified partition rotation.
3. **Full PITR Data Restore Drill:** Restore production-scale snapshot + WAL replay into isolated DR cluster, validating row counts, ledger hash-chain integrity, and `4/4/4` (or upgraded Citus) RLS flags.
4. **Chaos / Failover Test:** Kill 1 FreeRADIUS node, 1 Redis primary, and 1 Citus coordinator/worker under load; confirm automated failover within target RTO without duplicate billing or lost MFS webhook nonces.
5. **P0-11 & P0-14 Closure:** Formal operator credential-reuse sign-off (`P0-11`) and Citus 12.1 distributed-table RLS / `billing_audit_logs` re-sharding plan execution (`P0-14`).
