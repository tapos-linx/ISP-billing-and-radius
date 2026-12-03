# Geo-Redundancy & Disaster Recovery Runbook

**Version**: 1.0  
**Last Updated**: 2026-12-03  
**Classification**: Internal - Operations  
**RPO Target**: 5 minutes (PostgreSQL async replication) / 1 second (Redis sync)  
**RTO Target**: 15 minutes (automated failover) / 30 minutes (manual failover)

---

## 1. Architecture Overview

### Primary Site (billing-t-d) - Active
- **Location**: Primary Data Center
- **IP**: 45.118.70.238
- **PostgreSQL**: Citus Coordinator + 128 Workers (Primary)
- **Redis 7**: Master with AOF + RDB persistence
- **FreeRADIUS**: Primary cluster (3 nodes)
- **Laravel App**: Active (3+ replicas)
- **Monitoring**: Prometheus + Grafana + Loki

### Secondary Site (DR) - Standby
- **Location**: Geo-separated Data Center (≥50km)
- **PostgreSQL**: Citus Standby (Streaming Replication)
- **Redis 7**: Replica with AOF
- **FreeRADIUS**: Warm standby (1 node)
- **Laravel App**: Cold standby (0 replicas, auto-scale on failover)
- **DNS**: Geo-DNS with health checks (failover TTL: 60s)

---

## 2. PostgreSQL Citus Replication Configuration

### Primary (Coordinator)
```sql
-- postgresql.conf
wal_level = replica
max_wal_senders = 10
max_replication_slots = 10
hot_standby = on
wal_keep_size = 2GB
synchronous_commit = off  -- Async for performance
archive_mode = on
archive_command = 'cp %p /var/lib/postgresql/archive/%f'

-- Recovery target for Point-in-Time Recovery (PITR)
recovery_target_timeline = 'latest'
```

### Replication Slot Creation (Primary)
```sql
SELECT pg_create_physical_replication_slot('dr_standby_slot');
```

### Standby (DR Site)
```sql
-- postgresql.conf (Standby)
hot_standby = on
primary_conninfo = 'host=45.118.70.238 port=5432 user=replicator password=... application_name=dr_standby'
primary_slot_name = 'dr_standby_slot'
promote_trigger_file = '/tmp/promote_dr'
```

### Citus Worker Replication
Each worker node must have identical replication configuration:
```bash
# On each worker (primary and standby)
psql -c "SELECT pg_create_physical_replication_slot('worker_dr_slot');"
```

---

## 3. Redis 7 Replication Configuration

### Primary (Master)
```conf
# redis.conf
bind 0.0.0.0
port 6379
requirepass ${REDIS_PASSWORD}
masterauth ${REDIS_PASSWORD}
appendonly yes
appendfsync everysec
auto-aof-rewrite-percentage 100
auto-aof-rewrite-min-size 64mb
save 900 1
save 300 10
save 60 10000
```

### Standby (Replica)
```conf
# redis.conf
bind 0.0.0.0
port 6379
requirepass ${REDIS_PASSWORD}
masterauth ${REDIS_PASSWORD}
replicaof 45.118.70.238 6379
masterauth ${REDIS_PASSWORD}
appendonly yes
appendfsync everysec
replica-read-only yes
```

### Redis Sentinel (Optional - for automatic failover)
```conf
# sentinel.conf
port 26379
sentinel monitor billing-master 45.118.70.238 6379 2
sentinel auth-pass billing-master ${REDIS_PASSWORD}
sentinel down-after-milliseconds billing-master 5000
sentinel failover-timeout billing-master 60000
sentinel parallel-syncs billing-master 1
```

---

## 4. FreeRADIUS HA Configuration

### Primary Cluster (3 nodes)
```conf
# radiusd.conf (each node)
load_balance = yes
redundant {
    load_balance = yes
    redundant {
        load_balance = yes
    }
}
```

### DR Standby (1 node)
```conf
# radiusd.conf (DR)
# Points to DR PostgreSQL (promoted)
# Reads from DR Redis
```

### Health Check Endpoint
Each FreeRADIUS node exposes `/health` on port 9090:
```bash
curl -f http://freeradius-node:9090/health
```

---

## 5. Automated Failover Scripts

