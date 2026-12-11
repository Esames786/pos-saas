<?php

namespace Tests\Unit\Edge;

use PHPUnit\Framework\TestCase;

/**
 * 11 Dec 2026 (a live branch, wizard update 0.9.0 -> 0.9.1 during trading): the Cloud heard nothing from the Branch Server for
 * 146 s of the 150 s it allows before it pauses the Online POS. The update stopped the heartbeat first and started it only
 * after re-registering every task, installing the SYSTEM helper and re-permissioning the MySQL folders. Pin the order:
 * the heartbeat stops LAST and the lease writers start FIRST. (The Windows Sandbox drill measures the real gap.)
 */
class EdgeUpdateLeaseWriterOrderTest extends TestCase
{
    private function script(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/edge/' . $name);
    }

    public function test_register_starts_the_lease_writers_before_anything_slow(): void
    {
        $s = $this->script('Register-EdgeServices.ps1');
        $block = substr($s, (int) strpos($s, "    'Register' {"), 6000);
        $block = substr($block, 0, (int) strpos($block, "    'Start' {"));

        $startWriters = strpos($block, 'foreach ($t in $leaseWriters) { Register-EdgeTask');
        $this->assertNotFalse($startWriters, 'the lease writers are registered and started on their own');
        $this->assertStringContainsString("'edge:local:heartbeat-loop', 'edge:local:authority-worker'", $block);
        foreach (['foreach ($t in $tasks) {', 'Register-EdgeTask $gateway.name', 'Install-EdgeSelfHealHelper $helper', 'Set-EdgeHardening $hardening'] as $slow) {
            $at = strpos($block, $slow);
            $this->assertNotFalse($at, "Register still does: {$slow}");
            $this->assertLessThan($at, $startWriters, "the lease writers must start before: {$slow}");
        }
    }

    public function test_the_update_stops_the_heartbeat_after_the_authority_worker(): void
    {
        $s = str_replace("\r\n", "\n", $this->script('Update-EdgeAppliance.ps1'));
        $this->assertSame(1, preg_match('/function Stop-EdgeAuthorityWorker \{.*?\n\}\n/s', $s, $m));
        $fn = $m[0];

        $authority = strpos($fn, 'edge:local:authority-worker --stop');
        $authorityTaskStop = strpos($fn, 'Stop-ScheduledTask -TaskName $authorityTask');
        $heartbeat = strpos($fn, 'Stop-ScheduledTask -TaskName $heartbeatTask');
        $this->assertNotFalse($authority);
        $this->assertNotFalse($authorityTaskStop);
        $this->assertNotFalse($heartbeat);
        $this->assertLessThan($heartbeat, $authority, 'the heartbeat keeps running through the authority worker\'s graceful stop');
        $this->assertLessThan($heartbeat, $authorityTaskStop);
        $this->assertStringNotContainsString('if (-not $authorityTask) { return }', $fn, 'a box without an authority task still stops its heartbeat');
    }
}
