# EDGE 0.9.1 SELF-HEAL HELPER (task BingooEdgeSelfHealHelper) - the ONLY Bingoo Edge code that runs as SYSTEM.
#
# The 2-minute self-heal (`edge:local:self-heal --if-needed`) runs as LOCAL SERVICE and repairs the local database after a
# power cut. The few steps that need SYSTEM are REQUESTS to this script, through files in <data root>\state\helper:
#
#   request-<id>.json   {v:1, id, action, requested_at[, names]}   written by the self-heal (LOCAL SERVICE)
#   response-<id>.json  {v:1, id, ok, result, error, finished_at}  written here atomically (new temp file + move)
#
# Rules:
#   - only the actions in $Actions exist; anything else is answered ok:false. A request carries NO path, command or argument
#     (prune_broken alone takes folder NAMES, re-validated against the data folder). Every path comes from helper.json (written
#     by the elevated installer beside this script) or from the MySQL service's own ImagePath in the service manager;
#   - a request is read, then deleted (the "picked up" signal), then answered; one at a time. A request older than 10 minutes
#     (or dated in the future) is discarded without an answer;
#   - this script, helper.json and their folder must be changeable by SYSTEM / Administrators / TrustedInstaller only, and the
#     request folder must not be renamable by anybody else: checked at start and every 5 minutes, otherwise the helper REFUSES
#     to run (exit 3). It acts on the MySQL folders only when those are protected the same way (the setup hardens them);
#   - it dot-sources and imports nothing: services and tasks are driven through System32 tools, .NET and COM;
#   - no secret is ever logged, answered or put on a command line (the one-time init file and selfheal.env are ACL'd first).
#
# -TestMode -TestRoot <dir>: every service / task / ACL / mysqld call is a logged no-op (calls.log) against fakes under <dir>
# (fake\service.json, fake\tasks.json, fake\acl.json), for the contract tests on a box that cannot elevate. -TestRealAcl runs
# the real ACL check even in test mode. -Once handles the waiting requests once and exits.
# Windows PowerShell 5.1, pure ASCII.
param(
    [string]$ConfigFile = '',
    [switch]$TestMode,
    [string]$TestRoot = '',
    [switch]$TestRealAcl,
    [switch]$Once,
    [int]$MaxSeconds = 0
)
Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

$HelperVersion = '0.9.1'
$Actions = @('mysql.status', 'mysql.start', 'mysql.stop', 'mysql.suspend_recovery', 'mysql.restore_recovery', 'mysql.ensure_durability',
    'datadir.move_aside', 'datadir.initialize', 'datadir.prune_broken', 'tasks.stop_writers', 'tasks.start_writers')
$ActionParams = @{ 'datadir.prune_broken' = @('names') }
$BaseKeys = @('v', 'id', 'action', 'requested_at')
$ConfigKeys = @('v', 'data_root', 'ipc_dir', 'mysql_service', 'appliance_env', 'selfheal_env', 'writer_tasks', 'keep_broken', 'poll_ms')
# SYSTEM, Administrators, TrustedInstaller
$TrustedSids = @('S-1-5-18', 'S-1-5-32-544', 'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464')
# write data / append (add file / add folder), delete child, delete, WRITE_DAC, WRITE_OWNER, GENERIC_ALL, GENERIC_WRITE
$WriteMask = [long](0x2 -bor 0x4 -bor 0x40 -bor 0x10000 -bor 0x40000 -bor 0x80000 -bor 0x10000000 -bor 0x40000000)
# a folder that must not be renamed / deleted / re-ACLed by anybody else (creating entries inside is allowed)
$AnchorMask = [long](0x40 -bor 0x10000 -bor 0x40000 -bor 0x80000 -bor 0x10000000)
$StaleSeconds = 600
$FutureSeconds = 300
$MaxRequestBytes = 4096
$FailureResetSeconds = 86400
$FailureActions = 'restart/5000/restart/10000/restart/30000'
$IniSections = @('mysqld', 'server', 'mysqld-8.0')
$IniMarker = '# Bingoo Edge 0.9.1 durability (self-heal W6) - keep these lines'
$Sys32 = Join-Path $env:SystemRoot 'System32'
$Utf8 = New-Object System.Text.UTF8Encoding($false)