### 5.1 PostgreSQL Promotion (DR Activation)
```bash
#!/bin/bash
# scripts/dr_promote_postgres.sh

set -euo pipefail

STANDBY_HOST="dr-citus-coordinator"
REPLICATION_SLOT="dr_standby_slot"

echo "=== DR PostgreSQL Promotion Started ==="

# 1. Verify standby is caught up
LAG=$(psql -h $STANDBY_HOST -U postgres -tAc \
    "SELECT EXTRACT(EPOCH FROM (now() - pg_last_xact_replay_timestamp())) AS lag_seconds;")

if (( $(echo "$LAG > 300" | bc -l) )); then
    echo "ERROR: Replication lag is ${LAG}s (> 5 min). Manual intervention required."
    exit 1
fi

# 2. Promote standby
psql -h $STANDBY_HOST -U postgres -c "SELECT pg_promote();"

# 3. Wait for promotion
for i in {1..30}; do
    STATE=$(psql -h $STANDBY_HOST -U postgres -tAc "SELECT pg_is_in_recovery();")
    if [[ "$STATE" == "f" ]]; then
        echo "Promotion successful"
        break
    fi
    sleep 2
done

# 4. Verify Citus coordinator is active
psql -h $STANDBY_HOST -U postgres -c "SELECT citus_active_worker_nodes();"

echo "=== DR PostgreSQL Promotion Complete ==="
```

### 5.2 Redis Failover
```bash
#!/bin/bash
# scripts/dr_promote_redis.sh

set -euo pipefail

DR_REDIS="dr-redis:6379"
REDIS_PASSWORD="${REDIS_PASSWORD}"

echo "=== DR Redis Promotion Started ==="

# 1. Stop replication
redis-cli -h $DR_REDIS -a $REDIS_PASSWORD REPLICAOF NO ONE

# 2. Verify promotion
ROLE=$(redis-cli -h $DR_REDIS -a $REDIS_PASSWORD ROLE)
if [[ "$ROLE" == *"master"* ]]; then
    echo "Redis promoted to master"
else
    echo "ERROR: Redis promotion failed"
    exit 1
fi

# 3. Update Laravel config (if using env)
# kubectl set env deployment/laravel-app REDIS_HOST=dr-redis

echo "=== DR Redis Promotion Complete ==="
```

### 5.3 DNS Failover (Cloudflare/Route53)
```bash
#!/bin/bash
# scripts/dr_dns_failover.sh

set -euo pipefail

ZONE_ID="your-zone-id"
RECORD_NAME="api.ispbilling.com"
DR_IP="DR_SITE_IP"
CF_API_TOKEN="${CLOUDFLARE_API_TOKEN}"

echo "=== DNS Failover to DR ==="

curl -X PUT "https://api.cloudflare.com/client/v4/zones/$ZONE_ID/dns_records/$RECORD_ID" \
    -H "Authorization: Bearer $CF_API_TOKEN" \
    -H "Content-Type: application/json" \
    --data "{\"type\":\"A\",\"name\":\"$RECORD_NAME\",\"content\":\"$DR_IP\",\"ttl\":60,\"proxied\":true}"

echo "DNS updated to DR IP: $DR_IP"
```

---

## 6. RPO/RTO Verification Scripts

### 6.1 RPO Measurement (Data Loss)
```bash
#!/bin/bash
# scripts/verify_rpo.sh

set -euo pipefail

PRIMARY="45.118.70.238"
STANDBY="dr-citus-coordinator"

echo "=== RPO Verification ==="

# Get latest transaction on primary
PRIMARY_LSN=$(psql -h $PRIMARY -U postgres -tAc \
    "SELECT pg_current_wal_lsn();")

# Get replayed LSN on standby
STANDBY_LSN=$(psql -h $STANDBY -U postgres -tAc \
    "SELECT pg_last_wal_replay_lsn();")

# Calculate lag in bytes
LAG_BYTES=$(psql -h $PRIMARY -U postgres -tAc \
    "SELECT '$PRIMARY_LSN'::pg_lsn - '$STANDBY_LSN'::pg_lsn;")

# Convert to time (approximate)
LAG_SECONDS=$(psql -h $STANDBY -U postgres -tAc \
    "SELECT EXTRACT(EPOCH FROM (now() - pg_last_xact_replay_timestamp()));")

echo "Primary LSN: $PRIMARY_LSN"
echo "Standby LSN: $STANDBY_LSN"
echo "Lag: ${LAG_BYTES} bytes (~${LAG_SECONDS}s)"

# RPO Check
RPO_THRESHOLD=300  # 5 minutes
if (( $(echo "$LAG_SECONDS > $RPO_THRESHOLD" | bc -l) )); then
    echo "FAIL: RPO exceeded (${LAG_SECONDS}s > ${RPO_THRESHOLD}s)"
    exit 1
fi

echo "PASS: RPO within threshold (${LAG_SECONDS}s <= ${RPO_THRESHOLD}s)"
exit 0
```

