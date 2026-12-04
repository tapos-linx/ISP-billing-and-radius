<#
.SYNOPSIS
    4096-token-safe PowerShell runner for executing the 7 Multi-Vendor Audit Remediation
    steps via Qwen Code CLI + Local CPU Ollama (qwen-cpu:3b) with WSL2 verification.
.USAGE
    .\run_multivendor_qwen_ollama.ps1 -Step 1A
    .\run_multivendor_qwen_ollama.ps1 -Step 1B
    .\run_multivendor_qwen_ollama.ps1 -VerifyOnly
#>

param(
    [Parameter(Mandatory = $false)]
    [ValidateSet("1A", "1B", "1C", "1D", "2A", "2B", "3A", "3B", "4A", "4B", "5A", "5B", "6A", "6B", "7A", "7B", "7C", "ALL")]
    [string]$Step = "1A",

    [switch]$VerifyOnly,
    [switch]$SkipVerify
)

$ErrorActionPreference = "Stop"
$ProjectWinPath = "C:\Users\DESKTOP-SHIPU-W2\projects\ISP-billing-and-radius"
$ProjectWslPath = "/mnt/c/Users/DESKTOP-SHIPU-W2/projects/ISP-billing-and-radius"

# 1. Enforce Project Directory & Feature Branch
Set-Location $ProjectWinPath
$currentBranch = (git rev-parse --abbrev-ref HEAD).Trim()
if ($currentBranch -ne "feat/multi-vendor-readiness") {
    Write-Host "[Branch Switch] Switching to feat/multi-vendor-readiness..." -ForegroundColor Yellow
    git checkout feat/multi-vendor-readiness
}

# 2. Zero-Touch Live MikroTik Hardware Guardrail Check
if (Test-Path ".env") {
    $envContent = Get-Content ".env" -Raw
    if ($envContent -match "DRY_RUN=false") {
        Write-Error "ABORTED: DRY_RUN=false detected in .env. Set DRY_RUN=true before running automated agents."
        exit 1
    }
}

# 3. Configure Qwen Code CLI for Local CPU Ollama (127.0.0.1:11434)
$env:OPENAI_BASE_URL = "http://127.0.0.1:11434/v1"
$env:OPENAI_API_KEY  = "ollama"
$env:OPENAI_MODEL = "deepseek-v4.1-flash:cloud"

# Verify Ollama daemon is reachable
try {
    $null = Invoke-RestMethod -Uri "http://127.0.0.1:11434/api/tags" -Method Get -TimeoutSec 5
} catch {
    Write-Error "Ollama is not reachable on http://127.0.0.1:11434. Start Ollama first before running this script."
    exit 1
}

function Invoke-WslVerification {
    Write-Host "`n[WSL2 Quality Gate] Running PHPUnit, PHPStan Level 5, and Pint..." -ForegroundColor Cyan
    wsl -e bash -lc "cd '$ProjectWslPath' && php artisan test && ./vendor/bin/phpstan analyse --level=5 && ./vendor/bin/pint --test"
    if ($LASTEXITCODE -ne 0) {
        Write-Warning "WSL2 quality gate reported issues. Fix before committing."
    } else {
        Write-Host "[PASS] All PHPUnit, PHPStan, and Pint checks passed." -ForegroundColor Green
    }
}

if ($VerifyOnly) {
    Invoke-WslVerification
    exit 0
}

