<#
.SYNOPSIS
    Syncs Git workspaces (Windows -> GitHub -> Ubuntu) and establishes dual-stack SSH tunnel for Filament GUI.

.DESCRIPTION
    This script performs a three-way Git synchronization and establishes an SSH tunnel
    for accessing the Filament admin panel at http://127.0.0.1:8000/admin from the
    Windows workstation. It is designed to run idempotently via Windows Task Scheduler.

.NOTES
    Requires: Windows PowerShell 5.1+, Docker Desktop, OpenSSH client
    Repository: tapos-linx/ISP-billing-and-radius
    Ubuntu Server: billing-t-d (45.118.70.238:8292)
#>

[CmdletBinding()]
param()

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

$RepoRoot = "C:\Users\DESKTOP-SHIPU-W2\projects\ISP-billing-and-radius"
$UbuntuHost = "45.118.70.238"
$UbuntuPort = 8292
$UbuntuUser = "root"
$UbuntuPath = "/opt/isp-billing"
$TunnelLocalPort = 8000
$SshKeyPath = "$env:USERPROFILE\.ssh\id_ed25519"  # Adjust if using different key

function Write-Log {
    param([string]$Message, [string]$Level = "INFO")
    $timestamp = Get-Date -Format "yyyy-MM-dd HH:mm:ss"
    $prefix = switch ($Level) {
        "ERROR" { "[ERROR] " }
        "WARN"  { "[WARN]  " }
        default { "[INFO]  " }
    }
    Write-Host "$timestamp $prefix$Message"
}

function Test-PortListening {
    param([int]$Port)
    $connections = Get-NetTCPConnection -LocalPort $Port -ErrorAction SilentlyContinue
    return $connections -ne $null -and $connections.Count -gt 0
}

function Start-SshTunnel {
    param([int]$LocalPort)

    if (Test-PortListening -Port $LocalPort) {
        Write-Log "Port $LocalPort is already listening, skipping tunnel creation" "WARN"
        return $true
    }

    Write-Log "Starting dual-stack SSH tunnel on port $LocalPort..."

    $sshArgs = @(
        "-p", $UbuntuPort
        "-o", "ExitOnForwardFailure=yes"
        "-o", "ServerAliveInterval=30"
        "-o", "ServerAliveCountMax=3"
        "-o", "StrictHostKeyChecking=no"
        "-o", "UserKnownHostsFile=/dev/null"
        "-L", "127.0.0.1:$LocalPort:127.0.0.1:$LocalPort"
        "-L", "[::1]:$LocalPort:127.0.0.1:$LocalPort"
        "$UbuntuUser@$UbuntuHost"
        "-N"
    )

    try {
        # Start SSH tunnel in background (detached)
        $process = Start-Process -FilePath "ssh.exe" -ArgumentList $sshArgs -WindowStyle Hidden -PassThru
        Start-Sleep -Seconds 3

        if (Test-PortListening -Port $LocalPort) {
            Write-Log "SSH tunnel established successfully on port $LocalPort (PID: $($process.Id))"
            return $true
        } else {
            Write-Log "SSH tunnel process started but port $LocalPort not listening" "ERROR"
            return $false
        }
    } catch {
        Write-Log "Failed to start SSH tunnel: $($_.Exception.Message)" "ERROR"
        return $false
    }
}

function Sync-WindowsWorkspace {
    Write-Log "=== Syncing Windows workspace ==="
    Set-Location $RepoRoot

    # Remove stale git lock
    if (Test-Path ".git\index.lock") {
        Remove-Item -Force ".git\index.lock" -ErrorAction SilentlyContinue
        Write-Log "Removed stale .git/index.lock"
    }

    # Ensure on main branch
    $currentBranch = git branch --show-current
    if ($currentBranch -ne "main") {
        Write-Log "Current branch is '$currentBranch', switching to main..."
        git checkout main
    }

    # Fetch and fast-forward
    git fetch origin --prune
    try {
        git pull --ff-only origin main
        Write-Log "Windows workspace fast-forwarded to origin/main"
    } catch {
        Write-Log "Fast-forward failed, may have local commits" "WARN"
    }

    # Sync sync/aistudio-export branch
    git branch -f sync/aistudio-export main
    Write-Log "sync/aistudio-export fast-forwarded to main"
}

function Sync-GitHub {
    Write-Log "=== Pushing to GitHub ==="
    Set-Location $RepoRoot

    try {
        git push origin main sync/aistudio-export
        Write-Log "Pushed main and sync/aistudio-export to GitHub"
        return $true
    } catch {
        Write-Log "GitHub push failed: $($_.Exception.Message)" "ERROR"
        return $false
    }
}

