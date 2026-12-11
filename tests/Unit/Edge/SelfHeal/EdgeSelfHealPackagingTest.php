<?php

namespace Tests\Unit\Edge\SelfHeal;

use App\Services\Edge\AutoUpdate\EdgeAutoUpdateService;
use App\Services\Edge\EdgeSupervisionPlan;
use App\Services\Edge\SelfHeal\EdgeWriterTaskControl;
use Tests\TestCase;

/**
 * EDGE 0.9.1 SELF-HEAL (W6) — the Windows side, which this machine cannot execute (no elevation): the service plan (the ONE SYSTEM
 * task, the heartbeat loop, the MySQL hardening), the writer-task control command, the "attended install needed" gate of the
 * auto-updater, and static guards on the three PowerShell scripts (pure ASCII; the self-heal steps run before the schema upgrade;
 * the SYSTEM task is only ever registered with its exact command line).
 */
class EdgeSelfHealPackagingTest extends TestCase
{
    private function script(string $rel): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(base_path('scripts/edge/' . $rel)));
    }

    public function test_the_plan_runs_every_php_task_least_privilege_and_only_the_powershell_helper_as_system(): void
    {
        config(['app.role' => 'branch_server']);
        $plan = new EdgeSupervisionPlan();
        $tasks = $plan->tasks('C:\\php\\php.exe', 'C:\\Program Files\\Bingoo Edge');
        $byName = array_column($tasks, null, 'name');

        $hb = $byName[EdgeSupervisionPlan::HEARTBEAT_TASK] ?? null;
        $this->assertNotNull($hb, 'BingooEdgeHeartbeat is a supervised worker');
        $this->assertSame('edge:local:heartbeat-loop', $hb['artisan_command']);
        $this->assertSame('continuous', $hb['kind']);
        $this->assertFalse($hb['startup_db_retry'], 'it beats with the database down');
        foreach ($tasks as $t) {
            $this->assertSame(['NT AUTHORITY\\LOCAL SERVICE', 'limited'], [$t['principal'], $t['run_level']], $t['name'] . ' runs least-privilege');
        }

        // privilege split: the 2-minute self-heal is an ordinary LOCAL SERVICE task now
        $sh = $byName[EdgeSupervisionPlan::SELF_HEAL_TASK] ?? null;
        $this->assertNotNull($sh);
        $this->assertSame('"C:\\Program Files\\Bingoo Edge' . DIRECTORY_SEPARATOR . 'artisan" edge:local:self-heal --if-needed', $sh['arguments']);
        $this->assertSame(['at_startup', 'periodic', 2, 180], [$sh['trigger'], $sh['kind'], $sh['repeat_minutes'], $sh['execution_limit_minutes']]);
        $this->assertFalse($sh['startup_db_retry'], 'it does not wait for MySQL');

        // ... and the ONE SYSTEM task runs no PHP: System32 PowerShell + one script in the admin-only <install root>\selfheal
        $h = $plan->selfHealHelper('C:\\Program Files\\Bingoo Edge', 'C:\\ProgramData\\BingooEdge', $tasks);
        $this->assertSame(EdgeSupervisionPlan::SELF_HEAL_HELPER_TASK, $h['name']);
        $this->assertSame(['powershell', 'NT AUTHORITY\\SYSTEM', 'highest', 'at_startup', 'continuous', 999], [$h['kind_of_process'], $h['principal'], $h['run_level'], $h['trigger'], $h['kind'], $h['restart_count']]);
        $this->assertSame('C:\\Program Files\\Bingoo Edge\\selfheal', $h['install_dir']);
        $this->assertSame('-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "C:\\Program Files\\Bingoo Edge\\selfheal\\Invoke-EdgeSelfHealHelper.ps1"', $h['arguments']);
        $this->assertArrayNotHasKey('artisan_command', $h);
        $this->assertSame([
            'v' => 1, 'data_root' => 'C:\\ProgramData\\BingooEdge', 'ipc_dir' => 'C:\\ProgramData\\BingooEdge\\state\\helper', 'mysql_service' => 'BingooEdgeMySQL',
            'appliance_env' => 'C:\\ProgramData\\BingooEdge\\config\\appliance.env', 'selfheal_env' => 'C:\\ProgramData\\BingooEdge\\config\\selfheal.env',
            'writer_tasks' => ['BingooEdgePrintWorker', 'BingooEdgeSyncSender', 'BingooEdgeAuthorityWorker', 'BingooEdgeBackup', 'BingooEdgeUpdater'],
            'keep_broken' => 2, 'poll_ms' => 1500,
        ], $h['config'], 'never the web backends, the heartbeat loop or the self-heal itself');

        $hard = $plan->hardening();
        $this->assertSame(['name' => 'BingooEdgeMySQL', 'failure_reset_seconds' => 86400, 'failure_actions' => 'restart/5000/restart/10000/restart/30000', 'failure_flag' => 1], $hard['mysql_service']);
        $this->assertTrue($hard['fast_startup_off']);
    }

    public function test_the_writer_control_stops_everything_but_the_heartbeat_web_gateway_and_self_heal(): void
    {
        $plan = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-plan-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($plan, "\xEF\xBB\xBF" . json_encode(['tasks' => [
            ['name' => 'BingooEdgeWeb1', 'artisan_command' => 'edge:local:serve'],
            ['name' => 'BingooEdgeSyncSender', 'artisan_command' => 'edge:local:sync-send'],
            ['name' => 'BingooEdgeHeartbeat', 'artisan_command' => 'edge:local:heartbeat-loop'],
            ['name' => 'BingooEdgeBackup', 'artisan_command' => 'edge:local:backup'],
        ]]));
        try {
            $calls = [];
            $w = new EdgeWriterTaskControl('tasks', $plan, function (array $cmd) use (&$calls) {
                $calls[] = $cmd;

                return [0, '', ''];
            });
            $this->assertSame(['BingooEdgeSyncSender', 'BingooEdgeBackup'], $w->writerNames());
            $this->assertTrue($w->stop()['ok']);
            $cmd = $calls[0];
            $this->assertSame(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File'], array_slice($cmd, 0, 6));
            $this->assertStringEndsWith('Register-EdgeServices.ps1', $cmd[6]);
            $this->assertSame(['-Action', 'Stop', '-PlanFile', $plan, '-StopWaitSeconds', '20', '-Exclude', 'BingooEdgeGateway,BingooEdgeSelfHeal,BingooEdgeSelfHealHelper,BingooEdgeWeb1,BingooEdgeHeartbeat'], array_slice($cmd, 7));
            $this->assertSame('none', (new EdgeWriterTaskControl('none'))->mode());
            $this->assertSame(['ok' => true, 'detail' => 'no supervised tasks on this machine', 'stopped' => []], (new EdgeWriterTaskControl('none'))->stop());
        } finally {
            @unlink($plan);
        }
    }

    public function test_the_writer_control_in_helper_mode_stops_cooperatively_then_asks_the_helper(): void
    {
        $plan = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-plan-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($plan, json_encode(['tasks' => [
            ['name' => 'BingooEdgePrintWorker', 'artisan_command' => 'edge:local:print-worker'],
            ['name' => 'BingooEdgeAuthorityWorker', 'artisan_command' => 'edge:local:authority-worker'],
            ['name' => 'BingooEdgeSelfHeal', 'artisan_command' => 'edge:local:self-heal'],
            ['name' => 'BingooEdgeBackup', 'artisan_command' => 'edge:local:backup'],
        ]]));
        $helper = new class extends \App\Services\Edge\SelfHeal\EdgeSelfHealHelperClient
        {
            public array $calls = [];

            public function __construct()
            {
                parent::__construct('unused');
            }

            public function call(string $action, int $timeoutSeconds, array $params = []): array
            {
                $this->calls[] = $action;
                if ($action === 'tasks.start_writers') {
                    throw new \App\Services\Edge\SelfHeal\EdgeSelfHealHelperUnavailable('self-heal helper not running (tasks.start_writers not picked up within 20 s)');
                }

                return ['ok' => true, 'result' => ['stopped' => ['BingooEdgePrintWorker', 'BingooEdgeAuthorityWorker', 'BingooEdgeBackup'], 'missing' => []], 'error' => null];
            }
        };
        try {
            $exec = [];
            $w = new EdgeWriterTaskControl('helper', $plan, function (array $cmd) use (&$exec) {
                $exec[] = array_slice($cmd, 2);

                return [0, '', ''];
            }, $helper);
            $r = $w->stop();
            $this->assertTrue($r['ok']);
            $this->assertSame(['BingooEdgePrintWorker', 'BingooEdgeAuthorityWorker', 'BingooEdgeBackup'], $r['stopped']);
            $this->assertSame([['edge:local:print-worker', '--stop', '--stop-wait=20'], ['edge:local:authority-worker', '--stop']], $exec,
                'the workers finish their job first (same account, no privilege)');
            $this->assertSame(['tasks.stop_writers'], $helper->calls, 'the task stop itself is the helper\'s, by the names in its own helper.json');
            $this->expectException(\App\Services\Edge\SelfHeal\EdgeSelfHealHelperUnavailable::class);
            $w->start();
        } finally {
            @unlink($plan);
        }
    }

    public function test_the_auto_updater_reports_attended_install_needed_instead_of_trying(): void
    {
        $this->assertNotNull(EdgeAutoUpdateService::attendedInstallReason([], ['attended_install_below' => '0.9.1'], '0.9.0-edge'));
        $this->assertNull(EdgeAutoUpdateService::attendedInstallReason([], ['attended_install_below' => '0.9.1'], '0.9.1-edge'));
        $this->assertNull(EdgeAutoUpdateService::attendedInstallReason([], ['attended_install_below' => '0.9.1'], '0.9.2'));
        $this->assertNotNull(EdgeAutoUpdateService::attendedInstallReason(['requires_attended_install' => true], [], '0.9.1'));
        $this->assertSame('new MySQL service', EdgeAutoUpdateService::attendedInstallReason([], ['attended_install' => ['required' => true, 'reason' => 'new MySQL service']], '0.9.1'));
        $this->assertNull(EdgeAutoUpdateService::attendedInstallReason(['requires_attended_install' => false], ['requires_attended_install' => 'false'], '0.9.1'));
        $this->assertSame('0.9.1', config('edge.auto_update.attended_install_below'));
    }

    public function test_every_touched_script_is_pure_ascii(): void
    {
        foreach (['Register-EdgeServices.ps1', 'Update-EdgeAppliance.ps1', 'wizard/BingooEdgeWizard.psm1', 'wizard/Start-BingooEdgeWizard.ps1', 'Install-EdgeAppliance.ps1', 'selfheal/Invoke-EdgeSelfHealHelper.ps1'] as $rel) {
            $bytes = (string) file_get_contents(base_path('scripts/edge/' . $rel));
            $this->assertSame(0, preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $bytes), $rel . ' is pure ASCII (Windows PowerShell 5.1 reads it as ANSI)');
        }
    }

    public function test_register_installs_only_the_locked_down_powershell_helper_as_system_and_hardens_mysql_when_elevated(): void
    {
        $s = $this->script('Register-EdgeServices.ps1');
        $this->assertStringNotContainsString('Register-EdgeSelfHealTask', $s, 'no PHP task runs as SYSTEM any more');
        $this->assertSame(1, substr_count($s, "-UserId 'NT AUTHORITY\\SYSTEM'"), 'exactly one SYSTEM principal in the whole script');
        preg_match('/function Install-EdgeSelfHealHelper\b.*?\n}\n/s', $s, $m);
        $fn = $m[0] ?? '';
        $this->assertNotSame('', $fn);
        $this->assertStringContainsString("New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\\SYSTEM' -LogonType ServiceAccount -RunLevel Highest", $fn);
        $this->assertStringContainsString("\$ps = Join-Path \$env:SystemRoot 'System32\\WindowsPowerShell\\v1.0\\powershell.exe'", $fn, 'System32 PowerShell, never the plan\'s PHP');
        $this->assertStringContainsString("\$src = Join-Path \$PSScriptRoot 'selfheal\\Invoke-EdgeSelfHealHelper.ps1'", $fn, 'the script comes from this package, not from the plan');
        $this->assertStringContainsString("\$layout = Get-Content -LiteralPath \$layoutFile -Raw | ConvertFrom-Json", $fn, 'the data root comes from appliance.json');
        $this->assertStringContainsString("if ([string]\$h.install_dir -ne \$dir) { throw", $fn);
        $this->assertStringContainsString("-or \$planNames -notcontains \$w) {", $fn, 'writer names are checked against this plan');
        $this->assertStringContainsString("Invoke-EdgeIcacls \$dir /inheritance:r /grant:r \"\$(\$SidSystem):(OI)(CI)F\" \"\$(\$SidAdmins):(OI)(CI)F\" \"\$(\$SidUsers):(OI)(CI)RX\"", $fn);
        $this->assertLessThan(strpos($fn, 'Copy-Item -LiteralPath $src'), strpos($fn, 'Invoke-EdgeIcacls $dir /inheritance:r'), 'the folder is locked before the script is copied in');
        $this->assertStringContainsString('-MultipleInstances IgnoreNew', $fn);
        $this->assertStringContainsString('-RestartCount 999', $fn);
        $this->assertStringNotContainsString('Grant-EdgeTaskControl $', $fn, 'the service account gets no run/stop right on the SYSTEM task');
        $this->assertStringContainsString("throw 'Refusing to register Edge services as SYSTEM", $s, 'the workers still refuse SYSTEM');
        preg_match('/function Set-EdgeSelfHealDataFolders\b.*?\n}\n/s', $s, $m);
        $data = $m[0] ?? '';
        $this->assertStringContainsString("Invoke-EdgeIcacls \$state /inheritance:r /grant:r \"\$(\$SidSystem):(OI)(CI)F\" \"\$(\$SidAdmins):(OI)(CI)F\" \"\$(\$sid):(RX,WD,AD)\"", $data, 'the service account cannot rename the state folder');
        $this->assertStringContainsString("Invoke-EdgeIcacls \$ipc /grant \"\$(\$sid):(OI)(CI)(IO)M\"", $data);
        preg_match('/function Set-EdgeMySqlFolderAcl\b.*?\n}\n/s', $s, $m);
        $this->assertStringContainsString("OpenSubKey('SYSTEM\\CurrentControlSet\\Services\\' + \$svc)", $m[0] ?? '', 'MySQL paths from the service manager');
        $this->assertStringContainsString("'Install-EdgeSelfHealHelper'", "'" . (preg_match('/elseif \(-not \(Test-EdgeIsAdmin\)\).*?else \{ \$helperInstalled = (Install-EdgeSelfHealHelper) \$helper \}/s', $s, $mm) ? $mm[1] : '') . "'", 'installed only when elevated');
        $this->assertStringContainsString("InstallRoot = \$InstallRoot }", $this->script('Install-EdgeAppliance.ps1'));
        $this->assertStringContainsString("\$startArgs['InstallRoot'] = \$InstallRoot", $this->script('Update-EdgeAppliance.ps1'));

        preg_match('/function Set-EdgeHardening\b.*?\n}\n/s', $s, $m);
        $hard = $m[0] ?? '';
        $this->assertStringContainsString("& sc.exe failure \$svc 'reset=' ([string][int]\$h.mysql_service.failure_reset_seconds) 'actions=' ([string]\$h.mysql_service.failure_actions)", $hard);
        $this->assertStringContainsString('& sc.exe failureflag $svc', $hard);
        $this->assertStringContainsString("-Name 'HiberbootEnabled' -Value 0 -Type DWord", $hard);
        $this->assertStringContainsString("if (\$svc -notmatch '^BingooEdge[A-Za-z0-9_]*\$')", $hard, 'never another service');
        $this->assertStringContainsString('if (-not (Test-EdgeIsAdmin))', $hard);

        $this->assertStringContainsString('if (-not (Test-EdgeTaskRegistered ([string]$t.name))) { continue }', $s, 'Start skips a task this box never registered (auto-update without the attended setup)');
        $this->assertStringContainsString('[switch]$NoHardening', $s);
    }

    public function test_the_update_and_the_wizard_repair_the_database_before_the_schema_upgrade(): void
    {
        $u = $this->script('Update-EdgeAppliance.ps1');
        $dur = strpos($u, 'edge:local:self-heal --ensure-durability --json');
        $chk = strpos($u, 'edge:local:self-heal --force-check --json');
        $stop = strpos($u, "& (Join-Path \$scriptDir 'Register-EdgeServices.ps1') @stopArgs");
        $apply = strpos($u, "& \$php \$launcher edge:local:update \$UpdateFile (Join-Path \$PackageRoot 'app') \"--expected-plan-hash=\$ExpectedPlanHash\"");
        foreach (['durability' => $dur, 'force-check' => $chk, 'stop' => $stop, 'apply' => $apply] as $what => $pos) {
            $this->assertNotFalse($pos, $what);
        }
        $this->assertLessThan($chk, $dur, 'my.ini first (MySQL restarted once), then the check');
        $this->assertLessThan($stop, $chk, 'a broken database is rebuilt before anything is stopped or staged');
        $this->assertLessThan($apply, $chk);
        $this->assertStringContainsString('[switch]$SkipSelfHeal', $u);
        $journal = strpos($u, '& $php $launcher edge:local:journal --checkpoint --json --no-interaction');
        $this->assertNotFalse($journal, 'K6: the update seeds the sales journal');
        $this->assertGreaterThan($apply, $journal, 'on the upgraded database');
        $this->assertLessThan(strpos($u, "\$planArgs = @('edge:local:service-plan'"), $journal, 'before the new services start');
        $this->assertStringContainsString("if (\$keepRunning.Count -gt 0) { \$stopArgs['Exclude'] = \$keepRunning }", $u, 'the heartbeat loop keeps running through the update');

        $w = $this->script('wizard/BingooEdgeWizard.psm1');
        preg_match('/function Invoke-WizUpdate\b.*?\n}\n/s', $w, $m);
        $upd = $m[0] ?? '';
        $prep = strpos($upd, '$repair = Invoke-WizUpdateRepair $ctx');
        $before = strpos($upd, '$before = Get-WizHealth $ctx');
        $this->assertNotFalse($prep);
        $this->assertNotFalse($before);
        $this->assertLessThan($before, $prep, 'the database is repaired before the health baseline and the update');
        $this->assertStringContainsString("if (-not \$repair.Ok) { throw (\$repair.Code + ': ' + \$repair.Text) }", $upd, 'a refused repair stops the update');
        $this->assertStringContainsString("'-SkipSelfHeal'", $upd, 'the wizard ran the steps itself: the update script does not repeat them');
        preg_match('/function Invoke-WizUpdateRepair\b.*?\n}\n/s', $w, $m);
        $repairFn = $m[0] ?? '';
        $this->assertStringContainsString('if (-not (Test-WizIsAdmin))', $repairFn, 'only elevated');
        $this->assertStringContainsString('$hj = Invoke-WizSelfHealPrepare $ctx', $repairFn);
        preg_match('/function Get-WizUpdatePlan\b.*?\n}\n/s', $w, $m);
        $planFn = $m[0] ?? '';
        $planRepair = strpos($planFn, '$repair = Invoke-WizUpdateRepair $ctx');
        $this->assertNotFalse($planRepair, 'the update page repairs first');
        $this->assertLessThan(strpos($planFn, '$health = Get-WizHealth $ctx'), $planRepair, 'before it reads the health');
        $this->assertLessThan(strpos($planFn, "'edge:local:update'"), $planRepair, 'and before the dry-run plan');
        preg_match('/function Invoke-WizSelfHealPrepare\b.*?\n}\n/s', $w, $m);
        $prepFn = $m[0] ?? '';
        $this->assertStringContainsString("@('edge:local:self-heal', '--ensure-durability', '--json') -Package", $prepFn);
        $this->assertStringContainsString("@('edge:local:self-heal', '--force-check', '--json') -Package", $prepFn);
        $this->assertStringContainsString('WIZARD_DB_SELF_HEAL', $prepFn);
        preg_match('/function Invoke-WizInstall\b.*?\n}\n/s', $w, $m);
        $install = $m[0] ?? '';
        $seed = strpos($install, "Invoke-WizArtisan \$ctx @('edge:local:journal', '--checkpoint', '--json')");
        $this->assertNotFalse($seed, 'K6: a new install seeds the sales journal');
        $this->assertGreaterThan(strpos($install, '$enrolled = Invoke-WizEnrollUsers'), $seed, 'after the PINs are enrolled');
        foreach (['innodb_flush_log_at_trx_commit=1', 'innodb_doublewrite=ON'] as $line) {
            $this->assertStringContainsString("'" . $line . "'", $w, 'a new install writes ' . $line);
        }
    }

    public function test_the_scripts_parse_under_windows_powershell(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows PowerShell only');
        }
        $files = array_map(fn ($rel) => base_path('scripts/edge/' . $rel), ['Register-EdgeServices.ps1', 'Update-EdgeAppliance.ps1', 'wizard/BingooEdgeWizard.psm1', 'wizard/Start-BingooEdgeWizard.ps1', 'Install-EdgeAppliance.ps1', 'selfheal/Invoke-EdgeSelfHealHelper.ps1']);
        $ps = '$n = 0; foreach ($f in $args) { $t = $null; $e = $null; [void][System.Management.Automation.Language.Parser]::ParseFile($f, [ref]$t, [ref]$e); '
            . 'foreach ($x in $e) { $n++; Write-Output ("{0}:{1} {2}" -f $f, $x.Extent.StartLineNumber, $x.Message) } }; Write-Output ("ERRORS=" + $n)';
        $quoted = implode(' ', array_map(fn ($f) => "'" . str_replace("'", "''", $f) . "'", $files));
        $p = new \Symfony\Component\Process\Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', '& { ' . $ps . ' } ' . $quoted], null, null, null, 120);
        $p->run();
        $this->assertStringContainsString('ERRORS=0', $p->getOutput(), $p->getOutput() . $p->getErrorOutput());
    }
}
