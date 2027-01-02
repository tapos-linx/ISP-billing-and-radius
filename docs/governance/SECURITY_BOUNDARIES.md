# Security Boundaries & Data Classification

## 1. Hard Forbidden Actions (Zero Exceptions)
- **No `main` edits, merges, or direct pushes.**
- **No `git push --force` or history rewrites** on shared branches.
- **No `/opt/isp-billing` edits or inspections of `/opt/isp-billing/infra/secrets/*`.**
- **No production DB access, migrations on live DBs, or destructive DB commands** (`migrate:fresh`, `db:wipe`, `DROP DATABASE`, `TRUNCATE`).
- **No live ISP / Ready ISP hardware access** (OLT, ONU, MikroTik, live RADIUS/CoA/PoD).
- **No live payment gateway transactions** (bKash, Nagad, SSLCommerz, BEFTN).
- **No secrets, API keys, tokens, passwords, or `.env` contents** stored in git, docs, logs, or `/home/codexdev/.config/ready-isp/model-registry.json`.
- **No local Ollama models** anywhere in tooling, routing, or fallback chains.
- **No weakening security controls** (`TenantScope`, `FORCE RLS`, Laravel Policies, `RbacService`, `phpstan.neon`, or existing test assertions).

## 2. Data Classification Tiers

| Classification | Examples | Allowed Destinations |
|---|---|---|
| `RESTRICTED_SECRET` | API keys, DB passwords, `.env`, HMAC/MFS secrets, private keys | **NEVER** sent to any model, doc, log, or registry |
| `PROD_PII_LIVE` | Live subscriber PII, real invoices, live radacct sessions | **NEVER** sent to external cloud models or committed to git |
| `INTERNAL_SANITIZED_REPO` | Source code, synthetic test fixtures, sanitized audit reports, governance docs | Approved server agents (`codex`, `freebuff`, Antigravity SSH) & desktop IDE (manual) |
| `PUBLIC_AND_SANITIZED_CODE` | Non-secret code snippets, lint/PHPStan outputs, public framework docs | Approved `opencode` / cloud routing groups (A–F) |
| `NONE` | Excluded targets | `ollama_local` (banned) |

## 3. Repository & Host File Hygiene
- Secret registry files outside git (e.g., `/home/codexdev/.config/ready-isp/model-registry.json`) must be owned by `codexdev:codexdev` with mode `0600` (directory `0700`).
- Run a secret scan across every new/modified governance file before publication review (must return `0` hits).
- Any unverified security control or runtime check must be labeled `[NOT VERIFIED]` or `[BLOCKED]`.
