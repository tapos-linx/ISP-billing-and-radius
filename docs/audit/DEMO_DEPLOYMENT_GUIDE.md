# Demo Deployment Guide

## Prerequisites

- Docker and Docker Compose installed
- `MIKROTIK_MOCK=true` environment variable set (enforced by compose)
- PostgreSQL 16, Redis 7, and FreeRADIUS 3.2 services running
- PHP 8.2+ with required extensions (PDO, pgsql, mbstring, xml, curl, bcmath, intl)
- Application key configured: `php artisan key:generate`

## Startup

1. **Start the infrastructure stack**

   ```bash
   cd /root/projects/ISP-billing-and-radius
   docker compose -f compose.demo.yml up -d
   ```

2. **Wait for services to be healthy**

   ```bash
   # Wait for PostgreSQL
   docker compose -f compose.demo.yml exec postgres_primary pg_isready -U radius_user -d isp_billing

   # Wait for Redis
   docker compose -f compose.demo.yml exec redis_master redis-cli ping

   # Wait for FreeRADIUS
   docker compose -f compose.demo.yml exec isp_freeradius_1 radius_client -l localhost -x5 -C
   ```

3. **Run database migrations and seed**

   ```bash
   cd backend
   php artisan migrate --seed --seeder=DemoSeeder
   ```

   This will:
   - Create 2 tenants (SB Networks, Demo ISP)
   - Create 3 packages (Home 20M, Pro 50M, Corporate 100M) with NBR 5% VAT metadata
   - Create 2 mock NAS devices (RFC 5737 IPs 203.0.113.10, 203.0.113.11)
   - Create 10 subscribers with active subscriptions and sample invoices/payments
   - Create a non-production demo admin user

## Demo Login URLs

| User | Email | Password | Access |
|------|-------|----------|--------|
| Demo Admin | admin.demo@sbnetworks.bd | DemoAdmin@2026! | Super Admin (non-production) |
| Customer Demo | demo@sbnetworks.bd | DemoClient2026! | ResellerAgent (read/preview only) |

**Note:** The demo admin user is clearly marked non-production via the `admin.demo@` email prefix. Do not use credentials in production environments.

## Smoke Test Checks

Verify the demo deployment is working with these `curl` checks:

### API Health

```bash
# Postgres connectivity
curl -s http://127.0.0.1:5432 | head -1

# Redis connectivity
curl -s http://127.0.0.1:6379 | head -1

# FreeRADIUS status
curl -s -o /dev/null -w "%{http_code}" http://127.0.0.1:8404 (HAProxy stats)
```

### Subscriber API

```bash
# List subscribers for SB Networks (tenant_id=1)
curl -s http://127.0.0.1:8000/api/v1/subscribers?tenant_id=1 | jq '.data | length'

# Should return 5 subscribers (Home 20M + Pro 50M)

# List subscribers for Demo ISP (tenant_id=2)
curl -s http://127.0.0.1:8000/api/v1/subscribers?tenant_id=2 | jq '.data | length'

# Should return 5 subscribers (Corporate 100M)
```

### Package API

```bash
# List packages for SB Networks
curl -s http://127.0.0.1:8000/api/v1/packages?tenant_id=1 | jq '.data | length'

# Should return 3 packages (Home 20M, Pro 50M) with vat_rate_percent=5.00

# List packages for Demo ISP
curl -s http://127.0.0.1:8000/api/v1/packages?tenant_id=2 | jq '.data | length'

# Should return 1 package (Corporate 100M) with vat_rate_percent=5.00
```

### Invoice API

```bash
# List unpaid invoices
curl -s http://127.0.0.1:8000/api/v1/invoices?status=unpaid | jq '.data | length'

# Should return 10 invoices (one per subscriber), all with vat_rate_percent=5.00
```

### NAS API

```bash
# List NAS devices for SB Networks
curl -s http://127.0.0.1:8000/api/v1/nas?tenant_id=1 | jq '.data | length'

# Should return 1 NAS device (mikrotik-demo-1, server=203.0.113.10)

# List NAS devices for Demo ISP
curl -s http://127.0.0.1:8000/api/v1/nas?tenant_id=2 | jq '.data | length'

# Should return 1 NAS device (mikrotik-demo-2, server=203.0.113.11)
```

### Idempotency Verification

Run the demo seeder a second time and verify counts remain identical:

```bash
php artisan db:seed --seeder=DemoSeeder

# Verify:
# Tenant count: 2 (unchanged)
# Package count: 3 (unchanged)
# NAS count: 2 (unchanged)
# Subscriber count: 10 (unchanged)
# Invoice count: 10 (unchanged)
# Payment count: 10 (unchanged)
# Demo admin user count: 1 (unchanged)
```

## MIKROTIK_MOCK Mode

The demo deployment enforces `MIKROTIK_MOCK=true`. Mock NAS devices use RFC 5737 documentation IPs (203.0.113.0/24) and will **not** attempt live router connectivity. All RADIUS operations use mock responses.

- NAS 1: `203.0.113.10` (SB Networks)
- NAS 2: `203.0.113.11` (Demo ISP)

Configuration is pre-set for MikroTik/RoutingOS driver with:
- API port 8728 with TLS
- COA port 3799
- 2 ports

## Destroy

```bash
docker compose -f compose.demo.yml down -v
```