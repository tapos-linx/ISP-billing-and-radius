# Next Action

1. **Owner review of governance staging (`docs/persistent-governance`):**
   - Review the 17 staged files in `/home/codexdev/worktrees/gov-docs` and `/home/codexdev/.config/ready-isp/model-registry.json` (`0600`, zero secrets).
   - Authorize commit/push of `docs/persistent-governance` only after review.
2. **Execute separate visual gate (`N-04`):**
   - Run authenticated Playwright captures of `ExecutiveDashboard` using `mcr.microsoft.com/playwright:v1.52.0-noble` against a disposable test stack and store evidence under `/home/codexdev/audit-runs/crimson-obsidian-phase2a/n04-visual/`.
   - Do not fabricate visual pass claims prior to real screenshot inspection.
3. **Approve and scope `WP-2B-01` (Phase 2B):**
   - Obtain explicit owner approval before opening any Phase 2B editing worktree.
   - Include the verified Phase 2B pre-flight catches from `BLOCKERS.md` (8 unscoped `Tenant::pluck`, `JournalEntryResource::$model = null`, BCMath exact-money cleanup, and `ProrataCalculator::generateCreditNote` hardcoded `$tenantId = 1` + missing tenant filter).
