# Repository File Inventory

This inventory documents the repository structure and key components of the Enterprise ISP Billing and RADIUS BSS/OSS platform serving 1M-10M subscribers.

## Key Directories & Components

1. **Backend (`backend/`)**:
   - Laravel 11 application powering the carrier BSS/OSS API, Filament admin panel, billing engine, and RADIUS integration.
   - Controllers, Services, Actions, Jobs, and Models covering Subscriptions, Invoicing, AAA, Citus partitioning, MFS Webhooks, and AI Copilot.
   - Extensive test suite in `backend/tests/Feature/` and `backend/tests/Unit/`.

2. **Mobile Client (`mobile/` & `app/`)**:
   - React Native / Expo mobile app (`mobile/`) and Android Jetpack Compose / Kotlin application (`app/`) for subscriber self-care and field operations.

3. **Infrastructure & Deployment (`deploy/`, `infra/`, `helm/`, `stage1/`)**:
   - Docker Compose configurations, Kubernetes manifests (`deploy/kubernetes/`, `helm/isp-carrier-stack/`), Terraform scripts (`deploy/terraform/`), Ansible playbooks (`deploy/ansible/`), and FreeRADIUS configurations (`infra/freeradius/`, `stage1/freeradius/`).
   - Citus distributed PostgreSQL database initialization scripts (`infra/init-citus-shards-complete.sql`, `stage1/sql/`).

4. **Multi-Vendor Lab (`lab/`, `deploy/bng-configs/`, `provisioning/`)**:
   - Configuration templates and lab setups for MikroTik, Cisco, Huawei, Juniper, ZTE, and BDCOM network equipment.

5. **Documentation (`docs/`)**:
   - Comprehensive documentation including PRD, AppFlow, UI Spec, TRD, Schema, Architecture, Runbooks, Security, and Compliance packs.
