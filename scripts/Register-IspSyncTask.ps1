<#
.SYNOPSIS
    Registers the ISP Billing Sync & Tunnel task in Windows Task Scheduler.

.DESCRIPTION
    Creates a scheduled task named "ISP-Billing-Sync-And-Tunnel" that runs the
    Sync-And-Tunnel-Isp.ps1 script at user logon and optionally on a recurring
    schedule (default: every 30 minutes).

.NOTES
    Requires: Administrator privileges for registration
    Run from: C:\Users\DESKTOP-SHIPU-W2\projects\ISP-billing-and-radius\scripts\
#>

[CmdletBinding()]
param(
    [Parameter()]
    [string]$TaskName = "ISP-Billing-Sync-And-Tunnel",

    [Parameter()]
    [string]$Description = "Syncs ISP Billing Git workspaces (Windows -> GitHub -> Ubuntu) and establishes SSH tunnel for Filament GUI at http://127.0.0.1:8000/admin",

    [Parameter()]
    [string]$ScriptPath = "C:\Users\DESKTOP-SHIPU-W2\projects\ISP-billing-and-radius\scripts\Sync-And-Tunnel-Isp.ps1",

    [Parameter()]
    [string]$RunAtLogon = "true",  # "true" or "false"

    [Parameter()]
    [string]$RecurrenceMinutes = "30",  # Set to "0" to disable recurring

    [Parameter()]
    [switch]$Force  # Overwrite existing task
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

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

# Check if running as admin (required for Register-ScheduledTask)
$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) {
    Write-Log "This script requires Administrator privileges. Please run PowerShell as Administrator." "ERROR"
    exit 1
}

# Verify script exists
if (-not (Test-Path $ScriptPath)) {
    Write-Log "Script not found: $ScriptPath" "ERROR"
    exit 1
}

# Check if task already exists
$existingTask = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
if ($existingTask) {
    if ($Force) {
        Write-Log "Task '$TaskName' exists, removing..."
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
    } else {
        Write-Log "Task '$TaskName' already exists. Use -Force to overwrite." "WARN"
        exit 0
    }
}

# Build the action
$action = New-ScheduledTaskAction `
    -Execute "powershell.exe" `
    -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$ScriptPath`""

# Build triggers
$triggers = @()

# Trigger 1: At user logon
if ($RunAtLogon -eq "true") {
    $triggers += New-ScheduledTaskTrigger -AtLogOn -RandomDelay 00:02:00
    Write-Log "Added logon trigger with 2-minute random delay"
}

# Trigger 2: Recurring interval
if ($RecurrenceMinutes -gt 0) {
    $triggers += New-ScheduledTaskTrigger `
        -Once -At (Get-Date).AddMinutes(5) `
        -RepetitionInterval (New-TimeSpan -Minutes $RecurrenceMinutes) `
        -RepetitionDuration (New-TimeSpan -Days 3650)  # ~10 years instead of MaxValue
    Write-Log "Added recurring trigger every $RecurrenceMinutes minutes"
}

# Settings
$settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -RunOnlyIfNetworkAvailable `
    -ExecutionTimeLimit (New-TimeSpan -Hours 2) `
    -RestartCount 3 `
    -RestartInterval (New-TimeSpan -Minutes 5)

# Register the task
try {
    Register-ScheduledTask `
        -TaskName $TaskName `
        -Description $Description `
        -Action $action `
        -Trigger $triggers `
        -Settings $settings `
        -User "SYSTEM" `
        -RunLevel Highest `
        -Force

    Write-Log "Successfully registered scheduled task: $TaskName"
    Write-Log "Task will run at user logon and every $RecurrenceMinutes minutes"
    Write-Log "Script: $ScriptPath"

    # Verify registration
    $task = Get-ScheduledTask -TaskName $TaskName
    Write-Log "Task State: $($task.State)"
    Write-Log "Next Run Time: $($task.NextRunTime)"
} catch {
    Write-Log "Failed to register task: $($_.Exception.Message)" "ERROR"
    exit 1
}