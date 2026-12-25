# Production Deployment Guide — ISP Billing & RADIUS Platform

> **Audience**: Platform Engineers, SREs, Release Managers  
> **Scope**: Zero-downtime deployment to GCE/GKE or bare-metal Ubuntu 26.04 LTS  
> **Compliance**: NBR Mushak-6.3 VAT, BTRC CGNAT/IPDR 730-day retention  
> **Safety**: `MIKROTIK_MOCK_MODE=true` until explicit cutover checklist sign-off

---

## 1. Architecture Overview (compose.prod.yml)

| Service | Image | Ports (Host→Container) | Network | Healthcheck |
|---------|-------|------------------------|---------|-------------|
| **Citus Coordinator** | `citusdata/citus:12.1.3-alpine` | `5435→5432` | `isp_internal_net` | `pg_isready` |
| **Citus Worker 1** | `citusdata/citus:12.1.3-alpine` | — | `isp_internal_net` | — |
| **Citus Worker 2** | `citusdata/citus:12.1.3-alpine` | — | `isp_internal_net` | — |
| **PostgreSQL Primary** | `postgres:16-alpine` | `5432→5432` | `isp_internal_net` | `pg_isready` |
| **PostgreSQL Replica** | `postgres:16-alpine` | `5433→5432` | `isp_internal_net` | `pg_isready` |
| **Redis Cluster** | `redis:7.2-alpine` | `6381→6379` | `isp_internal_net` | `redis-cli ping` |
| **FreeRADIUS 1** | `freeradius/freeradius-server:3.2.3-alpine` | `1816→1812/udp`, `1817→1813/udp`, `3801→3799/udp` | `isp_internal_net`, `isp_external_net` | — |
| **FreeRADIUS LB (HAProxy)** | `haproxy:2.8-alpine` | `1816→1812/udp`, `1817→1813/udp`, `3801→3799/udp`, `8404→8404` | `isp_internal_net`, `isp_external_net` | — |
| **ClickHouse** | `clickhouse/clickhouse-server:24.3-alpine` | `8124→8123`, `9001→9000` | `isp_internal_net`, `isp_external_net` | `wget /ping` |
| **MinIO** | `bitnamilegacy/minio:2025.7.23-debian-12-r5` | `9002→9000`, `9003→9001` | `isp_internal_net` | — |
| **RabbitMQ** | `rabbitmq:3.12-management-alpine` | `5672→5672`, `15672→15672` | `isp_internal_net` | — |
| **PHP-FPM** | `infra/Dockerfile.laravel` | `9000` (expose) | `isp_internal_net` | — |
| **Nginx** | `infra/Dockerfile.laravel` | `8000→8000` | `isp_internal_net`, `isp_external_net` | — |
| **Queue Worker** | `infra/Dockerfile.laravel` | — | `isp_internal_net` | — |
| **Scheduler** | `infra/Dockerfile.laravel` | — | `isp_internal_net` | — |

**Networks**: `isp_internal_net` (10.250.10.0/24), `isp_external_net` (bridge)  
**Secrets**: All credentials via Docker secrets (`./secrets/*.txt`) — never in env files.

---

## 2. Pre-Deployment Prerequisites

### 2.1 Infrastructure Requirements
- **OS**: Ubuntu 26.04.1 LTS (billing-t-d @ 45.118.70.238) or GCE COS
- **Docker**: 24.0+, Docker Compose v2 (plugin)
- **Kernel**: `net.core.somaxconn=65535`, `vm.max_map_count=262144` (ClickHouse)
- **Storage**: NVMe for Citus workers + ClickHouse; separate volume for MinIO
- **Firewall**: Host-level `ufw`/`iptables` rules (see §4)

