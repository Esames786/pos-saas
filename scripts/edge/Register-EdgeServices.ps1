# P4 WINDOWS APPLIANCE - register / start / stop / unregister / inspect the Branch Server services.
#
# ONE source of truth: the plan JSON produced by `php <InstallRoot>\artisan edge:local:service-plan --json`
# (EdgeSupervisionPlan). This script never invents a task, a principal or an argument: it renders exactly what the
# plan says - N loopback web backends (edge:local:serve --worker=N), the print worker, the sync sender (periodic),
# the authority/heartbeat worker, the hourly backup, and the ONE non-artisan process, the TLS gateway (nginx).
#
# Policy (locked): Windows Scheduled Tasks, boot start, StartWhenAvailable, restart 999x every minute, a restricted
# service account (default NT AUTHORITY\LOCAL SERVICE), NON-elevated (RunLevel Limited), NEVER SYSTEM, no secret on
# any command line. Stop is COOPERATIVE first (worker --stop flags, nginx -s quit), then the task is stopped.
#
# Usage (elevated for the service account; -CurrentUser registers under the interactive user for a lab box):
#   .\Register-EdgeServices.ps1 -Action Register  -PlanFile "C:\ProgramData\BingooEdge\gateway\service-plan.json"
#   .\Register-EdgeServices.ps1 -Action Stop      -PlanFile ...   # cooperative stop + disable
#   .\Register-EdgeServices.ps1 -Action Start     -PlanFile ...
#   .\Register-EdgeServices.ps1 -Action Status    -PlanFile ...
#   .\Register-EdgeServices.ps1 -Action Unregister -PlanFile ...  # removes the tasks only; DB/outbox/backups untouched
#
# EDGE 0.9 (auto-update): -Exclude <task names> leaves those tasks alone (the updater never stops itself); -KeepEnabled makes
# Stop/Start only stop/run the tasks (no Disable/Enable - that needs write rights the service account does not hold). Register
# grants the SERVICE ACCOUNT read+run rights on each Bingoo task's security descriptor (never another principal, never SYSTEM),
# so the BingooEdgeUpdater task - running as that same account - can stop / start the others around a runtime switch.
#
# EDGE 0.9.1 (self-heal, privilege split): the 2-minute self-heal BingooEdgeSelfHeal (`edge:local:self-heal --if-needed`) is an
# ordinary task of the plan (service account, non-elevated). The ONE SYSTEM task is the self-heal HELPER, BingooEdgeSelfHealHelper:
# System32 Windows PowerShell running ONE pure-ASCII script, <InstallRoot>\selfheal\Invoke-EdgeSelfHealHelper.ps1, which Register
# (elevated only, -InstallRoot required) copies from this package next to a helper.json it writes itself from appliance.json (the
# data root) and the plan's task names - never a path from the service-account-writable plan file - and locks down (SYSTEM +
# Administrators full, everyone else read, inheritance removed). The helper performs only allowlisted MySQL / data-folder / writer-
# task actions the self-heal asks for through <data root>\state\helper. Register also gives the service account its self-heal
# folders (state, heal, journal, snapshots; the state folder and its helper request folder cannot be renamed by it) and - elevated -
# applies the power-cut hardening: BingooEdgeMySQL restarts itself after a crash (sc.exe failure), Windows Fast Startup is off, and
# the MySQL program / data folders become SYSTEM + Administrators only (users read the program folder; nobody else the data).
# Start / Stop never touch the helper (the auto-updater cannot, and must not). A task the plan names but this box has not
# registered (an update that needs the attended setup) is skipped by Start with ATTENDED_INSTALL_NEEDED, never an error.
# -Exclude also accepts one comma-separated string (powershell -File passes "a,b" as a single value).
param(
    [Parameter(Mandatory = $true)][ValidateSet('Register', 'Start', 'Stop', 'Unregister', 'Status')][string]$Action,
    [Parameter(Mandatory = $true)][string]$PlanFile,
    [string]$ServiceAccount = 'NT AUTHORITY\LOCAL SERVICE',
    [switch]$CurrentUser,
    [switch]$NoGateway,
    [int]$StopWaitSeconds = 150,
    [string[]]$Exclude = @(),
    [switch]$KeepEnabled,
    [switch]$NoTaskControlGrant,
    [switch]$NoHardening,
    [string]$InstallRoot = ''
)
$ErrorActionPreference = 'Stop'
$Exclude = @($Exclude | ForEach-Object { ([string]$_) -split ',' } | ForEach-Object { $_.Trim() } | Where-Object { $_ -ne '' })

