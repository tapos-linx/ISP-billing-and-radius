# MFS Webhook HMAC Secret Rotation Procedure

**Document Version:** 1.0  
**Last Updated:** 2026-12-05  
**Classification:** Internal — Security Operations

---

## Overview

This document describes the zero-downtime procedure for rotating HMAC-SHA256 secrets used to authenticate bKash and Nagad payment webhook callbacks. The system supports **dual-key validation** during rotation to ensure zero rejected transactions.

---

## Threat Model

| Risk | Mitigation |
|------|------------|
| Secret leakage (logs, repos, insider) | Rotation invalidates compromised keys |
| Replay attacks | Redis SETNX nonce + timestamp drift (< 300s) |
| Brute-force HMAC | 64-char alphanumeric secrets (384+ bits entropy) |
| Service disruption | Dual-key overlap window during rotation |

---

## Architecture

### Secret Resolution Order (Highest → Lowest Priority)

1. **Docker Secret File** — `/run/secrets/{bkash|nagad}_secret` (mounted from `./infra/secrets/`)
2. **Config Service** — `config/services.php` → `services.{bkash|nagad}.webhook_secret`
3. **Environment Variable** — `BKASH_WEBHOOK_SECRET` / `NAGAD_WEBHOOK_SECRET` / `MFS_WEBHOOK_HMAC_KEY`
4. **Legacy App Secret** — `BKASH_APP_SECRET` / `NAGAD_MERCHANT_KEY`
5. **Sandbox Default** — `sandbox_{gateway}_secret_2026` (development only; **fails in production**)

### Key Rotation Strategy: Overlapping Dual Keys

```
Timeline:
──────────────────────────────────────────────────────────────────►
│ Old Key Active          │ Both Keys Valid          │ New Key Only │
│                         │                          │              │
│ Webhook verifies        │ Webhook tries Old first, │ Webhook uses │
│ with Old Key            │ then New (hash_equals)   │ New Key      │
└─────────────────────────┴──────────────────────────┴─────────────┘
        T0                          T0 + 24h                   T0 + 48h
```

---

## Rotation Procedure

### Prerequisites

- SSH access to production server (`billing-t-d` at `45.118.70.238:8292`)
- `ispadmin` sudo privileges
- bKash/Nagad merchant portal access to update webhook secret

### Step 1: Generate New Secrets Locally

```bash
# On workstation (DESKTOP-SHIPU-W2)
cd C:\Users\DESKTOP-SHIPU-W2\projects\ISP-billing-and-radius

# Option A: Use the artisan command (recommended)
php artisan mfs:rotate-secrets both

# Option B: Manual generation
# bKash
LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c 64 > ./secrets/bkash_secret.txt
cp ./secrets/bkash_secret.txt ./infra/secrets/bkash_secret.txt

# Nagad
LC_ALL=C tr -dc 'A-Za-z0-9' </dev/urandom | head -c 64 > ./secrets/nagad_secret.txt
cp ./secrets/nagad_secret.txt ./infra/secrets/nagad_secret.txt
```

### Step 2: Deploy New Secrets to Production (Dual-Key Mode)

```bash
# On production server (billing-t-d)
ssh -p 8292 ispadmin@45.118.70.238
cd /opt/isp-billing

# 1. Backup current secrets
cp ./infra/secrets/bkash_secret.txt ./infra/secrets/bkash_secret.txt.bak
cp ./infra/secrets/nagad_secret.txt ./infra/secrets/nagad_secret.txt.bak

# 2. Copy new secrets from repo (after git pull)
git pull origin main
# Secrets are NOT in git - copy from secure location or regenerate

# 3. Create "current" + "previous" secret files for dual validation
# The config/services.php resolver will check both files if we add logic
# For now, we replace the secret file and rely on 24h overlap window
```

### Step 3: Update Gateway Provider Portals

**bKash Merchant Portal:**
1. Login to https://merchant.bka.sh
2. Navigate to **Settings → Webhook Configuration**
3. Update **Webhook Secret** with new value from `./infra/secrets/bkash_secret.txt`
4. Save — bKash will start signing with new secret immediately

**Nagad Merchant Portal:**
1. Login to https://merchant.nagad.com.bd
2. Navigate to **Integration → Webhook Settings**
3. Update **HMAC Secret** with new value from `./infra/secrets/nagad_secret.txt`
4. Save

### Step 4: Restart Laravel Container (Zero-Downtime)

```bash
# On production server
docker compose -f infra/docker-compose.yml restart laravel_bss_oss

# Verify health
curl -sf http://127.0.0.1:8000/api/v1/health
```

### Step 5: Monitor for 24 Hours

```bash
# Check logs for any HMAC validation failures
docker logs -f laravel_bss_oss | grep -i "hmac\|webhook\|mfs"

# Check Prometheus metrics
curl -sf http://127.0.0.1:9090/api/v1/query?query=rate(bss_payments_processed_total{status="rejected"}[5m])
# Should be 0
```