### 2.2 Secrets Provisioning (Run Once)
```bash
mkdir -p /opt/isp-billing/secrets
# Generate 32-char base64 secrets
openssl rand -base64 32 > /opt/isp-billing/secrets/db_password.txt
openssl rand -base64 32 > /opt/isp-billing/secrets/redis_password.txt
openssl rand -base64 32 > /opt/isp-billing/secrets/radius_secret.txt
openssl rand -base64 32 > /opt/isp-billing/secrets/rabbitmq_password.txt
chmod 600 /opt/isp-billing/secrets/*.txt
chown -R 999:999 /opt/isp-billing/secrets  # freerad/minio UID
```

### 2.3 Environment File (from .env.example)
```bash
cp .env.example .env.production
# Edit .env.production — NEVER commit real values
# Required overrides:
# APP_ENV=production
# APP_DEBUG=false
# DB_CONNECTION=pgsql
# DB_HOST=citus_master
# DB_PORT=5432
# DB_DATABASE=isp_bss_oss
# DB_USERNAME=isp_admin
# DB_PASSWORD_FILE=/run/secrets/db_password
# REDIS_HOST=redis_cluster
# REDIS_PORT=6379
# REDIS_PASSWORD_FILE=/run/secrets/redis_password
# QUEUE_CONNECTION=redis
# RABBITMQ_HOST=rabbitmq
# RABBITMQ_PASSWORD_FILE=/run/secrets/rabbitmq_password
# RADIUS_SECRET_FILE=/run/secrets/radius_secret
# CLICKHOUSE_DB=isp_telemetry
# MIKROTIK_MOCK_MODE=true   # <-- CRITICAL: keep true until §6 sign-off
```

---

## 3. Ordered Startup Sequence (Mandatory)

> **Rule**: Each layer must report `healthy` before launching the next. Use `docker compose -f compose.prod.yml ps --format json` to poll.

### Phase 0 — Host Preparation
```bash
# Kernel tuning (persist via /etc/sysctl.d/99-isp.conf)
sysctl -w net.core.somaxconn=65535
sysctl -w vm.max_map_count=262144
sysctl -w net.ipv4.ip_local_port_range="1024 65535"

# Firewall baseline (see §4)
ufw enable
```

### Phase 1 — Citus Cluster (Coordinator + Workers)
```bash
docker compose -f compose.prod.yml up -d citus_master citus_worker_1 citus_worker_2
# Wait for healthchecks (≈30s)
docker compose -f compose.prod.yml logs -f citus_master | grep -q "database system is ready to accept connections"

# Initialize schema (idempotent)
docker compose -f compose.prod.yml exec -T citus_master psql -U isp_admin -d isp_bss_oss < infra/init-citus-shards-complete.sql

# Verify shards distributed
docker compose -f compose.prod.yml exec -T citus_master psql -U isp_admin -d isp_bss_oss -c "
  SELECT nodename, count(*) as shards FROM pg_dist_shard_placement GROUP BY nodename;"
```

### Phase 2 — PostgreSQL Primary + Replica (Legacy RADIUS)
```bash
docker compose -f compose.prod.yml up -d postgres_primary postgres_replica
# Wait for streaming replication
docker compose -f compose.prod.yml exec -T postgres_primary psql -U radius_user -d isp_billing -c "
  SELECT * FROM pg_stat_replication;"
```

### Phase 3 — Redis Cluster
```bash
docker compose -f compose.prod.yml up -d redis_cluster
# Verify cluster mode (single-node cluster in compose)
docker compose -f compose.prod.yml exec redis_cluster redis-cli -a "$(cat /run/secrets/redis_password)" INFO replication
```

### Phase 4 — RabbitMQ
```bash
docker compose -f compose.prod.yml up -d rabbitmq
# Declare queues/exchanges via Laravel migration or management UI
docker compose -f compose.prod.yml exec rabbitmq rabbitmqctl wait --timeout 30 rabbitmq@rabbitmq_broker
```