if (-not (Test-Path $PlanFile)) { throw "Service plan not found: $PlanFile (run edge:local:service-plan --json first)" }
$plan = Get-Content -Path $PlanFile -Raw | ConvertFrom-Json
if ($ServiceAccount -match '(?i)^(NT AUTHORITY\\SYSTEM|SYSTEM|LocalSystem)$') {
    throw 'Refusing to register Edge services as SYSTEM - use a restricted service account.'
}
$php = [string]$plan.php
$launcher = Join-Path ([string]$plan.app_root) 'artisan'

function New-EdgePrincipal {
    if ($CurrentUser) {
        $me = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
        return New-ScheduledTaskPrincipal -UserId $me -LogonType Interactive -RunLevel Limited
    }
    return New-ScheduledTaskPrincipal -UserId $ServiceAccount -LogonType ServiceAccount -RunLevel Limited
}

function New-EdgeSettings($task) {
    # a periodic job with its own limit (the self-heal: 180 min) must not block its next runs forever (IgnoreNew)
    $limit = New-TimeSpan -Days 3650
    if ($task -and $task.PSObject.Properties['execution_limit_minutes'] -and [int]$task.execution_limit_minutes -gt 0) { $limit = New-TimeSpan -Minutes ([int]$task.execution_limit_minutes) }
    return New-ScheduledTaskSettingsSet -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
        -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries `
        -ExecutionTimeLimit $limit -MultipleInstances IgnoreNew
}

function New-EdgeTrigger($task) {
    $trigger = New-ScheduledTaskTrigger -AtStartup
    # 0.9.3 KEEP-ALIVE: a continuous worker that ENDS (exit 0: a duplicate-start refusal right after a real power cut, while the
    # old worker's heartbeat still looked fresh) was never started again until the next boot - "restart on failure" acts only on
    # a non-zero exit (Sandbox R3r, 13 Dec 2026: the authority and print workers ended at boot, nothing restarted them). Same
    # repetition as a periodic task: IgnoreNew makes it a no-op while the worker runs; a stopped + DISABLED task never fires.
    $minutes = 0
    if ($task.kind -eq 'periodic' -and $task.repeat_minutes) { $minutes = [int]$task.repeat_minutes }
    elseif ($task.kind -eq 'continuous' -and $task.PSObject.Properties['keepalive_minutes'] -and $task.keepalive_minutes) { $minutes = [int]$task.keepalive_minutes }
    if ($minutes -gt 0) {
        # [TimeSpan]::MaxValue serialises to P99999999DT23H59M59S, rejected by Windows 10 Task Scheduler (found at Khatri 21 Nov 2026)
        $interval = New-TimeSpan -Minutes $minutes
        $repeat = (New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval $interval `
            -RepetitionDuration (New-TimeSpan -Days 3650)).Repetition
        $trigger.Repetition = $repeat
        # An at-startup trigger starts repeating only after the NEXT boot: after an install or update without a restart a
        # periodic task ran once (Start) and then never again (a live branch, 11 Dec 2026: the 2-minute self-check, the sync
        # sender, the hourly backup and the update check all stopped at the update). A second, time trigger starts the
        # repetition one minute from now; the boot trigger keeps it going after every restart. IgnoreNew = never two at once.
        $fromNow = New-ScheduledTaskTrigger -Once -At ((Get-Date).AddMinutes(1)) -RepetitionInterval $interval `
            -RepetitionDuration (New-TimeSpan -Days 3650)
        return @($trigger, $fromNow)
    }
    return $trigger
}

function Register-EdgeTask($name, $exe, $arguments, $workdir, $task) {
    if ($arguments -match '(?i)(secret|password|recovery_key|Bearer )') {
        throw "Refusing to register [$name]: its command line looks like it carries a secret."
    }
    $action = New-ScheduledTaskAction -Execute $exe -Argument $arguments -WorkingDirectory $workdir
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    Register-ScheduledTask -TaskName $name -Action $action -Trigger (New-EdgeTrigger $task) -Settings (New-EdgeSettings $task) -Principal (New-EdgePrincipal) | Out-Null
    Grant-EdgeTaskControl $name
    Write-Host ("  registered {0,-28} {1} {2}" -f $name, (Split-Path $exe -Leaf), $arguments)
}

$tasks = @($plan.tasks | Where-Object { $Exclude -notcontains [string]$_.name })
$gateway = $plan.gateway
$gatewayEnabled = (-not $NoGateway) -and $gateway -and (Test-Path ([string]$gateway.executable)) -and ($Exclude -notcontains [string]$gateway.name)
$helper = $null
if ($plan.PSObject.Properties['self_heal_helper'] -and $plan.self_heal_helper -and ($Exclude -notcontains [string]$plan.self_heal_helper.name)) { $helper = $plan.self_heal_helper }
$hardening = $null
if ($plan.PSObject.Properties['hardening']) { $hardening = $plan.hardening }

function Test-EdgeIsAdmin {
    return (New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

$SidSystem = '*S-1-5-18'
$SidAdmins = '*S-1-5-32-544'
$SidUsers = '*S-1-5-32-545'
function Get-EdgeServiceSid {
    return (New-Object System.Security.Principal.NTAccount($ServiceAccount)).Translate([System.Security.Principal.SecurityIdentifier]).Value
}

function Invoke-EdgeIcacls {
    $out = & (Join-Path $env:SystemRoot 'System32\icacls.exe') @args 2>&1
    if ($LASTEXITCODE -ne 0) { throw ('icacls ' + ($args -join ' ') + ' failed: ' + (($out | Out-String).Trim())) }
}

# A folder the service account must not be able to swap for a link: if it already is one (planted while the account owned the
# folder), remove the LINK only and create the real folder.
function New-EdgeRealFolder([string]$path) {
    if (Test-Path -LiteralPath $path) {
        $it = Get-Item -LiteralPath $path -Force
        if ([int]($it.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
            Write-Warning "$path was a link (reparse point) - replaced by a real folder"
            [System.IO.Directory]::Delete($path, $false)
        }
    }
    if (-not (Test-Path -LiteralPath $path)) { New-Item -ItemType Directory -Path $path -Force | Out-Null }
}

# EDGE 0.9.1 - the self-heal's folders under the data root, for the service account (the self-heal runs as it):
#   heal, journal, snapshots: modify (like logs / backups);
#   state: files inside are the account's to add / change / delete, but the FOLDER itself (and state\helper, where the SYSTEM
#   helper reads requests) cannot be renamed, deleted or re-ACLed by it - so no link can ever be slipped under the helper.
function Set-EdgeSelfHealDataFolders([string]$dataRoot) {
    $sid = '*' + (Get-EdgeServiceSid)
    foreach ($d in @('heal', 'journal', 'snapshots')) {
        $p = Join-Path $dataRoot $d
        New-EdgeRealFolder $p
        Invoke-EdgeIcacls $p /grant "$($sid):(OI)(CI)M"
    }
    $state = Join-Path $dataRoot 'state'
    $ipc = Join-Path $state 'helper'
    New-EdgeRealFolder $state
    Invoke-EdgeIcacls $state /setowner $SidAdmins
    Invoke-EdgeIcacls $state /inheritance:r /grant:r "$($SidSystem):(OI)(CI)F" "$($SidAdmins):(OI)(CI)F" "$($sid):(RX,WD,AD)"
    Invoke-EdgeIcacls $state /grant "$($sid):(OI)(CI)(IO)M"
    New-EdgeRealFolder $ipc
    Invoke-EdgeIcacls $ipc /setowner $SidAdmins
    Invoke-EdgeIcacls $ipc /inheritance:r /grant:r "$($SidSystem):(OI)(CI)F" "$($SidAdmins):(OI)(CI)F" "$($sid):(RX,WD,AD)"
    Invoke-EdgeIcacls $ipc /grant "$($sid):(OI)(CI)(IO)M"
    Write-Host "  self-heal folders ready under $dataRoot (state, state\helper, heal, journal, snapshots)"
}

# EDGE 0.9.1 - install the ONE SYSTEM task: the self-heal helper. Elevated only. Everything it trusts is written HERE, from
# trusted sources: the script from this (admin-only) package folder, the data root from <InstallRoot>\appliance.json, the
# writer task names checked against this plan. The plan file is service-account-writable, so nothing else is taken from it.
function Install-EdgeSelfHealHelper($h) {
    if (-not $InstallRoot) { Write-Warning 'ATTENDED_INSTALL_NEEDED: -InstallRoot was not given - the self-heal helper was not installed.'; return $false }
    $root = $InstallRoot.TrimEnd('\')
    $layoutFile = Join-Path $root 'appliance.json'
    if (-not (Test-Path -LiteralPath $layoutFile)) { throw "Refusing to install the self-heal helper: $layoutFile not found." }
    $layout = Get-Content -LiteralPath $layoutFile -Raw | ConvertFrom-Json
    $dataRoot = ([string]$layout.data_root).TrimEnd('\')
    $dir = Join-Path $root 'selfheal'
    $name = [string]$h.name
    if ($name -cne 'BingooEdgeSelfHealHelper') { throw "Refusing to install the self-heal helper: unexpected task name [$name]." }
    if ([string]$h.install_dir -ne $dir) { throw "Refusing to install the self-heal helper: the plan's folder [$($h.install_dir)] is not $dir." }
    $c = $h.config
    if (([string]$c.data_root).TrimEnd('\') -ne $dataRoot) { throw "Refusing to install the self-heal helper: the plan's data root is not appliance.json's ($dataRoot)." }
    $svc = [string]$c.mysql_service
    if ($svc -cnotmatch '^BingooEdge[A-Za-z0-9_]{0,40}$') { throw "Refusing to install the self-heal helper: [$svc] is not a Bingoo Edge service name." }
    $planNames = @($plan.tasks | ForEach-Object { [string]$_.name })
    $writers = @()
    foreach ($w in @($c.writer_tasks)) {
        $w = [string]$w
        if ($w -cnotmatch '^BingooEdge[A-Za-z0-9]{1,40}$' -or $w -match '^BingooEdge(SelfHeal|SelfHealHelper|Heartbeat|Gateway|Web[0-9]+)$' -or $planNames -notcontains $w) {
            throw "Refusing to install the self-heal helper: [$w] is not a writer task of this plan."
        }
        $writers += $w
    }
    $keep = [Math]::Max(1, [Math]::Min(10, [int]$c.keep_broken))
    $src = Join-Path $PSScriptRoot 'selfheal\Invoke-EdgeSelfHealHelper.ps1'
    if (-not (Test-Path -LiteralPath $src)) { throw "The package has no self-heal helper script: $src" }

    Set-EdgeSelfHealDataFolders $dataRoot
    Stop-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue
    New-EdgeRealFolder $dir
    # lock the folder down FIRST, then put the script + configuration in (they inherit: SYSTEM + Administrators full, users read)
    Invoke-EdgeIcacls $dir /setowner $SidAdmins
    Invoke-EdgeIcacls $dir /inheritance:r /grant:r "$($SidSystem):(OI)(CI)F" "$($SidAdmins):(OI)(CI)F" "$($SidUsers):(OI)(CI)RX"
    Copy-Item -LiteralPath $src -Destination (Join-Path $dir 'Invoke-EdgeSelfHealHelper.ps1') -Force
    $cfg = [ordered]@{
        v = 1; data_root = $dataRoot; ipc_dir = "$dataRoot\state\helper"; mysql_service = $svc
        appliance_env = "$dataRoot\config\appliance.env"; selfheal_env = "$dataRoot\config\selfheal.env"
        writer_tasks = $writers; keep_broken = $keep; poll_ms = 1500
    }
    [System.IO.File]::WriteAllText((Join-Path $dir 'helper.json'), ($cfg | ConvertTo-Json -Depth 4), (New-Object System.Text.UTF8Encoding($false)))
    Invoke-EdgeIcacls (Join-Path $dir '*') /reset /T /C /Q
    Invoke-EdgeIcacls $dir /setowner $SidAdmins /T /C /Q

    $ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $arguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + (Join-Path $dir 'Invoke-EdgeSelfHealHelper.ps1') + '"'
    $action = New-ScheduledTaskAction -Execute $ps -Argument $arguments -WorkingDirectory $dir
    $settings = New-ScheduledTaskSettingsSet -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
        -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries `
        -ExecutionTimeLimit (New-TimeSpan -Days 3650) -MultipleInstances IgnoreNew
    $principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    # 0.9.3: at startup + keep-alive (started again within keepalive_minutes when it has ended; IgnoreNew while it runs)
    Register-ScheduledTask -TaskName $name -Action $action -Trigger (New-EdgeTrigger $h) -Settings $settings -Principal $principal | Out-Null
    # no run/stop right for the service account on this task (Grant-EdgeTaskControl is not called): nothing but the setup drives it
    Write-Host ("  registered {0,-28} powershell.exe {1}  (SYSTEM, at startup + keep-alive, continuous)" -f $name, $arguments)
    return $true
}

