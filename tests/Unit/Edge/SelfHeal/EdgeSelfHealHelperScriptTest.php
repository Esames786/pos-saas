<?php

namespace Tests\Unit\Edge\SelfHeal;

use App\Services\Edge\SelfHeal\EdgeSelfHealHelperClient;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * EDGE 0.9.1 SELF-HEAL (privilege split) — the SYSTEM helper script, run for real but NON-elevated in -TestMode against a temp
 * folder: every service / task / ACL / mysqld call is a logged no-op (calls.log) against fakes, everything else (the request
 * folder protocol, validation, the data-folder rename, selfheal.env, the init file, my.ini) is the real code path.
 *
 * Proves: an unknown action is refused, no path can be injected, a stale request is discarded unanswered, responses are atomic
 * and valid, secrets never reach a response or log, the helper refuses to start from a folder others can write (fake AND the real
 * ACL check on a user-owned temp folder), and the PHP client and the helper talk end to end.
 */
class EdgeSelfHealHelperScriptTest extends TestCase
{
    private string $root;

    private const WRITERS = ['BingooEdgePrintWorker', 'BingooEdgeSyncSender', 'BingooEdgeBackup'];

    protected function setUp(): void
    {
        parent::setUp();
        if (DIRECTORY_SEPARATOR !== '\\') {
            $this->markTestSkipped('Windows PowerShell 5.1 helper');
        }
        $this->root = rtrim(sys_get_temp_dir(), '\\/') . '\\e10s3-helper-' . bin2hex(random_bytes(4));
        foreach (['data\\state\\helper', 'data\\config', 'mysql\\bin', 'mysql-data\\mysql', 'fake', 'selfheal'] as $d) {
            mkdir($this->root . '\\' . $d, 0777, true);
        }
        file_put_contents($this->root . '\\mysql\\bin\\mysqld.exe', '');
        file_put_contents($this->root . '\\mysql-data\\ibdata1', 'old data');
        $base = str_replace('\\', '/', $this->root);
        file_put_contents($this->ini(), "[mysqld]\r\nbasedir={$base}/mysql\r\ndatadir={$base}/mysql-data\r\nport=3306\r\nskip-log-bin\r\ninnodb_buffer_pool_size=256M\r\n[client]\r\nport=3306\r\n");
        file_put_contents($this->root . '\\data\\config\\appliance.env', "APP_ENV=production\r\nEDGE_DB_DATABASE=bingoo_edge_local\r\nEDGE_DB_USERNAME=bingoo_edge\r\nEDGE_DB_PASSWORD='Pw-Secret-9x#y'\r\n");
        $this->fake('service', ['state' => 'running', 'pid' => 4242, 'exe' => $this->root . '\\mysql\\bin\\mysqld.exe', 'ini' => $this->ini(), 'recovery' => 'configured']);
        $this->fake('tasks', ['BingooEdgePrintWorker' => 'Running', 'BingooEdgeSyncSender' => 'Ready', 'BingooEdgeHeartbeat' => 'Running', 'BingooPrintAgent' => 'Running']);
        $this->config([]);
    }

    protected function tearDown(): void
    {
        if (isset($this->root) && is_dir($this->root)) {
            (new Process(['cmd.exe', '/d', '/c', 'rmdir', '/s', '/q', $this->root]))->run();
        }
        parent::tearDown();
    }

    private function ini(): string
    {
        return $this->root . '\\mysql\\my.ini';
    }

    private function ipc(): string
    {
        return $this->root . '\\data\\state\\helper';
    }

    private function fake(string $name, array $data): void
    {
        file_put_contents($this->root . '\\fake\\' . $name . '.json', json_encode($data, JSON_UNESCAPED_SLASHES));
    }

