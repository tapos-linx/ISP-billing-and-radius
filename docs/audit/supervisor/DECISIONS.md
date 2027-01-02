# Architectural & Governance Decisions

| Date (Asia/Dhaka) | Decision | Rationale | Status |
|---|---|---|---|
| `2026-12-23` | Maintain `CONDITIONAL GO` / no live ISP hardware access after P0-01..P0-14 closure (`2376bd22`). | External/lab gates (OLT/ONU, BEFTN, mobile E2E, benchmarks) remain open. | Active |
| `2027-01-02` | Accept Phase 2A Codex V3 verdict `PASS_WITH_NON_BLOCKING_NOTES` (`e4def9b7`). | B-01..B-05 & N-02 closed; 13/13 allowlist; 5/5 gates PASS; archive SHA-256 `9429c498...`. | Active |
| `2027-01-02` | **Hard ban on local Ollama models** across all routing/fallback chains. | Reliability, tool-calling fidelity, and operational policy (`PROJECT_SUPERVISOR_POLICY.md`). | Permanent |
| `2027-01-02` | **Ready ISP Development-First Directive.** | No production deployment or ISP onboarding until development completes AND owner approves explicitly. | Permanent |
| `2027-01-02` | Separate Desktop-only tools from Ubuntu server model registry. | Prevents futile probing of `Local Mistral` and `FreeLLMAPI / Claude Opus 5.2 IDE` on `billing-t-d`. | Permanent |
| `2027-01-02` | Isolate persistent governance docs in `/home/codexdev/worktrees/gov-docs` (`docs/persistent-governance`). | Preserves primary Phase 2A worktree `/home/codexdev/worktrees/crimson-obsidian-gui` untouched at `e4def9b7`. | Active |
| `2027-01-02` | Mark unreturned model context windows as `UNVERIFIED` in `model-registry.json`. | Zero fabrication policy; never invent context limits or benchmark numbers. | Permanent |
