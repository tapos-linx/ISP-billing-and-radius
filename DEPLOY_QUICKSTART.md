# ISP Billing & RADIUS — 3-Step Quickstart Guide

**Target:** Windows 11 (DESKTOP-SHIPU-W2) / Ubuntu 26.04.1 LTS (WSL2 or bare metal)
**Time to Live:** ~3 minutes

---

## ⚡ Step 1 — Clone & Deploy (One Command)

### Windows (PowerShell)
```powershell
# 1. Clone the repo
git clone https://github.com/tapos-linx/ISP-billing-and-radius.git
cd ISP-billing-and-radius

# 2. Run the one-command deployer (auto-generates secrets, builds UI, spins stack)
powershell -ExecutionPolicy Bypass -File .\scripts\vibe-deploy.ps1

# 3. Open the live GUIs (printed at end of script)
#   Filament Admin Panel:  http://127.0.0.1:8000/admin
#   NOC Command Center:    http://127.0.0.1:8000/noc/dashboard
#   Self-Care Portal:      http://127.0.0.1:8000/self-care
```

### Ubuntu / WSL2 (Bash)
```bash
# 1. Clone the repo
git clone https://github.com/tapos-linx/ISP-billing-and-radius.git
cd ISP-billing-and-radius

# 2. Run the one-command deployer
bash scripts/vibe-deploy.sh

# 3. Open the live GUIs (printed at end of script)
#   Filament Admin Panel:  http://127.0.0.1:8000/admin
#   NOC Command Center:    http://127.0.0.1:8000/noc/dashboard
#   Self-Care Portal:      http://127.0.0.1:8000/self-care
```

---

## 🔐 Step 2 — Seeded Demo Credentials (Immediate Login)

| Role | Email | Password | Access |
|------|-------|----------|--------|
| **Carrier Super Admin** | `admin@carrier.isp` | `Carrier@Admin2026!` | Full system access (all Filament resources, NOC, config) |
| **Customer Demo User** | `demo@sbnetworks.bd` | `DemoClient2026!` | Read/preview only (ResellerAgent role, tenant_id=1) |

> Both users are created idempotently by `DatabaseSeeder.php` + `DemoUserSeeder.php` on every `php artisan db:seed --force`.

---

## 🚀 Step 3 — Pre-Cutover Checklist (Production Go-Live)

Before switching `MIKROTIK_MOCK=false` and pointing at live BNG (`103.83.235.209`):

| ✅ Item | Action |
|---------|--------|
| **Live BNG Reachability** | `ping 103.83.235.209` && test RADIUS auth with `radtest pilot_pppoe_01 pilot_pass_123 103.83.235.209:1812 0 testing123` |
| **MFS Live Keys** | Replace `BKASH_APP_KEY`, `BKASH_APP_SECRET`, `NAGAD_MERCHANT_ID`, `NAGAD_MERCHANT_KEY` in `backend/.env` with production credentials from bKash/Nagad portal |
| **DNS & TLS** | Configure `APP_URL=https://billing.sbnetworks.bd`, ensure HTTPS termination at reverse proxy (Cloudflare Tunnel / Nginx) |
| **Secrets Rotation** | Re-generate `./secrets/*.txt` + `./infra/secrets/*.txt` with 32-char alphanumeric strings; update `backend/.env` accordingly |
| **Backup Verified** | Run `bash scripts/backup_database_encrypted.sh` and verify restore with `bash scripts/restore_database_encrypted.sh` |
| **Monitoring Active** | Grafana (`:3000`) and Prometheus (`:9090`) scraping `/api/v1/metrics`; SLA alert rules firing correctly |

### Toggle to Production Mode
```bash
# 1. Stop stack
docker compose -f infra/docker-compose.yml down

# 2. Set MIKROTIK_MOCK=false in .env
sed -i 's/^MIKROTIK_MOCK=.*/MIKROTIK_MOCK=false/' backend/.env

# 3. Update MFS keys in .env with live values
#    (edit backend/.env manually or use your secrets manager)

# 4. Redeploy
bash scripts/vibe-deploy.sh --production
```

---

## 🛠 Developer Shortcuts

```bash
# From repo root
make up          # Start full stack (alias for vibe-deploy.sh)
make down        # Stop & remove containers
make logs        # Tail all service logs
make build-ui    # Rebuild Vite frontend assets
make test        # Run PHPUnit inside Laravel container
make audit       # Run Pint + PHPStan (must pass 0 errors)
make seed        # Re-run database seeders
make doctor      # Health check: containers + artisan + /api/v1/health
```

```powershell
# Windows PowerShell equivalents
npm run up       # vibe-deploy.ps1
npm run down
npm run logs
npm run build-ui
npm run test
npm run audit
npm run seed
npm run doctor
```

---

## 📂 Key Paths

| Artifact | Location |
|----------|----------|
| **Laravel App** | `./backend` |
| **Docker Compose (Prod)** | `./infra/docker-compose.yml` |
| **Secrets (Gitignored)** | `./secrets/*.txt` → copied to `./infra/secrets/*.txt` |
| **FreeRADIUS Config** | `./stage1/freeradius/` (mounted read-only into container) |
| **Citus Init SQL** | `./init-citus-shards-complete.sql` |
| **Deployment Script (Ubuntu 26.04)** | `./deploy-ubuntu-26.04.sh` |

---

## 🆘 Troubleshooting

| Symptom | Fix |
|---------|-----|
| `docker compose` fails | `docker compose -f infra/docker-compose.yml config --quiet` to validate YAML |
| Health endpoint 500 | `docker exec laravel_bss_oss php artisan optimize:clear && docker exec laravel_bss_oss php artisan migrate --force` |
| RADIUS auth failing | Ensure `freeradius_aaa` container healthy; check `docker logs freeradius_aaa` |
| Frontend assets missing | `make build-ui` or `npm run build-ui` |
| Port conflicts (8000, 5432, 6379) | Change `LARAVEL_BIND_IP`, `DB_BIND_IP`, `REDIS_BIND_IP` in `.env` or compose file |

---

## 📋 Full Documentation

- **Architecture & Governance:** `AGENTS.md`, `CODEX_DEPLOY_SPEC.md`, `CODE_REVIEW_AUDIT_REPORT.md`
- **SDLC Checklist:** `docs/VIBE_CODING_SDLC_CHECKLIST.md` (7 stages, 40+ verification gates)
- **Production Deployment:** `deploy-ubuntu-26.04.sh` (idempotent bare-metal installer for `45.118.70.238`)
- **Security:** `README-SECRETS.md` (secret handling, rotation, Vault integration)

---

**Repository:** https://github.com/tapos-linx/ISP-billing-and-radius  
**Owner:** SB Networks BD (Tapos)  
**Stack:** Laravel 11, FilamentPHP v3, PostgreSQL 16 + Citus, FreeRADIUS 3.2, Redis 7, ClickHouse 24.3, RabbitMQ 3.12