    private function config(array $override): void
    {
        $dr = $this->root . '\\data';
        file_put_contents($this->root . '\\selfheal\\helper.json', json_encode(array_merge([
            'v' => 1, 'data_root' => $dr, 'ipc_dir' => $dr . '\\state\\helper', 'mysql_service' => 'BingooEdgeMySQL',
            'appliance_env' => $dr . '\\config\\appliance.env', 'selfheal_env' => $dr . '\\config\\selfheal.env',
            'writer_tasks' => self::WRITERS, 'keep_broken' => 2, 'poll_ms' => 500,
        ], $override), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }

    private function request(string $action, array $extra = [], ?string $at = null, ?string $id = null): string
    {
        $id ??= gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
        file_put_contents($this->ipc() . '\\request-' . $id . '.json', json_encode(array_merge(['v' => 1, 'id' => $id, 'action' => $action,
            'requested_at' => $at ?? gmdate('Y-m-d\TH:i:s\Z')], $extra), JSON_UNESCAPED_SLASHES));

        return $id;
    }

    /** @return array{0: int, 1: string} */
    private function runHelper(array $extra = []): array
    {
        $p = new Process(array_merge(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            base_path('scripts\\edge\\selfheal\\Invoke-EdgeSelfHealHelper.ps1'), '-TestMode', '-TestRoot', $this->root, '-Once'], $extra), null, null, null, 120);
        $p->run();

        return [(int) $p->getExitCode(), $p->getOutput() . $p->getErrorOutput()];
    }

    private function response(string $id): ?array
    {
        $f = $this->ipc() . '\\response-' . $id . '.json';
        if (! is_file($f)) {
            return null;
        }
        $raw = (string) file_get_contents($f);
        $this->assertStringStartsNotWith("\xEF\xBB\xBF", $raw, 'no BOM');
        $r = json_decode($raw, true);
        $this->assertIsArray($r, 'the response is one valid JSON document: ' . $raw);

        return $r;
    }

    private function calls(): string
    {
        $f = $this->root . '\\calls.log';

        return is_file($f) ? (string) file_get_contents($f) : '';
    }

    private function leftovers(): array
    {
        return array_values(array_filter(scandir($this->ipc()) ?: [], fn ($n) => str_ends_with($n, '.tmp') || str_starts_with($n, 'request-')));
    }

    public function test_status_answer_is_atomic_valid_and_the_request_is_taken(): void
    {
        $id = $this->request('mysql.status');
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        $r = $this->response($id);
        $this->assertSame(1, $r['v']);
        $this->assertSame($id, $r['id']);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertSame(['recovery_configured' => true, 'state' => 'running'], $this->ksorted($r['result']));
        $this->assertNull($r['error']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $r['finished_at']);
        $this->assertSame([], $this->leftovers(), 'the request is deleted and no temp file is left');
        $status = json_decode((string) file_get_contents($this->ipc() . '\\helper-status.json'), true);
        $this->assertTrue($status['acl_ok']);
        $this->assertSame('mysql.status', $status['last_action']);
        $this->assertTrue($status['test_mode']);
    }

    public function test_an_unknown_action_is_refused_and_nothing_runs(): void
    {
        $id = $this->request('system.run');
        $bad = $this->request('mysql.Stop');   // case matters
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        $this->assertSame(['ok' => false, 'error' => 'unknown action'], array_intersect_key($this->response($id), ['ok' => 1, 'error' => 1]));
        $this->assertFalse($this->response($bad)['ok']);
        $this->assertSame('', $this->calls(), 'no system call for a refused request');
        $this->assertSame([], $this->leftovers());
    }

    public function test_no_path_or_argument_can_be_injected(): void
    {
        $extraKey = $this->request('datadir.move_aside', ['datadir' => 'C:\\Windows']);
        $stopPath = $this->request('mysql.stop', ['service' => 'Spooler']);
        $traverse = $this->request('datadir.prune_broken', ['names' => ['..\\..\\Windows']]);
        $absolute = $this->request('datadir.prune_broken', ['names' => ['C:\\Windows\\System32']]);
        $notList = $this->request('datadir.prune_broken', ['names' => 'mysql-data-broken-20261201000000']);
        $otherFolder = $this->request('datadir.prune_broken', ['names' => ['mysql']]);   // a real folder beside the data, wrong name
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        foreach ([$extraKey, $stopPath] as $id) {
            $this->assertSame([false, 'invalid request: unexpected key'], [$this->response($id)['ok'], $this->response($id)['error']]);
        }
        foreach ([$traverse, $absolute, $notList] as $id) {
            $this->assertFalse($this->response($id)['ok']);
            $this->assertStringStartsWith('invalid request:', $this->response($id)['error']);
        }
        $r = $this->response($otherFolder);
        $this->assertTrue($r['ok']);
        $this->assertSame(['mysql'], $r['result']['refused'], 'only <datadir>-broken-<14 digits> names beside the data folder');
        $this->assertSame([], $r['result']['deleted']);
        $this->assertDirectoryExists($this->root . '\\mysql');
        $this->assertDirectoryExists($this->root . '\\mysql-data');
        $this->assertStringNotContainsString('rmdir', $this->calls());
        $this->assertStringNotContainsString('move ', $this->calls());
    }

    public function test_a_stale_or_future_request_is_discarded_unanswered(): void
    {
        $stale = $this->request('datadir.move_aside', [], gmdate('Y-m-d\TH:i:s\Z', time() - 11 * 60));
        $future = $this->request('mysql.stop', [], gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 60));
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        $this->assertNull($this->response($stale));
        $this->assertNull($this->response($future));
        $this->assertSame([], $this->leftovers(), 'both requests were taken away');
        $this->assertSame('', $this->calls(), 'nothing ran');
        $this->assertDirectoryExists($this->root . '\\mysql-data');
    }

