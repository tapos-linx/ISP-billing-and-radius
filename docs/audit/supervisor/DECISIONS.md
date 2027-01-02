# Architectural & Governance Decisions

| Date (Asia/Dhaka) | Decision | Rationale | Status |
|---|---|---|---|
| `2026-12-23` | Maintain `CONDITIONAL GO` / no live ISP hardware after P0-01..P0-14 (`2376bd22`). | External/lab gates remain open. | Active |
| `2027-01-02` | Phase 2A accepted `PASS_WITH_NON_BLOCKING_NOTES` (`e4def9b7`), N-04 CLOSED. | Final archive `bd5adc0b...`. | Active |
| `2027-01-02` | Close GOV-01, GOV-02, GOV-03 (`d590a3d7`). | Reconciled published SHA & `8495df64` provenance. | Closed |
| `2027-01-02` | Confirm `N01_DISCLOSURE_RISK=NO` on current role surface. | Only `SuperAdmin`/`TenantAdmin`/`NOC` can access dashboard/widgets. | Active |
| `2027-01-02` | Complete `WP-2B-01a` (`52b82845`), `HF1` (`affdfa8c`), `WP-2B-01b` (`201694cd`). | All 3 passed Pint, PHPStan L8, Citus 12.1 RLS PHPUnit (`isp_test`), and Codex CLI audit (`PASS_WITH_NON_BLOCKING_NOTES`). | Active |
| `2027-01-02` | Keep `WP-2B-02` & `WP-ASSET-01` read-only (`HOLD` for implementation). | Require owner VAT/rounding answers and build-image approval. | Active |
| `2027-01-02` | **Hard ban on local Ollama models** & **Development-First Directive**. | Permanent operational/security policy. | Permanent |
