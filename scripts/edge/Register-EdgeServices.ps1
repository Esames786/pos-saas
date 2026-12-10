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
# EDGE 0.9.1 (self-heal): Register also registers the plan's ONE SYSTEM task, BingooEdgeSelfHeal (`edge:local:self-heal
# --if-needed`, RunLevel Highest, at startup + every 2 minutes; it repairs the MySQL service and its data folder, which the
# service account cannot), after checking its command line is exactly that, and - elevated only - applies the power-cut
# hardening of the plan: BingooEdgeMySQL restarts itself after a crash (sc.exe failure) and Windows Fast Startup is off.
# Start / Stop never touch the self-heal task (the auto-updater cannot, and must not). A task the plan names but this box has
# not registered (an update that needs the attended setup) is skipped by Start with ATTENDED_INSTALL_NEEDED, never an error.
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
    [switch]$NoHardening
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

function New-EdgeSettings {
    return New-ScheduledTaskSettingsSet -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) `
        -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries `
        -ExecutionTimeLimit (New-TimeSpan -Days 3650) -MultipleInstances IgnoreNew
}

function New-EdgeTrigger($task) {
    $trigger = New-ScheduledTaskTrigger -AtStartup
    if ($task.kind -eq 'periodic' -and $task.repeat_minutes) {
        # [TimeSpan]::MaxValue serialises to P99999999DT23H59M59S, rejected by Windows 10 Task Scheduler (found at Khatri 21 Nov 2026)
        $repeat = (New-ScheduledTaskTrigger -Once -At (Get-Date) `
            -RepetitionInterval (New-TimeSpan -Minutes ([int]$task.repeat_minutes)) `
            -RepetitionDuration (New-TimeSpan -Days 3650)).Repetition
        $trigger.Repetition = $repeat
    }
    return $trigger
}

function Register-EdgeTask($name, $exe, $arguments, $workdir, $task) {
    if ($arguments -match '(?i)(secret|password|recovery_key|Bearer )') {
        throw "Refusing to register [$name]: its command line looks like it carries a secret."
    }
    $action = New-ScheduledTaskAction -Execute $exe -Argument $arguments -WorkingDirectory $workdir
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    Register-ScheduledTask -TaskName $name -Action $action -Trigger (New-EdgeTrigger $task) -Settings (New-EdgeSettings) -Principal (New-EdgePrincipal) | Out-Null
    Grant-EdgeTaskControl $name
    Write-Host ("  registered {0,-28} {1} {2}" -f $name, (Split-Path $exe -Leaf), $arguments)
}

$tasks = @($plan.tasks | Where-Object { $Exclude -notcontains [string]$_.name })
$gateway = $plan.gateway
$gatewayEnabled = (-not $NoGateway) -and $gateway -and (Test-Path ([string]$gateway.executable)) -and ($Exclude -notcontains [string]$gateway.name)
$selfHeal = $null
if ($plan.PSObject.Properties['self_heal'] -and $plan.self_heal -and ($Exclude -notcontains [string]$plan.self_heal.name)) { $selfHeal = $plan.self_heal }
$hardening = $null
if ($plan.PSObject.Properties['hardening']) { $hardening = $plan.hardening }

function Test-EdgeIsAdmin {
    return (New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

# EDGE 0.9.1 - the ONE SYSTEM task. Registered only when its command line is EXACTLY the plan's php + this install's artisan
# launcher + `edge:local:self-heal --if-needed` (nothing else may ever run as SYSTEM from a plan file). No run/stop right is
# granted to the service account on it (Grant-EdgeTaskControl is not called): the auto-updater never drives it.
function Register-EdgeSelfHealTask($t) {
    $name = [string]$t.name
    $expected = '"' + $launcher + '" edge:local:self-heal --if-needed'
    if ($name -notmatch '^BingooEdge[A-Za-z0-9]+$') { throw "Refusing to register the self-heal task: unexpected name [$name]." }
    if ([string]$t.executable -ne $php) { throw "Refusing to register [$name]: its executable is not the plan's PHP." }
    if ([string]$t.arguments -ne $expected) { throw "Refusing to register [$name] as SYSTEM: its command line is not exactly $expected" }
    if ([string]$t.arguments -match '(?i)(secret|password|recovery_key|Bearer )') { throw "Refusing to register [$name]: its command line looks like it carries a secret." }
    $action = New-ScheduledTaskAction -Execute $php -Argument $expected -WorkingDirectory ([string]$t.working_directory)
    $settings = New-ScheduledTaskSettingsSet -RestartCount 3 -RestartInterval (New-TimeSpan -Minutes 1) `
        -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries `
        -ExecutionTimeLimit (New-TimeSpan -Minutes ([int]$t.execution_limit_minutes)) -MultipleInstances IgnoreNew
    if ($CurrentUser) {
        # a LAB box without elevation: the task runs as the interactive user and can only DETECT (no service control)
        $me = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
        $principal = New-ScheduledTaskPrincipal -UserId $me -LogonType Interactive -RunLevel Limited
        Write-Warning "[$name] registered under the current user (-CurrentUser): it detects a broken database but cannot repair it."
    } else {
        $principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    }
    Unregister-ScheduledTask -TaskName $name -Confirm:$false -ErrorAction SilentlyContinue
    Register-ScheduledTask -TaskName $name -Action $action -Trigger (New-EdgeTrigger $t) -Settings $settings -Principal $principal | Out-Null
    Write-Host ("  registered {0,-28} {1} {2}  (SYSTEM, highest, every {3} min)" -f $name, (Split-Path $php -Leaf), $expected, [int]$t.repeat_minutes)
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
        foreach ($t in $tasks) { Register-EdgeTask $t.name $t.executable $t.arguments $t.working_directory $t }
        if ($gatewayEnabled) {
            if (-not (Test-Path ([string]$gateway.working_directory))) { New-Item -ItemType Directory -Path $gateway.working_directory -Force | Out-Null }
            Register-EdgeTask $gateway.name $gateway.executable $gateway.arguments $gateway.working_directory $gateway
        } else {
            Write-Warning 'TLS gateway task not registered (no gateway binary or -NoGateway). The LAN listener is missing until it is.'
        }
        if ($selfHeal) {
            if ($CurrentUser -or (Test-EdgeIsAdmin)) { Register-EdgeSelfHealTask $selfHeal }
            else { Write-Warning "ATTENDED_INSTALL_NEEDED: the self-heal task [$($selfHeal.name)] runs as SYSTEM and needs an elevated setup - not registered." ; $selfHeal = $null }
        }
        Set-EdgeHardening $hardening
        foreach ($t in $tasks) { Start-ScheduledTask -TaskName $t.name }
        if ($gatewayEnabled) { Start-ScheduledTask -TaskName $gateway.name }
        if ($selfHeal) { Start-ScheduledTask -TaskName $selfHeal.name -ErrorAction SilentlyContinue }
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
        if ($selfHeal) {
            Stop-ScheduledTask -TaskName $selfHeal.name -ErrorAction SilentlyContinue
            Unregister-ScheduledTask -TaskName $selfHeal.name -Confirm:$false -ErrorAction SilentlyContinue
        }
        Write-Host 'Service tasks removed (local database, outbox, backups and configuration untouched).'
    }
    'Status' {
        $names = @($tasks | ForEach-Object { $_.name })
        if ($gateway) { $names += $gateway.name }
        if ($selfHeal) { $names += $selfHeal.name }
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
