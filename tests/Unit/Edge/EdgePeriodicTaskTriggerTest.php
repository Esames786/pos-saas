<?php

namespace Tests\Unit\Edge;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * 11 Dec 2026 (a live branch, 0.9.1 update): every periodic Branch Server task (2-minute self-check, 2-minute sync sender,
 * hourly backup, update check) had ONLY an at-startup trigger with a repetition — which starts repeating after the next
 * boot. After the update (no restart) each ran once and stopped; the status page said "the database self-check task has
 * not run since …". Run the script's own New-EdgeTrigger in real PowerShell and check the triggers it builds.
 */
class EdgePeriodicTaskTriggerTest extends TestCase
{
    private function triggers(string $taskJson): array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows Task Scheduler cmdlets only');
        }
        $script = (string) file_get_contents(base_path('scripts/edge/Register-EdgeServices.ps1'));
        $this->assertSame(1, preg_match('/^function New-EdgeTrigger\(\$task\) \{.*?^\}$/ms', $script, $m), 'New-EdgeTrigger not found');

        $ps1 = sys_get_temp_dir() . '\\edge_trigger_' . uniqid() . '.ps1';
        file_put_contents($ps1, $m[0] . "\n"
            . '$task = \'' . $taskJson . '\' | ConvertFrom-Json' . "\n"
            . '$out = @(New-EdgeTrigger $task | ForEach-Object { [pscustomobject]@{ kind = $_.CimClass.CimClassName; start = $_.StartBoundary; interval = $_.Repetition.Interval; duration = $_.Repetition.Duration } })' . "\n"
            . 'ConvertTo-Json -InputObject $out -Compress' . "\n");
        try {
            $res = Process::run('powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' . $ps1 . '"');
        } finally {
            @unlink($ps1);
        }
        if (str_contains($res->errorOutput(), 'New-ScheduledTaskTrigger') && str_contains($res->errorOutput(), 'not recognized')) {
            $this->markTestSkipped('the ScheduledTasks module is not available here');
        }
        $this->assertSame(0, $res->exitCode(), $res->errorOutput());
        $data = json_decode(trim($res->output()), true);
        $this->assertIsArray($data, $res->output());

        return $data;
    }

    public function test_a_periodic_task_starts_repeating_now_and_after_every_boot(): void
    {
        $t = $this->triggers('{"kind":"periodic","repeat_minutes":2}');

        $this->assertCount(2, $t, 'a boot trigger AND a start-now trigger');
        $boot = collect($t)->firstWhere('kind', 'MSFT_TaskBootTrigger');
        $now = collect($t)->firstWhere('kind', 'MSFT_TaskTimeTrigger');
        $this->assertNotNull($boot, 'keeps repeating after a restart');
        $this->assertNotNull($now, 'starts repeating without a restart');
        $this->assertSame('PT2M', $boot['interval']);
        $this->assertSame('PT2M', $now['interval']);
        $this->assertSame('P3650D', $now['duration'], 'never [TimeSpan]::MaxValue (Windows 10 rejects it)');

        $start = \Carbon\Carbon::parse($now['start']);
        $this->assertTrue($start->between(now()->subMinutes(1), now()->addMinutes(3)), 'the time trigger starts about a minute from now, not at some later date: ' . $now['start']);
    }

    public function test_a_continuous_task_without_a_keepalive_keeps_one_boot_trigger(): void
    {
        $t = $this->triggers('{"kind":"continuous"}');

        $this->assertCount(1, $t);
        $this->assertSame('MSFT_TaskBootTrigger', $t[0]['kind']);
        $this->assertNull($t[0]['interval']);
    }

    /**
     * 0.9.3 (Sandbox R3r, 13 Dec 2026): after a REAL power cut + boot the authority and print workers ended at once (exit 0)
     * and, with only a boot trigger, nothing started them again until the next boot. A continuous task with a keep-alive is
     * started again every N minutes after a boot AND from now (IgnoreNew makes that a no-op while it runs).
     */
    public function test_a_continuous_worker_with_a_keepalive_is_started_again_after_it_ends(): void
    {
        $t = $this->triggers('{"kind":"continuous","keepalive_minutes":2}');

        $this->assertCount(2, $t, 'a boot trigger AND a start-now trigger, both repeating');
        $boot = collect($t)->firstWhere('kind', 'MSFT_TaskBootTrigger');
        $now = collect($t)->firstWhere('kind', 'MSFT_TaskTimeTrigger');
        $this->assertNotNull($boot);
        $this->assertNotNull($now);
        $this->assertSame('PT2M', $boot['interval'], 'after a power cut + boot');
        $this->assertSame('PT2M', $now['interval'], 'after an install or update without a restart');
        $this->assertSame('P3650D', $now['duration']);
    }

    public function test_the_heartbeat_loop_keepalive_is_one_minute(): void
    {
        $t = $this->triggers('{"kind":"continuous","keepalive_minutes":1}');

        $this->assertSame(['PT1M', 'PT1M'], collect($t)->pluck('interval')->all(), 'back well inside the 150 s the Cloud allows');
    }
}