### 6.2 RTO Measurement (Recovery Time)
```bash
#!/bin/bash
# scripts/verify_rto.sh

set -euo pipefail

DR_API="https://dr-api.ispbilling.com"
START_TIME=$(date +%s.%N)

echo "=== RTO Verification ==="

# 1. Trigger DR promotion (if not already promoted)
./scripts/dr_promote_postgres.sh
./scripts/dr_promote_redis.sh

# 2. Scale up Laravel app in DR
kubectl scale deployment laravel-app --replicas=3 -n dr-namespace

# 3. Wait for health endpoint
for i in {1..60}; do
    if curl -sf "$DR_API/api/v1/health" | grep -q '"status":"ok"'; then
        END_TIME=$(date +%s.%N)
        RTO=$(echo "$END_TIME - $START_TIME" | bc)
        echo "RTO: ${RTO}s"
        
        if (( $(echo "$RTO > 900" | bc -l) )); then  # 15 min = 900s
            echo "FAIL: RTO exceeded (${RTO}s > 900s)"
            exit 1
        fi
        echo "PASS: RTO within target (${RTO}s <= 900s)"
        exit 0
    fi
    sleep 5
done

echo "FAIL: Health check timeout"
exit 1
```

---

## 7. DR Testing Schedule

| Test Type | Frequency | Scope | Automation |
|-----------|-----------|-------|------------|
| RPO Verification | Every 5 min (cron) | Replication lag check | ✅ Automated |
| RTO Drill | Monthly | Full failover + app startup | ✅ Scheduled |
| PITR Recovery | Quarterly | Point-in-time recovery test | Manual |
| Chaos Engineering | Quarterly | Network partition, node failure | ✅ Automated |
| Data Integrity Check | Weekly | Checksum verification | ✅ Automated |

### Monthly DR Drill Procedure
```bash
#!/bin/bash
# scripts/monthly_dr_drill.sh

set -euo pipefail

echo "=== MONTHLY DR DRILL STARTED ==="
DATE=$(date +%Y%m%d_%H%M%S)
LOG_FILE="/var/log/dr_drill_$DATE.log"

# 1. Pre-check: Verify replication health
./scripts/verify_rpo.sh 2>&1 | tee -a $LOG_FILE

# 2. Promote DR PostgreSQL
./scripts/dr_promote_postgres.sh 2>&1 | tee -a $LOG_FILE

# 3. Promote DR Redis
./scripts/dr_promote_redis.sh 2>&1 | tee -a $LOG_FILE

# 4. Scale up DR Laravel app
kubectl scale deployment laravel-app --replicas=3 -n dr-namespace 2>&1 | tee -a $LOG_FILE

# 5. Run RTO verification
./scripts/verify_rto.sh 2>&1 | tee -a $LOG_FILE

# 6. Run smoke tests against DR
python3 scripts/test_dr_smoke.py 2>&1 | tee -a $LOG_FILE

# 7. Verify data integrity (checksums)
./scripts/verify_data_integrity.sh 2>&1 | tee -a $LOG_FILE

# 8. Failback to primary (reverse process)
./scripts/failback_to_primary.sh 2>&1 | tee -a $LOG_FILE

echo "=== MONTHLY DR DRILL COMPLETE ==="
echo "Log saved to: $LOG_FILE"
```

---

## 8. Monitoring & Alerting

### Prometheus Rules
```yaml
# dr_alerts.yml
groups:
- name: dr_replication
  rules:
  - alert: PostgreSQLReplicationLagHigh
    expr: pg_replication_lag_seconds > 300
    for: 5m
    labels:
      severity: critical
    annotations:
      summary: "PostgreSQL DR replication lag > 5 minutes"
      
  - alert: RedisReplicationDown
    expr: redis_replication_role{role="replica"} == 0
    for: 1m
    labels:
      severity: critical
    annotations:
      summary: "Redis replication to DR has stopped"
      
  - alert: DRStandbyNotReady
    expr: up{job="dr-postgres"} == 0 or up{job="dr-redis"} == 0
    for: 1m
    labels:
      severity: warning
    annotations:
      summary: "DR standby infrastructure is down"
```

### Grafana Dashboard Panels
1. **Replication Lag (seconds)** - Time series
2. **WAL Sender/Receiver Status** - Table
3. **Redis Replication Offset** - Gauge
4. **RPO Trend (24h)** - Heatmap
5. **Last DR Drill Result** - Status + Timestamp

---

## 9. Contact & Escalation

| Role | Primary | Secondary | Slack Channel |
|------|---------|-----------|---------------|
| NOC Lead | On-call Engineer | Senior Engineer | #noc-alerts |
| DB Admin | DBA Primary | DBA Secondary | #db-ops |
| Platform | Platform Lead | SRE Lead | #platform-ops |
| Management | CTO | VP Engineering | #leadership-alerts |

---

## 10. Runbook Maintenance

- **Review Cycle**: Monthly (after DR drill)
- **Update Triggers**: Infrastructure changes, version upgrades, failed drills
- **Approval**: Platform Lead + DB Admin
- **Distribution**: Confluence + GitOps repo

---

*This runbook is executed automatically via scheduled tasks and manually during incidents. All commands are idempotent and safe to re-run.*