# EDGE 0.9.1 (W6) - the MySQL folders of BingooEdgeMySQL (paths from the SERVICE MANAGER, not from the plan): the folder holding
# the program, my.ini, the error log and the data becomes SYSTEM + Administrators full, users read (the self-heal reads my.ini and
# the error log); the data folder and moved-aside copies SYSTEM + Administrators only. Only when program and data share one
# folder of their own (C:\BingooEdge); never a drive root or a system folder.
function Set-EdgeMySqlFolderAcl([string]$svc) {
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey('SYSTEM\CurrentControlSet\Services\' + $svc)
    if (-not $key) { return }
    $img = [string]$key.GetValue('ImagePath', '')
    $key.Close()
    $exe = ''; $ini = ''
    if ($img -match '^\s*"([^"]+)"') { $exe = $Matches[1] } elseif ($img -match '^\s*(\S+)') { $exe = $Matches[1] }
    if ($img -match '--defaults-file="([^"]+)"') { $ini = $Matches[1] } elseif ($img -match '--defaults-file=(\S+)') { $ini = $Matches[1] }
    if ((Split-Path -Leaf $exe) -ne 'mysqld.exe' -or -not $ini -or -not (Test-Path -LiteralPath $ini)) { Write-Warning "MySQL folders: $svc does not run mysqld.exe with a my.ini - ACLs left as they are"; return }
    $basedir = Split-Path -Parent (Split-Path -Parent ($exe -replace '/', '\'))
    $datadir = ''
    foreach ($line in [System.IO.File]::ReadAllLines(($ini -replace '/', '\'))) { if ($line -match '^\s*datadir\s*=\s*"?([^"#]+?)"?\s*$') { $datadir = ($Matches[1] -replace '/', '\').TrimEnd('\'); break } }
    $base = Split-Path -Parent $basedir
    if (-not $datadir -or (Split-Path -Parent $datadir) -ne $base -or $base.Length -le 3 -or $base -match '^[A-Za-z]:\\(Windows|Program Files|Program Files \(x86\)|ProgramData|Users)(\\|$)') {
        Write-Warning "MySQL folders: program and data are not in one folder of their own ($basedir, $datadir) - ACLs left as they are"
        return
    }
    $sid = '*' + (Get-EdgeServiceSid)
    Invoke-EdgeIcacls $base /setowner $SidAdmins
    Invoke-EdgeIcacls $base /inheritance:r /grant:r "$($SidSystem):(OI)(CI)F" "$($SidAdmins):(OI)(CI)F" "$($SidUsers):(OI)(CI)RX" "$($sid):(OI)(CI)RX"
    Invoke-EdgeIcacls (Join-Path $base '*') /reset /T /C /Q
    $leaf = Split-Path -Leaf $datadir
    foreach ($d in @(Get-ChildItem -LiteralPath $base -Directory -Force | Where-Object { $_.Name -eq $leaf -or $_.Name -like ($leaf + '-broken-*') })) {
        Invoke-EdgeIcacls $d.FullName /inheritance:r /grant:r "$($SidSystem):(OI)(CI)F" "$($SidAdmins):(OI)(CI)F"
    }
    Write-Host "  MySQL folders locked down: $base (SYSTEM + Administrators; users read), data SYSTEM + Administrators only"
}

# EDGE 0.9.1 (W6) - power-cut hardening; elevated only, never fatal (the services are registered either way).
function Set-EdgeHardening($h) {
    if ($NoHardening -or $CurrentUser -or -not $h) { return }
    if (-not (Test-EdgeIsAdmin)) { Write-Warning 'ATTENDED_INSTALL_NEEDED: not elevated - MySQL auto-restart and Fast Startup were not changed.'; return }
    $eap = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try {
        $svc = [string]$h.mysql_service.name
        if ($svc -notmatch '^BingooEdge[A-Za-z0-9_]*$') {
            Write-Warning "Hardening skipped: [$svc] is not a Bingoo Edge service name."
        } elseif (Get-Service -Name $svc -ErrorAction SilentlyContinue) {
            $null = & sc.exe failure $svc 'reset=' ([string][int]$h.mysql_service.failure_reset_seconds) 'actions=' ([string]$h.mysql_service.failure_actions) 2>&1
            if ($LASTEXITCODE -ne 0) { Write-Warning "sc.exe failure $svc exited $LASTEXITCODE" }
            $null = & sc.exe failureflag $svc ([string][int]$h.mysql_service.failure_flag) 2>&1
            Write-Host "  $svc restarts itself after a crash (5 s / 10 s / 30 s; count reset daily)"
            Set-EdgeMySqlFolderAcl $svc
        } else {
            Write-Host "  MySQL service $svc not on this box (external MySQL): restart policy left to its owner"
        }
        if ($h.fast_startup_off) {
            Set-ItemProperty -Path 'HKLM:\SYSTEM\CurrentControlSet\Control\Session Manager\Power' -Name 'HiberbootEnabled' -Value 0 -Type DWord
            Write-Host '  Windows Fast Startup off (a shutdown is a real shutdown: services start clean after a power cut)'
        }
    } catch {
        Write-Warning ('Hardening step failed: ' + $_.Exception.Message)
    } finally {
        $ErrorActionPreference = $eap
    }
}

# Start: a task the plan names but this box never registered (a package that needs the attended setup) is skipped, not fatal.
function Test-EdgeTaskRegistered([string]$name) {
    if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) { return $true }
    Write-Warning "ATTENDED_INSTALL_NEEDED: task [$name] is not registered on this Branch Server - run the Bingoo Edge setup (update mode) once as administrator."
    return $false
}

# EDGE 0.9 - let the service account (and only it) read + run/stop the Bingoo tasks, so the auto-updater (same account) can
# restart them after a verified runtime switch. GRGX on the task's own DACL; the task principal is never changed.
function Grant-EdgeTaskControl($name) {
    if ($NoTaskControlGrant -or $CurrentUser) { return }
    try {
        $sid = (New-Object System.Security.Principal.NTAccount($ServiceAccount)).Translate([System.Security.Principal.SecurityIdentifier]).Value
        $svc = New-Object -ComObject 'Schedule.Service'
        $svc.Connect()
        $task = $svc.GetFolder('\').GetTask($name)
        $sddl = [string]$task.GetSecurityDescriptor(4)   # DACL_SECURITY_INFORMATION
        $ace = "(A;;GRGX;;;$sid)"
        if ($sddl.IndexOf($ace) -lt 0) { $task.SetSecurityDescriptor($sddl + $ace, 0) }
    } catch {
        Write-Warning "Could not grant $ServiceAccount run/stop rights on [$name] (auto-update restarts need it): $($_.Exception.Message)"
    }
}

switch ($Action) {
    'Register' {
        Write-Host "Registering Bingoo Edge services from $PlanFile (principal: $(if ($CurrentUser) { 'current user' } else { $ServiceAccount }), non-elevated)"
        # The Cloud lease writers FIRST, registered and started before anything slow (the other tasks, the SYSTEM helper, the
        # MySQL folder permissions): the update stops the old heartbeat right before this Register, and at a live branch (11 Dec 2026,
        # 0.9.0 -> 0.9.1 in trading hours) the Cloud heard nothing for 146 s of the 150 s it allows. Starting one that already
        # runs is a no-op (IgnoreNew + the worker's own singleton).
        $leaseWriters = @($tasks | Where-Object { @('edge:local:heartbeat-loop', 'edge:local:authority-worker') -contains [string]$_.artisan_command })
        foreach ($t in $leaseWriters) { Register-EdgeTask $t.name $t.executable $t.arguments $t.working_directory $t; Start-ScheduledTask -TaskName $t.name }
        foreach ($t in $tasks) {
            if (@($leaseWriters | Where-Object { [string]$_.name -eq [string]$t.name }).Count -gt 0) { continue }
            Register-EdgeTask $t.name $t.executable $t.arguments $t.working_directory $t
        }
        if ($gatewayEnabled) {
            if (-not (Test-Path ([string]$gateway.working_directory))) { New-Item -ItemType Directory -Path $gateway.working_directory -Force | Out-Null }
            Register-EdgeTask $gateway.name $gateway.executable $gateway.arguments $gateway.working_directory $gateway
        } else {
            Write-Warning 'TLS gateway task not registered (no gateway binary or -NoGateway). The LAN listener is missing until it is.'
        }
        $helperInstalled = $false
        if ($helper) {
            if ($CurrentUser) { Write-Warning "[$($helper.name)] not installed under -CurrentUser (LAB box): the self-heal detects a broken database but cannot repair it." }
            elseif (-not (Test-EdgeIsAdmin)) { Write-Warning "ATTENDED_INSTALL_NEEDED: the self-heal helper [$($helper.name)] runs as SYSTEM and needs an elevated setup - not installed." }
            else { $helperInstalled = Install-EdgeSelfHealHelper $helper }
        }
        Set-EdgeHardening $hardening
        if ($helperInstalled) { Start-ScheduledTask -TaskName $helper.name -ErrorAction SilentlyContinue }   # before the self-heal's first check
        foreach ($t in $tasks) { Start-ScheduledTask -TaskName $t.name }
        if ($gatewayEnabled) { Start-ScheduledTask -TaskName $gateway.name }
        Write-Host 'Services registered and started.'
    }
    'Start' {
        foreach ($t in $tasks) {
            if (-not (Test-EdgeTaskRegistered ([string]$t.name))) { continue }
            if (-not $KeepEnabled) { Enable-ScheduledTask -TaskName $t.name -ErrorAction SilentlyContinue | Out-Null }; Start-ScheduledTask -TaskName $t.name
        }
        if ($gatewayEnabled) { if (-not $KeepEnabled) { Enable-ScheduledTask -TaskName $gateway.name -ErrorAction SilentlyContinue | Out-Null }; Start-ScheduledTask -TaskName $gateway.name }
        Write-Host 'Services started.'
    }
    'Stop' {
        # Cooperative first: the workers finish their in-flight job / tick and record a graceful stop. NEVER fatal: under
        # $ErrorActionPreference = 'Stop' Windows PowerShell 5.1 turns any stderr line of a native command into a terminating
        # error, and `nginx -s quit` from an administrator cannot open the quit event of a master started by the task principal
        # (LOCAL SERVICE): "OpenEvent(Global\ngx_quit_<pid>) failed (5: Access is denied)" - found by CP5 in the Windows Sandbox,
        # it aborted the wizard's update. Stopping the tasks below (plus the leftover-process sweep) is what really stops them.
        # EDGE 0.9 CP6: the cooperative stops honour -Exclude too. An excluded worker keeps running (Update-EdgeAppliance.ps1
        # keeps the authority/heartbeat worker alive through the update so the Cloud lease never lapses).
        $runsWorker = { param($cmd) @($tasks | Where-Object { [string]$_.artisan_command -eq $cmd -or [string]$_.arguments -match [regex]::Escape($cmd) }).Count -gt 0 }
        $eap = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        try {
            if (& $runsWorker 'edge:local:print-worker') {
                $null = & $php $launcher edge:local:print-worker --stop --stop-wait=$StopWaitSeconds 2>&1
                if ($LASTEXITCODE -ne 0) { Write-Warning 'Print worker did not confirm a graceful stop (lease expiry recovers any in-flight job).' }
            }
            if (& $runsWorker 'edge:local:authority-worker') {
                $null = & $php $launcher edge:local:authority-worker --stop 2>&1
                if ($LASTEXITCODE -ne 0) { Write-Warning 'Authority worker did not confirm a graceful stop.' }
            }
            if ($gatewayEnabled) {
                $null = & $gateway.executable -p $gateway.working_directory -c $gateway.config_path -s quit 2>&1
                if ($LASTEXITCODE -ne 0) { Write-Warning 'The gateway did not take the quit signal (another account started it) - its task is stopped instead.' }
            }
        } catch {
            Write-Warning ('Cooperative stop step failed (the tasks are stopped anyway): ' + $_.Exception.Message)
        } finally {
            $ErrorActionPreference = $eap
        }
        foreach ($t in $tasks) {
            Stop-ScheduledTask -TaskName $t.name -ErrorAction SilentlyContinue
            if (-not $KeepEnabled) { Disable-ScheduledTask -TaskName $t.name -ErrorAction SilentlyContinue | Out-Null }
        }
        if ($gatewayEnabled) {
            Stop-ScheduledTask -TaskName $gateway.name -ErrorAction SilentlyContinue
            if (-not $KeepEnabled) { Disable-ScheduledTask -TaskName $gateway.name -ErrorAction SilentlyContinue | Out-Null }
            # nginx worker processes can outlive the master's task: sweep the ones started from THIS gateway executable, so the
            # new runtime's gateway can bind 80 / 8443 again
            $exe = [string]$gateway.executable
            $deadline = (Get-Date).AddSeconds(15)
            do {
                $left = @(Get-CimInstance Win32_Process -Filter "Name = 'nginx.exe'" -ErrorAction SilentlyContinue | Where-Object { $_.ExecutablePath -and $_.ExecutablePath -ieq $exe })
                if ($left.Count -eq 0) { break }
                Start-Sleep -Milliseconds 500
            } while ((Get-Date) -lt $deadline)
            foreach ($p in $left) { Stop-Process -Id $p.ProcessId -Force -ErrorAction SilentlyContinue }
        }
        Write-Host $(if ($KeepEnabled) { 'Services stopped (left enabled).' } else { 'Services stopped and disabled (Start re-enables them).' })
    }
    'Unregister' {
        foreach ($t in $tasks) {
            Stop-ScheduledTask -TaskName $t.name -ErrorAction SilentlyContinue
            Unregister-ScheduledTask -TaskName $t.name -Confirm:$false -ErrorAction SilentlyContinue
        }
        if ($gateway) {
            Stop-ScheduledTask -TaskName $gateway.name -ErrorAction SilentlyContinue
            Unregister-ScheduledTask -TaskName $gateway.name -Confirm:$false -ErrorAction SilentlyContinue
        }
        if ($helper) {
            Stop-ScheduledTask -TaskName $helper.name -ErrorAction SilentlyContinue
            Unregister-ScheduledTask -TaskName $helper.name -Confirm:$false -ErrorAction SilentlyContinue
        }
        Write-Host 'Service tasks removed (local database, outbox, backups and configuration untouched).'
    }
    'Status' {
        $names = @($tasks | ForEach-Object { $_.name })
        if ($gateway) { $names += $gateway.name }
        if ($helper) { $names += $helper.name }
        foreach ($n in $names) {
            $st = Get-ScheduledTask -TaskName $n -ErrorAction SilentlyContinue
            if ($st) {
                $info = Get-ScheduledTaskInfo -TaskName $n
                Write-Host ("  {0,-28} {1,-10} last run {2}  result {3}" -f $n, $st.State, $info.LastRunTime, $info.LastTaskResult)
            } else {
                Write-Host ("  {0,-28} NOT REGISTERED" -f $n)
            }
        }
    }
}