### Phase 5 — ClickHouse
```bash
docker compose -f compose.prod.yml up -d clickhouse
# Wait for /ping
until curl -sf http://127.0.0.1:8124/ping; do sleep 2; done
# Schema auto-applied via ./clickhouse/init-db.sql mount
```

### Phase 6 — FreeRADIUS + HAProxy LB
```bash
docker compose -f compose.prod.yml up -d freeradius_1 freeradius_lb
# Verify RADIUS auth/acct/CoA ports
ss -lunp | grep -E '181[67]|3801'
# Check HAProxy stats
curl -s http://127.0.0.1:8404/ | grep -q "FRONTEND"
```

### Phase 7 — MinIO (Backup Target)
```bash
docker compose -f compose.prod.yml up -d minio
# Create backup bucket
docker compose -f compose.prod.yml exec minio mc alias set local http://localhost:9000 minioadmin minioadmin
docker compose -f compose.prod.yml exec minio mc mb local/isp-backups --ignore-existing
docker compose -f compose.prod.yml exec minio mc ilm add local/isp-backups --expire-days 730
```

### Phase 8 — Laravel Stack (PHP-FPM → Nginx → Workers → Scheduler)
```bash
# 1. PHP-FPM (base process)
docker compose -f compose.prod.yml up -d php_fpm

# 2. Run migrations (idempotent)
docker compose -f compose.prod.yml exec php_fpm php artisan migrate --force --env=production

# 3. Cache config/routes/views
docker compose -f compose.prod.yml exec php_fpm php artisan config:cache --env=production
docker compose -f compose.prod.yml exec php_fpm php artisan route:cache --env=production
docker compose -f compose.prod.yml exec php_fpm php artisan view:cache --env=production

# 4. Nginx (depends on php_fpm)
docker compose -f compose.prod.yml up -d nginx

# 5. Queue Workers (Horizontal: scale to CPU cores)
docker compose -f compose.prod.yml up -d --scale queue_worker=4 queue_worker

# 6. Scheduler (single instance)
docker compose -f compose.prod.yml up -d scheduler
```

### Phase 9 — Health Verification (All Green)
```bash
# Script: ./scripts/health_check_all.sh (create this)
docker compose -f compose.prod.yml ps --format "table {{.Name}}\t{{.Status}}\t{{.Health}}"
# All must show "healthy" or "running (no healthcheck)"
```

---

## 4. TLS & Firewall Ports (Production Hardening)

### 4.1 Host Firewall (UFW) — Apply After Phase 0
```bash
# Loopback & internal Docker bridge
ufw allow in on lo
ufw allow in on docker0

# Internal cluster (10.250.10.0/24) — unrestricted
ufw allow from 10.250.10.0/24

# External access — ONLY via reverse proxy (Cloud Armor / Nginx edge)
# NO direct exposure of 5432, 5435, 6379, 5672, 8123, 9000, 1812, 1813, 3799

# Management (restrict to bastion/jumpbox CIDR)
ufw allow from 10.0.0.0/8 to any port 22 proto tcp   # SSH
ufw allow from 10.0.0.0/8 to any port 8404 proto tcp  # HAProxy stats
ufw allow from 10.0.0.0/8 to any port 9003 proto tcp  # MinIO console

# Default deny
ufw default deny incoming
ufw default allow outgoing
ufw enable
```

### 4.2 TLS Termination (Edge)
- **Ingress**: Cloud Load Balancer / Nginx reverse proxy on 443 → `nginx:8000`
- **Certificates**: Let's Encrypt (cert-manager) or managed certs; mount to `/etc/nginx/certs`
- **Internal mTLS**: Not required in v1 (VPC isolation + Docker secrets). Plan for Istio/Linkerd in v2.

