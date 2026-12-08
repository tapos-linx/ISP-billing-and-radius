# Disaster Recovery & Geo-Redundancy Runbook

**Scope:** Procedures for Citus database restoration, FreeRADIUS failover, Redis replication recovery, and RTO/RPO objectives for enterprise carrier operations.

---

## 1. Objectives & Metrics
- **RPO (Recovery Point Objective)**: < 5 minutes (via continuous WAL archiving).
- **RTO (Recovery Time Objective)**: < 15 minutes for full service restoration.

## 2. Disaster Scenarios & Recovery Procedures

### Scenario A: Citus Coordinator Failure
1. Promote Citus standby coordinator to primary via PostgreSQL streaming replication (`pg_ctl promote`).
2. Update DNS / connection strings in Kubernetes ConfigMaps if necessary.
3. Verify worker node connectivity: `SELECT * FROM citus_get_active_worker_nodes();`.

### Scenario B: FreeRADIUS Cluster Outage
1. BGP Anycast automatically reroutes RADIUS traffic to secondary data center FreeRADIUS nodes.
2. Redis session state synchronizes across datacenters via Redis Enterprise Active-Active replication.

### Scenario C: Complete Database Restoration from Backup
1. Restore base backup snapshot to Citus coordinator and worker nodes.
2. Replay WAL archives up to failure timestamp.
3. Run verification suite: `php artisan test --filter=DatabaseIntegrityTest`.
