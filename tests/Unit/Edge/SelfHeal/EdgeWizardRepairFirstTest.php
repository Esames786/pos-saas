<?php

namespace Tests\Unit\Edge\SelfHeal;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * EDGE 0.9.1 setup wizard, UPDATE page: "repair first, then the plan, then the approval".
 *
 * Runs the REAL scripts/edge/wizard/BingooEdgeWizard.psm1 under Windows PowerShell with only its edges replaced (artisan calls,
 * child processes, the admin check - tests/Fixtures/EdgeWizardRepairFirst/Invoke-RepairFirstHarness.ps1). The local database
 * starts DOWN (MySQL stopped / crashing on the first insert) or readable-but-broken, and `self-heal --force-check` rebuilds it
 * into a database whose migration plan is DIFFERENT and non-empty (H_NEW instead of H_OLD).
 *
 *  D1: with MySQL down the page used to read the old runtime's health and dry-run first and showed "cannot be installed here";
 *      now the repair runs first (elevated, the NEW package's code), then the plan, and the update can be approved.
 *  D2: an approval of the plan read BEFORE the repair is refused by the update (WIZARD_UPDATE_PLAN_NOT_APPROVED) - the gate
 *      stays; with the repair-first order the approved plan IS the plan the update runs, and the repair is not repeated.
 *  A refused repair says so in plain words, and nothing after it runs (no dry run, no snapshot, no update).
 */
class EdgeWizardRepairFirstTest extends TestCase
{
    private ?string $root = null;

    protected function tearDown(): void
    {
        if ($this->root !== null && is_dir($this->root)) {
            $this->rmTree($this->root);
        }
        parent::tearDown();
    }

    public function test_with_mysql_down_the_page_repairs_first_then_shows_the_new_plan_and_the_approved_plan_is_the_one_the_update_runs(): void
    {
        $r = $this->harness('repair_first');

        $this->assertTrue($r['plan']['ok'], json_encode($r));
        $this->assertFalse($r['plan']['repair_refused']);
        $this->assertSame('H_NEW', $r['plan']['plan_hash'], 'the plan of the REPAIRED database');
        $this->assertSame(['2026_12_10_000000_new_step', '2026_12_10_000001_new_step'], $r['plan']['migrations']);
        $this->assertSame('standby', $r['plan']['authority'], 'the approval box is enabled');
        $this->assertSame('healed', $r['plan']['repair']['result']);
        $this->assertStringContainsString('has been repaired', $r['plan']['repair']['text']);

        // the update went through every gate (repair, health, standby, outbox, plan hash) up to its snapshot
        $this->assertNull($r['update_result']);
        $this->assertSame('HARNESS_REACHED_SNAPSHOT', $r['update_error'], 'not WIZARD_UPDATE_PLAN_NOT_APPROVED');

        $page = $this->before($r['calls'], '--- update ---');
        $this->assertSame([
            'process Install-EdgePrereqs.ps1',
            'edge:local:self-heal --ensure-durability [package] db=down',
            'edge:local:self-heal --force-check [package] db=down',
            'edge:local:health --json [installed] db=rebuilt',
            'edge:local:update --dry-run [installed] db=rebuilt',
        ], $page, 'repair (NEW package code) -> health -> plan; nothing read the database while it was down');

        $update = $this->after($r['calls'], '--- update ---');
        $this->assertNotContains('edge:local:self-heal --force-check [package] db=rebuilt', $update, 'the repair is not repeated after the approval');
        $this->assertNotContains('process Install-EdgePrereqs.ps1', $update, 'the prerequisites ran once');
        $this->assertSame([
            'update-key',
            'edge:local:health --json [installed] db=rebuilt',
            'edge:local:update --dry-run [installed] db=rebuilt',
            'edge:local:auto-update --snapshot-to [package] db=rebuilt',
        ], $update);
    }

    public function test_a_plan_approved_before_the_repair_is_refused_after_the_rebuild_changed_it(): void
    {
        $r = $this->harness('stale_approval');

        $this->assertNotNull($r['update_error']);
        $this->assertStringStartsWith('WIZARD_UPDATE_PLAN_NOT_APPROVED: approve plan H_NEW first', $r['update_error'],
            'the old order (plan read from the broken database, H_OLD approved, then the repair) never reached the update');
        $update = $this->after($r['calls'], '--- update ---');
        $this->assertContains('edge:local:self-heal --force-check [package] db=broken', $update);
        $this->assertNotContains('edge:local:auto-update --snapshot-to [package] db=rebuilt', $update, 'no snapshot, no update');
    }

    public function test_a_repair_refused_for_own_data_says_so_in_plain_words_and_nothing_else_runs(): void
    {
        $r = $this->harness('refused_unsafe');

        $this->assertFalse($r['plan']['ok']);
        $this->assertTrue($r['plan']['repair_refused']);
        $this->assertNull($r['plan']['plan_hash']);
        $this->assertFalse($r['plan']['repair']['ok']);
        $this->assertSame('unsafe', $r['plan']['repair']['result']);
        $this->assertFalse($r['plan']['repair']['moved']);
        $this->assertSame('WIZARD_DB_SELF_HEAL', $r['plan']['repair']['code']);
        $words = $r['plan']['error'];
        $this->assertStringStartsWith('The local database is damaged, but this PC still has sales or PINs that are not saved anywhere else yet, so the setup did not repair it.', $words);
        $this->assertStringContainsString('Nothing was moved or deleted.', $words);
        $this->assertStringContainsString('The Online POS keeps working: keep selling there.', $words);
        $this->assertStringContainsString('Call Bingoo support.', $words);
        $this->assertStringNotContainsString('WIZARD_', $words, 'no codes on the page');
        $this->assertStringNotContainsString('SQLSTATE', $words);

        $page = $this->before($r['calls'], '--- update ---');
        $this->assertSame([
            'process Install-EdgePrereqs.ps1',
            'edge:local:self-heal --ensure-durability [package] db=down',
            'edge:local:self-heal --force-check [package] db=down',
        ], $page, 'no health, no dry run after a refused repair');

        // the approval box stays disabled; even a headless update stops at the repair, before any snapshot or update
        $this->assertNotNull($r['update_error']);
        $this->assertStringStartsWith('WIZARD_DB_SELF_HEAL: The local database is damaged', $r['update_error']);
        foreach ($this->after($r['calls'], '--- update ---') as $call) {
            $this->assertStringNotContainsString('edge:local:update', $call);
            $this->assertStringNotContainsString('auto-update', $call);
            $this->assertStringNotContainsString('Update-EdgeAppliance', $call);
        }
        $this->assertContains('edge:local:self-heal --force-check [package] db=down', $this->after($r['calls'], '--- update ---'), 'a refusal is not kept: the next try repairs again');
    }

    public function test_a_repair_that_stopped_after_the_move_says_the_damaged_copy_is_kept_and_how_to_try_again(): void
    {
        $r = $this->harness('refused_after_move');

        $this->assertTrue($r['plan']['repair_refused']);
        $this->assertTrue($r['plan']['repair']['moved']);
        $words = $r['plan']['error'];
        $this->assertStringStartsWith('The repair of the local database started but could not finish. The damaged database is kept aside: nothing was deleted.', $words);
        $this->assertStringContainsString('Press Back, then Next, to try again (for example when the internet is back).', $words);
        $this->assertStringContainsString('(Details: no internet and no kept snapshot', $words);
        $this->assertStringNotContainsString('Nothing was moved', $words);
    }

    public function test_not_elevated_the_page_explains_that_it_could_not_check_the_database(): void
    {
        $r = $this->harness('not_elevated');

        $this->assertFalse($r['plan']['ok'], 'MySQL is down and nothing could repair it');
        $this->assertFalse($r['plan']['repair_refused']);
        $this->assertFalse($r['plan']['repair']['ran']);
        $this->assertStringContainsString('Run as administrator', $r['plan']['repair']['text']);
        foreach ($r['calls'] as $call) {
            $this->assertStringNotContainsString('self-heal', $call, 'never without elevation');
        }
    }

    // ── harness ──────────────────────────────────────────────────────────────

    /** @return array{plan: ?array, plan_error: ?string, update_error: ?string, update_result: ?string, calls: list<string>} */
    private function harness(string $scenario): array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows PowerShell only');
        }
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-wiz-' . $scenario . '-' . bin2hex(random_bytes(4));
        $runtime = $this->root . '\\runtime';
        foreach (['\\install', '\\runtime', '\\data', '\\logs', '\\package\\update'] as $d) {
            mkdir($this->root . $d, 0777, true);
        }
        file_put_contents($this->root . '\\install\\appliance.json', json_encode(['runtime_root' => $runtime, 'php' => 'C:\\php\\php.exe']));
        file_put_contents($runtime . '\\current', '0.8.5');
        file_put_contents($this->root . '\\package\\package-manifest.json', json_encode(['edge_app_version' => '0.9.1']));
        file_put_contents($this->root . '\\package\\update\\edge-update-0.9.1.json', '{}');

        $p = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            base_path('tests/Fixtures/EdgeWizardRepairFirst/Invoke-RepairFirstHarness.ps1'),
            '-ModulePath', base_path('scripts/edge/wizard/BingooEdgeWizard.psm1'), '-Root', $this->root, '-Scenario', $scenario], null, null, null, 120);
        $p->run();
        $file = $this->root . '\\result.json';
        $this->assertFileExists($file, 'harness output: ' . $p->getOutput() . $p->getErrorOutput());
        $raw = (string) file_get_contents($file);

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private function before(array $calls, string $mark): array
    {
        $i = array_search($mark, $calls, true);

        return array_values(array_slice($calls, 0, $i === false ? count($calls) : $i));
    }

    /** @return list<string> */
    private function after(array $calls, string $mark): array
    {
        $i = array_search($mark, $calls, true);

        return $i === false ? [] : array_values(array_slice($calls, $i + 1));
    }

    private function rmTree(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
