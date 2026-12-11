<?php

namespace Tests\Unit\Edge\SelfHeal;

use App\Services\Edge\SelfHeal\EdgeHelperMySqlControl;
use App\Services\Edge\SelfHeal\EdgeMySqlControl;
use App\Services\Edge\SelfHeal\EdgeSelfHealFailure;
use App\Services\Edge\SelfHeal\EdgeSelfHealHelperClient;
use App\Services\Edge\SelfHeal\EdgeSelfHealHelperUnavailable;
use App\Services\Edge\SelfHeal\EdgeSelfHealService;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * EDGE 0.9.1 SELF-HEAL (privilege split) — the LOCAL SERVICE side of the helper file protocol, against a fake helper that lives in
 * the client's sleep hook (it takes the request, then writes a response the way the real helper does), and the MySQL control on
 * top of it. Timeouts are "helper not running", a response that is not a valid answer to THIS request is never trusted.
 */
class EdgeSelfHealHelperClientTest extends TestCase
{
    private string $dir;

    /** @var list<array> requests the fake helper took */
    private array $taken = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-ipc-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        EdgeSelfHealService::removeTree($this->dir);
        parent::tearDown();
    }

    /**
     * @param  \Closure(array): (string|null)  $answer  the raw response text for a taken request (null = take it, never answer)
     */
    private function client(?\Closure $answer, bool $takes = true, int $pickup = 1): EdgeSelfHealHelperClient
    {
        return new EdgeSelfHealHelperClient($this->dir, $pickup, function (int $ms) use ($answer, $takes): void {
            usleep(20_000);
            if (! $takes) {
                return;
            }
            foreach (glob($this->dir . DIRECTORY_SEPARATOR . 'request-*.json') ?: [] as $f) {
                $req = json_decode((string) file_get_contents($f), true);
                unlink($f);   // = picked up
                $this->taken[] = $req;
                $text = $answer !== null ? $answer($req) : null;
                if ($text !== null) {
                    file_put_contents($this->dir . DIRECTORY_SEPARATOR . 'response-' . $req['id'] . '.json', $text);
                }
            }
        });
    }

    private static function ok(array $req, array $result): string
    {
        return json_encode(['v' => 1, 'id' => $req['id'], 'ok' => true, 'result' => $result, 'error' => null, 'finished_at' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    public function test_a_request_is_complete_json_with_only_the_allowed_fields_and_the_answer_is_returned(): void
    {
        $c = $this->client(fn (array $req) => self::ok($req, ['state' => 'running']));
        $r = $c->call('mysql.status', 5);

        $this->assertSame(['ok' => true, 'result' => ['state' => 'running'], 'error' => null], $r);
        $req = $this->taken[0];
        $this->assertSame(['v', 'id', 'action', 'requested_at'], array_keys($req));
        $this->assertSame([1, 'mysql.status'], [$req['v'], $req['action']]);
        $this->assertMatchesRegularExpression('/^\d{14}-[0-9a-f]{12}$/', $req['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $req['requested_at']);
        $this->assertSame([], array_values(array_diff(scandir($this->dir), ['.', '..'])), 'request and response both gone, no temp file left');

        $this->client(fn (array $req) => self::ok($req, ['deleted' => []]))->call('datadir.prune_broken', 5, ['names' => ['mysql-data-broken-20261201000000']]);
        $this->assertSame(['mysql-data-broken-20261201000000'], $this->taken[1]['names']);
    }

    public function test_unknown_actions_and_free_parameters_never_leave_this_process(): void
    {
        $c = $this->client(fn (array $req) => self::ok($req, []));
        foreach ([['system.run', []], ['mysql.stop', ['service' => 'Spooler']], ['datadir.move_aside', ['datadir' => 'C:\\Windows']]] as [$action, $params]) {
            try {
                $c->call($action, 5, $params);
                $this->fail($action . ' must be refused');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame([], $this->taken);
    }

    public function test_an_answer_that_is_not_for_this_request_is_never_trusted(): void
    {
        $bad = [
            'garbage' => fn (array $req) => '{not json',
            'wrong id' => fn (array $req) => json_encode(['v' => 1, 'id' => 'another', 'ok' => true, 'result' => ['state' => 'stopped']]),
            'wrong version' => fn (array $req) => json_encode(['v' => 2, 'id' => $req['id'], 'ok' => true, 'result' => []]),
            'ok not a bool' => fn (array $req) => json_encode(['v' => 1, 'id' => $req['id'], 'ok' => 'yes', 'result' => []]),
            'result not an object' => fn (array $req) => json_encode(['v' => 1, 'id' => $req['id'], 'ok' => true, 'result' => 'stopped']),
        ];
        foreach ($bad as $label => $answer) {
            $r = $this->client($answer)->call('mysql.stop', 5);
            $this->assertSame(['ok' => false, 'result' => [], 'error' => 'invalid helper response'], $r, $label);
        }
    }

    public function test_no_pickup_is_helper_not_running_and_the_request_is_withdrawn(): void
    {
        $c = $this->client(null, takes: false, pickup: 1);
        try {
            $c->call('datadir.move_aside', 600);
            $this->fail('no helper must raise');
        } catch (EdgeSelfHealHelperUnavailable $e) {
            $this->assertStringContainsString('self-heal helper not running (datadir.move_aside not picked up within 1 s)', $e->getMessage());
        }
        $this->assertSame([], glob($this->dir . DIRECTORY_SEPARATOR . 'request-*') ?: [], 'a stale request is not left for a helper that starts later');
    }

    public function test_taken_but_never_answered_is_a_hanging_helper(): void
    {
        $c = $this->client(fn (array $req) => null);
        $this->expectException(EdgeSelfHealHelperUnavailable::class);
        $this->expectExceptionMessage('self-heal helper did not answer datadir.initialize within 1 s');
        $c->call('datadir.initialize', 1);
    }

    public function test_no_request_folder_means_the_attended_setup_never_installed_the_helper(): void
    {
        $c = new EdgeSelfHealHelperClient($this->dir . DIRECTORY_SEPARATOR . 'missing');
        $this->expectException(EdgeSelfHealHelperUnavailable::class);
        $this->expectExceptionMessage('attended setup needed');
        $c->call('mysql.status', 5);
    }

    public function test_the_mysql_control_maps_helper_answers_and_refusals(): void
    {
        $answers = [];
        $c = $this->client(function (array $req) use (&$answers) {
            $a = array_shift($answers[$req['action']]);

            return json_encode(['v' => 1, 'id' => $req['id']] + $a);
        });
        $m = new EdgeHelperMySqlControl($c, 1);   // port 1: nothing listens (stop() waits for "closed")
        $this->assertSame('helper', $m->mode());

        $answers['mysql.status'] = [['ok' => true, 'result' => ['state' => 'running']], ['ok' => true, 'result' => ['state' => 'weird']], ['ok' => false, 'result' => [], 'error' => 'x']];
        $this->assertSame(EdgeMySqlControl::RUNNING, $m->state());
        $this->assertSame(EdgeMySqlControl::UNKNOWN, $m->state());
        $this->assertSame(EdgeMySqlControl::UNKNOWN, $m->state());

        $answers['mysql.stop'] = [['ok' => true, 'result' => ['state' => 'stopped']], ['ok' => true, 'result' => ['state' => 'running']]];
        $this->assertTrue($m->stop(5));
        $this->assertFalse($m->stop(5), 'not stopped = not stopped, whatever ok says');

        $answers['datadir.move_aside'] = [['ok' => true, 'result' => ['broken_path' => 'C:\\BingooEdge\\mysql-data-broken-20261210100000']], ['ok' => true, 'result' => ['missing' => true]],
            ['ok' => false, 'result' => [], 'error' => 'mysql_not_stopped: MySQL is running']];
        $this->assertSame('C:\\BingooEdge\\mysql-data-broken-20261210100000', $m->moveDataAside());
        $this->assertNull($m->moveDataAside());
        try {
            $m->moveDataAside();
            $this->fail('a refused move is a failed step');
        } catch (EdgeSelfHealFailure $e) {
            $this->assertTrue($e->retryable);
            $this->assertStringContainsString('mysql_not_stopped', $e->getMessage());
        }

        $answers['datadir.initialize'] = [['ok' => true, 'result' => ['initialized' => true]], ['ok' => false, 'result' => [], 'error' => 'datadir_exists: C:\\BingooEdge\\mysql-data exists'],
            ['ok' => false, 'result' => [], 'error' => 'not_protected: S-1-5-11 may change C:\\BingooEdge'], ['ok' => false, 'result' => [], 'error' => 'initialize_failed: mysqld exited 1 (MY-013236)']];
        $m->initialiseDataFolder();
        foreach ([[false, 'datadir_exists'], [false, 'not_protected'], [true, 'initialize_failed']] as [$retry, $what]) {
            try {
                $m->initialiseDataFolder();
                $this->fail($what);
            } catch (EdgeSelfHealFailure $e) {
                $this->assertSame($retry, $e->retryable, $what . ': ' . ($retry ? 'retried' : 'a person'));
            }
        }

        $answers['datadir.prune_broken'] = [['ok' => true, 'result' => ['deleted' => ['mysql-data-broken-20261201000000'], 'kept' => [], 'refused' => []]]];
        $this->assertSame(['D:/x/mysql-data-broken-20261201000000'], $m->pruneBroken(['D:/x/mysql-data-broken-20261201000000', 'D:/x/mysql-data-broken-20261202000000']));
        $this->assertSame(['mysql-data-broken-20261201000000', 'mysql-data-broken-20261202000000'], end($this->taken)['names'], 'names only, never paths');

        $answers['mysql.ensure_durability'] = [['ok' => true, 'result' => ['changed' => true, 'missing_before' => ['innodb_doublewrite'], 'restarted' => true]]];
        $this->assertSame(['ok' => true, 'changed' => true, 'missing_before' => ['innodb_doublewrite'], 'restarted' => true, 'error' => null], $m->ensureDurability());
    }

    public function test_a_facts_question_never_waits_for_a_silent_helper(): void
    {
        $c = $this->client(null, takes: false, pickup: 30);
        $m = new EdgeHelperMySqlControl($c, 1);
        $t = microtime(true);
        $this->assertNull($m->recoveryConfigured(), 'no helper heartbeat: unknown, at once');
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . EdgeSelfHealHelperClient::STATUS_FILE, json_encode(['v' => 1, 'beat_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 600)]));
        $this->assertNull($m->recoveryConfigured(), 'a heartbeat 10 minutes old: unknown, at once');
        $this->assertLessThan(2, microtime(true) - $t);
        $this->assertSame([], $this->taken);
    }
}