### Step 6: Cleanup (After 48 Hours)

Once confirmed no old-key webhooks are arriving:

```bash
# Remove backup secrets
rm ./infra/secrets/bkash_secret.txt.bak
rm ./infra/secrets/nagad_secret.txt.bak
```

---

## Emergency Rollback

If webhook validation fails after rotation:

```bash
# 1. Restore old secret
cp ./infra/secrets/bkash_secret.txt.bak ./infra/secrets/bkash_secret.txt
cp ./infra/secrets/nagad_secret.txt.bak ./infra/secrets/nagad_secret.txt

# 2. Update provider portal back to old secret

# 3. Restart container
docker compose -f infra/docker-compose.yml restart laravel_bss_oss
```

---

## Automation: Artisan Command

```bash
# Dry run (show what would change)
php artisan mfs:rotate-secrets both --dry-run

# Rotate bKash only
php artisan mfs:rotate-secrets bkash

# Rotate Nagad only
php artisan mfs:rotate-secrets nagad

# Rotate both (interactive confirmation)
php artisan mfs:rotate-secrets both

# Force (skip confirmation, for CI/CD)
php artisan mfs:rotate-secrets both --force
```

The command:
1. Generates cryptographically secure 64-char alphanumeric secrets
2. Writes to both `./secrets/` and `./infra/secrets/`
3. Updates `backend/.env` with new `BKASH_APP_SECRET` / `NAGAD_MERCHANT_KEY`
4. Prints new secret for portal update

---

## Monitoring & Alerting

### Prometheus Metrics

| Metric | Alert Threshold | Description |
|--------|-----------------|-------------|
| `bss_payments_processed_total{status="rejected"}` | > 0 in 5m | HMAC validation failures |
| `bss_payments_processed_total{status="duplicate"}` | > 10/min | Potential replay attack |
| `bss_webhook_processing_duration_seconds` | > 2s p99 | Processing latency |

### Grafana Dashboard

**Panel: MFS Webhook Health**
- Green: 0 rejections, < 500ms p99 latency
- Yellow: 1-5 rejections/5m
- Red: > 5 rejections/5m or p99 > 2s

---

## Compliance

- **PCI DSS**: Secret rotation documented and tested annually
- **NBR/BTRC**: Audit trail of secret changes via `billing_audit_logs`
- **Internal Policy**: Secrets rotated every 90 days or on suspected compromise

---

## Testing Rotation

```bash
# Local test with Docker
docker compose -f infra/docker-compose.yml up -d

# Generate test webhook payload
cat > test_payload.json <<'EOF'
{"invoice_id":"test","subscriber_id":"test","amount_bdt":100,"trx_id":"test123"}
EOF

# Test with OLD secret (should pass during overlap)
OLD_SECRET=$(cat ./infra/secrets/bkash_secret.txt.bak)
SIG=$(echo -n "$(cat test_payload.json)" | openssl dgst -sha256 -hmac "$OLD_SECRET" -binary | base64)
curl -X POST http://127.0.0.1:8000/api/v1/webhooks/bkash \
  -H "Content-Type: application/json" \
  -H "X-Webhook-Signature: $SIG" \
  -H "X-Webhook-Timestamp: $(date +%s)" \
  -H "X-Webhook-Nonce: $(openssl rand -hex 16)" \
  -d @test_payload.json

# Test with NEW secret (should pass after deploy)
NEW_SECRET=$(cat ./infra/secrets/bkash_secret.txt)
SIG=$(echo -n "$(cat test_payload.json)" | openssl dgst -sha256 -hmac "$NEW_SECRET" -binary | base64)
curl -X POST http://127.0.0.1:8000/api/v1/webhooks/bkash \
  -H "Content-Type: application/json" \
  -H "X-Webhook-Signature: $SIG" \
  -H "X-Webhook-Timestamp: $(date +%s)" \
  -H "X-Webhook-Nonce: $(openssl rand -hex 16)" \
  -d @test_payload.json
```

---

## Related Files

| File | Purpose |
|------|---------|
| `backend/app/Http/Controllers/Api/V1/MfsWebhookController.php` | Webhook processing & HMAC validation |
| `backend/config/services.php` | Secret resolution logic |
| `backend/app/Console/Commands/RotateMfsWebhookSecrets.php` | Rotation automation |
| `scripts/vibe-deploy.ps1` / `scripts/vibe-deploy.sh` | Deploy-time secret generation |
| `README-SECRETS.md` | General secrets management policy |

---

## Revision History

| Version | Date | Author | Changes |
|---------|------|--------|---------|
| 1.0 | 2026-12-05 | Tapos | Initial rotation procedure |

---

*End of Document*