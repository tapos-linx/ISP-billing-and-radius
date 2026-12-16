# Capacity & Performance Benchmark Plan (1M–10M Subscribers)

**Scope:** Enterprise BSS/OSS load testing, AAA throughput, Citus distributed query performance, and ClickHouse telemetry ingestion.

**New Benchmark Script:** `scripts/benchmarks/run-carrier-benchmark.sh`
- Measures bulk 100K subscriber insert/upsert throughput (records/sec) in a dedicated Citus tenant
- Measures 10K Redis fast-path auth/session lookups (ops/sec and P50/P95/P99 ms)
- Checks Citus pg_dist_shard_placement count & replication integrity
- Prints clean Markdown + JSON summary with zero secrets or real IPs
- Idempotent: safe to re-run; cleans up dedicated benchmark tenant after each run

---

## 1. Objectives
- Measure maximum concurrent PPPoE/IPoE authentication and accounting requests/sec (RADIUS) supported by FreeRADIUS + Redis caching + PostgreSQL/Citus backend.
- Benchmark Citus distributed database query latency across 1M, 5M, and 10M active subscriber records.
- Evaluate ClickHouse telemetry ingestion throughput for accounting records (`radacct`) and IPDR logs.
- **New:** Validate bulk subscriber insert/upsert throughput and Redis fast-path latency at scale using the carrier benchmark harness.

## 2. Test Scenarios
1. **RADIUS AAA Load Test (JMeter / `radperf`)**:
   - Target: 5,000 requests/sec authentication and 10,000 requests/sec accounting (Interim-Updates).
   - Success Criteria: 99.99% success rate, latency < 50ms per RADIUS response.
2. **Billing Engine Batch Invoicing (Laravel Job Dispatch)**:
   - Target: Generate 1,000,000 monthly invoices within 60 minutes using partitioned queue workers and Citus parallel inserts.
3. **API & Filament Admin Concurrent Load (Artillery / Locust)**:
   - Target: 500 concurrent administrative users querying subscriber billing graphs and NOC dashboards with response times < 200ms.
4. **Carrier Benchmark Harness** (`scripts/benchmarks/run-carrier-benchmark.sh`):
   - Bulk 100,000 synthetic subscriber insert/upsert throughput (records/sec) in a dedicated Citus tenant, with automated cleanup.
   - 10,000 Redis fast-path auth/session lookups (ops/sec and P50/P95/P99 ms).
   - Citus `pg_dist_shard_placement` count & replication check.
   - Output: clean Markdown + JSON summary with zero secrets or real IPs.

**1M–10M Subscriber Targets:**
- **1,000,000 subscribers**: DESIGNED ONLY – not verified until measured at scale using the benchmark harness.
- **5,000,000 subscribers**: DESIGNED ONLY – not verified until measured at scale using the benchmark harness.
- **10,000,000 subscribers**: DESIGNED ONLY – not verified until measured at scale using the benchmark harness.

## 3. Execution Methodology
- Utilize Docker Compose and containerlab test rigs (`deploy/containerlab/`) to simulate distributed BNG workers and client simulators.
- Record CPU, memory, IOPS, and network saturation metrics via Prometheus & Grafana monitoring stack (`infra/monitoring/`).
- **New:** Run the carrier benchmark harness (`scripts/benchmarks/run-carrier-benchmark.sh`) to validate baseline throughput and latency before scaling to 1M–10M subscriber simulations.
- All benchmarks must produce a Markdown + JSON summary with zero secrets or real IPs.
- Scale targets (1M–10M) remain marked DESIGNED ONLY / NOT VERIFIED until measured at that scope.