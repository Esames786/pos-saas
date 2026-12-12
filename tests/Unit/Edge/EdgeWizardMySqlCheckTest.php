<?php

namespace Tests\Unit\Edge;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * EDGE 0.9.3 — the "MySQL" line of the setup's Check this PC page. On an update (a live branch, 11 Dec) it listed the Branch
 * Server's OWN service as "other MySQL services found" with a WARN, which looked like a problem when nothing was wrong.
 */
class EdgeWizardMySqlCheckTest extends TestCase
{
    /** @return array{Level: string, Message: string} */
    private function check(string $mode, array $names): array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows PowerShell only');
        }
        $module = str_replace("'", "''", dirname(__DIR__, 3) . '/scripts/edge/wizard/BingooEdgeWizard.psm1');
        $list = implode(',', array_map(fn ($n) => "'" . $n . "'", $names)) ?: '@()';
        $p = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command',
            "\$ErrorActionPreference='Stop'; Import-Module '{$module}' -Force -DisableNameChecking; Get-WizMySqlCheck '{$mode}' @({$list}) 'BingooEdgeMySQL' | ConvertTo-Json -Compress"],
            null, null, null, 60);
        $p->run();
        $this->assertTrue($p->isSuccessful(), $p->getErrorOutput());

        return json_decode(trim($p->getOutput()), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_an_update_with_only_its_own_service_is_ok_and_says_it_is_kept(): void
    {
        $r = $this->check('update', ['BingooEdgeMySQL']);
        $this->assertSame('ok', $r['Level']);
        $this->assertStringContainsString('own database (BingooEdgeMySQL) is kept', $r['Message']);
        $this->assertStringNotContainsString('other MySQL', $r['Message']);
    }

    public function test_another_mysql_on_the_pc_still_warns_and_names_only_the_others(): void
    {
        $r = $this->check('update', ['BingooEdgeMySQL', 'MySQL80']);
        $this->assertSame(['warn', 'other MySQL services found: MySQL80 - Bingoo Edge uses its own and never touches them'], [$r['Level'], $r['Message']]);
    }

    public function test_a_fresh_install_over_an_existing_branch_server_service_warns_and_an_empty_pc_is_ok(): void
    {
        $this->assertSame('warn', $this->check('install', ['BingooEdgeMySQL'])['Level']);
        $empty = $this->check('install', []);
        $this->assertSame(['ok', 'will be installed from the package'], [$empty['Level'], $empty['Message']]);
    }
}
