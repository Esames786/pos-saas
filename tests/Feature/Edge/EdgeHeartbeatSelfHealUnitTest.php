<?php

namespace Tests\Feature\Edge;

use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeLocalDbHealthProbe;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 0.9.1 SELF-HEAL (W1 / K1 / K3 / K5) — the pure parts of the appliance heartbeat: how a failed write probe is classified, the exact
 * K1 health block, the state file's sequence reservation, loop liveness, binding check and the heal request file.
 */
class EdgeHeartbeatSelfHealUnitTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'edge-selfheal-unit-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_write_probe_failures_are_classified_corrupt_only_for_crash_and_storage_engine_errors(): void
    {
        // The 10 Dec signature: mysqld died on the INSERT → the client sees the server go away.
        $this->assertSame('corrupt', EdgeLocalDbHealthProbe::classifyWriteFailure(2013, 'SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query')[0]);
        $this->assertSame('corrupt', EdgeLocalDbHealthProbe::classifyWriteFailure(2006, 'MySQL server has gone away')[0]);
        $this->assertSame('corrupt', EdgeLocalDbHealthProbe::classifyWriteFailure(null, 'An existing connection was forcibly closed by the remote host')[0]);
        // Storage-engine / corrupt-table errors.
        $this->assertSame('corrupt', EdgeLocalDbHealthProbe::classifyWriteFailure(1030, 'Got error 168 - Unknown (generic) error from engine')[0]);
        $this->assertSame('corrupt', EdgeLocalDbHealthProbe::classifyWriteFailure(1877, 'Operation cannot be performed. The table is missing, corrupt or contains bad data.')[0]);
        $this->assertSame('corrupt', EdgeLocalDbHealthProbe::classifyWriteFailure(1812, 'Tablespace is missing for table')[0]);
        $this->assertSame('corrupt', EdgeLocalDbHealthProbe::classifyWriteFailure(null, 'InnoDB: Assertion failure in thread')[0]);

        // Not corruption: a rebuild would not help — reported down with the reason, never a heal request.
        [$db, $why] = EdgeLocalDbHealthProbe::classifyWriteFailure(1030, 'Got error 28 from storage engine');
        $this->assertSame('down', $db, 'OS errno 28 = disk full');
        $this->assertStringContainsString('disk is full', $why);
        $this->assertSame('down', EdgeLocalDbHealthProbe::classifyWriteFailure(1114, 'The table is full')[0]);
        $this->assertSame('down', EdgeLocalDbHealthProbe::classifyWriteFailure(1290, 'The MySQL server is running with the --read-only option')[0]);
        $this->assertSame('down', EdgeLocalDbHealthProbe::classifyWriteFailure(1205, 'Lock wait timeout exceeded; try restarting transaction')[0]);
        $this->assertSame('down', EdgeLocalDbHealthProbe::classifyWriteFailure(1142, 'INSERT command denied to user')[0]);
        [$db, $why] = EdgeLocalDbHealthProbe::classifyWriteFailure(9999, 'something else');
        $this->assertSame(['down', 'local database cannot write: the write probe failed (errno 9999)'], [$db, $why]);
    }

    public function test_the_k1_health_block_has_exactly_the_contract_keys(): void
    {
        $block = EdgeLocalDbHealthProbe::toHeartbeatBlock([
            'db' => 'corrupt', 'can_take_over' => false, 'reason' => str_repeat('x', 400), 'since' => '2026-12-10T16:53:00+05:00',
            'heal' => ['phase' => 'rebuilding', 'last_result' => null, 'last_heal_at' => null], 'facts' => ['errno' => 2013],
        ]);
        $this->assertSame(['db', 'can_take_over', 'reason', 'since', 'heal'], array_keys($block));
        $this->assertSame(190, mb_strlen($block['reason']), 'reason is bounded for the Cloud column');
        $this->assertArrayNotHasKey('facts', $block, 'internal facts never leave the appliance');

        $this->assertNull(EdgeLocalDbHealthProbe::healSummary(null));
        $this->assertSame(['phase' => 'done', 'last_result' => 'healed', 'last_heal_at' => '2026-12-10T17:20:00+05:00'],
            EdgeLocalDbHealthProbe::healSummary(['heal' => ['phase' => 'done', 'result' => 'healed', 'started_at' => '2026-12-10T17:00:00+05:00', 'finished_at' => '2026-12-10T17:20:00+05:00']]));
    }

    public function test_a_running_self_heal_is_reported_healing_without_touching_the_database(): void
    {
        $probe = new EdgeLocalDbHealthProbe(new \App\Services\Edge\EdgeLocalDbReadiness());
        \App\Services\Edge\EdgeLocalDbReadiness::fakeProbe(function () {
            throw new \LogicException('the database must not be probed while the self-heal runs');
        });
        try {
            $r = $probe->check(['heal' => ['phase' => 'restoring']]);
        } finally {
            \App\Services\Edge\EdgeLocalDbReadiness::fakeProbe(null);
        }
        $this->assertSame('healing', $r['db']);
        $this->assertStringContainsString('restoring', (string) $r['reason']);
        $this->assertTrue(EdgeAuthorityStateFile::healActive(['heal' => ['phase' => 'restoring']]));
        $this->assertFalse(EdgeAuthorityStateFile::healActive(['heal' => ['phase' => 'done']]));
        $this->assertFalse(EdgeAuthorityStateFile::healActive(['heal' => ['phase' => 'failed']]));
        $this->assertFalse(EdgeAuthorityStateFile::healActive(['heal' => null]));
    }

    public function test_sequences_are_reserved_so_two_writers_never_send_the_same_number(): void
    {
        $file = new EdgeAuthorityStateFile($this->dir);
        $file->merge(['seq' => 40, 'seq_sent' => 40], 'worker');
        $a = $file->allocateSeq(0, 'loop');
        $b = $file->allocateSeq(0, 'switch');             // the switch's direct beat while the loop's beat is in flight
        $c = $file->allocateSeq(45, 'worker');            // the DB's sequence is ahead (restored file)
        $this->assertSame([41, 42, 46], [$a, $b, $c]);
        $this->assertSame(46, $file->read()['seq_sent']);
        $this->assertSame(40, $file->read()['seq'], 'seq = last ACKNOWLEDGED, only an ack moves it');
    }

    public function test_loop_liveness_is_two_intervals_on_the_appliance_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 17:00:00'));
        $file = new EdgeAuthorityStateFile($this->dir);
        $this->assertFalse($file->loopAlive(), 'no loop ever stamped');
        $file->merge(['loop' => ['pid' => 1, 'beat_at' => now()->toIso8601String(), 'interval_seconds' => 20]], 'loop');
        $this->assertTrue($file->loopAlive());
        Carbon::setTestNow(now()->addSeconds(40));
        $this->assertTrue($file->loopAlive(), 'exactly 2 × interval is still alive');
        Carbon::setTestNow(now()->addSeconds(1));
        $this->assertFalse($file->loopAlive(), 'a silent loop → the worker beats itself');
    }

    public function test_the_file_is_trusted_only_for_the_same_binding(): void
    {
        $file = new EdgeAuthorityStateFile($this->dir);
        $file->merge(['device_id' => 'dev-1', 'activation_epoch' => 2, 'branch_id' => 7, 'edge_state' => 'local_active'], 'takeover');
        $meta = (object) ['device_uuid' => 'dev-1', 'activation_epoch' => 2, 'branch_id' => 7];
        $this->assertSame('local_active', $file->readFor($meta)['edge_state']);
        $this->assertNull($file->readFor((object) ['device_uuid' => 'dev-1', 'activation_epoch' => 3, 'branch_id' => 7]), 'a re-activation is another binding');
        $this->assertNull($file->readFor((object) ['device_uuid' => 'dev-2', 'activation_epoch' => 2, 'branch_id' => 7]));
        $this->assertNull($file->readFor((object) ['device_uuid' => 'dev-1', 'activation_epoch' => 2, 'branch_id' => 8]));
        $this->assertSame('local_active', $file->readFor(null)['edge_state'], 'DB down: the file is the only truth');
    }

    public function test_a_heal_request_is_written_once_with_the_k5_shape(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 16:53:00'));
        $file = new EdgeAuthorityStateFile($this->dir);
        $this->assertTrue($file->requestHeal('write_probe_failed: crash', ['db' => 'corrupt', 'errno' => 2013]));
        $this->assertFalse($file->requestHeal('again'), 'a waiting request is not overwritten');
        $body = json_decode((string) file_get_contents($file->healRequestPath()), true);
        $this->assertSame('write_probe_failed: crash', $body['reason']);
        $this->assertSame(now()->toIso8601String(), $body['requested_at']);
        $this->assertSame('corrupt', $body['db']);
        $this->assertSame($this->dir . DIRECTORY_SEPARATOR . 'heal.request', $file->healRequestPath());
    }
}