# Micro-prompts kept strictly compact for num_ctx 4096 on qwen-cpu:3b
$Prompts = @{
    "1A" = "In this Laravel 11 root directory, create app/Contracts/Network/RouterDriverInterface.php with strict PHP 8.3 return types for pushProfile, disconnectSession, updateBandwidth, and testConnection, plus app/Services/Network/RouterDriverFactory.php resolving drivers by vendor_type. Keep code concise and PHPStan Level 5 compliant."
    "1B" = "Implement app/Services/Network/Drivers/MikrotikRouterOsDriver.php and app/Services/Network/Drivers/CiscoIosDriver.php implementing App\Contracts\Network\RouterDriverInterface. Enforce DRY_RUN=true safety checks so no live network calls execute during tests."
    "1C" = "Implement app/Services/Network/Drivers/HuaweiNeDriver.php and app/Services/Network/Drivers/JuniperJunosDriver.php implementing App\Contracts\Network\RouterDriverInterface with vendor-specific attribute formatting and DRY_RUN=true safety guardrails."
    "1D" = "Implement app/Services/Network/Drivers/LinuxAccelPppDriver.php and app/Services/Network/Drivers/OltTr069Driver.php implementing App\Contracts\Network\RouterDriverInterface, and add PHPUnit unit tests in tests/Unit/Network/RouterDriverFactoryTest.php covering all 6 drivers."
    "2A" = "Create a Citus-compatible Laravel migration adding vendor_type (string default 'mikrotik'), driver_config (jsonb nullable), and firmware_family (string nullable) to the nas/routers table without unsupported triggers, and update the Nas/Router Eloquent model casts and fillable fields."
    "2B" = "Update FilamentPHP v3 NAS Resource form/table to select vendor_type (mikrotik, cisco, huawei, juniper, accel_ppp, olt_tr069) and update FreeRADIUS radgroupreply/radreply attribute mapping service to emit vendor VSA attributes (Mikrotik-Rate-Limit, Cisco-AVPair, Huawei-Input-Average-Rate, ERX-Ingress-Policy-Name, Accel-Rate-Limit) plus a PHPUnit test."
    "3A" = "Create app/Services/Network/TimeoutAndRetryPolicy.php and update RouterDriverInterface implementations so failed RFC 5176 CoA/PoD disconnects automatically trigger a vendor-specific SSH/CLI fallback method (logged to billing_audit_logs) while respecting DRY_RUN=true."
    "3B" = "Add a Redis 7 circuit-breaker wrapper per NAS IP in app/Services/Network/NasCircuitBreaker.php so unreachable BNG routers fail fast without blocking queue workers, and add PHPUnit tests simulating CoA timeout followed by SSH fallback and circuit-breaker trip."
    "4A" = "Create provisioning/golden-configs/ with parameterized Golden Config templates for MikroTik RouterOS v7, Cisco IOS-XE, Huawei NE-Series, Juniper Junos, and Linux Accel-PPP, plus provisioning/ansible/push_golden_config.yml and rollback_config.yml."
    "4B" = "Create Artisan command app/Console/Commands/NetworkConfigDriftCheck.php (defaulting to --dry-run=true) to compare golden config templates against cached router state and output diffs without touching live hardware."
    "5A" = "Create docs/VENDOR_SUPPORT_MATRIX.md detailing feature compatibility across MikroTik RouterOS v7, Cisco IOS-XE/XR, Huawei NE-Series, Juniper Junos, Linux Accel-PPP, and ZTE/VSOL OLT (CoA/PoD, Interim-Update, Dynamic Bandwidth, IPv6-PD, SSH Fallback, Drift Check)."
    "5B" = "Create lab/multi-vendor-interop/docker-compose.interop.yml and scripts/verify_multivendor_interop.py to test RADIUS Access-Request, Accounting, and CoA/PoD packets against simulated BNG targets and export JSON/Markdown verification reports."
    "6A" = "Audit Eloquent models and add a strict TenantScope global scope / HasTenant trait enforcing tenant_id isolation across subscribers, NAS routers, invoices, and MFS transactions, and fix any 500 errors on /tenants routes."
    "6B" = "Add RBAC policies (SuperAdmin, TenantAdmin, ResellerAgent, NocEngineer, BillingAuditor) and write tests/Feature/Tenancy/TenantIsolationTest.php verifying cross-tenant access returns 403/404 and /tenants returns 200 OK."
    "7A" = "Harden bKash, Nagad, and SSLCommerz webhook controllers with HMAC signature verification, Redis idempotency replay protection, IP allowlisting, and rate limiting, plus tests/Feature/Security/WebhookSecurityTest.php."
    "7B" = "Create docs/GEO_REDUNDANCY_DR_RUNBOOK.md and docker-compose.dr-standby.yml documenting primary-on-prem (billing-t-d) to secondary standby failover for PostgreSQL Citus and FreeRADIUS."
    "7C" = "Update .github/workflows/ci.yml to run PHPUnit, PHPStan Level 5, Pint, and Python readiness checks and export timestamped verification summaries into docs/audit-artifacts/."
}

function Invoke-MicroStep {
    param([string]$Key)
    Write-Host "`n============================================================" -ForegroundColor Yellow
    Write-Host " Executing Micro-Step $Key via Qwen Code ($env:OPENAI_MODEL)" -ForegroundColor Yellow
    Write-Host "============================================================" -ForegroundColor Yellow
    qwen -y -p "Use your file-writing tool to create/update the files on disk. Do not just print code in chat. $($Prompts[$Key])"
    if (-not $SkipVerify) {
        Invoke-WslVerification
    }
    Write-Host "`n[Next Action for Step $Key] Review 'git diff' and commit:" -ForegroundColor Green
    Write-Host "  git add -A && git commit -m `"feat(multivendor): complete audit step $Key`"" -ForegroundColor Gray
}

if ($Step -eq "ALL") {
    $orderedKeys = @("1A","1B","1C","1D","2A","2B","3A","3B","4A","4B","5A","5B","6A","6B","7A","7B","7C")
    foreach ($k in $orderedKeys) {
        Invoke-MicroStep -Key $k
    }
} else {
    Invoke-MicroStep -Key $Step
}
