# Capacity & Performance Benchmark Plan (1M–10M Subscribers)

**Scope:** Enterprise BSS/OSS load testing, AAA throughput, Citus distributed query performance, and ClickHouse telemetry ingestion.

---

## 1. Objectives
- Measure maximum concurrent PPPoE/IPoE authentication and accounting requests/sec (RADIUS) supported by FreeRADIUS + Redis caching + PostgreSQL/Citus backend.
- Benchmark Citus distributed database query latency across 1M, 5M, and 10M active subscriber records.
- Evaluate ClickHouse telemetry ingestion throughput for accounting records (`radacct`) and IPDR logs.

## 2. Test Scenarios
1. **RADIUS AAA Load Test (JMeter / `radperf`)**:
   - Target: 5,000 requests/sec authentication and 10,000 requests/sec accounting (Interim-Updates).
   - Success Criteria: 99.99% success rate, latency < 50ms per RADIUS response.
2. **Billing Engine Batch Invoicing (Laravel Job Dispatch)**:
   - Target: Generate 1,000,000 monthly invoices within 60 minutes using partitioned queue workers and Citus parallel inserts.
3. **API & Filament Admin Concurrent Load (Artillery / Locust)**:
   - Target: 500 concurrent administrative users querying subscriber billing graphs and NOC dashboards with response times < 200ms.

## 3. Execution Methodology
- Utilize Docker Compose and containerlab test rigs (`deploy/containerlab/`) to simulate distributed BNG workers and client simulators.
- Record CPU, memory, IOPS, and network saturation metrics via Prometheus & Grafana monitoring stack (`infra/monitoring/`).
