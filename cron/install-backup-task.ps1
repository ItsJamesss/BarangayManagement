# DocuNest - install the nightly backup task (no administrator rights needed)
#   Right-click > Run with PowerShell, or: powershell -ExecutionPolicy Bypass -File cron\install-backup-task.ps1
# Runs cron\backup.php every day at 21:00 as the signed-in Windows user, with no console window.
# If the computer was off at 21:00, Windows runs it as soon as it is back on (StartWhenAvailable).
$php    = 'C:\xampp\php\php-win.exe'
$script = Join-Path $PSScriptRoot 'backup.php'
$root   = Split-Path $PSScriptRoot -Parent

$action   = New-ScheduledTaskAction -Execute $php -Argument "`"$script`"" -WorkingDirectory $root
$trigger  = New-ScheduledTaskTrigger -Daily -At '21:00'
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries `
            -ExecutionTimeLimit (New-TimeSpan -Minutes 30) -MultipleInstances IgnoreNew

Register-ScheduledTask -TaskName 'DocuNest Nightly Backup' -Action $action -Trigger $trigger -Settings $settings `
  -Description 'DocuNest: nightly SQL export + encrypted backup, copied to Documents\DocuNest Backups. Log: storage\backups\backup.log' -Force | Out-Null

Get-ScheduledTask -TaskName 'DocuNest Nightly Backup' | Select-Object TaskName, State
Write-Host 'Installed. Next run:' (Get-ScheduledTaskInfo -TaskName 'DocuNest Nightly Backup').NextRunTime
