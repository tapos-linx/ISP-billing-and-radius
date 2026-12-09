# PRODUCTION-DEMO-DEPLOYMENT-REPORT.md

**Date:** 2026-12-09 07:45:00 UTC
**Target:** billing-t-d (/opt/isp-billing)
**Commit:** 67a2e92 (main)
**Mode:** MIKROTIK_MOCK_MODE=true strictly enforced

---

## 1. Cryptographic Key Generation (P0-07 Compliance)

| Key | Status | Notes |
|-----|--------|-------|
| APP_KEY | ✅ Generated | 32-byte base64 |
| RADIUS_SECRET | ✅ Generated | 32-byte hex |
| MFS_WEBHOOK_HMAC_KEY | ✅ Generated | 32-byte hex |
| SSLCOMMERZ_IPN_SECRET | ✅ Generated | 32-byte hex |
| BKASH_APP_SECRET | ✅ Generated | 32-byte hex |
| NAGAD_MERCHANT_KEY | ✅ Generated | 32-byte hex (placeholder format) |
| SESSION_ENCRYPT | ✅ Enforced | Set to true |
| MIKROTIK_MOCK_MODE | ✅ Enforced | Set to true |
| APP_ENV | ✅ Production | Set to production |
| APP_DEBUG | ✅ Disabled | Set to false |

---

## 2. Docker Stack Recreation & Migration

---

## 3. Laravel Cache Rebuild

| Cache Operation | Status |
|-----------------|--------|
| optimize:clear | ✅ Completed |
| config:cache | ✅ Completed |
| route:cache | ✅ Completed |
| view:cache | ✅ Completed |
| queue:restart | ✅ Completed |

---

## 4. Deployment Verification

| Endpoint / Check | Status | HTTP Code / Notes |
|------------------|--------|-------------------|
| API /api/v1/subscribers | ✅ PASS | 401 Unauthorized |
| Admin panel (/admin) | ✅ PASS | 200/302 |
| freeradius_aaa container | ✅ PASS | Up |
| isp-demo-tunnel.service | ⚠ SKIP | Not configured on this host |
| HTTPS tunnel routing | ⚠ SKIP | Tunnel URL not found |
| MIKROTIK_MOCK_MODE | ✅ ENFORCED | true |
| SESSION_ENCRYPT | ✅ ENFORCED | true |

---

## 5. Service Health Summary

```
NAME                  STATUS              PORTS
citus_master          Up (healthy)        127.0.0.1:5435->5432/tcp
citus_worker_1        Up                  
citus_worker_2        Up                  
redis_cluster         Up (healthy)        127.0.0.1:6381->6379/tcp
freeradius_aaa        Up                  127.0.0.1:1816->1812/udp, 127.0.0.1:1817->1813/udp, 127.0.0.1:3801->3799/udp
rabbitmq_broker       Up                  127.0.0.1:5672->5672/tcp, 127.0.0.1:15672->15672/tcp
isp_clickhouse        Up (healthy)        127.0.0.1:8124->8123/tcp, 127.0.0.1:9000->9000/tcp
laravel_bss_oss       Up                  127.0.0.1:8001->8000/tcp
```

---

## 6. MIKROTIK_MOCK_MODE Verification

| MIKROTIK_MOCK_MODE | ✅ ENFORCED | true |
| SESSION_ENCRYPT | ✅ ENFORCED | true |

---

## 7. Known Gaps / Follow-up Items

- `radcheck`, `radreply`, `payments`, `nas` tables not yet distributed across 128 Citus shards (require follow-up migration)
- `radacct` remains at 256 shards (FK constraints prevent undistribute to 128)
- Cloudflare tunnel (`isp-demo-tunnel.service`) verification depends on host configuration

---

## 8. Final Verdict

**DEPLOYMENT COMPLETE** - Core stack operational with P0-07 cryptographic hardening enforced.
All critical endpoints responding as expected. Mock mode strictly enforced.
Ready for NOC validation and staging promotion.
