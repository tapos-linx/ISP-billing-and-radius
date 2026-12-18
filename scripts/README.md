# Operational & Audit Scripts Inventory (`scripts/`)

All Bash scripts authored or maintained by Antigravity follow Constitution Part 7:
`#!/usr/bin/env bash`, `set -Eeuo pipefail`, working-directory & dependency validation, explicit error handling, zero hardcoded secrets, non-destructive defaults, `--help`, `--dry-run`, `bash -n`, and `shellcheck`.

## Safety Classifications
- **READ-ONLY:** Inspects repository/environment/containers without mutating code, data, or services.
- **TEST / VERIFY (NON-DESTRUCTIVE):** Executes static analysis, formatting checks, or bounded tests in isolated mock mode (`MIKROTIK_MOCK_MODE=true`).
- **MODIFYING (DRY-RUN SUPPORTED):** Modifies local configuration files or generated secrets; requires explicit flags and review.
- **DEPLOYMENT / OPS (CATEGORY B/C APPROVAL REQUIRED):** Restarts/rebuilds containers, restores backups, or touches shared infrastructure.

---

## Script Inventory

### `scripts/audit/`
| Script | Purpose | Safety Classification | Validation |
|---|---|---|---|
| `scripts/audit/antigravity_recon.sh` | Portable independent repo, runtime, `backend/` inventory, Citus/Docker, and agent/rules snapshot (`--help`, `--dry-run`, `--output`) | **READ-ONLY** | `bash -n` + `shellcheck` |
| `scripts/audit/antigravity_evidence_suite.sh` | Part 15 quality-gate runner (`composer validate`, `check-platform-reqs`, `audit`, Pint, PHPStan L8, `shellcheck`, secret scan, bounded PHPUnit, A2UI `pytest`, `mobile` typecheck) with explicit `PASS/FAIL/BLOCKED/SKIPPED/TIMEOUT/NOT RUN` statuses | **TEST / VERIFY (NON-DESTRUCTIVE)** | `bash -n` + `shellcheck` |
| `scripts/audit/00_env_and_providers.sh` | Host runtime, AI provider, and ECC plugin reconnaissance | **READ-ONLY** | Legacy (`bash -n`) |
| `scripts/audit/01_repo_recon.sh` | Earlier Batch 0 repo recon (note: checks root instead of `backend/`; superseded by `antigravity_recon.sh`) | **READ-ONLY** | Legacy |
| `scripts/audit/02_p0_readonly_checks.sh` | Earlier P0-1..P0-8 read-only check script (note: root paths; use `antigravity_evidence_suite.sh`) | **READ-ONLY** | Legacy |

### `scripts/testing/`
| Script | Purpose | Safety Classification |
|---|---|---|
| `scripts/testing/01_bounded_suite_runner.sh` | Runs PHPUnit sub-suites under `backend/tests/` with per-suite bounded timeouts (`--inventory`, `--run`, `--timeout`) | **TEST / VERIFY (NON-DESTRUCTIVE)** |

### `scripts/security/`
| Script | Purpose | Safety Classification |
|---|---|---|
| `scripts/security/01_secret_scan.sh` | Read-only tracked/history `.env` & key scan and pattern detector (never prints secret values) | **READ-ONLY** |
| `scripts/security/02_redis_secret_hardening.sh` | Prepares/audits Redis secret file hardening | **MODIFYING (DRY-RUN SUPPORTED)** |
| `scripts/security/03_check_ai_providers.sh` | Checks AI provider environment configuration without printing keys | **READ-ONLY** |
| `scripts/security/04_harden_redis_configs.sh` | Audits/updates Compose Redis config files to remove CLI `--requirepass` | **MODIFYING (DRY-RUN SUPPORTED)** |

### `scripts/radius/`
| Script | Purpose | Safety Classification |
|---|---|---|
| `scripts/radius/01_sync_citus_radius_auth.sh` | Syncs FreeRADIUS SQL auth against Citus (`--dry-run` recommended; requires Category B approval on shared DB/containers) | **DEPLOYMENT / OPS (APPROVAL REQUIRED)** |

### `scripts/benchmarks/` & Root Verification / Ops Scripts
| Script | Purpose | Safety Classification |
|---|---|---|
| `scripts/benchmarks/run-carrier-benchmark.sh`, `scripts/benchmark_reconnect_storm.py` | Synthetic carrier reconnect-storm / RADIUS load benchmarks (isolated lab only) | **TEST / VERIFY (LAB ONLY)** |
| `scripts/run_local_ci_checks.sh`, `scripts/run_isp_local_qa.sh`, `scripts/run_clickhouse_ipdr_verification.sh`, `scripts/run_hotspot_voucher_verification.sh`, `scripts/verify_multivendor_interop.py`, `scripts/test_*.py` | Local CI, QA, multi-vendor, and stage verification scripts | **TEST / VERIFY (NON-DESTRUCTIVE)** |
| `scripts/generate_docker_secrets.sh`, `scripts/backup_database_encrypted.sh` | Generates local Docker secrets / creates encrypted backups | **MODIFYING / OPS (APPROVAL REQUIRED)** |
| `scripts/restore_database_encrypted.sh`, `scripts/vibe-deploy.sh`, `scripts/run_single_sub_pilot.sh`, `scripts/run_stage10_ha_and_storage.sh`, `scripts/run_stage11_cloud_staging.sh`, `scripts/run_stage12_cutover.sh`, `scripts/run_stage13_evolution.sh` | Restore, pilot, staging, and cutover deployment workflows | **DEPLOYMENT / OPS (CATEGORY B/C APPROVAL REQUIRED)** |
| `scripts/*.ps1` | Windows/WSL2 companion automation scripts | **PLATFORM-SPECIFIC OPS** |