### 4.3 Port Reference (Host-Bound Only)
| Port | Service | Protocol | Exposure |
|------|---------|----------|----------|
| 8000 | Laravel (Nginx) | TCP | Edge LB only |
| 8404 | HAProxy Stats | TCP | Bastion only |
| 9003 | MinIO Console | TCP | Bastion only |
| 1816 | RADIUS Auth | UDP | HAProxy LB → NAS only |
| 1817 | RADIUS Acct | UDP | HAProxy LB → NAS only |
| 3801 | CoA/PoD | UDP | HAProxy LB → NAS only |

**All other ports (5432, 5435, 6379, 5672, 8123, 9000, 9002) are localhost-bound in compose.prod.yml.**

---

## 5. Zero-Downtime Deploy Procedure

### 5.1 Blue-Green via Docker Compose (Single Host)
```bash
#!/usr/bin/env bash
# deploy-zero-downtime.sh
set -euo pipefail

COMPOSE_FILE="compose.prod.yml"
NEW_IMAGE_TAG="${1:-latest}"  # e.g., ghcr.io/org/isp-billing:v2.3.1

# 1. Pull new images (no restart)
docker compose -f "$COMPOSE_FILE" pull php_fpm nginx queue_worker scheduler

# 2. Run migrations on new code (against live DB — backward-compatible only)
docker compose -f "$COMPOSE_FILE" run --rm php_fpm php artisan migrate --force --env=production

# 3. Warm caches
docker compose -f "$COMPOSE_FILE" run --rm php_fpm php artisan config:cache --env=production
docker compose -f "$COMPOSE_FILE" run --rm php_fpm php artisan route:cache --env=production
docker compose -f "$COMPOSE_FILE" run --rm php_fpm php artisan view:cache --env=production

# 4. Rolling restart: PHP-FPM first (Nginx proxies to new workers via upstream)
docker compose -f "$COMPOSE_FILE" up -d --no-deps --force-recreate php_fpm

# 5. Nginx (new config if changed)
docker compose -f "$COMPOSE_FILE" up -d --no-deps --force-recreate nginx

# 6. Queue Workers (drain in-flight jobs first)
docker compose -f "$COMPOSE_FILE" exec queue_worker php artisan queue:restart
sleep 5
docker compose -f "$COMPOSE_FILE" up -d --no-deps --force-recreate --scale queue_worker=4 queue_worker

# 7. Scheduler (single)
docker compose -f "$COMPOSE_FILE" up -d --no-deps --force-recreate scheduler

# 8. Verify
./scripts/health_check_all.sh
```

### 5.2 Database Migrations — Safety Rules
- **Only additive**: New columns (nullable), new tables, new indexes. **Never** `DROP COLUMN` or `RENAME` in forward migration.
- **Backward-compatible**: Old code must run against new schema.
- **Separate release**: Breaking schema changes → two deploy cycles (expand → migrate → contract).

### 5.3 Rollback (< 2 min)
```bash
docker compose -f compose.prod.yml up -d --force-recreate --rollback php_fpm nginx queue_worker scheduler
# If migration ran: create compensating migration, never `migrate:rollback` in prod.
```

---

## 6. MIKROTIK_MOCK_MODE=false Cutover Checklist

> **MANDATORY**: All items must be ✅ before flipping. One person owns the cutover.

