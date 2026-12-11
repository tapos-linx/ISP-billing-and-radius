# Disaster Recovery Runbook — ISP Billing & RADIUS Platform

> **Classification**: INTERNAL — SRE/Platform Engineering Only  
> **RPO Target**: 5 minutes (WAL-G), 1 hour (pgBackRest)  
> **RTO Target**: 15 minutes (single-node), 60 minutes (full cluster)  
> **Test Cadence**: Monthly DR drill (automated via GitHub Actions), Annual full failover

---

## 1. RPO / RTO Targets by Component

| Component | RPO | RTO | Backup Method | Recovery Method |
|-----------|-----|-----|---------------|-----------------|
| **Citus Coordinator + Workers** | 5 min | 15 min | WAL-G continuous (S3/MinIO) | PITR to new coordinator + reattach workers |
| **PostgreSQL Primary (Legacy RADIUS)** | 5 min | 10 min | WAL-G continuous | Promote replica + PITR |
| **Redis Cluster** | 1 hr | 5 min | RDB/AOF + MinIO hourly | Restore RDB → rebuild cluster |
| **ClickHouse** | 1 hr | 20 min | MinIO `clickhouse-backup` hourly | Restore from MinIO → ATTACH partitions |
| **RabbitMQ** | 0 (transient) | 5 min | Definitions export (daily) | Recreate queues/exchanges from definitions |
| **MinIO (Backups)** | 0 | 30 min | Cross-region replication (GCS/S3) | Failover to replica bucket |
| **FreeRADIUS Config** | 0 | 2 min | Git (infra/freeradius/*) | `docker compose up -d freeradius_1` |
| **Laravel Code/Config** | 0 | 5 min | Git + Docker image tags | `docker compose pull && deploy-zero-downtime.sh` |

> **Critical**: RADIUS accounting (`radacct`) and BTRC IPDR (`btrc_ipdr_records`) have **zero data loss requirement**. WAL-G + ClickHouse TTL + RabbitMQ DLQ cover this.

---

## 2. Backup Infrastructure (Pre-Provisioned)

### 2.1 WAL-G (PostgreSQL/Citus Continuous Archival)
```bash
# Runs as sidecar on citus_master + postgres_primary
# Config: /etc/wal-g.d/config.env
WALE_S3_PREFIX=s3://isp-backups/wal-g/citus
AWS_ENDPOINT=http://minio:9000
AWS_ACCESS_KEY_ID=minioadmin
AWS_SECRET_ACCESS_KEY=minioadmin
WALG_COMPRESSION=lz4
WALG_DELTA_MAX_STEPS=5
WALG_UPLOAD_CONCURRENCY=4
```
- **Schedule**: `wal-g backup-push /var/lib/postgresql/data` every 5 min (cron in sidecar)
- **Retention**: 7 daily + 4 weekly + 12 monthly (WAL-G `delete retain FULL 12 --confirm`)

### 2.2 pgBackRest (Alternative/Supplemental)
```bash
# Config: /etc/pgbackrest/pgbackrest.conf
[isp-billing]
pg1-path=/var/lib/postgresql/data
repo1-type=s3
repo1-s3-bucket=isp-backups
repo1-s3-endpoint=minio:9000
repo1-s3-key=minioadmin
repo1-s3-key-secret=minioadmin
repo1-retention-full=12
repo1-retention-diff=7
compress-type=lz4
```
- **Schedule**: Full weekly (Sun 02:00), Diff daily (02:30), Incr every 15 min

### 2.3 ClickHouse Backup (`clickhouse-backup`)
```bash
# Config: /etc/clickhouse-backup/config.yml
general:
  remote_storage: minio
  backup_path: /var/lib/clickhouse/backup
minio:
  endpoint: minio:9000
  access_key: minioadmin
  secret_key: minioadmin
  bucket: isp-backups
  path: clickhouse/
```
- **Schedule**: Hourly incremental, daily full (cron in sidecar)
- **Tables**: `btrc_ipdr_records`, `radacct_telemetry`, `btrc_monthly_summary`

### 2.4 RabbitMQ Definitions Export
```bash
# Daily 03:00 via cron in rabbitmq container
rabbitmqctl export_definitions /tmp/rabbitmq-definitions.json
mc cp /tmp/rabbitmq-definitions.json local/isp-backups/rabbitmq/definitions-$(date +%F).json
```

---

## 3. Component Recovery Procedures

### 3.1 Citus Worker Node Failure (Single Worker Down)

**Symptoms**: `pg_dist_node` shows worker `r` (unreachable); queries routing to that worker fail.

**Diagnosis**:
```bash
docker compose -f compose.prod.yml ps citus_worker_1
docker compose -f compose.prod.yml logs citus_worker_1 --tail 100
# Check if container OOM, disk full, or network partition
```

**Recovery (Automated if healthy host)**:
```bash
# 1. Restart container (preserves data volume)
docker compose -f compose.prod.yml restart citus_worker_1

# 2. Wait for healthcheck + re-register
until docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT citus_check_cluster_node_health();" | grep -q "t"; do sleep 5; done

# 3. Rebalance shards if needed (run during maintenance window)
docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT rebalance_table_shards('subscribers');"
```

**Recovery (Host Failed — New VM)**:
```bash
# 1. Provision new VM, install Docker, mount same NVMe volume (or restore from WAL-G)
# 2. Restore base backup + WAL to target directory
wal-g backup-fetch /var/lib/postgresql/data LATEST

# 3. Start PostgreSQL, promote, register as Citus worker
docker run -d --name citus_worker_1_new \
  -v /mnt/nvme:/var/lib/postgresql/data \
  -e POSTGRES_PASSWORD_FILE=/run/secrets/db_password \
  citusdata/citus:12.1.3-alpine

# 4. On coordinator: replace node
docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT citus_remove_node('citus_worker_1', 5432);
  SELECT citus_add_node('NEW_HOST_IP', 5432);"

# 5. Rebalance (background, non-blocking)
docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT rebalance_table_shards('subscribers', shard_transfer_mode => 'blocking');"
```

### 3.2 Citus Coordinator Failure (PITR Restore)

**RPO**: 5 min (WAL-G) | **RTO**: 15 min

```bash
# 1. Stop all writers (Laravel, FreeRADIUS, queue workers)
docker compose -f compose.prod.yml stop php_fpm nginx queue_worker scheduler freeradius_1 freeradius_lb

# 2. Provision new coordinator VM (same spec)
# 3. Restore latest base backup + WAL to exact recovery target
wal-g backup-fetch /var/lib/postgresql/data LATEST
# Create recovery.signal + restore_command for PITR
cat > /var/lib/postgresql/data/recovery.signal <<'EOF'
EOF
cat >> /var/lib/postgresql/data/postgresql.auto.conf <<'EOF'
restore_command = 'wal-g wal-fetch "%f" "%p"'
recovery_target_time = '2026-12-12 14:30:00+00'  # 5 min before incident
recovery_target_action = 'promote'
EOF

# 4. Start PostgreSQL (Citus image)
docker run -d --name citus_master_restore \
  -v /mnt/nvme:/var/lib/postgresql/data \
  -e POSTGRES_PASSWORD_FILE=/run/secrets/db_password \
  -p 5435:5432 \
  citusdata/citus:12.1.3-alpine

# 5. Wait for promotion (check logs)
docker logs citus_master_restore -f | grep -q "database system is ready to accept connections"

# 6. Re-register workers (they have local data; coordinator metadata restored)
docker exec citus_master_restore psql -U isp_admin -d isp_bss_oss -c "
  SELECT citus_add_node('citus_worker_1', 5432);
  SELECT citus_add_node('citus_worker_2', 5432);
  SELECT citus_check_cluster_node_health();"

# 7. Update DNS / compose.prod.yml to point to new coordinator IP
# 8. Restart all writers
docker compose -f compose.prod.yml up -d php_fpm nginx queue_worker scheduler freeradius_1 freeradius_lb

# 9. Verify data consistency (row counts on distributed tables)
docker exec citus_master_restore psql -U isp_admin -d isp_bss_oss -c "
  SELECT count(*) FROM subscribers;
  SELECT count(*) FROM radacct;"
```

### 3.3 PostgreSQL Primary (Legacy RADIUS) — Replica Promotion

**RPO**: 5 min | **RTO**: 10 min

```bash
# 1. Confirm primary is unreachable
docker compose -f compose.prod.yml ps postgres_primary

# 2. Promote replica
docker compose -f compose.prod.yml exec postgres_replica pg_ctl promote -D /var/lib/postgresql/data/pgdata

# 3. Verify promotion
docker compose -f compose.prod.yml exec postgres_replica psql -U radius_user -d isp_billing -c "
  SELECT pg_is_in_recovery();"  # must return 'f'

# 4. Update FreeRADIUS sql.conf to point to new primary (replica IP)
#    In compose.prod.yml: change freeradius_1 depends_on to use postgres_replica alias
#    Or update DNS/service discovery

# 5. Provision new replica from promoted primary (WAL-G base backup)
wal-g backup-fetch /var/lib/postgresql/data LATEST
# Start new replica with recovery.signal pointing to promoted primary
```

### 3.4 Redis Cluster Recovery

**RPO**: 1 hour (RDB snapshot) | **RTO**: 5 min

```bash
# 1. Stop writers to Redis
docker compose -f compose.prod.yml stop queue_worker scheduler php_fpm

# 2. Restore latest RDB from MinIO
mc cp local/isp-backups/redis/dump-$(date -d '1 hour ago' +%F-%H).rdb /tmp/dump.rdb
docker cp /tmp/dump.rdb redis_cluster:/data/dump.rdb

# 3. Restart Redis (loads RDB on startup)
docker compose -f compose.prod.yml restart redis_cluster

# 4. Verify
docker compose -f compose.prod.yml exec redis_cluster redis-cli -a "$(cat /run/secrets/redis_password)" INFO memory

# 5. Restart writers
docker compose -f compose.prod.yml up -d queue_worker scheduler php_fpm
```

### 3.5 ClickHouse Recovery (PITR via clickhouse-backup)

**RPO**: 1 hour | **RTO**: 20 min

```bash
# 1. Stop ingestion (FreeRADIUS → ClickHouse pipeline)
docker compose -f compose.prod.yml stop freeradius_1 freeradius_lb

# 2. List available backups
docker compose -f compose.prod.yml exec clickhouse clickhouse-backup list

# 3. Restore specific tables (btrc_ipdr_records, radacct_telemetry)
docker compose -f compose.prod.yml exec clickhouse clickhouse-backup restore \
  --tables="btrc_ipdr_records,radacct_telemetry,btrc_monthly_summary" \
  --remote=minio \
  2026-12-12T13:00:00  # hourly backup before incident

# 4. Verify row counts
docker compose -f compose.prod.yml exec clickhouse clickhouse-client -q "
  SELECT count() FROM isp_telemetry.btrc_ipdr_records;
  SELECT count() FROM isp_telemetry.radacct_telemetry;"

# 5. Restart ingestion
docker compose -f compose.prod.yml up -d freeradius_1 freeradius_lb
```

### 3.6 RADIUS Accounting Replay (ClickHouse → Citus `radacct`)

**Scenario**: FreeRADIUS wrote to ClickHouse but Citus `radacct` insert failed (network partition, schema mismatch). RabbitMQ DLQ captured failed jobs.

**Recovery**:
```bash
# 1. Identify missing sessions in Citus (last 24h)
docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT acctsessionid FROM radacct
  WHERE acctstarttime >= now() - INTERVAL '24 hours'
  EXCEPT
  SELECT acctsessionid FROM isp_telemetry.radacct_telemetry
  WHERE acctstarttime >= now() - INTERVAL '24 hours';" > /tmp/missing_sessions.txt

# 2. Export missing records from ClickHouse
docker compose -f compose.prod.yml exec clickhouse clickhouse-client --format CSV \
  -q "SELECT * FROM isp_telemetry.radacct_telemetry WHERE acctsessionid IN (SELECT * FROM file('/tmp/missing_sessions.txt', 'String'))" \
  > /tmp/radacct_replay.csv

# 3. Transform to Citus INSERT (map columns: radacctid→BIGSERIAL, acctuniqueid, etc.)
#    Use provided script: ./scripts/replay_clickhouse_to_citus.py /tmp/radacct_replay.csv

# 4. Bulk insert into Citus (batches of 10k)
docker compose -f compose.prod.yml exec -T citus_master psql -U isp_admin -d isp_bss_oss < /tmp/radacct_replay.sql

# 5. Verify counts match
docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT count(*) FROM radacct WHERE acctstarttime >= now() - INTERVAL '24 hours';"
docker compose -f compose.prod.yml exec clickhouse clickhouse-client -q "
  SELECT count() FROM isp_telemetry.radacct_telemetry WHERE acctstarttime >= now() - INTERVAL '24 hours';"
```

### 3.7 RabbitMQ DLQ Replay (Failed RADIUS Accounting Jobs)

**Scenario**: Queue worker crashed; messages in `radius_accounting_dlq`.

```bash
# 1. Check DLQ depth
docker compose -f compose.prod.yml exec rabbitmq rabbitmqctl list_queues name messages messages_ready messages_unacked | grep dlq

# 2. Requeue from DLQ to main queue
docker compose -f compose.prod.yml exec rabbitmq rabbitmqctl move_messages radius_accounting_dlq radius_accounting ""

# 3. Restart queue workers (they will consume replayed messages)
docker compose -f compose.prod.yml restart queue_worker

# 4. Monitor processing rate
watch -n 5 'docker compose -f compose.prod.yml exec rabbitmq rabbitmqctl list_queues name messages'
```

---

## 4. bKash / Nagad MFS Webhook Reconciliation Procedure

**Trigger**: Payment gateway callback received but invoice not marked paid (HMAC mismatch, duplicate trx_id, timeout).

### 4.1 Detection (Automated Alert)
```promql
# Prometheus alert: payment_webhook_failure_rate > 5% for 5m
rate(payment_webhook_failed_total[5m]) / rate(payment_webhook_received_total[5m]) > 0.05
```

### 4.2 Manual Reconciliation Steps

```bash
# 1. List unprocessed webhooks (last 24h)
docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT webhook_id, gateway, trx_id, amount_bdt, hmac_verified, processed_at
  FROM payment_webhooks
  WHERE processed_at >= now() - INTERVAL '24 hours'
    AND hmac_verified = FALSE
  ORDER BY processed_at DESC;"

# 2. For each failed webhook, fetch gateway transaction log
# bKash: POST https://tokenized.sandbox.bka.sh/v1.2.0-beta/transaction/query
# Nagad: POST https://sandbox.mynagad.com/api/dfs/verify/payment
# Use stored credentials from secrets (BKASH_APP_KEY/SECRET, NAGAD_MERCHANT_ID/KEY)

# 3. Verify transaction status externally
# If SUCCESS on gateway but FAILED in our system:
docker compose -f compose.prod.yml exec php_fpm php artisan billing:reconcile-webhook \
  --gateway=bkash --trx-id=BKASH_TXN_12345 --force

# 4. If DUPLICATE trx_id (idempotency key collision):
#    Check payment_webhooks.unique(tenant_id, trx_id) constraint
#    Keep first, void subsequent (audit trail in btrc_audit_logs)

# 5. If HMAC verification failed (secret rotation):
#    Rotate BKASH_WEBHOOK_SECRET / NAGAD_WEBHOOK_SECRET in secrets/
#    Restart php_fpm + queue_worker to pick up new secret
docker compose -f compose.prod.yml restart php_fpm queue_worker

# 6. Re-process failed webhooks (idempotent)
docker compose -f compose.prod.yml exec php_fpm php artisan billing:reprocess-webhooks --since="24 hours ago"
```

### 4.3 Post-Reconciliation Audit
```bash
# Verify invoice status matches gateway
docker compose -f compose.prod.yml exec citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT i.invoice_id, i.status, i.paid_at, pw.gateway, pw.trx_id, pw.amount_bdt
  FROM invoices i
  JOIN payment_webhooks pw ON pw.invoice_id = i.invoice_id
  WHERE pw.processed_at >= now() - INTERVAL '24 hours'
    AND i.status = 'paid'
  ORDER BY i.paid_at DESC;"

# Generate Mushak-6.3 XML for reconciled invoices
docker compose -f compose.prod.yml exec php_fpm php artisan billing:export-mushak-xml --reconciled-only
```

---

## 5. Full Region Outage (GCE us-central1 / Bare-Metal DC)

**RTO**: 60 min | **RPO**: 5 min (WAL-G cross-region)

### 5.1 Failover to DR Region (Pre-Provisioned Warm Standby)

**Prerequisites** (Maintained continuously):
- DR region: `us-east1` (GCE) or secondary DC
- MinIO cross-region replication: `isp-backups` → `isp-backups-dr`
- WAL-G pushes to both buckets
- Docker images in Artifact Registry (multi-region)
- DNS TTL 60s (Cloud DNS / Route53)

### 5.2 Failover Execution

```bash
#!/usr/bin/env bash
# failover-dr.sh — Run from bastion in DR region
set -euo pipefail

DR_COMPOSE="compose.prod.dr.yml"  # Same services, DR region IPs
PRIMARY_CIDR="10.250.10.0/24"
DR_CIDR="10.250.20.0/24"

# 1. Promote MinIO DR bucket to primary
mc alias set dr http://minio-dr:9000 minioadmin minioadmin
mc mirror --overwrite local/isp-backups dr/isp-backups

# 2. Restore Citus Coordinator (PITR to latest WAL)
wal-g backup-fetch /var/lib/postgresql/data LATEST --source=dr
# Start coordinator on DR VM
docker run -d --name citus_master_dr \
  -v /mnt/nvme:/var/lib/postgresql/data \
  -p 5435:5432 \
  citusdata/citus:12.1.3-alpine

# 3. Restore Citus Workers (base backup + WAL)
for worker in 1 2; do
  wal-g backup-fetch /mnt/nvme/worker_$worker LATEST --source=dr
  docker run -d --name citus_worker_${worker}_dr \
    -v /mnt/nvme/worker_$worker:/var/lib/postgresql/data \
    citusdata/citus:12.1.3-alpine
done

# 4. Register workers on DR coordinator
docker exec citus_master_dr psql -U isp_admin -d isp_bss_oss -c "
  SELECT citus_add_node('citus_worker_1_dr', 5432);
  SELECT citus_add_node('citus_worker_2_dr', 5432);"

# 5. Restore ClickHouse
docker run -d --name clickhouse_dr \
  -v /mnt/nvme/clickhouse:/var/lib/clickhouse \
  -p 8124:8123 -p 9001:9000 \
  clickhouse/clickhouse-server:24.3-alpine
docker exec clickhouse_dr clickhouse-backup restore --remote=dr 2026-12-12T14:00:00

# 6. Start Redis (restore RDB)
docker run -d --name redis_dr \
  -v /mnt/nvme/redis:/data \
  -p 6381:6379 \
  redis:7.2-alpine --appendonly yes
mc cp dr/isp-backups/redis/dump-latest.rdb /mnt/nvme/redis/dump.rdb
docker restart redis_dr

# 7. Start RabbitMQ (import definitions)
docker run -d --name rabbitmq_dr \
  -p 5672:5672 -p 15672:15672 \
  rabbitmq:3.12-management-alpine
docker exec rabbitmq_dr rabbitmqctl import_definitions /tmp/definitions.json

# 8. Deploy Laravel stack (pull latest images)
docker compose -f "$DR_COMPOSE" pull
docker compose -f "$DR_COMPOSE" up -d

# 9. Run migrations (should be no-op if schema in sync)
docker compose -f "$DR_COMPOSE" exec php_fpm php artisan migrate --force --env=production

# 10. Cut DNS (A records) to DR region IPs
#    gcloud dns record-sets update ... --rrdatas=DR_LB_IP

# 11. Verify end-to-end
./scripts/health_check_all.sh --region=dr
```

### 5.3 Failback (When Primary Region Restored)

```bash
# 1. Verify primary region healthy (all services green)
# 2. Sync DR → Primary (WAL-G, MinIO, ClickHouse backup)
# 3. Stop DR writers, start Primary writers
# 4. Cut DNS back to Primary
# 5. Decommission DR resources (keep warm standby)
```

---

## 6. DR Drill Schedule & Validation

| Drill | Frequency | Scope | Automation |
|-------|-----------|-------|------------|
| **WAL-G Restore Test** | Weekly (Sun 03:00) | Citus Coordinator PITR to staging | GitHub Action `dr-wal-g-restore.yml` |
| **ClickHouse Restore** | Weekly (Mon 03:00) | `btrc_ipdr_records` + `radacct_telemetry` | GitHub Action `dr-clickhouse-restore.yml` |
| **Redis RDB Restore** | Monthly | Full cluster rebuild | Manual (5 min) |
| **RabbitMQ Definitions** | Monthly | Queue/exchange recreation | Manual (2 min) |
| **Full Region Failover** | Quarterly | End-to-end DR region spin-up | Manual (60 min) — **requires approval** |
| **Payment Webhook Replay** | Monthly | bKash/Nagad sandbox reconciliation | GitHub Action `dr-webhook-reconcile.yml` |

**Success Criteria**: All drills must complete within RTO, data verified row-for-row against source.

---

## 7. Communication & Escalation

| Severity | Channel | Response Time | Escalation |
|----------|---------|---------------|------------|
| **SEV-1** (Data loss, full outage) | PagerDuty → Slack #incidents → Phone | 5 min | CTO, VP Eng, Compliance |
| **SEV-2** (Degraded: RADIUS auth > 500ms) | Slack #incidents | 15 min | Platform Lead, SRE On-Call |
| **SEV-3** (Single component down, redundancy holds) | Slack #platform-ops | 30 min | Platform Lead |

**Incident Commander**: SRE On-Call (rotates weekly)  
**Postmortem**: Within 48h for SEV-1/2; template in `docs/incidents/POSTMORTEM_TEMPLATE.md`

---

## 8. Appendix: Key Scripts Inventory

| Script | Purpose | Location |
|--------|---------|----------|
| `health_check_all.sh` | Full stack health verification | `scripts/` |
| `deploy-zero-downtime.sh` | Blue-green Laravel deploy | `scripts/` |
| `replay_clickhouse_to_citus.py` | RADIUS accounting replay | `scripts/` |
| `failover-dr.sh` | Full region failover | `scripts/` |
| `wal-g-restore-test.sh` | Weekly WAL-G validation | `scripts/dr/` |
| `clickhouse-restore-test.sh` | Weekly ClickHouse validation | `scripts/dr/` |

---

## 9. Sign-Off & Version Control

| Version | Date | Author | Change Summary | Approved By |
|---------|------|--------|----------------|-------------|
| 1.0 | 2026-12-12 | Platform Team | Initial production DR runbook | [Pending] |

> **Review Cycle**: Quarterly (Mar/Jun/Sep/Dec) or after any SEV-1 incident.  
> **Storage**: Git (`docs/audit/DISASTER_RECOVERY_RUNBOOK.md`) + Confluence (runbook link) + Printed copy in NOC.