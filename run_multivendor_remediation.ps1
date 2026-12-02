<#
.SYNOPSIS
    Interactive PowerShell runner to execute the 7 Multi-Vendor Audit Remediation Prompts via Gemini CLI.
.USAGE
    .\run_multivendor_remediation.ps1 -Step 1
    .\run_multivendor_remediation.ps1 -Step 0  # Run all steps sequentially with confirmation pauses
#>

param(
    [Parameter(Mandatory=$false)]
    [ValidateRange(0,7)]
    [int]$Step = 0
)

$ErrorActionPreference = "Stop"

# Verify Gemini CLI is installed
if (-not (Get-Command "gemini" -ErrorAction SilentlyContinue)) {
    Write-Error "Gemini CLI ('gemini') is not installed or not in PATH."
    exit 1
}

$Prompts = @{
    1 = @"
Read AGENTS.md, GEMINI.md, and our 01_PRD.md through 06_Plan.md files first to strictly follow our project conventions and zero-touch live hardware rules. Based on the Multi-Vendor Production Audit, refactor our router/NAS communication layer in laravel_bss_oss to eliminate MikroTik RouterOS v7 lock-in: 1) Create App\Contracts\Network\RouterDriverInterface with pushProfile, disconnectSession, updateBandwidth, and testConnection. 2) Implement MikrotikRouterOsDriver, CiscoIosDriver, HuaweiNeDriver, JuniperJunosDriver, LinuxAccelPppDriver, and OltTr069Driver under App\Services\Network\Drivers\. 3) Build RouterDriverFactory to resolve drivers dynamically by vendor_type without if/else vendor checks in business logic. 4) Add PHPUnit unit/feature tests for all 6 drivers and verify with PHPStan and Pint.
"@
    2 = @"
Following our Citus-compatible PostgreSQL 16 schema rules and FreeRADIUS 3.2 setup: 1) Create a Laravel migration adding vendor_type (default mikrotik), driver_config (JSONB), and firmware_family to the nas/routers table. 2) Update the Nas model and FilamentPHP v3 NAS Resource to configure vendor_type and vendor parameters. 3) Update FreeRADIUS 3.2 dictionaries (dictionary.mikrotik, dictionary.cisco, dictionary.huawei, dictionary.juniper, dictionary.accel) and Laravel radgroupreply/radreply VSA sync services. 4) Verify migrations and PHPUnit tests pass cleanly.
"@
    3 = @"
Implement resilient session termination and per-vendor timeout/retry policies per Section 2.2 of the audit: 1) Add configurable per-vendor TimeoutAndRetryPolicy loaded from nas.driver_config. 2) Implement automatic SSH/CLI/API fallback when RFC 5176 CoA/PoD fails or times out, logging fallback events to billing_audit_logs. 3) Add a Redis 7 circuit-breaker per NAS IP to protect Horizon/RabbitMQ workers during mass cutoffs. 4) Add unit tests simulating RFC 5176 timeout followed by successful SSH/API fallback.
"@
    4 = @"
Eliminate manual copy-paste router provisioning per Section 2.3 of the audit: 1) Create provisioning/golden-configs/ with parameterized templates for MikroTik RouterOS v7, Cisco IOS-XE, Huawei NE-Series, Juniper Junos, and Linux Accel-PPP. 2) Build provisioning/ansible/ playbooks (push_golden_config.yml, rollback_config.yml, drift_check.yml) with Netmiko fallback. 3) Create php artisan network:config-drift-check and a FilamentPHP v3 action gated behind DRY_RUN=true default safety flag.
"@
    5 = @"
Address Section 2.4 of the audit: 1) Create docs/VENDOR_SUPPORT_MATRIX.md detailing feature support across MikroTik, Cisco, Huawei, Juniper, Accel-PPP, and ZTE/VSOL OLT. 2) Create an EVE-NG/GNS3 containerlab topology under lab/multi-vendor-interop/ and scripts/verify_multivendor_interop.py to test RADIUS Auth/Acct/CoA and output verifiable JSON + Markdown reports. 3) Update our 12-stage tracker docs to distinguish Simulated Lab Verified vs Hardware/EVE-NG Interop Verified.
"@
    6 = @"
Fix multi-tenancy and reseller isolation gaps per Section 3 of the audit and ensure /tenants endpoints have zero 500 errors: 1) Enforce strict tenant_id / reseller_id global scoping across Eloquent models, Citus distributed tables, and Filament/API controllers. 2) Implement granular RBAC policies (SuperAdmin, TenantAdmin, ResellerAgent, NocEngineer, BillingAuditor). 3) Write PHPUnit cross-tenant isolation tests verifying 403/404 protection and 200 OK on /tenants routes.
"@
    7 = @"
Complete remaining Section 3 production-readiness gaps: 1) Harden bKash, Nagad, and SSLCommerz webhook controllers with HMAC verification, IP allowlisting, Redis idempotency keys, encrypted secrets, and tests/Feature/Security/WebhookSecurityTest.php. 2) Create docs/GEO_REDUNDANCY_DR_RUNBOOK.md and Citus + FreeRADIUS standby replication configs. 3) Update .github/workflows/ to export timestamped, verifiable test artifacts into docs/audit-artifacts/.
"@
}

function Invoke-RemediationStep([int]$StepNumber) {
    Write-Host "`n========================================================" -ForegroundColor Cyan
    Write-Host " Executing Multi-Vendor Audit Remediation - Step $StepNumber" -ForegroundColor Cyan
    Write-Host "========================================================`n" -ForegroundColor Cyan

    $PromptText = $Prompts[$StepNumber]
    
    # Launch Gemini CLI in non-interactive/auto-edit or interactive mode with the prompt
    gemini -p $PromptText

    Write-Host "`n[Step $StepNumber Complete] Review git diff and run tests before committing:" -ForegroundColor Green
    Write-Host "  git status && php artisan test" -ForegroundColor Yellow
}

if ($Step -eq 0) {
    for ($i = 1; $i -le 7; $i++) {
        Invoke-RemediationStep -StepNumber $i
        if ($i -lt 7) {
            $confirm = Read-Host "`nPress ENTER to continue to Step $($i + 1), or type 'q' to quit"
            if ($confirm -eq 'q') { break }
        }
    }
} else {
    Invoke-RemediationStep -StepNumber $Step
}