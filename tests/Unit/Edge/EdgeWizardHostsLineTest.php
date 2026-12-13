<?php

namespace Tests\Unit\Edge;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * EDGE 0.9.3 — the wizard's hosts line. In the LAB (11 Dec) a momentary "Stream was not readable" on the hosts file failed a
 * finished install and rolled ALL of it back; and the old reader turned a read error into an empty file, so the write that
 * followed would have wiped the PC's other hosts entries. Runs the real module functions on a temporary file.
 */
class EdgeWizardHostsLineTest extends TestCase
{
    private string $root;

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            foreach (glob($this->root . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->root);
        }
        parent::tearDown();
    }

    public function test_the_hosts_line_keeps_other_entries_rolls_back_and_a_locked_file_is_never_rewritten_nor_fatal(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows PowerShell only');
        }
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e093-hosts-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $p = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            dirname(__DIR__, 2) . '/Fixtures/EdgeWizardHosts/Invoke-HostsHarness.ps1',
            '-ModulePath', dirname(__DIR__, 3) . '/scripts/edge/wizard/BingooEdgeWizard.psm1', '-Root', $this->root], null, null, null, 120);
        $p->run();
        $file = $this->root . DIRECTORY_SEPARATOR . 'result.json';
        $this->assertFileExists($file, 'harness output: ' . $p->getOutput() . $p->getErrorOutput());
        $r = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $r['add']['done']);
        $this->assertSame(['# shop entries', '10.0.0.9  printer.local', '192.168.100.52  bingoo-edge.local'], $r['add']['lines'], 'old line replaced, the rest kept');
        $this->assertSame(['# shop entries', '10.0.0.9  printer.local', '192.168.1.5  bingoo-edge.local'], $r['undo']['lines'], 'the rollback restores the old line');
        $this->assertSame([true, false], [$r['twice']['first'], $r['twice']['second']]);

        $this->assertStringStartsWith('HOSTS_UNREADABLE', (string) $r['locked_error'], 'a file that cannot be read is never rewritten');
        $this->assertTrue($r['locked_file_unchanged']);
        $this->assertFalse($r['add_locked_threw'], 'a hosts hiccup never fails (and rolls back) the install');
        $this->assertSame(0, $r['add_locked_done'], 'nothing to roll back');
        $this->assertSame(1, substr_count((string) $r['log_warn'], '[WARN] hosts:'));
        $this->assertStringContainsString('open it by IP', (string) $r['log_warn']);

        $this->assertSame([true, ['10.1.1.1  bingoo-edge.local']], [$r['missing']['changed'], (array) $r['missing']['lines']]);

        // the real install context (no test path, strict mode) writes Windows' own hosts file
        $this->assertNull($r['real_ctx_error']);
        $this->assertSame(['# windows default', '10.2.2.2  bingoo-edge.local'], (array) $r['real_ctx_lines']);
    }
}
