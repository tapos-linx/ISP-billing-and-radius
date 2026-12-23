# Operational & Audit Scripts Inventory (`scripts/`)

**Last Verified (`billing-t-d`):** 2026-12-23  
**Total Scripts:** `62` (`32` `.sh`, `15` `.py`, `15` `.ps1`)  
**Bash Syntax Check (`bash -n` across all `scripts/**/*.sh`):** **`32/32 PASS`, `0 FAIL`** (`shellcheck -S error`: **`32/32 PASS`**).

All Bash scripts maintained under this repository should follow `AGENTS.md`:
`#!/usr/bin/env bash`, `set -Eeuo pipefail`, dependency checks, zero hardcoded secrets, non-destructive defaults, `--help`, `--dry-run`, timeouts, `bash -n`, and `shellcheck`.

## Safety Classifications (Category A / B / C)
- **Category A (Read-Only / Non-Destructive Local Verify):** Inspects repository, runtime, or runs isolated/mocked verification without mutating shared containers, DBs, or secrets.
- **Category B (Modifying / Shared Infra / Operator Approval Required):** Modifies configs, generates secrets, rebuilds/restarts containers, syncs auth tables, runs load/storm benchmarks, or writes backups/tunnels.
- **Category C (High-Risk / Cutover / Restore / Destructive Potential — Explicit Approval Required):** Restores databases, runs live deployment/cutover/pilot/multi-stage ops, or scrubs files.

---

## 1. Bash Scripts (`32` files)

### `scripts/audit/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/audit/00_env_and_providers.sh` | Host runtime, AI provider, and plugin reconnaissance | `docker`, `psql`/`pg_dump`, `redis-cli`, `php`, `radius`, `curl`, scanners | **Category A** | `PASS` |
| `scripts/audit/01_repo_recon.sh` | Legacy Batch 0 repo recon (superseded by `antigravity_recon.sh`) | `php` | **Category A** | `PASS` |
| `scripts/audit/02_p0_readonly_checks.sh` | Legacy P0-1..P0-8 read-only checks (superseded by `antigravity_evidence_suite.sh`) | `docker`, `php` | **Category A** | `PASS` |
| `scripts/audit/antigravity_evidence_suite.sh` | Quality-gate runner (Composer, Pint, PHPStan L8, ShellCheck, secret scan, bounded PHPUnit) | `php`/`composer`, `python3`, scanners | **Category A** | `PASS` |
| `scripts/audit/antigravity_recon.sh` | Portable repo, runtime, `backend/`, Citus/Docker, and rules snapshot (`--help`, `--dry-run`) | `docker`, `psql`, `redis-cli`, `php`, `python3` | **Category A** | `PASS` |

### `scripts/testing/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/testing/01_bounded_suite_runner.sh` | Runs PHPUnit sub-suites under `backend/tests/` with bounded per-suite timeouts | `php`/PHPUnit | **Category A** | `PASS` |

### `scripts/security/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/security/01_secret_scan.sh` | Read-only tracked/history `.env` and key pattern scanner (never prints values) | `git`, `gitleaks` (optional) | **Category A** | `PASS` |
| `scripts/security/02_redis_secret_hardening.sh` | Prepares/audits Redis secret file hardening | `docker`, `redis-cli`, `openssl` | **Category B** | `PASS` |
| `scripts/security/03_check_ai_providers.sh` | Checks AI provider env var presence without printing keys | `bash` | **Category A** | `PASS` |
| `scripts/security/04_harden_redis_configs.sh` | Updates Compose Redis configs to move `requirepass` to `0600` runtime conf & `noeviction` | `docker`, `python3` | **Category B** | `PASS` |

### `scripts/database/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/database/02_verify_p0_14_citus_rls_audit.sh` | Strictly read-only P0-14 Citus RLS, sharding, local-table gap, and `*_old`/`billing_audit_logs` audit (`--help`, `--dry-run`, `--log-file`) | `docker`, `psql`, `timeout` | **Category A** | `PASS` (`shellcheck -S error` `0`) |
| `scripts/database/03_dryrun_p0_14_citus_rls.sh` | Ephemeral 3-node `citusdata/citus:12.1.3-alpine` distributed-RLS dry-run (`p0_14_dryrun_*`, `--internal` net, zero host ports, `EXIT` cleanup trap); tests Variants A/B/C1–C4, `citus.propagate_set_commands`, and `isp_app` worker isolation (`--help`, `--dry-run`, `--log-file`) | `docker`, `openssl`, `timeout` | **Category A** | `PASS` (`shellcheck -S error` `0`) |

### `scripts/backup/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/backup/01_verify_restore_drill.sh` | Non-destructive schema-only `pg_dump` from `citus_master` -> disposable `isp_restore_drill` on `isp_test_citus` ONLY, verifies table/RLS/policy parity, drops only `isp_restore_drill` (`--help`, `--dry-run`) | `docker`, `pg_dump`, `psql`, `timeout` | **Category A** | `PASS` (`shellcheck -S error` `0`) |

