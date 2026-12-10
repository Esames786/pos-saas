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

    public function test_the_plan_adds_the_heartbeat_loop_as_a_least_privilege_worker_and_one_system_self_heal_task(): void
    {
        config(['app.role' => 'branch_server']);
        $plan = new EdgeSupervisionPlan();
        $tasks = $plan->tasks('C:\\php\\php.exe', 'C:\\Program Files\\Bingoo Edge\\app');
        $byName = array_column($tasks, null, 'name');

        $hb = $byName[EdgeSupervisionPlan::HEARTBEAT_TASK] ?? null;
        $this->assertNotNull($hb, 'BingooEdgeHeartbeat is a supervised worker');
        $this->assertSame('edge:local:heartbeat-loop', $hb['artisan_command']);
        $this->assertSame('continuous', $hb['kind']);
        $this->assertFalse($hb['startup_db_retry'], 'it beats with the database down');
        foreach ($tasks as $t) {
            $this->assertStringNotContainsStringIgnoringCase('SYSTEM', (string) ($t['principal'] ?? ''), $t['name'] . ' runs least-privilege');
            $this->assertNotSame('edge:local:self-heal', $t['artisan_command'] ?? null, 'the SYSTEM task is never among the workers');
        }

        $sh = $plan->selfHeal('C:\\php\\php.exe', 'C:\\Program Files\\Bingoo Edge\\app');
        $this->assertSame(EdgeSupervisionPlan::SELF_HEAL_TASK, $sh['name']);
        $this->assertSame('"C:\\Program Files\\Bingoo Edge\\app' . DIRECTORY_SEPARATOR . 'artisan" edge:local:self-heal --if-needed', $sh['arguments']);
        $this->assertSame(['NT AUTHORITY\\SYSTEM', 'highest', 'at_startup', 'periodic', 2], [$sh['principal'], $sh['run_level'], $sh['trigger'], $sh['kind'], $sh['repeat_minutes']]);
        $this->assertFalse($sh['startup_db_retry'], 'it does not wait for MySQL');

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
            $this->assertSame(['-Action', 'Stop', '-PlanFile', $plan, '-StopWaitSeconds', '20', '-Exclude', 'BingooEdgeGateway,BingooEdgeSelfHeal,BingooEdgeWeb1,BingooEdgeHeartbeat'], array_slice($cmd, 7));
            $this->assertSame('none', (new EdgeWriterTaskControl('none'))->mode());
            $this->assertSame(['ok' => true, 'detail' => 'no supervised tasks on this machine', 'stopped' => []], (new EdgeWriterTaskControl('none'))->stop());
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
        foreach (['Register-EdgeServices.ps1', 'Update-EdgeAppliance.ps1', 'wizard/BingooEdgeWizard.psm1', 'wizard/Start-BingooEdgeWizard.ps1', 'Install-EdgeAppliance.ps1'] as $rel) {
            $bytes = (string) file_get_contents(base_path('scripts/edge/' . $rel));
            $this->assertSame(0, preg_match('/[^\x09\x0A\x0D\x20-\x7E]/', $bytes), $rel . ' is pure ASCII (Windows PowerShell 5.1 reads it as ANSI)');
        }
    }

    public function test_register_only_ever_registers_the_exact_self_heal_command_as_system_and_hardens_mysql_when_elevated(): void
    {
        $s = $this->script('Register-EdgeServices.ps1');
        preg_match('/function Register-EdgeSelfHealTask\b.*?\n}\n/s', $s, $m);
        $fn = $m[0] ?? '';
        $this->assertNotSame('', $fn);
        $this->assertStringContainsString("\$expected = '\"' + \$launcher + '\" edge:local:self-heal --if-needed'", $fn);
        $this->assertStringContainsString('if ([string]$t.arguments -ne $expected) { throw', $fn);
        $this->assertStringContainsString('if ([string]$t.executable -ne $php) { throw', $fn);
        $this->assertStringContainsString("New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\\SYSTEM' -LogonType ServiceAccount -RunLevel Highest", $fn);
        $this->assertStringContainsString('-MultipleInstances IgnoreNew', $fn);
        $this->assertStringNotContainsString('Grant-EdgeTaskControl', $fn, 'the service account gets no run/stop right on the SYSTEM task');
        $this->assertStringContainsString("throw 'Refusing to register Edge services as SYSTEM", $s, 'the workers still refuse SYSTEM');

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
        $prep = strpos($upd, 'if (Test-WizIsAdmin) { [void](Invoke-WizSelfHealPrepare $ctx) }');
        $before = strpos($upd, '$before = Get-WizHealth $ctx');
        $this->assertNotFalse($prep);
        $this->assertNotFalse($before);
        $this->assertLessThan($before, $prep, 'the database is repaired before the health baseline and the update');
        $this->assertStringContainsString("'-SkipSelfHeal'", $upd, 'the wizard ran the steps itself: the update script does not repeat them');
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
        $files = array_map(fn ($rel) => base_path('scripts/edge/' . $rel), ['Register-EdgeServices.ps1', 'Update-EdgeAppliance.ps1', 'wizard/BingooEdgeWizard.psm1', 'wizard/Start-BingooEdgeWizard.ps1']);
        $ps = '$n = 0; foreach ($f in $args) { $t = $null; $e = $null; [void][System.Management.Automation.Language.Parser]::ParseFile($f, [ref]$t, [ref]$e); '
            . 'foreach ($x in $e) { $n++; Write-Output ("{0}:{1} {2}" -f $f, $x.Extent.StartLineNumber, $x.Message) } }; Write-Output ("ERRORS=" + $n)';
        $quoted = implode(' ', array_map(fn ($f) => "'" . str_replace("'", "''", $f) . "'", $files));
        $p = new \Symfony\Component\Process\Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', '& { ' . $ps . ' } ' . $quoted], null, null, null, 120);
        $p->run();
        $this->assertStringContainsString('ERRORS=0', $p->getOutput(), $p->getOutput() . $p->getErrorOutput());
    }
}
