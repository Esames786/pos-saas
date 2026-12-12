# EDGE 0.9.3 — runs the REAL wizard hosts functions against a temporary hosts file (never the PC's own). Writes result.json.
param([Parameter(Mandatory = $true)][string]$ModulePath, [Parameter(Mandatory = $true)][string]$Root)
$ErrorActionPreference = 'Stop'
Import-Module $ModulePath -Force -DisableNameChecking
$out = [ordered]@{}
$hosts = Join-Path $Root 'hosts'
$original = [string[]]@('# shop entries', '10.0.0.9  printer.local', '192.168.1.5  bingoo-edge.local')
[IO.File]::WriteAllLines($hosts, $original, [Text.Encoding]::ASCII)
$log = Join-Path $Root 'wizard.log'
$newCtx = { param($ip) @{ Headless = $false; Progress = $null; Answers = @{}; Lan = @{ Ip = $ip; Hostname = 'bingoo-edge.local' }; Done = (New-Object System.Collections.ArrayList); LogFile = $log; HostsPath = $hosts } }

# 1) the install's line replaces the old one, every other line kept; the rollback puts the old line back
$ctx = & $newCtx '192.168.100.52'
Add-WizHostsLine $ctx
$out.add = [ordered]@{ done = $ctx.Done.Count; lines = @([IO.File]::ReadAllLines($hosts)) }
Undo-WizInstall $ctx
$out.undo = [ordered]@{ lines = @([IO.File]::ReadAllLines($hosts)) }

# 2) the same line twice: no change, nothing to roll back
$r = Set-WizHostsEntry $hosts '192.168.100.52' 'bingoo-edge.local'
$r2 = Set-WizHostsEntry $hosts '192.168.100.52' 'bingoo-edge.local'
$out.twice = [ordered]@{ first = $r.Changed; second = $r2.Changed }

# 3) a hosts file another process holds: never rewritten, the install goes on with a warning
$before = [IO.File]::ReadAllText($hosts)
$lock = [IO.File]::Open($hosts, [IO.FileMode]::Open, [IO.FileAccess]::ReadWrite, [IO.FileShare]::None)
try {
    try { [void](Set-WizHostsEntry $hosts '10.9.9.9' 'bingoo-edge.local' 2); $out.locked_error = $null } catch { $out.locked_error = $_.Exception.Message }
    $ctx = & $newCtx '10.9.9.9'
    try { Add-WizHostsLine $ctx; $out.add_locked_threw = $false } catch { $out.add_locked_threw = $true; $out.add_locked_error = $_.Exception.Message }
    $out.add_locked_done = $ctx.Done.Count
} finally { $lock.Close() }
$out.locked_file_unchanged = ([IO.File]::ReadAllText($hosts) -eq $before)
$out.log_warn = @(Get-Content -Path $log | Where-Object { $_ -match '\[WARN\] hosts:' })

# 4) no hosts file at all: created with our line only
$missing = Join-Path $Root 'hosts-missing'
$r4 = Set-WizHostsEntry $missing '10.1.1.1' 'bingoo-edge.local'
$out.missing = [ordered]@{ changed = $r4.Changed; lines = @([IO.File]::ReadAllLines($missing)) }

# 5) the context a REAL install builds (no HostsPath; the module runs in strict mode): Windows' own path, here a fake SystemRoot
$realRoot = $env:SystemRoot
$etc = Join-Path (Join-Path $Root 'win') 'System32\drivers\etc'
New-Item -ItemType Directory -Force -Path $etc | Out-Null
[IO.File]::WriteAllLines((Join-Path $etc 'hosts'), [string[]]@('# windows default'), [Text.Encoding]::ASCII)
$real = @{ Headless = $false; Progress = $null; Answers = @{}; Lan = @{ Ip = '10.2.2.2'; Hostname = 'bingoo-edge.local' }; Done = (New-Object System.Collections.ArrayList); LogFile = $log }
$env:SystemRoot = Join-Path $Root 'win'
try { Add-WizHostsLine $real; $out.real_ctx_error = $null } catch { $out.real_ctx_error = $_.Exception.Message } finally { $env:SystemRoot = $realRoot }
$out.real_ctx_lines = @([IO.File]::ReadAllLines((Join-Path $etc 'hosts')))

$out.log_warn = ($out.log_warn -join "`n")
$out | ConvertTo-Json -Depth 6 | Set-Content -Path (Join-Path $Root 'result.json') -Encoding UTF8
