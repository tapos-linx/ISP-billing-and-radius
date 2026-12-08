New-Item -ItemType Directory -Path "Z:\dev\repos\ISP-billing-and-radius\audit" -Force | Out-Null
Get-Clipboard | Set-Content "Z:\dev\repos\ISP-billing-and-radius\audit\MASTER_PROMPT.md" -Encoding UTF8
Z:\dev\repos\Start-ECC-AutoFailover.ps1