function Sync-Ubuntu {
    Write-Log "=== Syncing Ubuntu server ==="

    $sshCmd = "cd $UbuntuPath && git fetch origin --prune && git checkout main && git pull --ff-only origin main && docker exec -w /var/www/html laravel_bss_oss php artisan optimize:clear"

    try {
        $result = ssh -p $UbuntuPort -o ConnectTimeout=10 -o BatchMode=yes -o StrictHostKeyChecking=no "$UbuntuUser@$UbuntuHost" $sshCmd
        Write-Log "Ubuntu sync completed successfully"
        Write-Log $result
        return $true
    } catch {
        Write-Log "Ubuntu sync failed: $($_.Exception.Message)" "ERROR"
        return $false
    }
}

function Verify-HealthChecks {
    Write-Log "=== Running health checks ==="
    Set-Location $RepoRoot

    # Verify FreeRADIUS loopback auth
    try {
        $radtest = ssh -p $UbuntuPort -o ConnectTimeout=10 -o BatchMode=yes -o StrictHostKeyChecking=no "$UbuntuUser@$UbuntuHost" "docker exec freeradius_aaa radtest pilot_pppoe_01 pilot_pass_123 127.0.0.1 0 secure_radius_secret_key_2026"
        if ($radtest -match "Access-Accept") {
            Write-Log "FreeRADIUS loopback authentication: PASS"
        } else {
            Write-Log "FreeRADIUS loopback authentication: FAIL" "ERROR"
        }
    } catch {
        Write-Log "FreeRADIUS health check failed: $($_.Exception.Message)" "ERROR"
    }

    # Verify Laravel admin endpoint
    try {
        $curlResult = ssh -p $UbuntuPort -o ConnectTimeout=10 -o BatchMode=yes -o StrictHostKeyChecking=no "$UbuntuUser@$UbuntuHost" "curl -sS -I http://127.0.0.1:8000/admin"
        if ($curlResult -match "302") {
            Write-Log "Laravel admin endpoint (Ubuntu): 302 Found - PASS"
        } else {
            Write-Log "Laravel admin endpoint (Ubuntu): Unexpected response" "WARN"
        }
    } catch {
        Write-Log "Laravel admin health check failed: $($_.Exception.Message)" "ERROR"
    }

    # Verify HEAD commit hash matches
    try {
        $winHash = (git rev-parse --short HEAD).Trim()
        $githubHash = (git ls-remote origin main | Select-String "refs/heads/main").ToString().Split()[0].Substring(0,7)
        $ubuntuHash = ssh -p $UbuntuPort -o ConnectTimeout=10 -o BatchMode=yes -o StrictHostKeyChecking=no "$UbuntuUser@$UbuntuHost" "cd $UbuntuPath && git rev-parse --short HEAD"

        Write-Log "Windows HEAD:   $winHash"
        Write-Log "GitHub HEAD:    $githubHash"
        Write-Log "Ubuntu HEAD:    $ubuntuHash.Trim()"

        if ($winHash -eq $githubHash -and $winHash -eq $ubuntuHash.Trim()) {
            Write-Log "All three workspaces SYNCHRONIZED at commit $winHash"
        } else {
            Write-Log "HEAD commit mismatch detected!" "ERROR"
        }
    } catch {
        Write-Log "HEAD verification failed: $($_.Exception.Message)" "ERROR"
    }
}

# Main execution
Write-Log "=== ISP Billing Sync & Tunnel Task Started ==="
Write-Log "Repository: $RepoRoot"
Write-Log "Ubuntu: ${UbuntuUser}@${UbuntuHost}:${UbuntuPort} (${UbuntuPath})"

try {
    Sync-WindowsWorkspace
    $githubOk = Sync-GitHub
    $ubuntuOk = Sync-Ubuntu
    Verify-HealthChecks
    $tunnelOk = Start-SshTunnel -LocalPort $TunnelLocalPort

    # Verify tunnel from Windows side
    if ($tunnelOk) {
        Start-Sleep -Seconds 2
        try {
            $response = Invoke-WebRequest -Uri "http://127.0.0.1:$TunnelLocalPort/admin/login" -UseBasicParsing -TimeoutSec 10
            if ($response.StatusCode -eq 200) {
                Write-Log "Filament GUI tunnel VERIFIED: http://127.0.0.1:$TunnelLocalPort/admin (HTTP 200)"
            } else {
                Write-Log "Filament GUI returned HTTP $($response.StatusCode)" "WARN"
            }
        } catch {
            Write-Log "Filament GUI tunnel verification failed: $($_.Exception.Message)" "ERROR"
        }
    }

    Write-Log "=== ISP Billing Sync & Tunnel Task Completed ==="
    exit 0
} catch {
    Write-Log "FATAL ERROR: $($_.Exception.Message)" "ERROR"
    exit 1
}