if ($TestMode) {
    if (-not $TestRoot -or -not (Test-Path -LiteralPath $TestRoot -PathType Container)) { Write-Output 'HELPER_TEST_ROOT: -TestMode needs an existing -TestRoot folder'; exit 2 }
    $TestRoot = (Resolve-Path -LiteralPath $TestRoot).ProviderPath.TrimEnd('\')
    $HelperDir = Join-Path $TestRoot 'selfheal'
    if (-not (Test-Path -LiteralPath $HelperDir)) { New-Item -ItemType Directory -Path $HelperDir -Force | Out-Null }
    if (-not $ConfigFile) { $ConfigFile = Join-Path $HelperDir 'helper.json' }
} else {
    $HelperDir = $PSScriptRoot
    $expectedConfig = Join-Path $HelperDir 'helper.json'
    if ($ConfigFile -and ($ConfigFile -ne $expectedConfig)) { Write-Output 'HELPER_CONFIG: the configuration is read only from helper.json beside this script'; exit 2 }
    $ConfigFile = $expectedConfig
}
$script:LogOk = $false
$script:StartedAt = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
$script:LastAction = $null
$script:LastActionAt = $null
$script:LastIpcProblem = $null
$cfg = $null

# ---- small tools ---------------------------------------------------------------------------------------------------------
function Get-UtcStamp { return (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ') }

function Write-HelperLog([string]$msg) {
    if (-not $script:LogOk) { return }
    try {
        $dir = Join-Path $HelperDir 'logs'
        if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
        $f = Join-Path $dir 'helper.log'
        if ((Test-Path -LiteralPath $f) -and (Get-Item -LiteralPath $f -Force).Length -gt 1048576) { Move-Item -LiteralPath $f -Destination ($f + '.1') -Force }
        [System.IO.File]::AppendAllText($f, ((Get-UtcStamp) + ' ' + $msg + "`r`n"), $Utf8)
    } catch { }
}

# TestMode only: the system call that WOULD have run.
function Write-HelperCall([string]$what) {
    [System.IO.File]::AppendAllText((Join-Path $TestRoot 'calls.log'), ($what + "`r`n"), $Utf8)
}

function Get-Prop($o, [string]$name, $default = $null) {
    if ($null -eq $o) { return $default }
    $p = $o.PSObject.Properties[$name]
    if ($null -eq $p) { return $default }
    return $p.Value
}

function Read-HelperJson([string]$path) {
    $raw = [System.IO.File]::ReadAllText($path)
    if ($raw.Length -gt 0 -and $raw[0] -eq [char]0xFEFF) { $raw = $raw.Substring(1) }
    return (ConvertFrom-Json -InputObject $raw)
}

function Test-HelperPathShape([string]$p) {
    if (-not $p -or $p.Length -gt 220) { return $false }
    if ($p -notmatch '^[A-Za-z]:\\[^"<>|?*\r\n\t]*$') { return $false }
    if ($p -match '\\\.{1,2}(\\|$)' -or $p -match '\\\\' -or $p -match '[\\ ]$') { return $false }
    return $true
}

function Test-HelperUnderTest([string]$p) {
    return $p.StartsWith($TestRoot + '\', [System.StringComparison]::OrdinalIgnoreCase)
}

function Test-HelperReparse([string]$p) {
    $it = Get-Item -LiteralPath $p -Force
    return ([int]($it.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0)
}

function Get-HelperSafeText([string]$s) {
    if (-not $s) { return $null }
    $s = ($s -replace '[\r\n\t]+', ' ').Trim()
    if ($s.Length -gt 300) { $s = $s.Substring(0, 300) }
    return $s
}

# Run a System32 tool / mysqld with a fixed argument line built from validated values only. TestMode: logged, not run.
function Invoke-HelperNative([string]$exe, [string]$arguments, [int]$timeoutSec = 60, [string]$workDir = '') {
    if ($TestMode) { Write-HelperCall ((Split-Path -Leaf $exe) + ' ' + $arguments); return @{ Code = 0; Out = '' } }
    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $exe
    $psi.Arguments = $arguments
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.CreateNoWindow = $true
    $psi.WorkingDirectory = $(if ($workDir) { $workDir } else { $Sys32 })
    $p = [System.Diagnostics.Process]::Start($psi)
    $o = $p.StandardOutput.ReadToEndAsync()
    $e = $p.StandardError.ReadToEndAsync()
    if (-not $p.WaitForExit($timeoutSec * 1000)) {
        try { $p.Kill() } catch { }
        return @{ Code = 124; Out = 'timeout' }
    }
    $p.WaitForExit()
    return @{ Code = $p.ExitCode; Out = ([string]$o.Result + [string]$e.Result) }
}

function Set-HelperFake([string]$file, [string]$prop, $value) {
    $o = Read-HelperJson $file
    $o | Add-Member -NotePropertyName $prop -NotePropertyValue $value -Force
    [System.IO.File]::WriteAllText($file, ($o | ConvertTo-Json -Depth 5), $Utf8)
}

# ---- ACL checks ----------------------------------------------------------------------------------------------------------
# $mode: 'object' (a file / folder whose CONTENT is trusted: nobody else may write, add, delete or re-ACL), 'anchor' (a folder
# that must not be renamed, deleted or re-ACLed by anybody else). Returns $null when protected, else the reason.
function Get-HelperUnprotected([string]$path, [string]$mode) {
    if ($TestMode -and -not $TestRealAcl) {
        $f = Join-Path $TestRoot 'fake\acl.json'
        if (Test-Path -LiteralPath $f) {
            $why = Get-Prop (Read-HelperJson $f) 'unprotected' $null
            if ($why) { return [string]$why }
        }
        return $null
    }
    if (-not (Test-Path -LiteralPath $path)) { return "missing: $path" }
    if (Test-HelperReparse $path) { return "a link (reparse point): $path" }
    $acl = Get-Acl -LiteralPath $path
    $owner = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
    if ($TrustedSids -notcontains $owner) { return "owned by $owner (not SYSTEM / Administrators): $path" }
    $mask = $WriteMask
    if ($mode -eq 'anchor') { $mask = $AnchorMask }
    foreach ($r in $acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])) {
        if ($r.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) { continue }
        if (([int]$r.PropagationFlags -band 2) -ne 0) { continue }   # inherit-only: does not apply to this object
        $sid = $r.IdentityReference.Value
        if ($TrustedSids -contains $sid) { continue }
        $rights = [long]([int]$r.FileSystemRights) -band [long]4294967295
        if (($rights -band $mask) -ne 0) { return ('{0} may change {1} (rights 0x{2:X})' -f $sid, $path, $rights) }
    }
    return $null
}

function Get-HelperAncestorsUnprotected([string]$path) {
    $p = Split-Path -Parent $path
    while ($p) {
        $r = Get-HelperUnprotected $p 'anchor'
        if ($r) { return $r }
        $up = Split-Path -Parent $p
        if (-not $up -or $up -eq $p) { break }
        $p = $up
    }
    return $null
}

# This script, helper.json and their folder (+ the folders above it).
function Get-HelperInstallUnprotected {
    $r = Get-HelperUnprotected $HelperDir 'object'
    if (-not $r -and (-not $TestMode -or $TestRealAcl)) { $r = Get-HelperUnprotected $PSCommandPath 'object' }
    if (-not $r) { $r = Get-HelperUnprotected $ConfigFile 'object' }
    if (-not $r) { $r = Get-HelperAncestorsUnprotected $HelperDir }
    return $r
}

# The request folder: nobody else may rename it (or the state folder / data root above it) to slip a link in.
function Get-HelperIpcAclUnprotected {
    $r = Get-HelperUnprotected $cfg.Ipc 'anchor'
    if (-not $r) { $r = Get-HelperAncestorsUnprotected $cfg.Ipc }
    return $r
}

# Every loop: the request folder and the folders above it are real folders, not links.
function Get-HelperIpcProblem {
    foreach ($p in @($cfg.DataRoot, $cfg.StateDir, $cfg.Ipc)) {
        if (-not (Test-Path -LiteralPath $p -PathType Container)) { return "missing: $p" }
        if (Test-HelperReparse $p) { return "a link (reparse point): $p" }
    }
    return $null
}

# ---- configuration -------------------------------------------------------------------------------------------------------
function Read-HelperConfig {
    if (-not (Test-Path -LiteralPath $ConfigFile -PathType Leaf)) { throw "helper.json missing: $ConfigFile" }
    $c = Read-HelperJson $ConfigFile
    foreach ($k in $c.PSObject.Properties.Name) { if ($ConfigKeys -cnotcontains $k) { throw "helper.json: unknown key [$k]" } }
    $v = Get-Prop $c 'v'
    if (-not ($v -is [int]) -or $v -ne 1) { throw 'helper.json: v must be 1' }
    $dr = [string](Get-Prop $c 'data_root' '')
    if (-not (Test-HelperPathShape $dr)) { throw 'helper.json: data_root is not an absolute path' }
    if ($TestMode -and -not (Test-HelperUnderTest $dr)) { throw 'helper.json: in test mode the data root must be under -TestRoot' }
    $want = @{ ipc_dir = "$dr\state\helper"; appliance_env = "$dr\config\appliance.env"; selfheal_env = "$dr\config\selfheal.env" }
    foreach ($k in $want.Keys) { if ([string](Get-Prop $c $k '') -ne $want[$k]) { throw "helper.json: $k must be $($want[$k])" } }
    $svc = [string](Get-Prop $c 'mysql_service' '')
    if ($svc -cnotmatch '^BingooEdge[A-Za-z0-9_]{0,40}$') { throw 'helper.json: mysql_service is not a Bingoo Edge service name' }
    $writers = @()
    foreach ($w in @(Get-Prop $c 'writer_tasks' @())) {
        $w = [string]$w
        if ($w -cnotmatch '^BingooEdge[A-Za-z0-9]{1,40}$') { throw "helper.json: [$w] is not a Bingoo Edge task name" }
        if ($w -match '^BingooEdge(SelfHeal|SelfHealHelper|Heartbeat|Gateway|Web[0-9]+)$') { throw "helper.json: [$w] is never stopped by the helper" }
        $writers += $w
    }
    if ($writers.Count -gt 20) { throw 'helper.json: too many writer tasks' }
    $keep = Get-Prop $c 'keep_broken' 2
    if (-not ($keep -is [int]) -or $keep -lt 1 -or $keep -gt 10) { throw 'helper.json: keep_broken must be 1..10' }
    $poll = Get-Prop $c 'poll_ms' 1500
    if (-not ($poll -is [int]) -or $poll -lt 500 -or $poll -gt 5000) { throw 'helper.json: poll_ms must be 500..5000' }
    return @{
        DataRoot = $dr; StateDir = "$dr\state"; Ipc = $want.ipc_dir; ApplianceEnv = $want.appliance_env; SelfHealEnv = $want.selfheal_env
        Service = $svc; Writers = $writers; KeepBroken = [int]$keep; PollMs = [int]$poll
    }
}

# ---- MySQL service + its folders (from the service manager, never from a request) -----------------------------------------
function Get-HelperService {
    if ($TestMode) {
        $f = Join-Path $TestRoot 'fake\service.json'
        if (-not (Test-Path -LiteralPath $f)) { return @{ State = 'missing'; ProcId = 0; Exe = ''; Ini = '' } }
        $s = Read-HelperJson $f
        return @{ State = [string](Get-Prop $s 'state' 'stopped'); ProcId = [int](Get-Prop $s 'pid' 0); Exe = [string](Get-Prop $s 'exe' ''); Ini = [string](Get-Prop $s 'ini' '') }
    }
    $q = Invoke-HelperNative (Join-Path $Sys32 'sc.exe') ('queryex "' + $cfg.Service + '"') 20
    if ($q.Code -eq 1060 -or $q.Out -match '\b1060\b') { return @{ State = 'missing'; ProcId = 0; Exe = ''; Ini = '' } }
    $word = ''
    if ($q.Out -match 'STATE\s*:\s*\d+\s+(\w+)') { $word = $Matches[1].ToUpperInvariant() }
    $state = 'unknown'
    if ($word -eq 'RUNNING') { $state = 'running' } elseif ($word -eq 'STOPPED') { $state = 'stopped' } elseif ($word -like '*_PENDING') { $state = 'pending' }
    $procId = 0
    if ($q.Out -match 'PID\s*:\s*(\d+)') { $procId = [int]$Matches[1] }
    $exe = ''; $ini = ''
    $key = [Microsoft.Win32.Registry]::LocalMachine.OpenSubKey('SYSTEM\CurrentControlSet\Services\' + $cfg.Service)
    if ($key) {
        $img = [string]$key.GetValue('ImagePath', '')
        $key.Close()
        if ($img -match '^\s*"([^"]+)"') { $exe = $Matches[1] } elseif ($img -match '^\s*(\S+)') { $exe = $Matches[1] }
        if ($img -match '--defaults-file="([^"]+)"') { $ini = $Matches[1] } elseif ($img -match '--defaults-file=(\S+)') { $ini = $Matches[1] }
    }
    return @{ State = $state; ProcId = $procId; Exe = $exe; Ini = $ini }
}

function Get-HelperRecoveryConfigured {
    if ($TestMode) {
        $s = Read-HelperJson (Join-Path $TestRoot 'fake\service.json')
        return ([string](Get-Prop $s 'recovery' 'configured') -eq 'configured')
    }
    $q = Invoke-HelperNative (Join-Path $Sys32 'sc.exe') ('qfailure "' + $cfg.Service + '"') 20
    if ($q.Code -ne 0) { return $null }
    return ($q.Out -match '(?i)\bRESTART\b')
}

function Get-HelperLayout {
    $s = Get-HelperService
    if ($s.State -eq 'missing') { throw ('service_missing: ' + $cfg.Service + ' is not installed on this PC') }
    $exe = ([string]$s.Exe) -replace '/', '\'
    $ini = ([string]$s.Ini) -replace '/', '\'
    if (-not (Test-HelperPathShape $exe) -or (Split-Path -Leaf $exe) -ne 'mysqld.exe') { throw 'service_image: the service does not run mysqld.exe' }
    if (-not (Test-HelperPathShape $ini) -or -not (Test-Path -LiteralPath $ini -PathType Leaf)) { throw 'service_ini: the service has no --defaults-file my.ini' }
    if ($TestMode -and (-not (Test-HelperUnderTest $exe) -or -not (Test-HelperUnderTest $ini))) { throw 'test mode: the fake service points outside -TestRoot' }
    $opts = Get-IniOptions ([System.IO.File]::ReadAllText($ini))
    $basedir = Split-Path -Parent (Split-Path -Parent $exe)
    if ($opts.Contains('basedir') -and ($opts['basedir'] -is [string])) { $basedir = ([string]$opts['basedir'] -replace '/', '\').TrimEnd('\') }
    $datadir = Join-Path $basedir 'data'
    if ($opts.Contains('datadir') -and ($opts['datadir'] -is [string])) { $datadir = ([string]$opts['datadir'] -replace '/', '\').TrimEnd('\') }
    if (-not (Test-HelperPathShape $datadir) -or -not (Test-HelperPathShape $basedir)) { throw 'datadir: my.ini basedir / datadir are not absolute paths' }
    $leaf = Split-Path -Leaf $datadir
    $parent = Split-Path -Parent $datadir
    if ($leaf -notmatch '^[A-Za-z0-9._-]{1,64}$' -or -not $parent -or $parent.Length -le 3) { throw "datadir: refusing [$datadir] (a drive root or an unusual name)" }
    if ($datadir -ieq $basedir -or $basedir.StartsWith($datadir + '\', [System.StringComparison]::OrdinalIgnoreCase)) { throw 'datadir: the data folder holds the MySQL program' }
    if ($TestMode -and -not (Test-HelperUnderTest $datadir)) { throw 'test mode: the data folder is outside -TestRoot' }
    return @{ Service = $s; Exe = $exe; Ini = $ini; Basedir = $basedir; Datadir = $datadir; Parent = $parent; Leaf = $leaf }
}

# The helper changes the data folder / my.ini / runs mysqld only when nobody but the administrators can change them.
function Assert-HelperDataProtected($L, [switch]$RunsMysqld) {
    $r = Get-HelperUnprotected $L.Ini 'object'
    if (-not $r) { $r = Get-HelperUnprotected $L.Parent 'object' }
    if (-not $r) { $r = Get-HelperAncestorsUnprotected $L.Parent }
    if (-not $r -and (Test-Path -LiteralPath $L.Datadir)) { $r = Get-HelperUnprotected $L.Datadir 'anchor' }
    if (-not $r -and $RunsMysqld) {
        $r = Get-HelperUnprotected $L.Exe 'object'
        if (-not $r) { $r = Get-HelperUnprotected (Split-Path -Parent $L.Exe) 'object' }
        if (-not $r) { $r = Get-HelperUnprotected $L.Basedir 'object' }
    }
    if ($r) { throw ('not_protected: ' + $r + ' - run the Bingoo Edge setup once as administrator') }
}

function Start-HelperMySql {
    $s = Get-HelperService
    if ($s.State -eq 'missing') { throw ('service_missing: ' + $cfg.Service) }
    if ($s.State -eq 'running') { return 'running' }
    if ($TestMode) {
        Write-HelperCall ('service-start ' + $cfg.Service)
        Set-HelperFake (Join-Path $TestRoot 'fake\service.json') 'state' 'running'
        return 'running'
    }
    [void](Invoke-HelperNative (Join-Path $Sys32 'sc.exe') ('start "' + $cfg.Service + '"') 30)
    $deadline = (Get-Date).AddSeconds(60)
    do {
        $st = (Get-HelperService).State
        if ($st -eq 'running') { return $st }
        Start-Sleep -Milliseconds 1000
    } while ((Get-Date) -lt $deadline)
    return (Get-HelperService).State
}

# Stop BingooEdgeMySQL; a wedged mysqld (corrupt page, hung shutdown) is ended by the PID the service manager names, only.
function Stop-HelperMySql {
    $s = Get-HelperService
    if ($s.State -eq 'missing' -or $s.State -eq 'stopped') { return @{ State = $s.State; Killed = $false } }
    if ($TestMode) {
        Write-HelperCall ('service-stop ' + $cfg.Service)
        $f = Join-Path $TestRoot 'fake\service.json'
        if (Get-Prop (Read-HelperJson $f) 'stop_hangs' $false) {
            Write-HelperCall ('taskkill /PID ' + $s.ProcId + ' /T /F')
        }
        Set-HelperFake $f 'state' 'stopped'
        return @{ State = 'stopped'; Killed = [bool](Get-Prop (Read-HelperJson $f) 'stop_hangs' $false) }
    }
    [void](Invoke-HelperNative (Join-Path $Sys32 'sc.exe') ('stop "' + $cfg.Service + '"') 30)
    $deadline = (Get-Date).AddSeconds(90)
    do {
        if ((Get-HelperService).State -eq 'stopped') { return @{ State = 'stopped'; Killed = $false } }
        Start-Sleep -Milliseconds 1000
    } while ((Get-Date) -lt $deadline)
    $killed = $false
    if ($s.ProcId -gt 0) {
        $proc = $null
        try { $proc = [System.Diagnostics.Process]::GetProcessById($s.ProcId) } catch { $proc = $null }
        if ($proc -and $proc.ProcessName -ieq 'mysqld') {
            [void](Invoke-HelperNative (Join-Path $Sys32 'taskkill.exe') ('/PID ' + $s.ProcId + ' /T /F') 30)
            $killed = $true
        }
    }
    $deadline = (Get-Date).AddSeconds(15)
    do {
        $st = (Get-HelperService).State
        if ($st -eq 'stopped') { break }
        Start-Sleep -Milliseconds 1000
    } while ((Get-Date) -lt $deadline)
    return @{ State = $st; Killed = $killed }
}

# ---- my.ini durability (the same rules as App\Services\Edge\SelfHeal\EdgeMySqlIni) -----------------------------------------
function ConvertTo-IniKey([string]$k) {
    $k = $k.Trim().ToLowerInvariant()
    $k = [regex]::Replace($k, '^loose[-_]', '')
    return $k.Replace('-', '_')
}

function Split-IniLine([string]$t) {
    $t = [regex]::Replace($t, '\s+#.*$', '')
    $i = $t.IndexOf('=')
    if ($i -ge 0) { return , @((ConvertTo-IniKey $t.Substring(0, $i)), $t.Substring($i + 1).Trim().Trim([char[]]@([char]34, [char]39))) }
    return , @((ConvertTo-IniKey $t), $true)
}

function Get-IniOptions([string]$content) {
    $out = [ordered]@{}
    $section = $null
    foreach ($line in [regex]::Split($content, "\r\n|\n|\r")) {
        $t = $line.Trim()
        if ($t -eq '' -or $t[0] -eq [char]'#' -or $t[0] -eq [char]';' -or $t[0] -eq [char]'!') { continue }
        if ($t -match '^\[([^\]]+)\]') { $section = $Matches[1].Trim().ToLowerInvariant(); continue }
        if ($IniSections -notcontains $section) { continue }
        $kv = Split-IniLine $t
        $out[$kv[0]] = $kv[1]
    }
    return $out
}

function Get-IniHave($v) {
    if ($null -eq $v) { return $null }
    if ($v -is [bool]) { return 'ON' }
    return [string]$v
}

function Get-IniBinlogMode($opts) {
    if ($opts.Contains('skip_log_bin') -or $opts.Contains('disable_log_bin')) { return 'off' }
    if ($opts.Contains('log_bin')) {
        $v = $opts['log_bin']
        if (($v -is [bool]) -or (@('0', 'off') -notcontains ([string]$v).ToLowerInvariant())) { return 'explicit' }
        return 'off'
    }
    return 'default'
}

function Get-IniRequired($opts) {
    $req = [ordered]@{ 'innodb_flush_log_at_trx_commit' = '1'; 'innodb_doublewrite' = 'ON'; 'innodb_flush_method' = 'unbuffered' }
    if ((Get-IniBinlogMode $opts) -eq 'off') { $req['skip_log_bin'] = 'ON' } else { $req['sync_binlog'] = '1' }
    return $req
}

function Test-IniSatisfies([string]$key, $have, [string]$want) {
    if ($null -eq $have) { return $false }
    $h = ([string]$have).Trim([char[]]@([char]32, [char]9, [char]34, [char]39)).ToLowerInvariant()
    if ($key -eq 'innodb_doublewrite') { return (@('on', '1', 'true', 'detect_and_recover') -contains $h) }
    if ($key -eq 'skip_log_bin') { return $true }
    return ($h -eq $want.ToLowerInvariant())
}

function Get-IniRender([string]$key, [string]$want) {
    if ($key -eq 'skip_log_bin') { return 'skip-log-bin' }
    return ($key + '=' + $want)
}

function Set-IniDurability([string]$content) {
    if ($content -notmatch '(?mi)^\s*\[mysqld\]\s*$') { return @{ Changed = $false; Content = $content; Error = 'NO_MYSQLD_SECTION: the option file has no [mysqld] section.'; MissingBefore = @() } }
    $eol = "`n"
    if ($content.Contains("`r`n")) { $eol = "`r`n" }
    $rows = New-Object System.Collections.Generic.List[string]
    foreach ($r in [regex]::Split($content, "\r\n|\n|\r")) { $rows.Add($r) }
    $trailing = ($rows.Count -gt 0 -and $rows[$rows.Count - 1] -eq '')
    if ($trailing) { $rows.RemoveAt($rows.Count - 1) }
    $opts = Get-IniOptions $content
    $required = Get-IniRequired $opts
    $missingBefore = @()
    foreach ($k in $required.Keys) {
        $have = $null
        if ($opts.Contains($k)) { $have = Get-IniHave $opts[$k] }
        if (-not (Test-IniSatisfies $k $have $required[$k])) { $missingBefore += $k }
    }
    $done = @{}
    $section = $null
    $mysqldEnd = -1
    $firstMysqld = -1
    for ($i = 0; $i -lt $rows.Count; $i++) {
        $t = $rows[$i].Trim()
        if ($t -match '^\[([^\]]+)\]') {
            if ($firstMysqld -ge 0 -and $mysqldEnd -lt 0) { $mysqldEnd = $i }
            $section = $Matches[1].Trim().ToLowerInvariant()
            if ($section -eq 'mysqld' -and $firstMysqld -lt 0) { $firstMysqld = $i }
            continue
        }
        if ($t -eq '' -or $t[0] -eq [char]'#' -or $t[0] -eq [char]';' -or $IniSections -notcontains $section) { continue }
        $kv = Split-IniLine $t
        if (-not $required.Contains($kv[0])) { continue }
        if (-not (Test-IniSatisfies $kv[0] (Get-IniHave $kv[1]) $required[$kv[0]])) { $rows[$i] = Get-IniRender $kv[0] $required[$kv[0]] }
        $done[$kv[0]] = $true
    }
    $insert = New-Object System.Collections.Generic.List[string]
    foreach ($k in $required.Keys) { if (-not $done.ContainsKey($k)) { $insert.Add((Get-IniRender $k $required[$k])) } }
    if ($insert.Count -gt 0) {
        $insert.Insert(0, $IniMarker)
        $at = $mysqldEnd
        if ($at -lt 0) { $at = $rows.Count }
        while ($at -gt 0 -and $rows[$at - 1].Trim() -eq '' -and ($at - 1) -gt $firstMysqld) { $at-- }
        $rows.InsertRange($at, $insert)
    }
    $new = [string]::Join($eol, $rows.ToArray())
    if ($trailing) { $new += $eol }
    return @{ Changed = ($new -cne $content); Content = $new; Error = $null; MissingBefore = $missingBefore }
}

# ---- files holding a secret ----------------------------------------------------------------------------------------------
function Set-HelperAcl([string]$path, [string]$mode) {
    $icacls = Join-Path $Sys32 'icacls.exe'
    if ($mode -eq 'secret') { $a = '"' + $path + '" /inheritance:r /grant:r *S-1-5-18:F *S-1-5-32-544:F' }
    else { $a = '"' + $path + '" /inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F' }
    $r = Invoke-HelperNative $icacls $a 120
    if ($r.Code -ne 0) { throw ("acl_failed: could not restrict $path to SYSTEM + Administrators (icacls " + $r.Code + ')') }
}

# Create the file EMPTY, restrict it to SYSTEM + Administrators, only then write the secret into it.
function Write-HelperSecretFile([string]$path, [string]$text) {
    if (Test-Path -LiteralPath $path) {
        if (Test-HelperReparse $path) { throw "secret_file: $path is a link - refusing" }
        [System.IO.File]::Delete($path)
    }
    $fs = New-Object System.IO.FileStream($path, [System.IO.FileMode]::CreateNew, [System.IO.FileAccess]::Write, [System.IO.FileShare]::None)
    $fs.Dispose()
    Set-HelperAcl $path 'secret'
    [System.IO.File]::WriteAllText($path, $text, (New-Object System.Text.ASCIIEncoding))
}

function Remove-HelperSecretFile([string]$path) {
    try {
        if (Test-Path -LiteralPath $path -PathType Leaf) {
            $len = (Get-Item -LiteralPath $path -Force).Length
            [System.IO.File]::WriteAllBytes($path, (New-Object byte[] ([int]$len)))
            [System.IO.File]::Delete($path)
        }
    } catch { Write-HelperLog 'could not remove a one-time init file' }
}

function New-HelperPassword([int]$len) {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'   # 57 characters
    $rng = New-Object System.Security.Cryptography.RNGCryptoServiceProvider
    $sb = New-Object System.Text.StringBuilder
    $buf = New-Object byte[] 1
    while ($sb.Length -lt $len) {
        $rng.GetBytes($buf)
        $b = [int]$buf[0]
        if ($b -lt 228) { [void]$sb.Append($alphabet[$b % 57]) }   # 228 = 4 x 57: no modulo bias
    }
    $rng.Dispose()
    return $sb.ToString()
}

# The Edge DB settings from appliance.env (the installer's quoting: '...' literal, "..." with \\ and \" escapes).
function Read-HelperApplianceEnv([string]$path) {
    $h = @{}
    foreach ($line in [System.IO.File]::ReadAllLines($path)) {
        if ($line -notmatch '^\s*(EDGE_DB_[A-Z]+)\s*=(.*)$') { continue }
        $k = $Matches[1]
        $v = $Matches[2].Trim()
        if ($v.Length -ge 2 -and $v.StartsWith("'") -and $v.EndsWith("'")) { $v = $v.Substring(1, $v.Length - 2) }
        elseif ($v.Length -ge 2 -and $v.StartsWith('"') -and $v.EndsWith('"')) { $v = [regex]::Replace($v.Substring(1, $v.Length - 2), '\\(["\\])', '$1') }
        else { $v = [regex]::Replace($v, '\s+#.*$', '') }
        $h[$k] = $v
    }
    return $h
}

function ConvertTo-SqlText([string]$s) { return $s.Replace('\', '\\').Replace("'", "''") }

function Remove-HelperTree([string]$path) {
    if (-not (Test-Path -LiteralPath $path)) { return }
    if (Test-HelperReparse $path) { [System.IO.Directory]::Delete($path, $false); return }   # a link: remove the link only
    if ($TestMode) {
        Write-HelperCall ('rmdir /s /q ' + $path)
        [System.IO.Directory]::Delete($path, $true)
        return
    }
    [void](Invoke-HelperNative (Join-Path $Sys32 'cmd.exe') ('/d /c rmdir /s /q "' + $path + '"') 900)
}

function Invoke-HelperMysqldInit($L, [string]$initFile) {
    if ($TestMode) {
        $lines = @([System.IO.File]::ReadAllLines($initFile) | Where-Object { $_.Trim() -ne '' })
        $rootFirst = ($lines.Count -gt 0 -and $lines[0].StartsWith("ALTER USER 'root'@'localhost' IDENTIFIED BY '"))
        Write-HelperCall ('mysqld --initialize-insecure (fake) statements=' + $lines.Count + ' root_first=' + $rootFirst + ' init_file=' + $initFile)
        foreach ($stmt in $lines) { Write-HelperCall ('  sql: ' + [regex]::Replace($stmt, "IDENTIFIED BY '(?:[^']|'')*'", "IDENTIFIED BY '***'")) }
        if (Get-Prop (Read-HelperJson (Join-Path $TestRoot 'fake\service.json')) 'init_fails' $false) { return @{ Code = 1; Out = '[ERROR] [MY-013236] fake' } }
        New-Item -ItemType Directory -Force -Path (Join-Path $L.Datadir 'mysql') | Out-Null
        [System.IO.File]::WriteAllText((Join-Path $L.Datadir 'ibdata1'), 'fake', $Utf8)
        return @{ Code = 0; Out = '' }
    }
    $a = '--defaults-file="' + $L.Ini + '" --initialize-insecure --init-file="' + $initFile + '" --console'
    return (Invoke-HelperNative $L.Exe $a 900 $L.Basedir)
}

function Read-HelperState {
    $f = Join-Path $HelperDir 'state.json'
    if (-not (Test-Path -LiteralPath $f)) { return $null }
    try { return (Read-HelperJson $f) } catch { return $null }
}

function Write-HelperState($o) {
    [System.IO.File]::WriteAllText((Join-Path $HelperDir 'state.json'), ($o | ConvertTo-Json -Compress), $Utf8)
}

# ---- the actions ---------------------------------------------------------------------------------------------------------
function Invoke-ActionMySqlStatus {
    $s = Get-HelperService
    $rec = $null
    if ($s.State -ne 'missing') { $rec = Get-HelperRecoveryConfigured }
    return @{ state = $s.State; recovery_configured = $rec }
}

function Invoke-ActionMySqlStart {
    $st = Start-HelperMySql
    if ($st -ne 'running' -and $st -ne 'pending') { throw ("start_failed: MySQL is $st after the start") }
    return @{ state = $st }
}

function Invoke-ActionMySqlStop {
    $r = Stop-HelperMySql
    return @{ state = $r.State; killed = $r.Killed }
}

function Invoke-ActionSuspendRecovery {
    if ((Get-HelperService).State -eq 'missing') { throw ('service_missing: ' + $cfg.Service) }
    $sc = Join-Path $Sys32 'sc.exe'
    $r = Invoke-HelperNative $sc ('failure "' + $cfg.Service + '" reset= 0 actions= ""') 20
    if ($TestMode) { Set-HelperFake (Join-Path $TestRoot 'fake\service.json') 'recovery' 'suspended' }
    if ($r.Code -ne 0) { throw ('sc_failed: sc failure exited ' + $r.Code) }
    return @{ recovery_configured = $false }
}

function Invoke-ActionRestoreRecovery {
    if ((Get-HelperService).State -eq 'missing') { throw ('service_missing: ' + $cfg.Service) }
    $sc = Join-Path $Sys32 'sc.exe'
    $r = Invoke-HelperNative $sc ('failure "' + $cfg.Service + '" reset= ' + $FailureResetSeconds + ' actions= ' + $FailureActions) 20
    [void](Invoke-HelperNative $sc ('failureflag "' + $cfg.Service + '" 1') 20)
    if ($TestMode) { Set-HelperFake (Join-Path $TestRoot 'fake\service.json') 'recovery' 'configured' }
    if ($r.Code -ne 0) { throw ('sc_failed: sc failure exited ' + $r.Code) }
    return @{ recovery_configured = $true }
}

function Invoke-ActionEnsureDurability {
    $L = Get-HelperLayout
    $why = Get-HelperUnprotected $L.Ini 'object'
    if (-not $why) { $why = Get-HelperUnprotected (Split-Path -Parent $L.Ini) 'object' }
    if ($why) { throw ('not_protected: ' + $why + ' - run the Bingoo Edge setup once as administrator') }
    $content = [System.IO.File]::ReadAllText($L.Ini)
    $a = Set-IniDurability $content
    if ($a.Error) { throw $a.Error }
    $restarted = $false
    if ($a.Changed) {
        Copy-Item -LiteralPath $L.Ini -Destination ($L.Ini + '.bak-' + (Get-Date).ToString('yyyyMMddHHmmss')) -Force
        [System.IO.File]::WriteAllText($L.Ini, $a.Content, $Utf8)
        if ((Get-HelperService).State -eq 'running') {
            $stop = Stop-HelperMySql
            if ($stop.State -ne 'stopped') { throw 'restart_failed: MySQL did not stop to load the new my.ini' }
            [void](Start-HelperMySql)
            $restarted = $true
        }
    }
    return @{ changed = [bool]$a.Changed; missing_before = @($a.MissingBefore); restarted = $restarted; ini = $L.Ini }
}

function Invoke-ActionMoveAside {
    $L = Get-HelperLayout
    Assert-HelperDataProtected $L
    if (-not (Test-Path -LiteralPath $L.Datadir)) {
        # moved already (the self-heal lost power before it recorded the answer)? Answer the folder moved in the last day.
        $st = Read-HelperState
        $last = [string](Get-Prop $st 'last_move' '')
        $at = [string](Get-Prop $st 'moved_at' '')
        if ($last -and $at -and (Test-Path -LiteralPath $last -PathType Container)) {
            $when = [DateTime]::MinValue
            if ([DateTime]::TryParse($at, [Globalization.CultureInfo]::InvariantCulture, [Globalization.DateTimeStyles]::AdjustToUniversal, [ref]$when) -and ((Get-Date).ToUniversalTime() - $when).TotalHours -lt 24) {
                return @{ broken_path = $last; resumed = $true }
            }
        }
        return @{ missing = $true }
    }
    $stop = Stop-HelperMySql
    if ($stop.State -ne 'stopped' -and $stop.State -ne 'missing') { throw ('mysql_not_stopped: MySQL is ' + $stop.State + ' - the data folder was not moved') }
    $stamp = (Get-Date).ToString('yyyyMMddHHmmss')
    $dest = Join-Path $L.Parent ($L.Leaf + '-broken-' + $stamp)
    $n = 2
    while (Test-Path -LiteralPath $dest) {
        if ($n -gt 99) { throw 'move_failed: no free broken-folder name' }
        $dest = Join-Path $L.Parent ($L.Leaf + '-broken-' + $stamp + '-' + $n)
        $n++
    }
    Write-HelperState @{ pending_move = $dest; last_move = [string](Get-Prop (Read-HelperState) 'last_move' ''); moved_at = [string](Get-Prop (Read-HelperState) 'moved_at' '') }
    if ($TestMode) { Write-HelperCall ('move ' + $L.Datadir + ' -> ' + $dest) }
    $ok = $false
    for ($i = 0; $i -lt 20 -and -not $ok; $i++) {
        try { [System.IO.Directory]::Move($L.Datadir, $dest); $ok = $true } catch { Start-Sleep -Milliseconds 500 }   # a handle closes a moment after mysqld ends
    }
    if (-not $ok) { throw 'move_failed: the data folder could not be renamed (still in use)' }
    Write-HelperState @{ pending_move = $null; last_move = $dest; moved_at = (Get-UtcStamp) }
    return @{ broken_path = $dest; killed = $stop.Killed }
}

function Invoke-ActionInitialize {
    $L = Get-HelperLayout
    Assert-HelperDataProtected $L -RunsMysqld
    $s = Get-HelperService
    if ($s.State -ne 'stopped') { throw ('mysql_running: MySQL is ' + $s.State + ' - stop it (move the data folder aside) first') }
    $marker = $L.Datadir + '.initializing'
    if (Test-Path -LiteralPath $L.Datadir) {
        if (-not (Test-Path -LiteralPath $marker -PathType Leaf)) { throw ('datadir_exists: ' + $L.Datadir + ' exists and was not started by this helper - refusing to touch it') }
        Remove-HelperTree $L.Datadir   # a half-built folder of this helper's own earlier attempt (power cut mid-initialise)
        if (Test-Path -LiteralPath $L.Datadir) { throw ('datadir_exists: the half-built ' + $L.Datadir + ' could not be removed') }
    }
    $why = Get-HelperUnprotected $cfg.ApplianceEnv 'object'
    if ($why) { throw ('not_protected: ' + $why) }
    $envv = Read-HelperApplianceEnv $cfg.ApplianceEnv
    $db = [string]$envv['EDGE_DB_DATABASE']; $user = [string]$envv['EDGE_DB_USERNAME']; $pw = [string]$envv['EDGE_DB_PASSWORD']
    if ($db -notmatch '^[A-Za-z0-9_]{1,64}$') { throw 'appliance_env: EDGE_DB_DATABASE is missing or unusual' }
    if ($user -notmatch '^[A-Za-z0-9_.-]{1,32}$') { throw 'appliance_env: EDGE_DB_USERNAME is missing or unusual' }
    if ($pw.Length -lt 1 -or $pw.Length -gt 200 -or $pw -match '[\x00-\x1F]') { throw 'appliance_env: EDGE_DB_PASSWORD is missing or unusual' }
    [System.IO.File]::WriteAllText($marker, (Get-UtcStamp), $Utf8)
    $isRoot = ($user -ieq 'root')
    $rootPw = $pw
    if (-not $isRoot) {
        $rootPw = New-HelperPassword 28
        Write-HelperSecretFile $cfg.SelfHealEnv ("# Bingoo Edge self-heal: MySQL root of the rebuilt data folder (SYSTEM + Administrators only)`r`n" +
            'MYSQL_ROOT_PASSWORD=' + $rootPw + "`r`nMYSQL_ROOT_SET_AT=" + (Get-UtcStamp) + "`r`nMYSQL_DATADIR=" + $L.Datadir + "`r`n")
    }
    $bt = [string][char]96
    # (each line built in parentheses: in PowerShell the comma binds tighter than +)
    $lines = New-Object System.Collections.Generic.List[string]
    $lines.Add(("ALTER USER 'root'@'localhost' IDENTIFIED BY '" + (ConvertTo-SqlText $rootPw) + "';"))
    $lines.Add(("CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY '" + (ConvertTo-SqlText $rootPw) + "';"))
    $lines.Add("GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;")
    $lines.Add(('CREATE DATABASE IF NOT EXISTS ' + $bt + $db + $bt + ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'))
    if (-not $isRoot) {
        $brokenPattern = $db.Substring(0, [Math]::Min(40, $db.Length)).Replace('_', '\_') + '\_broken\_%'
        foreach ($h in @('127.0.0.1', 'localhost')) {
            $lines.Add(("CREATE USER IF NOT EXISTS '" + (ConvertTo-SqlText $user) + "'@'" + $h + "' IDENTIFIED BY '" + (ConvertTo-SqlText $pw) + "';"))
            $lines.Add(('GRANT ALL PRIVILEGES ON ' + $bt + $db + $bt + ".* TO '" + (ConvertTo-SqlText $user) + "'@'" + $h + "';"))
            $lines.Add(('GRANT ALL PRIVILEGES ON ' + $bt + $brokenPattern + $bt + ".* TO '" + (ConvertTo-SqlText $user) + "'@'" + $h + "';"))
        }
    }
    $lines.Add('FLUSH PRIVILEGES;')
    $private = Join-Path $HelperDir 'private'
    if (-not (Test-Path -LiteralPath $private)) { New-Item -ItemType Directory -Path $private -Force | Out-Null }
    Set-HelperAcl $private 'folder'
    $initFile = Join-Path $private ('init-' + [guid]::NewGuid().ToString('N') + '.sql')
    $r = $null
    try {
        Write-HelperSecretFile $initFile (($lines -join "`n") + "`n")
        $lines = $null; $pw = $null; $rootPw = $null
        $r = Invoke-HelperMysqldInit $L $initFile
    } finally {
        Remove-HelperSecretFile $initFile
    }
    if ($r.Code -ne 0 -or ([string]$r.Out) -match '\[ERROR\]') {
        # never echo mysqld's text (an init-file error can quote the SQL): the MY- codes only
        $codes = @([regex]::Matches([string]$r.Out, 'MY-\d{6}') | ForEach-Object { $_.Value } | Select-Object -Unique -First 5) -join ','
        throw ('initialize_failed: mysqld --initialize exited ' + $r.Code + $(if ($codes) { ' (' + $codes + ')' } else { '' }))
    }
    if (-not (Test-Path -LiteralPath $L.Datadir -PathType Container)) { throw 'initialize_failed: mysqld did not create the data folder' }
    Set-HelperAcl $L.Datadir 'folder'   # the data: SYSTEM + Administrators only
    Remove-Item -LiteralPath $marker -Force
    $out = @{ initialized = $true; datadir = $L.Datadir; root_password_file = $null }
    if (-not $isRoot) { $out.root_password_file = $cfg.SelfHealEnv }
    return $out
}

function Invoke-ActionPruneBroken([string[]]$names) {
    $L = Get-HelperLayout
    Assert-HelperDataProtected $L
    $pattern = '^' + [regex]::Escape($L.Leaf) + '-broken-\d{14}(-\d{1,3})?$'
    $onDisk = @(Get-ChildItem -LiteralPath $L.Parent -Directory -Force | Where-Object { $_.Name -match $pattern } | Sort-Object Name -Descending | ForEach-Object { $_.Name })
    $protected = @($onDisk | Select-Object -First $cfg.KeepBroken)
    $deleted = @(); $kept = @(); $refused = @()
    foreach ($n in $names) {
        if ($n -notmatch $pattern) { $refused += $n; continue }
        if ($protected -contains $n) { $kept += $n; continue }
        $p = Join-Path $L.Parent $n
        if (-not (Test-Path -LiteralPath $p)) { $deleted += $n; continue }   # gone already
        if (-not (Test-Path -LiteralPath $p -PathType Container) -or (Test-HelperReparse $p)) { $refused += $n; continue }
        Remove-HelperTree $p
        if (-not (Test-Path -LiteralPath $p)) { $deleted += $n } else { $kept += $n }
    }
    return @{ deleted = @($deleted); kept = @($kept); refused = @($refused) }
}

function Get-HelperTask([string]$name) {
    $svc = New-Object -ComObject 'Schedule.Service'
    $svc.Connect()
    try { return $svc.GetFolder('\').GetTask($name) } catch { return $null }
}

function Invoke-ActionWriters([bool]$stop) {
    $done = @(); $missing = @()
    foreach ($n in $cfg.Writers) {
        if ($TestMode) {
            $fake = Join-Path $TestRoot 'fake\tasks.json'
            $t = $null
            if (Test-Path -LiteralPath $fake) { $t = Get-Prop (Read-HelperJson $fake) $n $null }
            if ($null -eq $t) { $missing += $n; continue }
            if ($stop) { Write-HelperCall ('task-stop ' + $n); Write-HelperCall ('task-disable ' + $n); Set-HelperFake $fake $n 'Disabled' }
            else { Write-HelperCall ('task-enable ' + $n); Write-HelperCall ('task-run ' + $n); Set-HelperFake $fake $n 'Running' }
            $done += $n
            continue
        }
        $t = Get-HelperTask $n
        if ($null -eq $t) { $missing += $n; continue }
        if ($stop) {
            try { $t.Stop(0) } catch { }
            $t.Enabled = $false
        } else {
            $t.Enabled = $true
            [void]$t.Run($null)
        }
        $done += $n
    }
    if ($stop) { return @{ stopped = @($done); missing = @($missing) } }
    return @{ started = @($done); missing = @($missing) }
}

function Invoke-HelperAction([string]$action, $params) {
    switch ($action) {
        'mysql.status' { return (Invoke-ActionMySqlStatus) }
        'mysql.start' { return (Invoke-ActionMySqlStart) }
        'mysql.stop' { return (Invoke-ActionMySqlStop) }
        'mysql.suspend_recovery' { return (Invoke-ActionSuspendRecovery) }
        'mysql.restore_recovery' { return (Invoke-ActionRestoreRecovery) }
        'mysql.ensure_durability' { return (Invoke-ActionEnsureDurability) }
        'datadir.move_aside' { return (Invoke-ActionMoveAside) }
        'datadir.initialize' { return (Invoke-ActionInitialize) }
        'datadir.prune_broken' { return (Invoke-ActionPruneBroken $params['names']) }
        'tasks.stop_writers' { return (Invoke-ActionWriters $true) }
        'tasks.start_writers' { return (Invoke-ActionWriters $false) }
    }
    throw "unknown action: $action"
}

# ---- the protocol --------------------------------------------------------------------------------------------------------
# Atomic: a NEW temp file (never an existing name: a planted link fails CreateNew), flushed, then moved onto the final name.
function Write-HelperAtomic([string]$dir, [string]$finalName, [string]$text) {
    $final = Join-Path $dir $finalName
    $tmp = Join-Path $dir ('.' + $finalName + '.' + [guid]::NewGuid().ToString('N') + '.tmp')
    $bytes = $Utf8.GetBytes($text)
    $fs = New-Object System.IO.FileStream($tmp, [System.IO.FileMode]::CreateNew, [System.IO.FileAccess]::Write, [System.IO.FileShare]::None)
    try { $fs.Write($bytes, 0, $bytes.Length); $fs.Flush($true) } finally { $fs.Dispose() }
    try {
        if ([System.IO.File]::Exists($final)) { [System.IO.File]::Delete($final) }
        [System.IO.File]::Move($tmp, $final)
    } catch {
        try { [System.IO.File]::Delete($tmp) } catch { }
        throw
    }
}

function Send-HelperResponse([string]$id, [bool]$ok, $result, $err) {
    if ($null -eq $result) { $result = @{} }
    $o = [ordered]@{ v = 1; id = $id; ok = $ok; result = $result; error = (Get-HelperSafeText $err); finished_at = (Get-UtcStamp) }
    try { Write-HelperAtomic $cfg.Ipc ('response-' + $id + '.json') ($o | ConvertTo-Json -Depth 6 -Compress) }
    catch { Write-HelperLog ('could not write the response ' + $id + ': ' + (Get-HelperSafeText $_.Exception.Message)) }
}

function Write-HelperStatus([string]$busy = '', [string]$refused = '') {
    $o = [ordered]@{
        v = 1; pid = $PID; version = $HelperVersion; started_at = $script:StartedAt; beat_at = (Get-UtcStamp)
        acl_ok = (-not $refused); refused = $(if ($refused) { Get-HelperSafeText $refused } else { $null }); busy = $(if ($busy) { $busy } else { $null })
        last_action = $script:LastAction; last_action_at = $script:LastActionAt; test_mode = [bool]$TestMode
    }
    try { Write-HelperAtomic $cfg.Ipc 'helper-status.json' ($o | ConvertTo-Json -Compress) } catch { }
}

function Get-HelperRequestTime($s) {
    if ($s -is [DateTime]) { return $s.ToUniversalTime() }
    if (-not ($s -is [string])) { return $null }
    $d = [DateTime]::MinValue
    $styles = [Globalization.DateTimeStyles]::AssumeUniversal -bor [Globalization.DateTimeStyles]::AdjustToUniversal
    if ([DateTime]::TryParseExact($s, "yyyy-MM-dd'T'HH:mm:ss'Z'", [Globalization.CultureInfo]::InvariantCulture, $styles, [ref]$d)) { return $d }
    return $null
}

function Invoke-HelperRequest($f) {
    $id = $null
    if ($f.Name -match '^request-([A-Za-z0-9-]{8,64})\.json$') { $id = $Matches[1] }
    $isLink = ([int]($f.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0)
    if (-not $id -or $isLink) {
        try { [System.IO.File]::Delete($f.FullName) } catch { }
        Write-HelperLog ('discarded a request file: ' + $(if ($isLink) { 'it is a link' } else { 'bad name' }))
        return
    }
    $size = $f.Length
    $raw = $null
    if ($size -le $MaxRequestBytes) { try { $raw = [System.IO.File]::ReadAllText($f.FullName) } catch { $raw = $null } }
    try { [System.IO.File]::Delete($f.FullName) } catch { Write-HelperLog "could not take request $id"; return }   # = picked up
    if ($size -gt $MaxRequestBytes) { Send-HelperResponse $id $false $null 'invalid request: too large'; return }
    if ($null -eq $raw) { Send-HelperResponse $id $false $null 'invalid request: unreadable'; return }
    if ($raw.Length -gt 0 -and $raw[0] -eq [char]0xFEFF) { $raw = $raw.Substring(1) }
    $req = $null
    try { $req = ConvertFrom-Json -InputObject $raw } catch { $req = $null }
    if ($null -eq $req -or -not ($req -is [System.Management.Automation.PSCustomObject])) { Send-HelperResponse $id $false $null 'invalid request: not a JSON object'; return }
    $at = Get-HelperRequestTime (Get-Prop $req 'requested_at')
    if ($null -eq $at) { Send-HelperResponse $id $false $null 'invalid request: requested_at'; return }
    $age = ((Get-Date).ToUniversalTime() - $at).TotalSeconds
    if ($age -gt $StaleSeconds -or $age -lt (-1 * $FutureSeconds)) {
        Write-HelperLog ("discarded stale request $id (age " + [int]$age + ' s), not answered')
        return
    }
    $v = Get-Prop $req 'v'
    if (-not ($v -is [int]) -or $v -ne 1) { Send-HelperResponse $id $false $null 'invalid request: v'; return }
    $rid = Get-Prop $req 'id'
    if (-not ($rid -is [string]) -or $rid -cne $id) { Send-HelperResponse $id $false $null 'invalid request: id'; return }
    $action = Get-Prop $req 'action'
    if (-not ($action -is [string]) -or ($Actions -cnotcontains $action)) {
        Write-HelperLog ("refused request " + $id + ": unknown action")
        Send-HelperResponse $id $false $null 'unknown action'
        return
    }
    $allowed = @($BaseKeys)
    if ($ActionParams.ContainsKey($action)) { $allowed += $ActionParams[$action] }
    foreach ($k in $req.PSObject.Properties.Name) {
        if ($allowed -cnotcontains $k) { Send-HelperResponse $id $false $null 'invalid request: unexpected key'; return }   # request text is never echoed
    }
    $params = @{}
    if ($action -eq 'datadir.prune_broken') {
        $names = $null
        if ($req.PSObject.Properties['names']) { $names = $req.PSObject.Properties['names'].Value }   # not via a function: a return unrolls a 1-item array
        if (-not ($names -is [System.Array]) -or $names.Count -lt 1 -or $names.Count -gt 10) { Send-HelperResponse $id $false $null 'invalid request: names'; return }
        $clean = @()
        foreach ($n in $names) {
            if (-not ($n -is [string]) -or $n -notmatch '^[A-Za-z0-9._-]{1,80}$' -or $n -match '^\.+$') { Send-HelperResponse $id $false $null 'invalid request: a name is not a plain folder name'; return }
            $clean += $n
        }
        $params['names'] = $clean
    }
    $script:LastAction = $action
    $script:LastActionAt = Get-UtcStamp
    Write-HelperStatus $action
    try {
        $result = Invoke-HelperAction $action $params
        Send-HelperResponse $id $true $result $null
        Write-HelperLog "$action ($id): ok"
    } catch {
        $err = Get-HelperSafeText $_.Exception.Message
        Send-HelperResponse $id $false $null $err
        Write-HelperLog "$action ($id): failed - $err"
    }
}

function Invoke-HelperRequests {
    $files = @(Get-ChildItem -LiteralPath $cfg.Ipc -Filter 'request-*' -Force -ErrorAction SilentlyContinue | Where-Object { -not $_.PSIsContainer } | Sort-Object Name)
    foreach ($f in $files) { Invoke-HelperRequest $f }
}

# Answers nobody collected (the caller gave up) and abandoned temp files.
function Remove-HelperLeftovers {
    $now = Get-Date
    foreach ($f in @(Get-ChildItem -LiteralPath $cfg.Ipc -Force -ErrorAction SilentlyContinue | Where-Object { -not $_.PSIsContainer })) {
        $age = ($now - $f.LastWriteTime).TotalSeconds
        if (($f.Name -like 'response-*.json' -and $age -gt 3600) -or ($f.Name -like '*.tmp' -and $age -gt $StaleSeconds)) {
            try { [System.IO.File]::Delete($f.FullName) } catch { }
        }
    }
}

# ---- main ----------------------------------------------------------------------------------------------------------------
try { $cfg = Read-HelperConfig } catch { Write-Output ('HELPER_CONFIG: ' + (Get-HelperSafeText $_.Exception.Message)); exit 2 }

$refusal = Get-HelperInstallUnprotected
if (-not $refusal) {
    $script:LogOk = $true
    $refusal = Get-HelperIpcAclUnprotected
}
if ($refusal) {
    if (-not (Get-HelperIpcProblem)) { Write-HelperStatus '' $refusal }
    Write-HelperLog ('REFUSED to run: ' + $refusal)
    Write-Output ('HELPER_REFUSED: ' + (Get-HelperSafeText $refusal))
    exit 3
}

# one helper at a time: an exclusive lock file in the protected helper folder (a name nobody else can create or hold)
$lock = $null
try { $lock = New-Object System.IO.FileStream((Join-Path $HelperDir 'helper.lock'), [System.IO.FileMode]::OpenOrCreate, [System.IO.FileAccess]::ReadWrite, [System.IO.FileShare]::None) }
catch { Write-Output 'HELPER_BUSY: another helper is running'; exit 0 }

Write-HelperLog ("started (pid $PID, version $HelperVersion" + $(if ($TestMode) { ', TEST MODE' } else { '' }) + ')')
$started = Get-Date
$lastAcl = Get-Date
$lastBeat = [DateTime]::MinValue
try {
    while ($true) {
        $problem = Get-HelperIpcProblem
        if ($problem) {
            if ($problem -ne $script:LastIpcProblem) { Write-HelperLog ('request folder not usable, not reading it: ' + $problem); $script:LastIpcProblem = $problem }
            if ($Once) { exit 4 }
            Start-Sleep -Seconds 10
            continue
        }
        $script:LastIpcProblem = $null
        if (((Get-Date) - $lastAcl).TotalSeconds -ge 300) {
            $lastAcl = Get-Date
            $u = Get-HelperInstallUnprotected
            if (-not $u) { $u = Get-HelperIpcAclUnprotected }
            if ($u) { Write-HelperLog ('REFUSED to go on: ' + $u); Write-HelperStatus '' $u; exit 3 }
        }
        Invoke-HelperRequests
        if (((Get-Date) - $lastBeat).TotalSeconds -ge 30 -or $Once) {
            Remove-HelperLeftovers
            Write-HelperStatus
            $lastBeat = Get-Date
        }
        if ($Once) { break }
        if ($MaxSeconds -gt 0 -and ((Get-Date) - $started).TotalSeconds -ge $MaxSeconds) { break }
        Start-Sleep -Milliseconds $cfg.PollMs
    }
} finally {
    if ($lock) { $lock.Dispose() }
}
exit 0