| # | Check | Verification Command | Owner | ✅ |
|---|-------|----------------------|-------|----|
| 1 | All NAS devices registered in `nas` table with correct secrets | `docker exec citus_master psql -U isp_admin -d isp_bss_oss -c "SELECT nasname, shortname, type FROM nas;"` | NetEng | |
| 2 | RADIUS clients reachable from FreeRADIUS containers | `docker exec freeradius_1 radtest testuser testpass 127.0.0.1:1816 0 testing123` | NetEng | |
| 3 | CoA/PoD works against live MikroTik | `docker exec freeradius_1 radclient -x 10.250.10.5:3799 disconnect testing123 <<<'User-Name="testuser"'` | NetEng | |
| 4 | Bandwidth profiles (tariffs) match MikroTik queue trees | `ssh admin@mikrotik "/queue tree print"` vs `SELECT name, rate_limit FROM tariffs;` | NetEng | |
| 5 | VLAN/PPPoE mapping matches `subscribers.vlan_id` | Cross-reference NAS export | NetEng | |
| 6 | BTRC IPDR schema matches NAT device output | `docker exec clickhouse clickhouse-client -q "DESCRIBE isp_telemetry.btrc_ipdr_records"` | Compliance | |
| 7 | Mushak-6.3 VAT invoices generate valid XML | `docker exec php_fpm php artisan billing:test-mushak-xml` | Finance | |
| 8 | Payment webhooks (bKash/Nagad) receive callbacks in staging | `curl -X POST https://staging.api.isp.bd/webhook/bkash -d '...'` | Finance | |
| 9 | Monitoring alerts fire on RADIUS auth/acct latency > 200ms | Grafana alert test | SRE | |
| 10 | Runbook §3 (DR) rehearsed in last 30 days | `docs/audit/DISASTER_RECOVERY_RUNBOOK.md` drill date | SRE | |

### Cutover Execution
```bash
# 1. Update .env.production
sed -i 's/MIKROTIK_MOCK_MODE=true/MIKROTIK_MOCK_MODE=false/' .env.production

# 2. Restart FreeRADIUS + Laravel workers (picks up new env)
docker compose -f compose.prod.yml restart freeradius_1 freeradius_lb php_fpm queue_worker scheduler

# 3. Verify live auth within 60s
watch -n 5 'docker exec freeradius_1 radtest liveuser livepass 127.0.0.1:1816 0 testing123'

# 4. If any failure → immediate revert
sed -i 's/MIKROTIK_MOCK_MODE=false/MIKROTIK_MOCK_MODE=true/' .env.production
docker compose -f compose.prod.yml restart freeradius_1 freeradius_lb php_fpm queue_worker scheduler
```

---

## 7. NBR Mushak-6.3 & BTRC CGNAT Compliance Checks

### 7.1 Mushak-6.3 (VAT Invoice)
- **Schema**: `invoices.mushak_6_3_number`, `invoices.isp_bin_number`, `invoices.customer_bin_nid`
- **Validation**: Run `php artisan billing:validate-mushak --all` monthly
- **Export**: `php artisan billing:export-mushak-xml --period=2026-12` → submit to NBR portal
- **Rate**: 5% standard (config: `billing.vat.standard_rate_percent`)

### 7.2 BTRC CGNAT / IPDR (730-Day Retention)
- **Table**: `isp_telemetry.btrc_ipdr_records` (TTL 730 days via ClickHouse)
- **Fields**: `framed_ip`, `public_nat_ip`, `public_port_start`, `public_port_end`, `event_type` (NAT_BIND)
- **Audit Query**:
  ```sql
  SELECT count(), min(event_time), max(event_time)
  FROM isp_telemetry.btrc_ipdr_records
  WHERE event_time >= now() - INTERVAL 30 DAY
  GROUP BY tenant_id;
  ```
- **Monthly Summary**: `isp_telemetry.btrc_monthly_summary` (SummingMergeTree) for instant reports

---

## 8. Operational Runbooks (Quick Reference)

| Scenario | Runbook Section |
|----------|-----------------|
| Citus worker down | DR Runbook §3.1 |
| Redis failover | DR Runbook §3.2 |
| RADIUS accounting backlog | DR Runbook §3.3 |
| ClickHouse disk full | DR Runbook §3.4 |
| Payment webhook mismatch | DR Runbook §3.5 |
| Full region outage | DR Runbook §4 |

---

## 9. Sign-Off

| Role | Name | Signature | Date |
|------|------|-----------|------|
| Platform Lead | | | |
| Network Engineering | | | |
| Finance/Compliance | | | |
| SRE On-Call | | | |

> **Document Version**: 1.0  
> **Last Updated**: 2026-12-12  
> **Next Review**: 2027-03-12 (Quarterly)