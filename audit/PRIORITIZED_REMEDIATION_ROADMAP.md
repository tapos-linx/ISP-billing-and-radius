# Prioritized Remediation Roadmap

**Scope:** Eisenhower-prioritized remediation roadmap for enterprise ISP billing and RADIUS BSS/OSS platform.

---

## 1. Priority Classification
- **P0 (Critical / Immediate)**: Security vulnerabilities, tenant isolation leaks, unencrypted secrets, authentication bypass risks.
- **P1 (High / Pre-Production)**: Performance bottlenecks, backup verification, alerting gaps, redundancy testing.
- **P2 (Medium / Post-Launch)**: UI enhancements, additional vendor drivers, advanced telemetry dashboards.

## 2. Action Items & Roadmap

| ID | Category | Description | Priority | Target Milestone | Status |
|----|----------|-------------|----------|------------------|--------|
| REM-01 | Security | Enforce fail-closed secrets handling across all containers | P0 | Milestone 1 (Completed) | `VERIFIED` |
| REM-02 | Security | Enable atomic Redis nonces & HMAC validation for MFS webhooks | P0 | Milestone 1 (Completed) | `VERIFIED` |
| REM-03 | Database | Enforce Citus tenant isolation scopes & append-only audit triggers | P0 | Milestone 1 (Completed) | `VERIFIED` |
| REM-04 | Network | Complete multi-vendor CI interop test suite (`verify_multivendor_interop.py`) | P1 | Milestone 2 | `PENDING` |
| REM-05 | Capacity | Execute 1M subscriber load test against Citus cluster & FreeRADIUS | P1 | Milestone 2 | `PENDING` |
| REM-06 | Operations| Conduct disaster recovery failover drill in staging environment | P1 | Milestone 3 | `PENDING` |
