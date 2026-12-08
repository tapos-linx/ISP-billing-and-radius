# Database Architecture Audit

## 1. Overview
The database architecture employs PostgreSQL with Citus extensions for distributed table sharding across workers, alongside Redis for caching/session management and ClickHouse for high-volume IPDR and accounting telemetry (`radacct`).

## 2. Schema & Tenant Isolation
- **Tenant Isolation**: Core tables include `tenant_id` columns with foreign keys referencing the `tenants` table. Global scopes (`TenantScope`) enforce tenant data segregation at the ORM level.
- **Partitioning & Append-Only Logs**: Accounting records (`radacct`) and audit logs (`billing_audit_logs`) are partitioned and protected by append-only database triggers (`2026_12_03_000001_enforce_append_only_triggers.php`).
- **Distributed Sharding (Citus)**: Distributed tables for subscribers and accounting logs are keyed on `tenant_id` or `subscriber_id` to ensure localized query execution and horizontal scalability across 1M–10M subscribers.
