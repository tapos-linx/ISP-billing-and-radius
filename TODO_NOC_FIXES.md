# NOC Command Center Fixes (Defect C & D)

## Defect C: NOC Command Center Filament Page

### Issues Identified:
1. **Missing `noc-command-center.js`** - Referenced in Blade view but doesn't exist
2. **GIS Map OLTs/ONUs placement** - OLTs and ONUs don't have direct lat/long, need association via zone/branch
3. **Diagram Menu #10** - Uses Cytoscape.js loaded from CDN dynamically
4. **NOC Telemetry Strip Widget** - Implemented, needs verification
4. **AI Copilot Drawer Widget** - Implemented, needs verification

### Fixes Needed:
- [ ] Create `resources/js/noc-command-center.js` with Alpine.js components for NOC page
- [ ] Update GIS map tab to place OLTs at their zone/branch/subzone coordinates
- [ ] Update GIS map tab to place ONUs at their distribution box/branch coordinates
- [ ] Add noc-command-center.js to Vite build pipeline
- [ ] Verify NOC Telemetry Strip Widget works correctly
- [ ] Verify AI Copilot Drawer Widget works correctly
- [ ] Run security review on NOC page components

## Defect D: GUI_MENU_FUNCTIONAL_AUDIT.csv Reconciliation

### Issues Identified:
1. Two versions of the CSV exist:
   - `/audit/GUI_MENU_FUNCTIONAL_AUDIT.csv` - 6 rows (minimal)
   - `/docs/audit/GUI_MENU_FUNCTIONAL_AUDIT.csv` - 19 rows (detailed)
2. Need to reconcile against actual:
   - Filament Resources routes
   - Filament Pages routes
   - API routes
   - Auth tests
   - Database models and policies

### Fixes Needed:
- [ ] Audit all Filament Resources against CSV
- [ ] Audit all Filament Pages against CSV
- [ ] Audit API routes against CSV
- [ ] Verify auth tests exist for each menu item
- [ ] Verify database models and policies match
- [ ] Update `/audit/GUI_MENU_FUNCTIONAL_AUDIT.csv` with complete reconciliation
- [ ] Ensure both CSV files are consistent

## Verification Gates:
- [ ] PHP syntax check (lint)
- [ ] PHPStan static analysis (if not running full suite)
- [ ] Security review of NOC page components
- [ ] Verify Filament page loads without errors