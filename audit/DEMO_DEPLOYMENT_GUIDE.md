# Demo & Local Development Deployment Guide

**Scope:** Quick-start instructions for launching the complete BSS/OSS stack in an isolated local environment using Docker Compose and virtual MikroTik CHR.

---

## 1. Prerequisites
- Docker Engine (v24+) & Docker Compose (v2.20+)
- Git & PowerShell (Windows) or Bash (Linux/macOS)
- Minimum 8GB RAM allocated to Docker Desktop.

## 2. Quick Start Steps

1. **Clone & Setup Environment:**
   ```bash
   git clone https://github.com/tapos-linx/ISP-billing-and-radius.git
   cd ISP-billing-and-radius
   cp backend/.env.example backend/.env
   cp infra/.env.example infra/.env
   ```

2. **Launch Docker Stack:**
   ```bash
   docker compose up -d
   ```
   *This starts PostgreSQL/Citus, Redis, RabbitMQ, FreeRADIUS, ClickHouse, and the Laravel backend.*

3. **Run Database Migrations & Seeders:**
   ```bash
   docker compose exec backend php artisan migrate --seed
   ```

4. **Access Admin Portal & Services:**
   - Filament Admin Panel: `http://localhost:8000/admin` (Default Login: `admin@isp.com` / `password`)
   - FreeRADIUS AAA: Port `1812/udp` (Auth) & `1813/udp` (Acct)
   - ClickHouse UI: Port `8123`