    public function test_bad_json_wrong_version_and_wrong_id_are_answered_ok_false(): void
    {
        $id1 = gmdate('YmdHis') . '-aaaaaaaaaaaa';
        file_put_contents($this->ipc() . '\\request-' . $id1 . '.json', '{not json');
        $id2 = $this->request('mysql.status', ['v' => 2]);
        $id3 = gmdate('YmdHis') . '-bbbbbbbbbbbb';
        file_put_contents($this->ipc() . '\\request-' . $id3 . '.json', json_encode(['v' => 1, 'id' => 'someone-else', 'action' => 'mysql.status', 'requested_at' => gmdate('Y-m-d\TH:i:s\Z')]));
        file_put_contents($this->ipc() . '\\request-x.json', '{}');   // a bad name: removed, unanswered
        $id4 = gmdate('YmdHis') . '-cccccccccccc';
        file_put_contents($this->ipc() . '\\request-' . $id4 . '.json', str_repeat(' ', 5000));
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        $this->assertSame('invalid request: not a JSON object', $this->response($id1)['error']);
        $this->assertSame('invalid request: v', $this->response($id2)['error']);
        $this->assertSame('invalid request: id', $this->response($id3)['error']);
        $this->assertSame('invalid request: too large', $this->response($id4)['error']);
        $this->assertFileDoesNotExist($this->ipc() . '\\request-x.json');
        $this->assertSame([], $this->leftovers());
    }

