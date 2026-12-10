<?php

namespace Tests\MySql;

use App\Services\Edge\EdgeAuthorityService;
use App\Services\Edge\EdgeAuthorityTick;
use App\Services\Edge\EdgeHeartbeatLoop;
use App\Services\Edge\EdgeLocalDbHealthProbe;
use App\Services\Edge\EdgeStandbyFreshnessService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\MySql\Support\EdgeSelfHealHarness;

/**
 * 0.9.1 SELF-HEAL — W1: the appliance heartbeat no longer depends on the local database or on the worker's pulls.
 *
 * 10 Dec: the Branch Server's sales_orders tablespace corrupted, mysqld died on every insert, and because the heartbeat read its
 * sequence from edge_local_meta and rode the authority worker's tick, it went SILENT — the Cloud fenced the shop's Online POS.
 * Proven here on a real MySQL with the real Cloud lease service: the loop beats from the state file with the DB down (health
 * says so, the sequence keeps rising, the edge_state is the file's), seeds the file from edge_local_meta on its first run, adopts
 * a STALE sequence into file AND meta, asks the self-heal task to act on corruption / a crash loop, and while it is alive the
 * worker does not beat (and does when it dies); the worker's pulls stop at the per-tick budget.
 */
class EdgeHeartbeatLoopMySqlTest extends MySqlTenantTestCase
{
    use EdgeSelfHealHarness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSelfHeal();
    }

    protected function tearDown(): void
    {
        $this->tearDownSelfHeal();
        parent::tearDown();
    }

    private function loop(): EdgeHeartbeatLoop
    {
        return app()->make(EdgeHeartbeatLoop::class);
    }

    private function tick(): array
    {
        return app()->make(EdgeAuthorityTick::class)->run('test-worker');
    }

    public function test_first_run_seeds_the_state_file_from_meta_and_beats_with_the_k1_health_block(): void
    {
        // A 0.9.0 appliance upgraded: edge_local_meta holds the lease bookkeeping, there is no state file yet.
        DB::connection('tenant')->table('edge_local_meta')->update(['authority_heartbeat_seq' => 7, 'authority_last_ack_at' => now()->subSeconds(15), 'authority_lease_ttl_seconds' => 60]);
        $this->assertNull($this->stateFile()->read());

        $r = $this->loop()->beatOnce(20);

        $this->assertTrue($r['sent'] && $r['ok'], json_encode($r));
        $this->assertSame(['db', 'ok', 'can_take_over' => true], [$r['source'], $r['db'], 'can_take_over' => $r['can_take_over']]);
        $beat = $this->lastBeat();
        $this->assertSame(8, $beat['seq'], 'seq = max(file, meta) + 1 — continues the 0.9.0 sequence');
        $this->assertSame('standby', $beat['edge_state']);
        $this->assertIsArray($beat['build'], 'the build block rides the beat while the DB answers');
        $this->assertSame(['db', 'can_take_over', 'reason', 'since', 'heal'], array_keys($beat['health']));
        $this->assertSame(['ok', true], [$beat['health']['db'], $beat['health']['can_take_over']]);

        $f = $this->file();
        $this->assertSame([$this->shDevice, 1, $this->branchId], [$f['device_id'], $f['activation_epoch'], $f['branch_id']], 'the file was seeded with THIS binding');
        $this->assertSame(['standby', 8, 'cloud', 60], [$f['edge_state'], $f['seq'], $f['holder_seen'], $f['lease_ttl_seconds']]);
        $this->assertSame(now()->toIso8601String(), $f['last_ack_at']);
        $this->assertSame('loop', $f['writer']);
        $this->assertTrue($this->stateFile()->loopAlive(), 'the loop stamped its liveness');
        $this->assertSame('ok', $f['health']['db']);
        // The DB side of the ack is recorded exactly as before (shared ack path): seq, last ack, watermarks, counters.
        $m = $this->meta();
        $this->assertSame([8, 'sw:cloud-1', 1, 0], [(int) $m->authority_heartbeat_seq, (string) $m->standby_stock_watermark_seen, (int) $m->heartbeat_consecutive_acks, (int) $m->heartbeat_consecutive_failures]);
        $this->assertSame(1, (int) DB::connection('tenant')->table('edge_local_health_probe')->value('probe_count'), 'the write probe upserted its one row');
    }

    public function test_with_the_local_database_down_the_beat_still_leaves_from_the_state_file(): void
    {
        $this->assertTrue($this->loop()->beatOnce(20)['ok']);
        $first = $this->lastBeat()['seq'];
        // An earlier Switch to Offline committed local_active (file + meta), then the local MySQL died.
        DB::connection('tenant')->table('edge_local_meta')->update(['authority_state' => 'local_active']);
        $this->stateFile()->merge(['edge_state' => 'local_active'], 'takeover');
        $this->at(20);
        $this->localDatabaseDown();

        $a = $this->loop()->beatOnce(20);
        $this->at(20);
        $b = $this->loop()->beatOnce(20);

        $this->assertTrue($a['sent'] && $a['ok'] && $b['ok'], json_encode([$a, $b]));
        $this->assertSame(['file', 'down', false], [$a['source'], $a['db'], $a['can_take_over']]);
        $beat = $this->lastBeat();
        $this->assertSame([$first + 1, $first + 2], [$this->beats[1]['seq'], $this->beats[2]['seq']], 'the sequence keeps rising without the DB');
        $this->assertSame('local_active', $beat['edge_state'], 'edge_state comes from the state file');
        $this->assertNull($beat['build'], 'no build block without the DB');
        $this->assertSame('down', $beat['health']['db']);
        $this->assertFalse($beat['health']['can_take_over']);
        $this->assertStringContainsString('not reachable', (string) $beat['health']['reason']);
        $this->assertSame($a['health']['since'], $b['health']['since'], '`since` = when the database went down, kept across beats');
        $this->assertSame($first + 2, $this->file()['seq']);
        $this->assertSame(now()->toIso8601String(), $this->file()['last_ack_at'], 'the ack is recorded in the file');

        // The database returns: the next beat is DB-sourced again and the sequence continues above everything sent.
        $this->localDatabaseUp();
        $this->assertSame('sick', $this->cloudLease()->edge_health, 'the real Cloud stored the K1 block of the DB-down beats (status line: sick, not "Unknown")');
        $this->assertStringContainsString('not reachable', (string) $this->cloudLease()->edge_health_reason);
        $this->at(20);
        $c = $this->loop()->beatOnce(20);
        $this->assertSame(['db', 'ok'], [$c['source'], $c['db']]);
        $this->assertSame('ok', $this->cloudLease()->edge_health);
        $this->assertSame($first + 3, $this->lastBeat()['seq']);
        $this->assertSame($first + 3, (int) $this->meta()->authority_heartbeat_seq, 'meta catches up on the first beat with the DB back');
        $this->assertSame('local_active', $this->lastBeat()['edge_state']);
        $this->assertSame('edge', $this->cloudLease()->holder);
    }

    public function test_with_the_database_down_and_no_state_file_nothing_is_sent(): void
    {
        $this->localDatabaseDown();
        $r = $this->loop()->beatOnce(20);
        $this->localDatabaseUp();

        $this->assertFalse($r['sent']);
        $this->assertSame([], $this->beats, 'a box that never had a state file never took over — it sends nothing');
        $this->assertSame('down', $this->file()['health']['db'], 'the loop still stamps what it saw');
    }

    public function test_a_stale_sequence_is_adopted_into_the_state_file_and_edge_local_meta(): void
    {
        // The Cloud is ahead (this box was restored from an older backup): its lease is at seq 50.
        $this->asCloudLease(50);
        DB::connection('tenant')->table('edge_local_meta')->update(['authority_heartbeat_seq' => 3]);

        $r = $this->loop()->beatOnce(20);
        $this->assertFalse($r['ok']);
        $this->assertSame(4, $this->lastBeat()['seq']);
        $this->assertSame(50, $this->file()['seq'], 'adopted into the file');
        $this->assertSame(50, (int) $this->meta()->authority_heartbeat_seq, 'adopted into edge_local_meta');

        $this->at(20);
        $this->assertTrue($this->loop()->beatOnce(20)['ok']);
        $this->assertSame(51, $this->lastBeat()['seq'], 'the next beat is accepted');

        // The same resync with the DB DOWN goes into the file only — and the next file beat is accepted.
        $this->asCloudLease(80);
        $this->localDatabaseDown();
        $this->at(20);
        $this->assertFalse($this->loop()->beatOnce(20)['ok']);
        $this->assertSame(80, $this->file()['seq']);
        $this->at(20);
        $this->assertTrue($this->loop()->beatOnce(20)['ok']);
        $this->assertSame(81, $this->lastBeat()['seq']);
        $this->localDatabaseUp();
    }

    private function asCloudLease(int $seq): void
    {
        config(['app.role' => 'cloud']);
        try {
            app(\App\Services\Edge\EdgeAuthorityLeaseService::class)->heartbeat(\App\Models\Master\EdgeDevice::where('public_uuid', $this->shDevice)->firstOrFail(), $seq, 'standby');
        } finally {
            config(['app.role' => 'branch_server']);
        }
    }

    public function test_corruption_asks_the_self_heal_task_once_and_still_beats(): void
    {
        $this->assertTrue($this->loop()->beatOnce(20)['ok']);
        // mysqld answers the connect but dies on the INSERT (the 10 Dec signature).
        EdgeLocalDbHealthProbe::fakeWriteProbe(fn () => ['ok' => false, 'errno' => 2013, 'message' => 'SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query']);
        $this->at(20);
        $r = $this->loop()->beatOnce(20);

        $this->assertSame('corrupt', $r['db']);
        $this->assertTrue($r['sent'] && $r['ok'], 'the beat still leaves (from the file)');
        $this->assertSame('file', $r['source']);
        $this->assertSame('corrupt', $this->lastBeat()['health']['db']);
        $this->assertFalse($this->lastBeat()['health']['can_take_over']);
        $this->assertNotNull($r['heal_requested']);
        $request = json_decode((string) file_get_contents($this->stateFile()->healRequestPath()), true);
        $this->assertStringStartsWith('write_probe_failed: ', $request['reason']);
        $this->assertArrayHasKey('requested_at', $request);
        $this->assertSame(['corrupt', 2013, 'heartbeat-loop'], [$request['db'], $request['errno'], $request['by']]);

        // The next beats do not pile up requests (one is waiting; and the cooldown holds after the task took it).
        $this->at(20);
        $this->assertNull($this->loop()->beatOnce(20)['heal_requested']);
        unlink($this->stateFile()->healRequestPath());
        $this->at(20);
        $this->assertNull($this->loop()->beatOnce(20)['heal_requested'], 'cooldown: the self-heal task is working on it');

        // While the self-heal runs the loop reports `healing` and never probes the database.
        $this->stateFile()->merge(['heal' => ['phase' => 'rebuilding', 'started_at' => now()->toIso8601String()]], 'heal');
        EdgeLocalDbHealthProbe::fakeWriteProbe(fn () => throw new \LogicException('must not probe while healing'));
        $this->at(20);
        $h = $this->loop()->beatOnce(20);
        $this->assertSame('healing', $h['db']);
        $this->assertSame(['healing', 'rebuilding'], [$this->lastBeat()['health']['db'], $this->lastBeat()['health']['heal']['phase']]);
        $this->assertFileDoesNotExist($this->stateFile()->healRequestPath());
    }

    public function test_a_crash_loop_of_a_reachable_server_asks_for_a_heal(): void
    {
        $this->assertTrue($this->loop()->beatOnce(20)['ok']);      // reachable
        $this->localDatabaseDown();
        $this->at(20);
        $this->assertNull($this->loop()->beatOnce(20)['heal_requested']);   // stop #1
        $this->localDatabaseUp();
        $this->at(20);
        $this->loop()->beatOnce(20);                                         // back
        $this->localDatabaseDown();
        $this->at(20);
        $r = $this->loop()->beatOnce(20);                                    // stop #2 within 10 minutes
        $this->localDatabaseUp();

        $this->assertNotNull($r['heal_requested']);
        $this->assertStringStartsWith('crash_loop: ', json_decode((string) file_get_contents($this->stateFile()->healRequestPath()), true)['reason']);
    }

    public function test_while_the_loop_is_alive_the_worker_does_not_beat_and_when_it_dies_the_worker_beats(): void
    {
        $this->assertTrue($this->loop()->beatOnce(20)['ok']);
        $this->assertCount(1, $this->beats);

        $this->at(10);
        $t = $this->tick();
        $this->assertCount(1, $this->beats, 'the loop owns the beat — the worker only observes it');
        $this->assertTrue($t['heartbeat']['ok'] && $t['heartbeat']['observed']);
        $this->assertSame('heartbeat-loop', $t['heartbeat']['by']);
        $this->assertSame('standby_freshness', $t['work']['kind'], 'an observed ack still runs the standby work');

        // The loop dies (no stamp for > 2 × interval): the worker beats itself, with the health block.
        $this->at(31);
        $t = $this->tick();
        $this->assertCount(2, $this->beats);
        $this->assertSame('worker', $t['heartbeat']['by']);
        $this->assertTrue($t['heartbeat']['ok']);
        $this->assertSame($this->beats[0]['seq'] + 1, $this->lastBeat()['seq']);
        $this->assertSame('ok', $this->lastBeat()['health']['db']);
        $this->assertSame('worker', $this->file()['writer']);
    }

    public function test_the_per_tick_budget_skips_the_remaining_pulls_and_bounds_the_connect_timeout(): void
    {
        $this->assertTrue(app(EdgeAuthorityService::class)->heartbeat()['ok']);
        config(['edge.sync.connect_timeout' => 10, 'edge.authority.pull_connect_timeout' => 5]);
        $calls = 0;
        $seenConnect = [];
        // A slow pull ran the budget out: the areas after the first are skipped (resumed next tick); the fallback beat hook runs
        // between areas.
        $out = app(EdgeStandbyFreshnessService::class)->tick('authority-worker', microtime(true) - 1, function () use (&$calls, &$seenConnect) {
            $calls++;
            $seenConnect[] = (int) config('edge.sync.connect_timeout');
        });
        $this->assertSame('current', $out['config'], 'the first area always runs');
        $this->assertSame(['skipped:budget', 'skipped:budget', 'skipped:budget', 'skipped:budget'], [$out['stock'], $out['returnable'], $out['supplier_finance'], $out['purchase_return']]);
        $this->assertSame(4, $calls);
        $this->assertSame([5, 5, 5, 5], $seenConnect, 'the per-pull connect timeout is bounded during the tick');
        $this->assertSame(10, (int) config('edge.sync.connect_timeout'), 'and restored afterwards');

        // Within budget every area runs.
        $out = app(EdgeStandbyFreshnessService::class)->tick('authority-worker', microtime(true) + 60);
        $this->assertNotContains('skipped:budget', $out);
    }

    public function test_the_heartbeat_loop_command_runs_once_and_refuses_a_second_instance(): void
    {
        $rc = Artisan::call('edge:local:heartbeat-loop', ['--once' => true]);
        $this->assertSame(0, $rc, Artisan::output());
        $this->assertCount(1, $this->beats);
        $this->assertTrue($this->stateFile()->loopAlive());

        // A second instance while the first holds the lock exits cleanly without beating.
        $dir = $this->stateFile()->directory();
        $lock = fopen($dir . DIRECTORY_SEPARATOR . 'heartbeat-loop.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->assertSame(0, Artisan::call('edge:local:heartbeat-loop', ['--once' => true]));
            $this->assertStringContainsString('already running', Artisan::output());
            $this->assertCount(1, $this->beats);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
