---
name: isp-billing-radius-ops
description: Architect, debug, test, synchronize, and operate the carrier-grade ISP Billing, CRM, and BSS/OSS platform (tapos-linx/ISP-billing-and-radius) across Windows (DESKTOP-SHIPU-W0‰, GitHub, and Ubuntu 26.04.1 LTS (billing-t-d at 45.118.70.238). Use whenever working on Laravel 11, FilamentPHP v3, PostgreSQL 16 + Citus sharding, FreeRADIUS 3.2, Redis 7, ClickHouse 24.3, multi-vendor BNG drivers, Docker quality gates (Pint, PHPStan Level 5, PHPUnit), 3-way Git sync, or localhost SSH tunneling to http://127.0.0.1:8000/admin.
---

# ISP Billing & RADIUS BSS/OSS Operations (`tapos-linx/ISP-billing-and-radius`)

## 1. Infrastructure Topology
- Application Stack: Laravel 11, FilamentPHP v3 (`/admin`), PostgreSQL 16 + Citus sharding (`tenant_id`), Redis 7 (`redis_cluster`), FreeRADIUS 3.2 (`freeradius_aaa`), ClickHouse 24.3, RabbitMQ, and multi-vendor BNG drivers (MikroTik, Accel-PPP, Cisco, Juniper, Huawei).
- Windows Workstation (DESKTOP-SHIPU-W2): C:\Users\DESKTOP-SHIPU-W2\projects\ISP-billing-and-radius (Docker Desktop + PowerShell + WSL2).
- GitHub Remote: git@github.com:tapos-linx/ISP-billing-and-radius.git (branches `main`, `sync/aistudio-export`, `feat/multi-vendor-readiness`).
- Ubuntu 26.04.1 LTS Server (billing-t-d): root@45.118.70.238 (SSH port 8292) at /opt/isp-billing (using /opt/isp-billing/infra/docker-compose.yml).

## 2. Non-Negotiable Safety Guardrails
1. Zero Destructive DB Commands: Never run `migrate:fresh`, `db:wipe`, `DROP TABLE`, or docker volume pruning on Windows or Ubuntu 45.118.70.238.
2. Live Network Isolation: Keep `MIKROTIK_MOCK_MODE=true` and test AAA strictly against loopback pilot_pppoe_01 (pilot_pass_123).
3. Repo Governance: Obey AGENTS.md, GEMINI.md, and .aiexclude. Never overwrite infra/docker-compose.yml with boilerplate; preserve LF (`\n`) line endings.
4. Terminal Separation: Label commands by TERMINAL 1 (powershell), TERMINAL 2 (ssh tunnel), and TERMINAL 3 (ubuntu server).

## 3. Isolated Quality Gate (isp-test-runner)
- Attach to both Citus and FreeRADIUS Docker networks and mount infra/secrets:/run/secrets:ro so redis_cluster authenticates cleanly.
- Run linearly: `./vendor/bin/pint --test && ./vendor/bin/phpstan analyse --level=5 --memory-limit=1G --error-format=raw app && php artisan test`.
- Always pass *$targetPool into DB::transaction closures in RadiusSyncService and avoid redundant is_string() guards that trigger PHPStan Level 5 always-false warnings.

## 4. 3-Way Workspace Sync (Windows -> GitHub -> Ubuntu 26.04.1)
- Windows: git fetch origin --prune && git checkout main && git add backend/ && git commit -m "..." && git branch -f sync/aistudio-export main && git push origin main sync/aistudio-export
- Ubuntu (/opt/isp-billing): git fetch origin --prune && git checkout main && git pull --ff-only origin main && docker exec -w /var/www/html laravel_bss_oss php artisan optimize:clear

## 5. Localhost Filament GUI Tunnel (http://127.0.0.1:8000/admin)
- laravel_bss_oss binds 127.0.0.1:8000 on Ubuntu. Open dual-stack tunnel in Terminal 2:
  ssh -p 8292 -o ExitOnForwardFailure=yes -o ServerAliveInterval=30 -L 127.0.0.1:8000:127.0.0.1:8000 -L [::1]:8000:127.0.0.1:8000 root@45.118.70.238 -N
- Admin login: admin@sbnetworks.bd /super admin tenant_id = 1.