    public function test_move_aside_then_initialise_builds_a_fresh_folder_and_keeps_every_secret_out_of_answers_and_logs(): void
    {
        $move = $this->request('mysql.suspend_recovery');
        $move2 = $this->request('datadir.move_aside');
        [$code, $out] = $this->runHelper();
        $this->assertSame(0, $code, $out);
        $this->assertTrue($this->response($move)['ok']);
        $r = $this->response($move2);
        $this->assertTrue($r['ok'], json_encode($r));
        $broken = $r['result']['broken_path'];
        $this->assertMatchesRegularExpression('/\\\\mysql-data-broken-\d{14}$/', $broken);
        $this->assertFileExists($broken . '\\ibdata1', 'the old data is kept, renamed');
        $this->assertDirectoryDoesNotExist($this->root . '\\mysql-data');
        $this->assertStringContainsString('failure "BingooEdgeMySQL" reset= 0 actions= ""', $this->calls());
        $this->assertStringContainsString('service-stop BingooEdgeMySQL', $this->calls());

        // asked again after a power cut: the same folder, nothing moved twice
        $again = $this->request('datadir.move_aside');
        $this->runHelper();
        $this->assertSame(['broken_path' => $broken, 'resumed' => true], $this->ksorted($this->response($again)['result']));

        $init = $this->request('datadir.initialize');
        [$code, $out] = $this->runHelper();
        $this->assertSame(0, $code, $out);
        $r = $this->response($init);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertTrue($r['result']['initialized']);
        $this->assertSame($this->root . '\\data\\config\\selfheal.env', $r['result']['root_password_file']);
        $this->assertFileExists($this->root . '\\mysql-data\\ibdata1');
        $this->assertFileDoesNotExist($this->root . '\\mysql-data.initializing');
        $env = (string) file_get_contents($this->root . '\\data\\config\\selfheal.env');
        $this->assertMatchesRegularExpression('/^MYSQL_ROOT_PASSWORD=[A-HJ-NP-Za-km-z2-9]{28}\r$/m', $env);
        preg_match('/^MYSQL_ROOT_PASSWORD=(\S+)/m', $env, $m);
        $calls = $this->calls();
        $this->assertMatchesRegularExpression('/mysqld --initialize-insecure \(fake\) statements=11 root_first=True init_file=(\S+)/', $calls);
        preg_match_all('/^  sql: (.*)\r$/m', $calls, $sql);
        $this->assertSame([
            "ALTER USER 'root'@'localhost' IDENTIFIED BY '***';",
            "CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY '***';",
            "GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;",
            'CREATE DATABASE IF NOT EXISTS `bingoo_edge_local` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
            "CREATE USER IF NOT EXISTS 'bingoo_edge'@'127.0.0.1' IDENTIFIED BY '***';",
            "GRANT ALL PRIVILEGES ON `bingoo_edge_local`.* TO 'bingoo_edge'@'127.0.0.1';",
            "GRANT ALL PRIVILEGES ON `bingoo\\_edge\\_local\\_broken\\_%`.* TO 'bingoo_edge'@'127.0.0.1';",
            "CREATE USER IF NOT EXISTS 'bingoo_edge'@'localhost' IDENTIFIED BY '***';",
            "GRANT ALL PRIVILEGES ON `bingoo_edge_local`.* TO 'bingoo_edge'@'localhost';",
            "GRANT ALL PRIVILEGES ON `bingoo\\_edge\\_local\\_broken\\_%`.* TO 'bingoo_edge'@'localhost';",
            'FLUSH PRIVILEGES;',
        ], $sql[1], 'the same statements as the PHP direct path (EdgeSelfHealService::initSql)');
        preg_match('/init_file=(\S+)/', $calls, $f);
        $this->assertFileDoesNotExist($f[1], 'the one-time init file is gone');
        $this->assertStringContainsString('icacls.exe "' . $this->root . '\\data\\config\\selfheal.env" /inheritance:r /grant:r *S-1-5-18:F *S-1-5-32-544:F', $calls);
        $this->assertStringContainsString('icacls.exe "' . $this->root . '\\selfheal\\private" /inheritance:r', $calls);
        $this->assertStringContainsString('icacls.exe "' . $f[1] . '" /inheritance:r', $calls, 'the init file is restricted before the SQL is written');
        $this->assertStringContainsString('icacls.exe "' . $this->root . '\\mysql-data" /inheritance:r', $calls);
        $everything = $calls . json_encode($r) . (string) @file_get_contents($this->root . '\\selfheal\\logs\\helper.log') . (string) @file_get_contents($this->ipc() . '\\helper-status.json');
        $this->assertStringNotContainsString($m[1], $everything, 'the new root password is only in selfheal.env');
        $this->assertStringNotContainsString('Pw-Secret-9x', $everything, 'the Edge password is never echoed');

        // the folder exists now and was finished (no .initializing marker): a second initialise refuses to touch it
        $twice = $this->request('datadir.initialize');
        $this->runHelper();
        $this->assertFalse($this->response($twice)['ok']);
        $this->assertStringStartsWith('datadir_exists:', $this->response($twice)['error'] ?? '');
        $this->assertFileExists($this->root . '\\mysql-data\\ibdata1');
    }