### `scripts/performance/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/performance/01_part10_lab_benchmark.sh` | `[ISOLATED LAB BENCHMARK — NOT PRODUCTION]` Category A harness: read-only RADIUS P50/P95/P99 latency (stdin secret/password files) + isolated PHPUnit webhook/dunning timing (`--help`, `--dry-run`) | `docker`/`radclient`, `python3`, `timeout`, `php` | **Category A** | `PASS` (`shellcheck -S error` `0`) |

### `scripts/radius/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/radius/01_sync_citus_radius_auth.sh` | Syncs FreeRADIUS SQL auth against Citus (`--dry-run` supported) | `docker`, `psql` | **Category B** | `PASS` |

### `scripts/benchmarks/` & Root `.sh` Scripts
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/benchmarks/run-carrier-benchmark.sh` | Synthetic carrier reconnect-storm / RADIUS benchmark (isolated lab only) | `psql`, `redis-cli`, `python3` | **Category B** | `PASS` |
| `scripts/backup_database_encrypted.sh` | Creates encrypted PostgreSQL/Redis backup archive | `docker`, `pg_dump`, `redis-cli`, `openssl`/`gpg` | **Category B** | `PASS` |
| `scripts/generate_docker_secrets.sh` | Generates local Docker secret files under `infra/secrets/` | `docker`, `python3`, `openssl` | **Category B** | `PASS` |
| `scripts/restore_database_encrypted.sh` | Restores encrypted database backup archive | `docker`, `pg_restore`/`psql`, `openssl`/`gpg` | **Category C** | `PASS` |
| `scripts/run_clickhouse_ipdr_verification.sh` | Runs ClickHouse IPDR verification suite | `python3`, ClickHouse | **Category A** | `PASS` |
| `scripts/run_hotspot_voucher_verification.sh` | Runs hotspot voucher verification suite | `python3` | **Category A** | `PASS` |
| `scripts/run_isp_local_qa.sh` | Orchestrates local QA checks across backend/DB/RADIUS | `docker`, `psql`, `php`, `python3`, `radtest` | **Category A** | `PASS` |
| `scripts/run_local_ci_checks.sh` | Runs local CI mirror checks | `docker`, `php`, `python3` | **Category A** | `PASS` |
| `scripts/run_single_sub_pilot.sh` | Single-subscriber pilot cutover automation | `docker`, `psql`, `redis-cli`, `radtest`, `ssh` | **Category C** | `PASS` |
| `scripts/run_stage10_ha_and_storage.sh` | Stage 10 HA & storage verification wrapper | `docker`, `python3` | **Category B** | `PASS` |
| `scripts/run_stage11_cloud_staging.sh` | Stage 11 cloud staging wrapper | `python3` | **Category C** | `PASS` |
| `scripts/run_stage12_cutover.sh` | Stage 12 cutover wrapper | `python3` | **Category C** | `PASS` |
| `scripts/run_stage13_evolution.sh` | Stage 13 evolution & day-2 ops wrapper | `python3` | **Category C** | `PASS` |
| `scripts/vibe-deploy.sh` | Deployment script (line 70 loop syntax fixed) | `docker`, `php`, `curl` | **Category C** | `PASS` |

### `scripts/deployment/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/deployment/pre_deploy_gate.sh` | Part 19 pre-deployment gate: Git branch/SHA/clean tree, `composer validate --no-check-publish`, `vendor/bin/pint --test`, `vendor/bin/phpstan analyse --memory-limit=1G`, `bash -n` across `scripts/**/*.sh` (`--help`, `--dry-run`) | `bash`, `git`; optional: `composer`, `php`, `vendor/bin/pint`, `vendor/bin/phpstan` | **Category A** | `PASS` |

### `scripts/docker/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/docker/validate_compose_stack.sh` | Read-only `docker compose config -q` validation for repo compose files using safe non-secret dummy placeholder env vars (never live secrets or `.env`), plus non-destructive `docker ps` health summary (`--help`, `--dry-run`) | `bash`; optional: `docker`, `docker compose` | **Category A** | `PASS` |

### `scripts/environment/`
| Script | Purpose | Dependencies | Safety Class | `bash -n` |
|---|---|---|---|---|
| `scripts/environment/check_env_parity.sh` | Read-only check of PHP, Composer, Docker, Node, Git SHA/branch, and audit tools (`shellcheck`, `gitleaks`, `trivy`, `radtest`, `ollama`, `opencode`). Never prints `.env` or secret values (`--help`, `--dry-run`) | `bash`, `git`; optional: `php`, `composer`, `docker`, `node`, `shellcheck`, `gitleaks`, `trivy`, `radtest`, `ollama`, `opencode` | **Category A** | `PASS` |

---

## 2. Python Scripts (`15` files)

| Script | Purpose | Dependencies | Safety Class |
|---|---|---|---|
| `scripts/benchmark_reconnect_storm.py` | Simulates PPPoE reconnect storm against isolated lab stack | `docker`, `pg`, `redis`, HTTP, RADIUS | **Category B** |
| `scripts/cloud_ops_5_2_desktop.py` | Cloud/desktop ops automation helper | `docker`, `pg`, HTTP, `ssh`, RADIUS | **Category C** |
| `scripts/test_e2e_mfs_settlement.py` | E2E MFS webhook & settlement verification | `docker`, `pg`, `redis`, HTTP, RADIUS | **Category A** |
| `scripts/test_ha_and_backup_restore.py` | HA & backup/restore verification harness | `docker`, `pg`, `redis`, RADIUS | **Category B** |
| `scripts/test_multitenancy_isolation.py` | HTTP multi-tenancy isolation smoke tests | HTTP | **Category A** |
| `scripts/test_observability_and_sla.py` | Observability & SLA metric checks | `docker`, HTTP, RADIUS | **Category A** |
| `scripts/test_phase7_production_readiness.py` | Phase 7 production readiness check suite | `docker`, `pg`, `redis`, RADIUS | **Category A** |
| `scripts/test_phase8_concurrency_and_storm.py` | Phase 8 concurrency & storm verification | `docker`, `pg`, `redis`, HTTP, RADIUS | **Category B** |
| `scripts/test_release2_clickhouse_ipdr.py` | ClickHouse IPDR ingestion/query tests | `docker`, ClickHouse, HTTP | **Category A** |
| `scripts/test_release2_hotspot_voucher.py` | Hotspot voucher lifecycle tests | `docker`, `pg`, `redis`, HTTP | **Category A** |
| `scripts/test_stage10_ha_and_storage.py` | Stage 10 HA/storage assertions | `docker`, `pg`, `redis`, RADIUS | **Category A** |
| `scripts/test_stage11_cloud_staging.py` | Stage 11 cloud staging assertions | `docker`, `redis`, RADIUS | **Category A** |
| `scripts/test_stage12_cutover_and_pilot.py` | Stage 12 cutover/pilot assertions | `docker`, `redis`, RADIUS | **Category B** |
| `scripts/test_stage13_evolution_and_day2_ops.py` | Stage 13 day-2 ops assertions | `docker`, `redis`, ClickHouse | **Category A** |
| `scripts/verify_multivendor_interop.py` | Multi-vendor NAS/RADIUS interop verification | `ssh`, RADIUS | **Category B** |

---

## 3. PowerShell Scripts (`15` files — Windows / WSL2 Companions)

| Script | Purpose | Dependencies | Safety Class |
|---|---|---|---|
| `scripts/Register-IspSyncTask.ps1` | Registers Windows scheduled sync task | `ssh`, RADIUS | **Category B** |
| `scripts/Run-ClickHouseIpdrVerification.ps1` | PowerShell wrapper for ClickHouse IPDR verification | ClickHouse | **Category A** |
| `scripts/Run-HotspotVoucherVerification.ps1` | PowerShell wrapper for hotspot voucher verification | `redis` | **Category A** |
| `scripts/Run-IspLocalQa.ps1` | PowerShell local QA runner | `docker`, `pg`, RADIUS | **Category A** |
| `scripts/Run-Stage10HaStorage.ps1` | PowerShell Stage 10 HA/storage runner | `docker`, RADIUS | **Category B** |
| `scripts/Run-Stage11CloudStaging.ps1` | PowerShell Stage 11 cloud staging runner | PowerShell stdlib | **Category C** |
| `scripts/Run-Stage12Cutover.ps1` | PowerShell Stage 12 cutover runner | RADIUS | **Category C** |
| `scripts/Run-Stage13Evolution.ps1` | PowerShell Stage 13 evolution runner | `docker`, ClickHouse | **Category C** |
| `scripts/Sync-And-Tunnel-Isp.ps1` | Syncs repo & opens SSH/service tunnel | `docker`, HTTP, `ssh`, RADIUS | **Category B** |
| `scripts/backup_database_encrypted.ps1` | Encrypted database backup (Windows) | `docker`, `pg`, `openssl`/`gpg`, RADIUS | **Category B** |
| `scripts/generate_docker_secrets.ps1` | Generates local Docker secrets (Windows) | `docker`, RADIUS | **Category B** |
| `scripts/restore_database_encrypted.ps1` | Encrypted database restore (Windows) | `docker`, `pg`, `openssl`/`gpg` | **Category C** |
| `scripts/run_local_ci_checks.ps1` | Local CI checks wrapper (Windows) | `docker`, RADIUS | **Category A** |
| `scripts/scrub_hardcoded_secrets.ps1` | Secret-scrubbing utility (Windows; review diff carefully) | PowerShell, RADIUS | **Category C** |
| `scripts/vibe-deploy.ps1` | Deployment wrapper (Windows) | `docker`, HTTP, RADIUS | **Category C** |
