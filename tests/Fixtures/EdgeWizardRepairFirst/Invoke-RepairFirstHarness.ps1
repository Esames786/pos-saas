# EDGE 0.9.1 wizard "repair first" harness (tests/Unit/Edge/SelfHeal/EdgeWizardRepairFirstTest.php).
#
# Imports the REAL BingooEdgeWizard.psm1 and replaces only its edges inside the module scope: Test-WizIsAdmin, the artisan
# calls (Invoke-WizArtisan), child processes (Invoke-WizProcess), the prerequisite script lookup and the update key. The local
# database is a small state machine:
#   down     - MySQL stopped / crashing: health and the dry-run plan fail until the repair rebuilt it
#   broken   - readable but damaged (what a plan read BEFORE the repair saw: plan H_OLD)
#   rebuilt  - after `self-heal --force-check`: plan H_NEW (a different, non-empty plan)
# Writes <Root>\result.json: the plan the update page got, the update's error (the harness stops the update at its snapshot
# step with HARNESS_REACHED_SNAPSHOT = every gate before it passed) and every call in order. Nothing real runs.
param(
    [Parameter(Mandatory = $true)][string]$ModulePath,
    [Parameter(Mandatory = $true)][string]$Root,
    [Parameter(Mandatory = $true)][string]$Scenario
)
$ErrorActionPreference = 'Stop'
Import-Module $ModulePath -Force -DisableNameChecking
$mod = Get-Module BingooEdgeWizard

$global:Harness = @{
    Calls = New-Object System.Collections.ArrayList
    Db = $(if ($Scenario -eq 'stale_approval') { 'broken' } else { 'down' })
    Admin = ($Scenario -ne 'not_elevated')
    Scenario = $Scenario
}

& $mod {
    function script:Test-WizIsAdmin { return [bool]$global:Harness.Admin }
    function script:Resolve-WizUpdatePublicKey($ctx) { [void]$global:Harness.Calls.Add('update-key'); return 'harness-key' }
    function script:Get-WizPrereqScript($ctx) { return 'C:\harness\Install-EdgePrereqs.ps1' }
    function script:Invoke-WizProcess {
        param([string]$FilePath, [string[]]$ArgumentList = @(), [hashtable]$Environment = @{}, [string]$WorkingDirectory, [int]$TimeoutSec = 900)
        $file = $ArgumentList[[array]::IndexOf($ArgumentList, '-File') + 1]
        [void]$global:Harness.Calls.Add('process ' + (Split-Path -Leaf $file))
        return [pscustomobject]@{ ExitCode = 0; StdOut = 'ok'; StdErr = '' }
    }
    function script:Invoke-WizArtisan($ctx, [string[]]$Arguments, [switch]$Package, [int]$TimeoutSec = 900) {
        $h = $global:Harness
        $name = $Arguments[0]
        $flag = $(if ($Arguments.Count -gt 1 -and $Arguments[1] -like '--*') { ' ' + ($Arguments[1] -replace '=.*$', '') } else { '' })
        if ($name -eq 'edge:local:update') { $flag = ' --dry-run' }
        [void]$h.Calls.Add($name + $flag + $(if ($Package) { ' [package]' } else { ' [installed]' }) + ' db=' + $h.Db)
        $ok = { param($json) [pscustomobject]@{ ExitCode = 0; StdOut = $json; StdErr = '' } }
        $down = [pscustomobject]@{ ExitCode = 1; StdOut = ''; StdErr = 'SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it' }
        switch ($name + $flag) {
            'edge:local:self-heal --ensure-durability' { return (& $ok '{"ini":"C:\\BingooEdge\\mysql\\my.ini","changed":false,"missing_before":[],"restarted":false,"result":"ok","detail":null}') }
            'edge:local:self-heal --force-check' {
                switch ($h.Scenario) {
                    'refused_unsafe' {
                        return [pscustomobject]@{ ExitCode = 1; StdErr = ''; StdOut = '{"result":"unsafe","exit_code":1,"phase":"failed","detail":"own data not provably kept (outbox 3 in the old database, not in a verified capture, no journal) - nothing was moved (retry at 2026-12-11T10:05:00+05:00)","kind":"datadir","heal_id":"h1","moved":false,"retryable":true}' }
                    }
                    'refused_after_move' {
                        return [pscustomobject]@{ ExitCode = 1; StdErr = ''; StdOut = '{"result":"failed","exit_code":1,"phase":"failed","detail":"no internet and no kept snapshot (retry at 2026-12-11T10:05:00+05:00)","kind":"datadir","heal_id":"h2","moved":true,"retryable":true}' }
                    }
                    default {
                        $h.Db = 'rebuilt'
                        return (& $ok '{"result":"healed","exit_code":0,"phase":"done","detail":"rebuilt: Cloud bootstrap, own data restored","kind":"datadir","heal_id":"h3"}')
                    }
                }
            }
            'edge:local:health --json' {
                if ($h.Db -eq 'down') { return $down }
                return (& $ok '{"status":"OK","authority":{"state":"standby"},"sync":{"outbox_pending":0,"outbox_leased":0},"database":{"reachable":true},"runtime":{"edge_app_version":"0.8.5","boot_problems":[]},"problems":[]}')
            }
            'edge:local:update --dry-run' {
                if ($h.Db -eq 'down') { return $down }
                if ($h.Db -eq 'broken') { return (& $ok '{"verdict":"OK","plan_hash":"H_OLD","plan":{"entries":[{"migration":"2026_11_01_000000_old_step"}],"run":["2026_11_01_000000_old_step"],"skip":[]}}') }
                return (& $ok '{"verdict":"OK","plan_hash":"H_NEW","plan":{"entries":[{"migration":"2026_12_10_000000_new_step"},{"migration":"2026_12_10_000001_new_step"}],"run":["2026_12_10_000000_new_step","2026_12_10_000001_new_step"],"skip":[]}}')
            }
            'edge:local:auto-update --snapshot-to' { throw 'HARNESS_REACHED_SNAPSHOT' }
        }
        return (& $ok '{}')
    }
}