    public function test_initialise_refuses_a_data_folder_it_did_not_start(): void
    {
        $this->fake('service', ['state' => 'stopped', 'pid' => 0, 'exe' => $this->root . '\\mysql\\bin\\mysqld.exe', 'ini' => $this->ini()]);
        $id = $this->request('datadir.initialize');
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        $this->assertFalse($this->response($id)['ok']);
        $this->assertStringStartsWith('datadir_exists:', $this->response($id)['error']);
        $this->assertFileExists($this->root . '\\mysql-data\\ibdata1');
        $this->assertSame('old data', file_get_contents($this->root . '\\mysql-data\\ibdata1'));
        $this->assertFileDoesNotExist($this->root . '\\data\\config\\selfheal.env');
    }

    public function test_prune_keeps_the_newest_two_on_disk_and_deletes_only_named_older_ones(): void
    {
        foreach (['20261201000000', '20261202000000', '20261203000000', '20261204000000'] as $ts) {
            mkdir($this->root . '\\mysql-data-broken-' . $ts);
        }
        $id = $this->request('datadir.prune_broken', ['names' => ['mysql-data-broken-20261201000000', 'mysql-data-broken-20261204000000', 'mysql-data-broken-20261130000000']]);
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        $r = $this->response($id)['result'];
        $this->assertSame(['mysql-data-broken-20261201000000', 'mysql-data-broken-20261130000000'], $r['deleted'], 'deleted, or gone already');
        $this->assertSame(['mysql-data-broken-20261204000000'], $r['kept'], 'never one of the newest two on disk');
        $this->assertDirectoryDoesNotExist($this->root . '\\mysql-data-broken-20261201000000');
        $this->assertDirectoryExists($this->root . '\\mysql-data-broken-20261202000000', 'not named = not touched');
        $this->assertDirectoryExists($this->root . '\\mysql-data-broken-20261204000000');
    }

    public function test_writer_tasks_are_only_the_configured_names(): void
    {
        $stop = $this->request('tasks.stop_writers');
        $this->runHelper();
        $r = $this->response($stop);
        $this->assertTrue($r['ok']);
        $this->assertSame(['BingooEdgePrintWorker', 'BingooEdgeSyncSender'], $r['result']['stopped']);
        $this->assertSame(['BingooEdgeBackup'], $r['result']['missing']);
        $calls = $this->calls();
        $this->assertStringContainsString('task-disable BingooEdgePrintWorker', $calls);
        $this->assertStringNotContainsString('Heartbeat', $calls);
        $this->assertStringNotContainsString('BingooPrintAgent', $calls);

        $start = $this->request('tasks.start_writers');
        $this->runHelper();
        $this->assertSame(['BingooEdgePrintWorker', 'BingooEdgeSyncSender'], $this->response($start)['result']['started']);
    }

    public function test_a_config_naming_a_task_the_helper_must_never_stop_is_refused(): void
    {
        foreach ([['writer_tasks' => ['BingooEdgeHeartbeat']], ['writer_tasks' => ['BingooPrintAgent']], ['mysql_service' => 'MySQL80'],
            ['data_root' => 'C:\\Windows'], ['ipc_dir' => 'C:\\Windows\\Temp'], ['extra' => 1]] as $bad) {
            $this->config($bad);
            $id = $this->request('mysql.status');
            [$code, $out] = $this->runHelper();
            $this->assertSame(2, $code, json_encode($bad) . ' ' . $out);
            $this->assertNull($this->response($id));
            @unlink($this->ipc() . '\\request-' . $id . '.json');
        }
    }

