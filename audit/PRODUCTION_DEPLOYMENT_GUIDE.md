# Production Deployment Guide (Carrier Grade)

**Scope:** Production-grade deployment procedures for Kubernetes (`helm/isp-carrier-stack/`), Citus distributed cluster, FreeRADIUS AAA, and automated CI/CD pipelines.

---

## 1. Production Architecture Overview
- **Orchestration**: Kubernetes (EKS / GKE / Bare-Metal K3s) managed via Helm charts in `helm/isp-carrier-stack/`.
- **Database**: Citus distributed PostgreSQL cluster with dedicated coordinator and worker nodes.
- **AAA**: Clustered FreeRADIUS with Redis session synchronization behind Anycast IP or hardware load balancers.
- **Storage**: Read-only tmpfs Docker secrets mounted at `/run/secrets/`.

## 2. Deployment Steps

1. **Configure Secrets & Values:**
   - Populate production secrets in Kubernetes Secrets or Vault (DB password, Redis token, FreeRADIUS shared secret, MFS API keys).
   - Update `helm/isp-carrier-stack/values.yaml` with production domain names and resource requests/limits.

2. **Deploy Helm Release:**
   ```bash
   helm upgrade --install isp-carrier-stack helm/isp-carrier-stack \
     --namespace isp-production \
     --create-namespace \
     --values helm/isp-carrier-stack/values-production.yaml
   ```

3. **Run Database Migrations & Citus Shard Initialization:**
   ```bash
   kubectl exec -n isp-production deploy/laravel-backend -- php artisan migrate --force
   kubectl exec -n isp-production deploy/laravel-backend -- php artisan citus:init-shards
   ```

4. **Health Check & Verification:**
   - Verify `/health` endpoint and Prometheus scraping targets in `infra/monitoring/`.
