# Architectural & Governance Decisions

| Date (Asia/Dhaka) | Decision | Rationale | Status |
|---|---|---|---|
| `2026-12-23` | Maintain `CONDITIONAL GO` / no live ISP hardware access after P0-01..P0-14 closure (`2376bd22`). | External/lab gates (OLT/ONU, BEFTN, mobile E2E, benchmarks) remain open. | Active |
| `2027-01-02` | Accept Phase 2A Codex V3 verdict `PASS_WITH_NON_BLOCKING_NOTES` (`e4def9b7`). | B-01..B-05 & N-02 closed; 13/13 allowlist; 5/5 gates PASS; archive SHA-256 `9429c498...`. | Active |
| `2027-01-02` | **Close GOV-01, GOV-02, GOV-03.** | Recorded published SHA `5f659e9c...`, tracked accurate HOLD -> final visual/audit state, and reconciled `8495df64` archive provenance to `e4def9b7`. | Closed |
| `2027-01-02` | Confirm TenantAdmin HTTP 403 on Customer 360° is **intended policy**. | `Customer360Resource.php:29–32` strictly enforces `auth()->user()?->role === RbacService::ROLE_SUPER_ADMIN`. Never weaken to force 200. | Permanent |
| `2027-01-02` | **Close N-04** following SuperAdmin 8/8 visual matrix + final Codex audit (`PASS_WITH_NON_BLOCKING_NOTES`). | `exec-dashboard` 4/4 HTTP 200 + TenantAdmin denial 4/4 HTTP 403 + SuperAdmin c360 8/8 HTTP 200 verified. | Closed |
| `2027-01-02` | Phase 2B planning: **GO** (12/12 synced); Phase 2B implementation: **HOLD**; Production: **NO-GO**. | Explicit owner approval required before Phase 2B coding, `main` merge, or production deployment. | Active |
| `2027-01-02` | **Hard ban on local Ollama models** across all routing/fallback chains. | Reliability, tool-calling fidelity, and operational policy (`PROJECT_SUPERVISOR_POLICY.md`). | Permanent |
| `2027-01-02` | **Ready ISP Development-First Directive.** | No production deployment or ISP onboarding until development completes AND owner approves explicitly. | Permanent |
| `2027-01-02` | Separate Desktop-only tools from Ubuntu server model registry. | Prevents futile probing of `Local Mistral` and `FreeLLMAPI / Claude Opus 5.2 IDE` on `billing-t-d`. | Permanent |
| `2027-01-02` | Mark unreturned model context windows as `UNVERIFIED` in `model-registry.json`. | Zero fabrication policy; never invent context limits or benchmark numbers. | Permanent |