    public function test_ensure_durability_adds_the_lines_keeps_sizes_and_restarts_mysql_once(): void
    {
        $id = $this->request('mysql.ensure_durability');
        [$code, $out] = $this->runHelper();

        $this->assertSame(0, $code, $out);
        $r = $this->response($id);
        $this->assertTrue($r['ok'], json_encode($r));
        $this->assertTrue($r['result']['changed']);
        $this->assertTrue($r['result']['restarted']);
        $this->assertSame(['innodb_flush_log_at_trx_commit', 'innodb_doublewrite', 'innodb_flush_method'], $r['result']['missing_before']);
        $ini = (string) file_get_contents($this->ini());
        $this->assertStringContainsString("skip-log-bin\r\ninnodb_buffer_pool_size=256M\r\n# Bingoo Edge 0.9.1 durability (self-heal W6) - keep these lines\r\ninnodb_flush_log_at_trx_commit=1\r\ninnodb_doublewrite=ON\r\ninnodb_flush_method=unbuffered\r\n[client]", $ini);
        $this->assertFalse(\App\Services\Edge\SelfHeal\EdgeMySqlIni::applyDurability($ini, true)['changed'], 'the PHP and PowerShell rules agree');
        $this->assertCount(1, glob($this->ini() . '.bak-*'));
        $this->assertStringContainsString("service-stop BingooEdgeMySQL\r\nservice-start BingooEdgeMySQL", $this->calls());

        $again = $this->request('mysql.ensure_durability');
        $this->runHelper();
        $this->assertFalse($this->response($again)['result']['changed']);
    }

    public function test_it_refuses_to_run_from_a_folder_others_can_write(): void
    {
        $this->fake('acl', ['unprotected' => 'S-1-5-11 may change the helper folder']);
        $id = $this->request('datadir.move_aside');
        [$code, $out] = $this->runHelper();

        $this->assertSame(3, $code, $out);
        $this->assertStringContainsString('HELPER_REFUSED', $out);
        $this->assertFileExists($this->ipc() . '\\request-' . $id . '.json', 'not picked up: the self-heal reports "helper not running"');
        $status = json_decode((string) file_get_contents($this->ipc() . '\\helper-status.json'), true);
        $this->assertFalse($status['acl_ok']);
        $this->assertStringContainsString('S-1-5-11', $status['refused']);
        $this->assertDirectoryExists($this->root . '\\mysql-data');
    }

    public function test_the_real_acl_check_bites_on_a_folder_owned_by_a_normal_user(): void
    {
        $id = $this->request('mysql.status');
        [$code, $out] = $this->runHelper(['-TestRealAcl']);

        $this->assertSame(3, $code, $out);
        $this->assertMatchesRegularExpression('/HELPER_REFUSED: (owned by S-1-5-21-[\d-]+|S-1-5-[\d-]+ may change)/', $out, 'a developer-owned temp folder is not protected');
        $this->assertFileExists($this->ipc() . '\\request-' . $id . '.json');
    }

    public function test_the_php_client_and_the_helper_talk_end_to_end(): void
    {
        $p = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File',
            base_path('scripts\\edge\\selfheal\\Invoke-EdgeSelfHealHelper.ps1'), '-TestMode', '-TestRoot', $this->root, '-MaxSeconds', '40'], null, null, null, 90);
        $p->start();
        try {
            $client = new EdgeSelfHealHelperClient($this->ipc(), 30);
            $r = $client->call('mysql.status', 30);
            $this->assertTrue($r['ok'], json_encode($r) . $p->getOutput());
            $this->assertSame('running', $r['result']['state']);
            $r = $client->call('tasks.stop_writers', 30);
            $this->assertSame(['BingooEdgePrintWorker', 'BingooEdgeSyncSender'], $r['result']['stopped']);
            $r = $client->call('datadir.prune_broken', 30, ['names' => ['..']]);
            $this->assertSame(['ok' => false, 'result' => [], 'error' => 'invalid request: a name is not a plain folder name'], $r);
            $this->assertNotNull($client->status());
            $this->assertSame([], $this->leftovers());
        } finally {
            $p->stop(5);
        }
    }

    private function ksorted(array $a): array
    {
        ksort($a);

        return $a;
    }
}