$answers = @{ install_root = (Join-Path $Root 'install'); data_root = (Join-Path $Root 'data'); log_dir = (Join-Path $Root 'logs') }
$ctx = Initialize-WizContext -Answers $answers -PackageRoot (Join-Path $Root 'package')

$out = [ordered]@{ scenario = $Scenario; plan = $null; plan_error = $null; update_error = $null; update_result = $null; calls = @() }
if ($Scenario -eq 'stale_approval') {
    # the 0.9.1-before-the-fix order: the page read the plan of the NOT-yet-repaired database and the owner approved it;
    # the update repaired the database and then read another plan
    $ctx.ApprovedPlanHash = 'H_OLD'
} else {
    try {
        $plan = Get-WizUpdatePlan $ctx
        $out.plan = [ordered]@{
            ok = [bool]$plan.Ok; repair_refused = [bool]$plan.RepairRefused; plan_hash = $plan.PlanHash; authority = $plan.Authority
            pending = $plan.Pending; migrations = @($plan.Migrations); error = $plan.Error
            repair = $(if ($plan.Repair) { [ordered]@{ ok = [bool]$plan.Repair.Ok; ran = [bool]$plan.Repair.Ran; result = $plan.Repair.Result; moved = $plan.Repair.Moved; code = $plan.Repair.Code; text = $plan.Repair.Text } } else { $null })
        }
        # what the page's checkbox does, only when it is enabled (plan OK, Cloud selling, nothing waiting)
        if ($plan.Ok -and $plan.Authority -eq 'standby' -and $plan.Pending -eq 0) { $ctx.ApprovedPlanHash = $plan.PlanHash }
    } catch { $out.plan_error = $_.Exception.Message }
}
[void]$global:Harness.Calls.Add('--- update ---')
try { $out.update_result = [string](Invoke-WizUpdate $ctx).Result } catch { $out.update_error = $_.Exception.Message }
$out.calls = @($global:Harness.Calls)
[IO.File]::WriteAllText((Join-Path $Root 'result.json'), ($out | ConvertTo-Json -Depth 6), (New-Object Text.UTF8Encoding($false)))
