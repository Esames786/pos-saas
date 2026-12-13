<?php

namespace Tests\Unit\Edge\SelfHeal;

use App\Models\Edge\EdgeLocalMeta;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeBackupKeyProvider;
use App\Services\Edge\EdgeLocalBootstrapImporter;
use App\Services\Edge\SelfHeal\EdgeKeptSnapshotStore;
use App\Services\Edge\SelfHeal\EdgeMySqlControl;
use App\Services\Edge\SelfHeal\EdgeMySqlErrorLogScanner;
use App\Services\Edge\SelfHeal\EdgeMySqlInstance;
use App\Services\Edge\SelfHeal\EdgeNoMySqlControl;
use App\Services\Edge\SelfHeal\EdgeOwnDataRecoveryContract;
use App\Services\Edge\SelfHeal\EdgeSelfHealContext;
use App\Services\Edge\SelfHeal\EdgeSelfHealDb;
use App\Services\Edge\SelfHeal\EdgeSelfHealFailure;
use App\Services\Edge\SelfHeal\EdgeSelfHealIntegrityProbe;
use App\Services\Edge\SelfHeal\EdgeSelfHealService;
use App\Services\Edge\SelfHeal\EdgeSelfHealState;
use App\Services\Edge\SelfHeal\EdgeSelfHealStepRunner;
use App\Services\Edge\SelfHeal\EdgeWriterTaskControl;
use Carbon\CarbonImmutable;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Tests\TestCase;

/**
 * EDGE 0.9.1 SELF-HEAL (W3/K5) — the orchestration, driven through fakes: MySQL control, writer tasks (the real
 * EdgeWriterTaskControl with a recording executor), child steps, CHECK TABLE probe, K9 own-data recovery. The data folder,
 * the broken folders, the state file, the error log and the kept snapshots are REAL files in a temp directory.
 * mysqld --initialize is the one seam replaced (TestableSelfHealService); the real-mysqld rehearsal runs it for real.
 */
class EdgeSelfHealServiceTest extends TestCase
{
    private const SECRET = 'edge-db-password-never-in-state';

    private string $root;

    private FakeHealDb $db;

    private FakeMySqlControl $mysql;

    private FakeStepRunner $runner;

    private FakeIntegrityProbe $probe;

    private FakeOwnData $own;

    private RecordingHealState $state;

    private EdgeMySqlInstance $inst;

    private EdgeKeptSnapshotStore $snapshots;

    private EdgeWriterTaskControl $writers;

    /** @var list<list<string>> */
    private array $writerCalls = [];

    private CarbonImmutable $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-heal-' . bin2hex(random_bytes(4));
        foreach (['mysql/bin', 'mysql-data/bingoo_edge_unit', 'state', 'heal', 'snapshots', 'config', 'gateway'] as $d) {
            mkdir($this->root . '/' . $d, 0777, true);
        }
        touch($this->root . '/mysql/bin/' . (DIRECTORY_SEPARATOR === '\\' ? 'mysqld.exe' : 'mysqld'));
        file_put_contents($this->root . '/mysql-data/bingoo_edge_unit/sales_orders.ibd', 'OLD-DATA');
        file_put_contents($this->root . '/mysql/my.ini', "[mysqld]\nport=3399\n");
        file_put_contents($this->root . '/gateway/service-plan.json', json_encode(['tasks' => [
            ['name' => 'BingooEdgeWeb1', 'artisan_command' => 'edge:local:serve'],
            ['name' => 'BingooEdgePrintWorker', 'artisan_command' => 'edge:local:print-worker'],
            ['name' => 'BingooEdgeSyncSender', 'artisan_command' => 'edge:local:sync-send'],
            ['name' => 'BingooEdgeHeartbeat', 'artisan_command' => 'edge:local:heartbeat-loop'],
        ]]));
        config([
            'app.role' => null,
            'edge.self_heal.enabled' => true,
            'edge.self_heal.unreachable_grace_seconds' => 300,
            'edge.self_heal.keep_broken' => 2,
            'edge.self_heal.retry_base_minutes' => 5,
            'edge.self_heal.retry_max_minutes' => 360,
            'edge.self_heal.integrity_every_hours' => 24,
            'edge.sync.device_id' => 'device-unit-1',
            'edge.sync.device_secret' => 'device-secret-unit',
            'edge.backup.recovery_key' => 'configured',
        ]);
        $n = fn (string $p) => EdgeMySqlInstance::norm($this->root . '/' . $p);
        $this->inst = new EdgeMySqlInstance($n('mysql/my.ini'), $n('mysql'), $n('mysql-data'), 3399, $n('mysql-error.log'), 'BingooEdgeMySQL');
        $this->db = new FakeHealDb(['host' => '127.0.0.1', 'port' => 3399, 'database' => 'bingoo_edge_unit', 'username' => 'bingoo_edge', 'password' => self::SECRET]);
        $this->mysql = new FakeMySqlControl($this->db);
        $this->runner = new FakeStepRunner($this->db);
        $this->probe = new FakeIntegrityProbe();
        $this->own = new FakeOwnData();
        $this->own->db = $this->db;
        $this->state = new RecordingHealState(new EdgeAuthorityStateFile($this->root . '/state'));
        $this->snapshots = new EdgeKeptSnapshotStore(new FixedKeyProvider(), $this->root . '/snapshots');
        $this->writers = new EdgeWriterTaskControl('tasks', $this->root . '/gateway/service-plan.json', function (array $cmd, int $timeout): array {
            $this->writerCalls[] = $cmd;

            return [0, '', ''];
        });
        $this->t = CarbonImmutable::parse('2026-12-10T10:00:00+00:00');
    }

    protected function tearDown(): void
    {
        EdgeSelfHealService::removeTree($this->root);
        parent::tearDown();
    }

    private function service(?EdgeMySqlControl $mysql = null): TestableSelfHealService
    {
        return new TestableSelfHealService(new EdgeSelfHealContext($this->state, $this->db, $this->inst, $mysql ?? $this->mysql, $this->writers, $this->runner,
            $this->probe, $this->own, $this->snapshots, new EdgeMySqlErrorLogScanner(), $this->root . '/config/selfheal.env', $this->root . '/heal'));
    }

    private function heal(string $mode = EdgeSelfHealService::MODE_IF_NEEDED, int $atSeconds = 0, ?TestableSelfHealService $svc = null): array
    {
        $this->state->phases = [];

        return ($svc ?? $this->service())->run(['mode' => $mode, 'now' => $this->t->addSeconds($atSeconds), 'lock_wait_seconds' => 0]);
    }

    private function crashMarker(int $secondsBefore = 60): void
    {
        $at = $this->t->subSeconds($secondsBefore)->format('Y-m-d\TH:i:s.u\Z');
        file_put_contents($this->root . '/mysql-error.log', "{$at} 0 [System] [MY-010116] [Server] mysqld.exe (mysqld 8.0.30) starting as process 1\n"
            . "{$at} 0 [ERROR] [MY-011971] [InnoDB] Page [page id: space=411, page number=5] log sequence number 98765 is in the future! Current system log sequence number 4321.\n", FILE_APPEND);
    }

    private function request(string $reason = 'write probe failed 3 times'): void
    {
        file_put_contents($this->root . '/state/heal.request', json_encode(['requested_at' => $this->t->subSeconds(30)->toIso8601String(), 'reason' => $reason]));
    }

    private function brokenFolders(): array
    {
        return array_map('basename', $this->inst->brokenFolders());
    }

    private function writerActions(): array
    {
        return array_map(fn ($c) => $c[array_search('-Action', $c, true) + 1], $this->writerCalls);
    }

    private function stateFileText(): string
    {
        return (string) file_get_contents($this->root . '/state/authority.json');
    }

    // ── healthy ─────────────────────────────────────────────────────────────

    public function test_a_healthy_box_answers_fast_and_runs_the_full_check_only_when_due(): void
    {
        $r = $this->heal();
        $this->assertSame(['healthy', 0], [$r['result'], $r['exit_code']]);
        $this->assertSame(1, $this->probe->calls, 'first run: one full CHECK TABLE');

        $r = $this->heal(atSeconds: 120);
        $this->assertSame('healthy', $r['result']);
        $this->assertSame(1, $this->probe->calls, 'the 2-minute steady state: no CHECK TABLE');

        $this->db->uptime = 30;   // mysqld restarted since the last check (power cut, crash, reboot)
        $this->heal(atSeconds: 240);
        $this->assertSame(2, $this->probe->calls, 'after a mysqld restart the check runs again');

        $this->db->uptime = 999999;
        $this->heal(atSeconds: 25 * 3600);
        $this->assertSame(3, $this->probe->calls, 'and once a day');

        $h = $this->state->heal();
        $this->assertNull($h['phase'], 'no heal was started');
        $this->assertSame('ok', $h['last_integrity']['verdict']);
        $this->assertNotNull($h['last_check_at']);
        $this->assertNotNull($h['last_good_at']);
        $this->assertSame([], $this->writerCalls, 'no task was touched');
        $this->assertSame([], $this->mysql->calls, 'MySQL was not touched');
        $this->assertSame(0, $this->own->captures);
    }

    public function test_a_heal_request_on_a_healthy_database_is_a_false_alarm_and_is_consumed(): void
    {
        $this->heal();
        $this->request();
        $r = $this->heal(atSeconds: 120);

        $this->assertSame('healthy', $r['result']);
        $this->assertStringContainsString('heal request checked', $r['detail']);
        $this->assertSame(2, $this->probe->calls, 'a request always gets a full CHECK TABLE');
        $this->assertFileDoesNotExist($this->root . '/state/heal.request');
        $this->assertSame('false_alarm', $this->state->heal()['last_check']['result']);
        $this->assertSame([], $this->writerCalls);
    }

    public function test_a_login_refusal_is_reported_and_never_repaired(): void
    {
        $this->db->reachable = false;
        $this->db->errorKind = 'access_denied';
        $this->crashMarker();
        $r = $this->heal();

        $this->assertSame(['skipped', 0], [$r['result'], $r['exit_code']]);
        $this->assertStringContainsString('refused the login', $r['detail']);
        $this->assertSame([], $this->mysql->calls);
        $this->assertSame([], $this->writerCalls);
        $this->assertSame(['bingoo_edge_unit'], array_map('basename', glob($this->root . '/mysql-data/*') ?: []));
    }

    /** 0.9.3 (Sandbox R2, 11 Dec): a MySQL control that cannot tell the state is never read as "down" — nothing is rebuilt. */
    public function test_an_unknown_mysql_state_is_never_a_reason_to_rebuild(): void
    {
        $this->db->reachable = false;
        $this->db->errorKind = 'refused';
        $this->mysql->state = EdgeMySqlControl::UNKNOWN;
        $this->own->journal = 0;
        foreach ([0, 130, 600] as $at) {
            $r = $this->heal(atSeconds: $at);
            $this->assertSame(['skipped', 0], [$r['result'], $r['exit_code']], json_encode($r));
            $this->assertStringContainsString('cannot tell whether MySQL runs', $r['detail']);
        }
        $this->assertSame([], $this->mysql->calls, 'no stop / start it cannot control');
        $this->assertSame([], $this->writerCalls);
        $this->assertSame([], $this->brokenFolders(), 'nothing moved aside');
        $this->assertSame(['bingoo_edge_unit'], array_map('basename', glob($this->root . '/mysql-data/*') ?: []));
    }

    public function test_the_seed_of_the_k3_state_file_comes_from_edge_local_meta_once(): void
    {
        $this->db->pdo->exec('CREATE TABLE edge_local_meta (singleton_guard INTEGER, runtime_state TEXT, tenant_code TEXT, branch_id INTEGER, device_uuid TEXT, activation_epoch INTEGER,
            authority_state TEXT, authority_heartbeat_seq INTEGER, authority_last_ack_at TEXT, authority_lease_ttl_seconds INTEGER, authority_cloud_holder_seen TEXT)');
        $this->db->pdo->exec("INSERT INTO edge_local_meta VALUES (1, 'bootstrapped', 'tenant-a', 7, 'device-uuid-7', 3, 'standby', 41, NULL, 600, 'cloud')");

        $this->heal();
        $s = (new EdgeAuthorityStateFile($this->root . '/state'))->read();
        $this->assertSame('device-uuid-7', $s['device_id']);
        $this->assertSame(7, $s['branch_id']);
        $this->assertSame('standby', $s['edge_state']);
        $this->assertSame(41, $s['seq']);

        $this->assertFalse($this->service()->seedAuthorityState(), 'never overwrites what is there');
    }

    // ── the full rebuild ────────────────────────────────────────────────────

    public function test_a_crash_marker_rebuilds_the_data_folder_phase_by_phase_and_keeps_the_broken_one(): void
    {
        $this->db->census = [2, 3, 0];
        $this->own->capture = ['ok' => true, 'file' => 'capture-1.enc', 'counts' => ['outbox_unsynced' => 2, 'credentials' => 3, 'local_customers' => 0], 'unreadable_tables' => []];
        $this->crashMarker();
        $this->request();
        $svc = $this->service();
        $r = $this->heal(svc: $svc);

        $this->assertSame(['healed', 0], [$r['result'], $r['exit_code']], json_encode($r));
        $this->assertSame('datadir', $r['kind']);
        $this->assertSame(['detecting', 'stopping', 'moving_aside', 'initialising', 'schema', 'pulling_cloud', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames());

        // the broken data is renamed, never deleted; the new folder is a fresh one
        $this->assertSame(['mysql-data-broken-20261210100000'], $this->brokenFolders());
        $this->assertSame('OLD-DATA', file_get_contents($this->root . '/mysql-data-broken-20261210100000/bingoo_edge_unit/sales_orders.ibd'));
        $this->assertDirectoryExists($this->root . '/mysql-data');
        $this->assertFileDoesNotExist($this->root . '/mysql-data/bingoo_edge_unit/sales_orders.ibd');
        $this->assertSame(1, $svc->initialised);

        // MySQL: recovery actions suspended while the folder is swapped, stopped, started on the new folder, recovery back
        $this->assertSame(['suspend', 'stop', 'start', 'restore'], $this->mysql->calls);
        // writers: stopped (the heartbeat loop, web, gateway and the self-heal keep running), started again at the end
        $this->assertSame(['Stop', 'Start'], $this->writerActions());
        $exclude = explode(',', $this->writerCalls[0][array_search('-Exclude', $this->writerCalls[0], true) + 1]);
        sort($exclude);
        $this->assertSame(['BingooEdgeGateway', 'BingooEdgeHeartbeat', 'BingooEdgeSelfHeal', 'BingooEdgeSelfHealHelper', 'BingooEdgeWeb1'], $exclude);
        $this->assertStringNotContainsString('PrintAgent', json_encode($this->writerCalls));

        // child steps in order: schema -> Cloud pull -> health; CHECK TABLE twice (detect + verify)
        $this->assertSame(['edge:local:db-init', 'edge:local:bootstrap-pull', 'edge:local:health', 'edge:local:journal'], $this->runner->calls, 'the journal is re-seeded last');
        $this->assertSame(2, $this->probe->calls);
        $this->assertSame(['capture-1.enc'], $this->own->restoredFrom);

        $h = $this->state->heal();
        $this->assertSame('healed', $h['last_result']);
        $this->assertTrue($h['own_data']['proven']);
        $this->assertSame(['outbox_unsynced' => 2, 'credentials' => 3, 'local_customers' => 0], $h['own_data']['census']);
        $this->assertCount(1, $h['kept']);
        $this->assertTrue($h['kept'][0]['own_data_proven']);
        $this->assertFalse($h['writers_stopped']);
        $this->assertSame('cloud', $h['bookmarks']['summary']['bootstrap']['source']);
        $this->assertFileDoesNotExist($this->root . '/state/heal.request', 'the request this heal served is consumed');
        $this->assertFileExists($this->root . '/state/heal.request.served', '... and kept as evidence');
        $this->assertSame($this->t->toIso8601String(), $h['rebuilt_at'], 'the moment the database was replaced (stale enrolment assertions)');
        $this->assertNull($h['action_needed']);
        $this->assertSame('ok', $h['journal_checkpoint']);
        $this->assertSame(['outbox_unsynced' => 2, 'credentials' => 3, 'local_customers' => 0], $h['own_data']['restore']['present'], 'counted again in the rebuilt database');
        $this->assertStringNotContainsString(self::SECRET, $this->stateFileText(), 'no secret in the state file');

        // and the next 2-minute run is a quiet healthy check (the old marker is behind the cursor)
        $this->db->uptime = 999999;
        $r = $this->heal(atSeconds: 120);
        $this->assertSame('healthy', $r['result']);
    }

    public function test_a_backup_written_heal_request_with_appended_updates_is_read_by_its_reason(): void
    {
        file_put_contents($this->root . '/state/heal.request', json_encode(['v' => 1, 'requested_at' => '2026-12-10T09:58:00+00:00', 'requested_by' => 'backup',
            'reason' => 'backup could not read sales_orders (errno 2013)', 'updates' => [['at' => '2026-12-10T09:59:00+00:00', 'reason' => 'again']]]));
        $r = $this->heal(EdgeSelfHealService::MODE_CHECK_ONLY);
        $this->assertSame('healthy', $r['result'], 'a full check found nothing: a false alarm');
        $this->assertSame('request', $r['findings'][0]['what']);
        $this->assertStringContainsString('backup could not read sales_orders', $r['findings'][0]['detail']);
        $this->assertFileExists($this->root . '/state/heal.request', '--check-only never consumes a request');

        file_put_contents($this->root . '/state/heal.request', 'not json at all');
        $this->assertSame('unreadable request file', $this->state->request()['reason'], 'an unreadable request still counts');
    }

    public function test_pins_of_an_older_activation_generation_are_the_one_human_action_after_a_heal(): void
    {
        $this->db->census = [0, 2, 0];
        $this->own->capture = ['ok' => true, 'file' => 'capture-epoch.enc', 'counts' => ['edge_sync_outbox' => 0, 'edge_local_user_credentials' => 2, 'customers' => 5], 'unreadable_tables' => []];
        $this->own->restore = ['ok' => true, 'source' => 'capture:capture-epoch.enc', 'counts' => ['credentials' => 2], 'missing' => [
            'credentials_stale_epoch: 2 PIN/password credential(s) belong to activation generation(s) 3 but this Branch Server is generation 4 - they were kept, not re-stamped; re-enrol those users through the setup wizard user step.',
        ]];
        $this->crashMarker();
        $r = $this->heal();

        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertStringContainsString('ACTION: re-enrol the PIN users', $r['detail']);
        $h = $this->state->heal();
        $this->assertStringContainsString('credentials_stale_epoch: 2', $h['action_needed']);
        $this->assertTrue($h['own_data']['proven'], 'the 2 PINs were proven captured from S4\'s per-table counts');
        $this->assertSame(['outbox_unsynced' => 0, 'credentials' => 2, 'local_customers' => 5], EdgeSelfHealService::ownCounts(['edge_sync_outbox' => 0, 'edge_local_user_credentials' => 2, 'customers' => 5, 'edge_local_meta' => 1]));
        $this->assertSame(['credentials' => 1], EdgeSelfHealService::ownCounts(['credentials' => 1, 'edge_local_user_credentials' => 9]), 'category keys win');
    }

    public function test_own_data_that_cannot_be_proven_stops_before_anything_moves_and_is_retried_after_the_back_off(): void
    {
        $this->db->census = [5, 0, 0];
        $this->own->capture = ['ok' => false, 'file' => null, 'counts' => [], 'unreadable_tables' => ['edge_sync_outbox']];
        $this->crashMarker();
        $r = $this->heal();

        $this->assertSame(['unsafe', 1], [$r['result'], $r['exit_code']]);
        $this->assertStringContainsString('5 outbox unsynced', $r['detail']);
        $this->assertStringContainsString('nothing was moved', $r['detail']);
        $this->assertSame(['detecting', 'stopping', 'failed'], $this->state->phaseNames());
        $this->assertSame([], $this->brokenFolders(), 'nothing was moved');
        $this->assertSame('OLD-DATA', file_get_contents($this->root . '/mysql-data/bingoo_edge_unit/sales_orders.ibd'));
        $this->assertNotContains('stop', $this->mysql->calls, 'MySQL was never stopped');
        $this->assertSame(['Stop', 'Start'], $this->writerActions(), 'the writers run again (the sync sender may drain the events)');
        $h = $this->state->heal();
        $this->assertTrue($h['retryable']);
        $this->assertSame($this->t->addMinutes(5)->toIso8601String(), $h['next_retry_at']);
        $this->assertSame('stopping', $h['bookmarks']['failed_phase']);

        $r = $this->heal(atSeconds: 60);
        $this->assertSame(['waiting', 3], [$r['result'], $r['exit_code']], 'the back-off is honoured');
        $this->assertCount(2, $this->writerCalls);

        // the capture works now: the retry repeats the proof and heals (the old marker still counts - evidence is not forgotten)
        $this->own->capture = ['ok' => true, 'file' => 'capture-2.enc', 'counts' => ['outbox_unsynced' => 5, 'credentials' => 0, 'local_customers' => 0], 'unreadable_tables' => []];
        $r = $this->heal(atSeconds: 6 * 60);
        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame(['stopping', 'moving_aside', 'initialising', 'schema', 'pulling_cloud', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames());
        $this->assertSame(['capture-2.enc'], $this->own->restoredFrom);
        $this->assertSame(0, $this->state->heal()['attempts']);
    }

    public function test_an_unreadable_old_database_needs_the_journal_and_the_restore_must_give_it_all_back(): void
    {
        $this->crashMarker();
        $this->db->reachable = false;
        $this->mysql->state = EdgeMySqlControl::STOPPED;
        $this->mysql->startWorks = false;
        $r = $this->heal();

        $this->assertSame('unsafe', $r['result']);
        $this->assertStringContainsString('no journal', $r['detail']);
        $this->assertSame([], $this->brokenFolders());
        $this->assertTrue($this->state->heal()['retryable']);

        // S4's journal knows 3 unsynced events; the old server still does not start (the new folder does); the installer's
        // --force-check skips the back-off
        $this->own->journal = 3;
        $this->own->restore = ['ok' => true, 'source' => 'backup+journal', 'counts' => ['outbox_unsynced' => 3, 'credentials' => 0, 'local_customers' => 0], 'missing' => []];
        $this->mysql->state = EdgeMySqlControl::STOPPED;
        $this->db->reachable = false;
        $r = $this->heal(EdgeSelfHealService::MODE_FORCE_CHECK, 60);

        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame(['stopping', 'moving_aside', 'initialising', 'schema', 'pulling_cloud', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames(),
            'the evidence (log marker) is not re-decided: the retry resumes at the own-data proof');
        $this->assertSame([null], $this->own->restoredFrom, 'no capture: backup + journal');
        $this->assertSame('after_restore', $this->state->heal()['own_data']['proven']);
        $this->assertSame(3, $this->state->heal()['own_data']['journal_unsynced']);
    }

    /**
     * A readable old database whose own data no verified capture covers: S4's journal is the proof when it accounts for at least the
     * unsynced events counted; the restore (backup + journal) must then give back the WHOLE census. Unsafe before any move only when
     * there is no journal (or it has fewer events than the database).
     */
    public function test_a_readable_database_without_a_capture_is_proven_by_the_journal_and_must_get_its_whole_census_back(): void
    {
        $this->db->census = [3, 2, 1];
        $this->own->capture = ['ok' => false, 'file' => null, 'counts' => [], 'unreadable_tables' => []];
        $this->crashMarker();

        $this->own->journal = 2;   // the journal lags the database: not a proof
        $r = $this->heal();
        $this->assertSame(['unsafe', 1], [$r['result'], $r['exit_code']]);
        $this->assertStringContainsString('the journal has only 2 unsynced', $r['detail']);
        $this->assertStringContainsString('nothing was moved', $r['detail']);
        $this->assertSame([], $this->brokenFolders());

        $this->own->journal = 3;
        $this->own->restore = ['ok' => true, 'source' => 'backup+journal', 'counts' => ['outbox_unsynced' => 3, 'credentials' => 2, 'local_customers' => 1], 'missing' => []];
        $r = $this->heal(EdgeSelfHealService::MODE_FORCE_CHECK, 60);
        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame([null], $this->own->restoredFrom, 'no capture to restore from: backup + journal');
        $own = $this->state->heal()['own_data'];
        $this->assertSame([EdgeSelfHealService::PROVEN_BY_JOURNAL, 3], [$own['proven'], $own['journal_unsynced']]);
        $this->assertSame(['mysql-data-broken-20261210100100'], $this->brokenFolders());
        $this->assertTrue($this->state->heal()['kept'][0]['own_data_proven']);
    }

    public function test_a_journal_proof_whose_restore_misses_a_pin_keeps_the_broken_folder_for_a_person(): void
    {
        $this->db->census = [1, 2, 0];
        $this->own->capture = ['ok' => false, 'file' => null, 'counts' => [], 'unreadable_tables' => []];
        $this->own->journal = 1;
        $this->own->restore = ['ok' => true, 'source' => 'backup+journal', 'counts' => ['outbox_unsynced' => 1, 'credentials' => 1, 'local_customers' => 0], 'missing' => []];
        $this->crashMarker();
        $r = $this->heal();

        $this->assertSame('unsafe', $r['result']);
        $this->assertStringContainsString('credentials 1/2', $r['detail'], 'the whole census counted before the move, not only the journal events');
        $this->assertSame(['mysql-data-broken-20261210100000'], $this->brokenFolders());
        $this->assertFalse($this->state->heal()['kept'][0]['own_data_proven'], 'never pruned');
        $this->assertSame('OLD-DATA', file_get_contents($this->root . '/mysql-data-broken-20261210100000/bingoo_edge_unit/sales_orders.ibd'));
    }

    /**
     * The data folder is gone and there is no internet, on a box where 0.9.1 has been running (journal + kept snapshot): the
     * 2-minute task alone rebuilds it - backup + journal for the own data, the kept snapshot for menu / users / printers.
     */
    public function test_a_deleted_data_folder_without_internet_is_rebuilt_from_the_journal_and_the_kept_snapshot_by_the_two_minute_task(): void
    {
        config(['app.role' => 'branch_server']);
        $this->assertNotNull($this->snapshots->keep(self::package('hash-kept', 21), 'bootstrap'));
        config(['app.role' => null]);
        $imported = [];
        $this->mock(EdgeLocalBootstrapImporter::class, function ($m) use (&$imported) {
            $m->shouldReceive('import')->once()->andReturnUsing(function (array $package) use (&$imported) {
                $imported[] = $package['manifest']['manifest_hash'];
                $this->db->bound = true;

                return new EdgeLocalMeta();
            });
        });
        EdgeSelfHealService::removeTree($this->root . '/mysql-data');
        $this->db->reachable = false;
        $this->mysql->state = EdgeMySqlControl::STOPPED;
        $this->mysql->startWorks = false;   // mysqld cannot start without its data folder
        $this->runner->online = false;
        $this->own->journal = 2;
        $this->own->restore = ['ok' => true, 'source' => 'backup+journal', 'counts' => ['outbox_unsynced' => 2, 'credentials' => 3, 'local_customers' => 0], 'missing' => []];

        $r = $this->heal();   // --if-needed, the first run

        $this->assertSame(['healed', 0], [$r['result'], $r['exit_code']], json_encode($r));
        $this->assertSame(['detecting', 'stopping', 'moving_aside', 'initialising', 'schema', 'pulling_cloud', 'loading_snapshot', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames());
        $h = $this->state->heal();
        $this->assertContains('mysql_wont_start', $h['reasons']);
        $this->assertNull($h['bookmarks']['summary']['broken_path'], 'nothing to move aside');
        $this->assertSame([], $this->brokenFolders());
        $this->assertSame([], $h['kept']);
        $this->assertSame(['after_restore', 2], [$h['own_data']['proven'], $h['own_data']['journal_unsynced']]);
        $this->assertSame([null], $this->own->restoredFrom, 'backup + journal');
        $this->assertSame(['hash-kept'], $imported);
        $this->assertSame('snapshot', $h['bookmarks']['summary']['bootstrap']['source']);
        $this->assertSame(['Stop', 'Start'], $this->writerActions(), 'the writers run again');
        $this->assertDirectoryExists($this->root . '/mysql-data');
    }

    /** A Switch to Offline recorded before the database went down is left exactly as it was by the heal (S2 finishes it after). */
    public function test_a_switch_to_offline_recorded_before_the_heal_survives_the_rebuild_untouched(): void
    {
        $takeover = ['id' => 'sw-1', 'source' => 'switch', 'status' => 'pending', 'phase' => 'healing', 'mode' => 'countdown',
            'requested_at' => $this->t->subMinutes(3)->toIso8601String(), 'requested_by' => 'Owner (E1)', 'message' => 'healing'];
        $this->state->stateFile()->update(function (array $s) use ($takeover) {
            $s['takeover'] = $takeover;
            $s['edge_state'] = 'standby';

            return $s;
        }, 'switch');
        $this->crashMarker();
        $r = $this->heal();

        $this->assertSame('healed', $r['result'], json_encode($r));
        $after = json_decode($this->stateFileText(), true);
        $this->assertSame($takeover, $after['takeover'], 'the heal writes only its own block');
        $this->assertSame('standby', $after['edge_state']);
    }

    public function test_a_restore_that_falls_short_after_the_move_keeps_the_broken_data_for_a_person(): void
    {
        $this->crashMarker();
        $this->db->census = [4, 0, 0];
        $this->own->capture = ['ok' => true, 'file' => 'capture-3.enc', 'counts' => ['outbox_unsynced' => 4, 'credentials' => 0, 'local_customers' => 0], 'unreadable_tables' => []];
        $this->own->restore = ['ok' => true, 'source' => 'capture', 'counts' => ['outbox_unsynced' => 3, 'credentials' => 0, 'local_customers' => 0], 'missing' => []];
        $r = $this->heal();

        $this->assertSame('unsafe', $r['result']);
        $this->assertStringContainsString('outbox_unsynced 3/4', $r['detail']);
        $h = $this->state->heal();
        $this->assertFalse($h['retryable'], 'after the move an own-data shortfall is never retried by itself');
        $this->assertSame(['mysql-data-broken-20261210100000'], $this->brokenFolders());
        $this->assertFalse($h['kept'][0]['own_data_proven']);
        $this->assertSame(['Stop'], $this->writerActions(), 'the writers stay stopped: the new database lacks own data');

        $r = $this->heal(atSeconds: 3600);
        $this->assertSame(['unsafe', 1], [$r['result'], $r['exit_code']], 'it waits for a person (--force)');
        $this->assertSame([], $this->state->phases);
    }

    // ── resume, lock, grace, modes ──────────────────────────────────────────

    public function test_a_power_cut_in_the_schema_step_resumes_there_on_the_next_run(): void
    {
        rename($this->root . '/mysql-data', $this->root . '/mysql-data-broken-20261210095500');
        mkdir($this->root . '/mysql-data');
        $this->db->freshServer();
        $this->db->pdo->exec('CREATE TABLE migrations (id INTEGER)');   // db-init was cut off half-way
        $this->state->put(['phase' => 'schema', 'heal_id' => 'h-cut', 'kind' => 'datadir', 'started_at' => $this->t->subMinutes(5)->toIso8601String(),
            'kept' => [['kind' => 'datadir', 'path' => EdgeMySqlInstance::norm($this->root . '/mysql-data-broken-20261210095500'), 'created_at' => $this->t->subMinutes(5)->toIso8601String(), 'heal_id' => 'h-cut', 'own_data_proven' => false]],
            'bookmarks' => ['writers_stopped' => true, 'own_data' => ['proven' => true, 'census' => ['outbox_unsynced' => 1, 'credentials' => 0, 'local_customers' => 0], 'capture' => ['ok' => true, 'file' => 'capture-cut.enc', 'counts' => ['outbox_unsynced' => 1]]],
                'broken_path' => EdgeMySqlInstance::norm($this->root . '/mysql-data-broken-20261210095500'), 'init_started' => true, 'init_done' => true, 'schema_started' => true]]);
        $this->mysql->state = EdgeMySqlControl::STOPPED;   // after the reboot the rebuilt server is not up yet
        $this->db->reachable = false;
        $this->own->restore = ['ok' => true, 'source' => 'capture', 'counts' => ['outbox_unsynced' => 1, 'credentials' => 0, 'local_customers' => 0], 'missing' => []];
        $svc = $this->service();
        $r = $this->heal(svc: $svc);

        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame(['start'], array_slice($this->mysql->calls, 0, 1), 'the resume starts the rebuilt server first');
        $this->assertSame(['schema', 'pulling_cloud', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames());
        $this->assertSame(0, $svc->initialised, 'the folder initialised before the cut is reused');
        $this->assertContains('DROP TABLE IF EXISTS `migrations`', $this->db->pdo->execs, 'the half-built schema of THIS heal is rebuilt');
        $this->assertSame(['capture-cut.enc'], $this->own->restoredFrom);
        $this->assertSame('OLD-DATA', file_get_contents($this->root . '/mysql-data-broken-20261210095500/bingoo_edge_unit/sales_orders.ibd'));
        $this->assertTrue($this->state->heal()['kept'][0]['own_data_proven']);
    }

    public function test_a_power_cut_right_after_the_rename_resumes_without_moving_anything_again(): void
    {
        $broken = EdgeMySqlInstance::norm($this->root . '/mysql-data-broken-20261210095900');
        rename($this->root . '/mysql-data', $broken);
        $this->state->put(['phase' => 'moving_aside', 'heal_id' => 'h-cut2', 'kind' => 'datadir', 'started_at' => $this->t->subMinutes(1)->toIso8601String(),
            'bookmarks' => ['writers_stopped' => true, 'own_data' => ['proven' => true, 'census' => ['outbox_unsynced' => 0, 'credentials' => 0, 'local_customers' => 0], 'capture' => null],
                'broken_path' => $broken, 'recovery_suspended' => true, 'mysql_stopped' => true]]);
        $this->mysql->state = EdgeMySqlControl::STOPPED;
        $this->db->reachable = false;
        $svc = $this->service();
        $r = $this->heal(svc: $svc);

        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame(['moving_aside', 'initialising', 'schema', 'pulling_cloud', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames());
        $this->assertSame(1, $svc->initialised);
        $this->assertSame(['mysql-data-broken-20261210095900'], $this->brokenFolders());
        $this->assertCount(1, $this->state->heal()['kept'], 'registered once');
    }

    public function test_both_folders_present_after_a_cut_is_left_to_a_person(): void
    {
        $broken = EdgeMySqlInstance::norm($this->root . '/mysql-data-broken-20261210095900');
        mkdir($broken);
        $this->state->put(['phase' => 'moving_aside', 'heal_id' => 'h-cut3', 'kind' => 'datadir',
            'bookmarks' => ['writers_stopped' => true, 'own_data' => ['proven' => true, 'census' => ['outbox_unsynced' => 0, 'credentials' => 0, 'local_customers' => 0]], 'broken_path' => $broken]]);
        $r = $this->heal();

        $this->assertSame(['failed', 1], [$r['result'], $r['exit_code']]);
        $this->assertStringContainsString('refusing to guess', $r['detail']);
        $this->assertFalse($this->state->heal()['retryable']);
        $this->assertSame('OLD-DATA', file_get_contents($this->root . '/mysql-data/bingoo_edge_unit/sales_orders.ibd'));

        $r = $this->heal(atSeconds: 7200);
        $this->assertSame('failed', $r['result'], 'a non-retryable failure waits for --force');
    }

    public function test_one_heal_at_a_time(): void
    {
        $other = new EdgeSelfHealState(new EdgeAuthorityStateFile($this->root . '/state'));
        $this->assertTrue($other->acquire(0));
        try {
            $r = $this->heal();
            $this->assertSame(['busy', 3], [$r['result'], $r['exit_code']]);
            $this->assertSame(0, $this->db->probes, 'nothing was looked at');
        } finally {
            $other->release();
        }
        $this->assertSame('healthy', $this->heal()['result']);
    }

    public function test_a_running_but_silent_mysql_gets_its_grace_then_is_rebuilt(): void
    {
        $this->db->reachable = false;
        $this->mysql->state = EdgeMySqlControl::RUNNING;   // e.g. InnoDB crash recovery after a power cut
        $r = $this->heal();
        $this->assertSame(['recovering', 3], [$r['result'], $r['exit_code']]);
        $this->assertSame($this->t->toIso8601String(), $this->state->heal()['unreachable_since']);

        $r = $this->heal(atSeconds: 200);
        $this->assertSame('recovering', $r['result']);
        $this->assertSame($this->t->toIso8601String(), $this->state->heal()['unreachable_since'], 'the first moment is kept');
        $this->assertSame([], $this->writerCalls);

        $this->own->journal = 0;   // S4's journal: nothing unsynced
        $r = $this->heal(atSeconds: 301);
        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame(['mysql_not_accepting'], $this->state->heal()['reasons']);
        $this->assertSame(['mysql-data-broken-20261210100501'], $this->brokenFolders());
        $this->assertNull($this->state->heal()['unreachable_since'], 'cleared by the heal');
    }

    public function test_mysql_that_came_back_by_itself_ends_a_waiting_heal_as_not_needed(): void
    {
        $this->db->reachable = false;
        $this->mysql->state = EdgeMySqlControl::RUNNING;
        $this->heal();
        $r = $this->heal(atSeconds: 301);   // grace over -> heal -> no journal, unreadable -> unsafe, nothing moved
        $this->assertSame('unsafe', $r['result']);
        $this->assertSame(['mysql_not_accepting'], $this->state->heal()['reasons']);

        $this->db->reachable = true;   // InnoDB finished its recovery
        $r = $this->heal(atSeconds: 301 + 6 * 60);
        $this->assertSame('healthy', $r['result'], json_encode($r));
        $this->assertSame('not_needed', $this->state->heal()['result']);
        $this->assertSame([], $this->brokenFolders());
    }

    public function test_without_mysql_control_a_data_folder_repair_is_only_reported(): void
    {
        $this->crashMarker();
        $r = $this->heal(svc: $this->service(new EdgeNoMySqlControl(3399, 'developer tree')));

        $this->assertSame(['needed', 2], [$r['result'], $r['exit_code']]);
        $this->assertSame('datadir', $r['kind']);
        $this->assertSame([], $this->writerCalls);
        $this->assertSame([], $this->brokenFolders());
    }

    public function test_check_only_reports_and_changes_nothing(): void
    {
        $this->crashMarker();
        $r = $this->heal(EdgeSelfHealService::MODE_CHECK_ONLY);

        $this->assertSame(['needed', 2], [$r['result'], $r['exit_code']]);
        $this->assertSame('log_marker', $r['findings'][0]['what']);
        $this->assertNull($this->state->heal()['phase']);
        $this->assertSame([], $this->writerCalls);
        $this->assertSame([], $this->mysql->calls);
    }

    public function test_a_damaged_table_whose_schema_cannot_be_moved_escalates_to_the_data_folder(): void
    {
        $this->probe->verdicts = [EdgeSelfHealIntegrityProbe::CORRUPT];   // CHECK TABLE says corrupt, the server stays up
        $old = $this->db->pdo;
        $r = $this->heal();

        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame('datadir', $this->state->heal()['kind']);
        $this->assertContains('CREATE DATABASE IF NOT EXISTS `bingoo_edge_unit_broken_20261210100000` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $old->execs, 'the lighter path was tried first');        $this->assertSame(['mysql-data-broken-20261210100000'], $this->brokenFolders());
    }

    // ── Cloud / no internet ─────────────────────────────────────────────────

    public function test_no_internet_loads_the_newest_kept_snapshot_that_imports(): void
    {
        config(['app.role' => 'branch_server']);
        $this->assertNotNull($this->snapshots->keep(self::package('hash-a', 11), 'bootstrap'));
        $this->assertNotNull($this->snapshots->keep(self::package('hash-b', 12), 'bootstrap'));
        config(['app.role' => null]);
        $this->assertCount(2, $this->snapshots->candidates());

        $tried = [];
        $this->mock(EdgeLocalBootstrapImporter::class, function ($m) use (&$tried) {
            $m->shouldReceive('import')->twice()->andReturnUsing(function (array $package) use (&$tried) {
                $tried[] = $package['manifest']['manifest_hash'];
                if (count($tried) === 1) {
                    throw new RuntimeException('BOOTSTRAP_BINDING_MISMATCH: older epoch');
                }
                $this->db->bound = true;

                return new EdgeLocalMeta();
            });
        });
        $this->runner->online = false;
        $this->crashMarker();
        $r = $this->heal();

        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame(['detecting', 'stopping', 'moving_aside', 'initialising', 'schema', 'pulling_cloud', 'loading_snapshot', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames());
        $this->assertCount(2, $tried, 'the next snapshot is tried when one does not import');
        $boot = $this->state->heal()['bookmarks']['summary']['bootstrap'];
        $this->assertSame('snapshot', $boot['source']);
        $this->assertStringContainsString('Could not resolve host', $boot['pull_error']);
        $this->assertStringContainsString('kept snapshot', $r['detail']);
    }

    public function test_no_internet_and_no_snapshot_waits_then_resumes_at_the_cloud_step(): void
    {
        $this->runner->online = false;
        $this->crashMarker();
        $svc = $this->service();
        $r = $this->heal(svc: $svc);

        $this->assertSame(['failed', 1], [$r['result'], $r['exit_code']]);
        $this->assertStringContainsString('waiting for the internet', $r['detail']);
        $h = $this->state->heal();
        $this->assertTrue($h['retryable']);
        $this->assertSame('bootstrap', $h['bookmarks']['failed_phase']);
        $this->assertSame(['Stop'], $this->writerActions(), 'the half-rebuilt box does not sell');

        $this->runner->online = true;
        $r = $this->heal(atSeconds: 6 * 60, svc: $svc);
        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame(['pulling_cloud', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames());
        $this->assertSame(1, $svc->initialised, 'the folder is not built twice');
        $this->assertSame(['Stop', 'Start'], $this->writerActions());
    }

    // ── kept artefacts ──────────────────────────────────────────────────────

    public function test_only_proven_old_broken_folders_beyond_the_newest_two_are_deleted(): void
    {
        $kept = [];
        foreach (['20261201000000' => true, '20261205000000' => true, '20261208000000' => true, '20261203000000' => false] as $ts => $proven) {
            $p = EdgeMySqlInstance::norm($this->root . '/mysql-data-broken-' . $ts);
            mkdir($p);
            $kept[] = ['kind' => 'datadir', 'path' => $p, 'created_at' => CarbonImmutable::createFromFormat('YmdHis', $ts, 'UTC')->toIso8601String(), 'heal_id' => 'h' . $ts, 'own_data_proven' => $proven];
        }
        mkdir($this->root . '/mysql-data-broken-20261130000000');   // renamed by hand: never recorded, never deleted
        $this->state->put(['kept' => $kept]);

        $deleted = $this->service()->pruneKept();

        $this->assertSame([EdgeMySqlInstance::norm($this->root . '/mysql-data-broken-20261201000000')], $deleted);
        $this->assertSame(['mysql-data-broken-20261208000000', 'mysql-data-broken-20261205000000', 'mysql-data-broken-20261203000000', 'mysql-data-broken-20261130000000'], $this->brokenFolders());
        $this->assertCount(4, $this->state->heal()['kept']);
    }

    // ── privilege split: on the appliance the self-heal runs as LOCAL SERVICE and the helper does the privileged steps ──

    /** @return array{0: FakeHelperClient, 1: TestableSelfHealService} */
    private function helperMode(): array
    {
        $helper = new FakeHelperClient($this->root, $this->db);
        $this->writers = new EdgeWriterTaskControl('helper', $this->root . '/gateway/service-plan.json', function (array $cmd, int $timeout): array {
            $this->writerCalls[] = $cmd;

            return [0, '', ''];
        }, $helper);

        return [$helper, $this->service(new \App\Services\Edge\SelfHeal\EdgeHelperMySqlControl($helper, $helper->port))];
    }

    public function test_on_the_appliance_every_privileged_step_is_a_helper_action(): void
    {
        [$helper, $svc] = $this->helperMode();
        try {
            $this->db->census = [1, 2, 0];
            $this->own->capture = ['ok' => true, 'file' => 'capture-h.enc', 'counts' => ['outbox_unsynced' => 1, 'credentials' => 2, 'local_customers' => 0], 'unreadable_tables' => []];
            $this->crashMarker();
            $r = $this->heal(svc: $svc);

            $this->assertSame(['healed', 0], [$r['result'], $r['exit_code']], json_encode($r));
            $this->assertSame(['tasks.stop_writers', 'mysql.suspend_recovery', 'datadir.move_aside', 'datadir.initialize', 'mysql.start', 'mysql.restore_recovery', 'tasks.start_writers'],
                array_values(array_filter($helper->calls, fn ($a) => $a !== 'mysql.status')), 'nothing privileged runs in this process');
            $this->assertSame(0, $svc->initialised, 'mysqld --initialize is the helper\'s, never this process\'s');
            $this->assertSame(['mysql-data-broken-20261210100000'], $this->brokenFolders());
            $this->assertSame('OLD-DATA', file_get_contents($this->root . '/mysql-data-broken-20261210100000/bingoo_edge_unit/sales_orders.ibd'));
            $this->assertFileDoesNotExist($this->root . '/config/selfheal.env', 'this process never writes (or reads) the root password');
            $this->assertSame([[PHP_BINARY, base_path('artisan'), 'edge:local:print-worker', '--stop', '--stop-wait=20']], $this->writerCalls, 'only the cooperative stop runs here (no Register-EdgeServices from a LOCAL SERVICE process)');
            $this->assertSame(['edge:local:db-init', 'edge:local:bootstrap-pull', 'edge:local:health', 'edge:local:journal'], $this->runner->calls);
        } finally {
            $helper->close();
        }
    }

    public function test_a_helper_that_does_not_answer_makes_the_heal_wait_then_it_resumes_where_it_stopped(): void
    {
        [$helper, $svc] = $this->helperMode();
        try {
            $this->own->capture = ['ok' => true, 'file' => 'capture-w.enc', 'counts' => ['outbox_unsynced' => 0, 'credentials' => 0, 'local_customers' => 0], 'unreadable_tables' => []];
            $this->crashMarker();
            $helper->unavailableOn['datadir.move_aside'] = 1;
            $r = $this->heal(svc: $svc);

            $this->assertSame(['waiting', 3], [$r['result'], $r['exit_code']], json_encode($r));
            $this->assertStringContainsString('self-heal helper not running', $r['detail']);
            $h = $this->state->heal();
            $this->assertSame('moving_aside', $h['phase'], 'not failed: the step is not skipped, it waits');
            $this->assertSame(0, (int) $h['attempts'], 'a missing helper is not a failed attempt (no back-off)');
            $this->assertDirectoryExists($this->root . '/mysql-data/bingoo_edge_unit', 'nothing moved');
            $this->assertSame([], $this->brokenFolders());

            $r = $this->heal(atSeconds: 120, svc: $svc);
            $this->assertSame('healed', $r['result'], json_encode($r));
            $this->assertSame(['moving_aside', 'initialising', 'schema', 'pulling_cloud', 'restoring_own_data', 'verifying', 'done'], $this->state->phaseNames(), 'resumed at the step that waited');
            $this->assertSame(['mysql-data-broken-20261210100000'], $this->brokenFolders());
        } finally {
            $helper->close();
        }
    }

    public function test_an_invalid_helper_answer_is_a_failed_step_never_trusted(): void
    {
        [$helper, $svc] = $this->helperMode();
        try {
            $this->own->capture = ['ok' => true, 'file' => 'capture-i.enc', 'counts' => ['outbox_unsynced' => 0, 'credentials' => 0, 'local_customers' => 0], 'unreadable_tables' => []];
            $this->crashMarker();
            $helper->invalidOn['datadir.move_aside'] = 1;
            $r = $this->heal(svc: $svc);

            $this->assertSame('failed', $r['result'], json_encode($r));
            $this->assertStringContainsString('invalid helper response', $r['detail']);
            $this->assertTrue($this->state->heal()['retryable']);
            $this->assertDirectoryExists($this->root . '/mysql-data/bingoo_edge_unit');
        } finally {
            $helper->close();
        }
    }

    public static function package(string $hash, int $revision): array
    {
        return ['manifest' => ['manifest_hash' => $hash, 'config_revision' => $revision, 'snapshot_uuid' => 'snap-' . $hash, 'tenant_id' => 1, 'branch_id' => 2], 'sections' => ['menu' => ['rows' => []]]];
    }
}

/** mysqld --initialize replaced by a mkdir (the real-mysqld rehearsal runs the real one). */
class TestableSelfHealService extends EdgeSelfHealService
{
    public int $initialised = 0;

    protected function initialiseDataFolder(EdgeMySqlInstance $inst): void
    {
        $this->context()->state->bookmark('init_started', true);
        mkdir($inst->datadir, 0777, true);
        $this->initialised++;
        $db = $this->context()->db;
        if ($db instanceof FakeHealDb) {
            $db->freshServer();
        }
        $mysql = $this->context()->mysql;
        if ($mysql instanceof FakeMySqlControl) {
            $mysql->startWorks = true;
        }
    }
}

final class RecordingHealState extends EdgeSelfHealState
{
    public array $phases = [];

    public function put(array $values): array
    {
        if (array_key_exists('phase', $values)) {
            $this->phases[] = $values['phase'];
        }

        return parent::put($values);
    }

    public function phaseNames(): array
    {
        return $this->phases;
    }
}

/** A server that "answers" with an in-memory SQLite (SHOW TABLES translated; server DDL recorded, not run). */
class FakePdo extends PDO
{
    public array $execs = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:');
        $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public function exec(string $statement): int|false
    {
        $this->execs[] = $statement;
        if (preg_match('/^\s*(CREATE DATABASE|DROP DATABASE|SET SESSION|RENAME TABLE|USE )/i', $statement)) {
            return 0;
        }

        return parent::exec(str_replace('`', '"', $statement));
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (trim($query) === 'SHOW TABLES') {
            $query = "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'";
        }

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

class FakeHealDb extends EdgeSelfHealDb
{
    public bool $reachable = true;

    public ?string $errorKind = null;

    public bool $databaseExists = true;

    public bool $schemaPresent = true;

    public bool $bound = true;

    public ?int $uptime = 999999;

    /** @var array{0:int,1:int,2:int} outbox unsynced, credentials, local customers */
    public array $census = [0, 0, 0];

    public FakePdo $pdo;

    public int $probes = 0;

    public function __construct(array $config)
    {
        parent::__construct($config);
        $this->pdo = new FakePdo();
    }

    public function freshServer(): void
    {
        $this->pdo = new FakePdo();
        $this->schemaPresent = false;
        $this->bound = false;
        $this->databaseExists = true;
        $this->uptime = 1;
        $this->census = [0, 0, 0];
    }

    public function probe(int $timeout = 3): array
    {
        $this->probes++;
        if (! $this->reachable) {
            return ['reachable' => false, 'error_kind' => $this->errorKind ?? 'refused', 'errno' => 2002, 'uptime' => null, 'database_exists' => null, 'schema_present' => null, 'bound' => null];
        }

        return ['reachable' => true, 'error_kind' => null, 'errno' => null, 'uptime' => $this->uptime, 'database_exists' => $this->databaseExists,
            'schema_present' => $this->databaseExists ? $this->schemaPresent : null, 'bound' => $this->schemaPresent ? $this->bound : null];
    }

    public function census(int $timeout = 5): array
    {
        if (! $this->reachable) {
            return ['outbox_unsynced' => null, 'credentials' => null, 'local_customers' => null, 'errors' => ['outbox_unsynced' => 'errno 2002'], 'lost_connection' => true];
        }

        return ['outbox_unsynced' => $this->census[0], 'credentials' => $this->census[1], 'local_customers' => $this->census[2], 'errors' => [], 'lost_connection' => false];
    }

    public function connect(bool $withDatabase = true, int $timeout = 3): PDO
    {
        if (! $this->reachable) {
            throw new PDOException('SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it');
        }

        return $this->pdo;
    }
}

class FakeMySqlControl implements EdgeMySqlControl
{
    public array $calls = [];

    public string $state = self::RUNNING;

    public bool $startWorks = true;

    public function __construct(private readonly FakeHealDb $db)
    {
    }

    public function mode(): string
    {
        return 'process';
    }

    public function state(): string
    {
        return $this->state;
    }

    public function start(int $timeoutSeconds): bool
    {
        $this->calls[] = 'start';
        if (! $this->startWorks) {
            $this->state = self::STOPPED;

            return false;
        }
        $this->state = self::RUNNING;
        $this->db->reachable = true;
        $this->db->errorKind = null;

        return true;
    }

    public function stop(int $timeoutSeconds): bool
    {
        $this->calls[] = 'stop';
        $this->state = self::STOPPED;
        $this->db->reachable = false;

        return true;
    }

    public function suspendRecovery(): void
    {
        $this->calls[] = 'suspend';
    }

    public function restoreRecovery(): void
    {
        $this->calls[] = 'restore';
    }

    public function recoveryConfigured(): ?bool
    {
        return true;
    }
}

class FakeStepRunner extends EdgeSelfHealStepRunner
{
    public array $calls = [];

    public bool $online = true;

    /** @var array<string, array{0:int,1:string,2:string}> */
    public array $fail = [];

    public function __construct(private readonly FakeHealDb $db)
    {
        parent::__construct();
    }

    public function artisan(array $args, int $timeoutSeconds = 600): array
    {
        $cmd = (string) $args[0];
        $this->calls[] = $cmd;
        if (isset($this->fail[$cmd])) {
            return $this->fail[$cmd];
        }

        return match ($cmd) {
            'edge:local:db-init' => (function () {
                $this->db->pdo->exec('CREATE TABLE edge_sync_outbox (id INTEGER)');
                $this->db->schemaPresent = true;
                $this->db->bound = false;

                return [0, 'Edge-local database initialised.', ''];
            })(),
            'edge:local:bootstrap-pull' => $this->online
                ? (function () {
                    $this->db->bound = true;

                    return [0, 'imported', ''];
                })()
                : [1, '', 'EDGE_BOOTSTRAP_PULL_FAILED: cURL error 6: Could not resolve host: cloud.example'],
            'edge:local:health' => [0, json_encode(['status' => 'ok', 'database' => ['reachable' => $this->db->reachable, 'schema_present' => $this->db->schemaPresent], 'binding' => ['bound' => (bool) $this->db->bound]]), ''],
            default => [0, '{}', ''],
        };
    }
}

class FakeIntegrityProbe extends EdgeSelfHealIntegrityProbe
{
    public int $calls = 0;

    /** @var list<string> verdicts for the next checks; then OK */
    public array $verdicts = [];

    public function __construct()
    {
        parent::__construct(new EdgeSelfHealStepRunner());
    }

    public function check(int $timeoutSeconds): array
    {
        $this->calls++;
        $v = array_shift($this->verdicts) ?? self::OK;

        return ['verdict' => $v, 'results' => [['table' => 'sales_orders', 'status' => $v === self::OK ? 'ok' : $v, 'msg' => '']], 'seconds' => 0.1, 'detail' => null];
    }
}

class FakeOwnData implements EdgeOwnDataRecoveryContract
{
    public array $capture = ['ok' => true, 'file' => 'capture.enc', 'counts' => ['outbox_unsynced' => 0, 'credentials' => 0, 'local_customers' => 0], 'unreadable_tables' => []];

    public ?array $restore = null;

    public ?int $journal = null;

    public int $captures = 0;

    public array $restoredFrom = [];

    /** the restore writes into this server: its census afterwards is what the restore says it put back */
    public ?FakeHealDb $db = null;

    public function captureFromLiveDb(): array
    {
        $this->captures++;

        return $this->capture;
    }

    public function restoreInto(?string $capturedFile): array
    {
        $this->restoredFrom[] = $capturedFile;
        $r = $this->restore ?? ['ok' => true, 'source' => $capturedFile !== null ? 'capture' : 'backup', 'counts' => $this->capture['counts'], 'missing' => []];
        if ($this->db !== null) {
            $c = $r['counts'];
            $this->db->census = [(int) ($c['outbox_unsynced'] ?? 0), (int) ($c['credentials'] ?? 0), (int) ($c['local_customers'] ?? 0)];
        }

        return $r;
    }

    public function unsyncedEventCount(): ?int
    {
        return $this->journal;
    }
}

final class FixedKeyProvider implements EdgeBackupKeyProvider
{
    public function currentKeyId(): string
    {
        return 'unit-key-1';
    }

    public function wrappingKey(?string $keyId = null): string
    {
        if ($keyId !== null && $keyId !== 'unit-key-1') {
            throw new RuntimeException('unknown key');
        }

        return str_repeat('k', 32);
    }
}

/**
 * The SYSTEM helper as the self-heal sees it, with the helper's effects done on the temp folders: a real TCP listener stands for
 * MySQL (the helper control probes the port), move_aside renames the data folder, initialize creates a fresh one. unavailableOn
 * makes an action time out like a helper that is not running; invalidOn returns what the client returns for a bad answer.
 */
final class FakeHelperClient extends \App\Services\Edge\SelfHeal\EdgeSelfHealHelperClient
{
    public array $calls = [];

    public array $unavailableOn = [];

    public array $invalidOn = [];

    public int $port;

    /** @var resource|null */
    private $server = null;

    private string $state = 'running';

    public function __construct(private readonly string $root, private readonly FakeHealDb $db)
    {
        parent::__construct($root . '/state/helper');
        $this->server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($this->server, false), ':'), 1);
    }

    public function close(): void
    {
        if (is_resource($this->server)) {
            fclose($this->server);
        }
        $this->server = null;
    }

    public function status(): ?array
    {
        return ['v' => 1, 'beat_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    public function call(string $action, int $timeoutSeconds, array $params = []): array
    {
        $this->calls[] = $action;
        if (($this->unavailableOn[$action] ?? 0) > 0) {
            $this->unavailableOn[$action]--;
            throw new \App\Services\Edge\SelfHeal\EdgeSelfHealHelperUnavailable('self-heal helper not running (' . $action . ' not picked up within 20 s)');
        }
        if (($this->invalidOn[$action] ?? 0) > 0) {
            $this->invalidOn[$action]--;

            return ['ok' => false, 'result' => [], 'error' => 'invalid helper response'];
        }
        $ok = fn (array $r = []) => ['ok' => true, 'result' => $r, 'error' => null];
        $data = $this->root . DIRECTORY_SEPARATOR . 'mysql-data';
        switch ($action) {
            case 'mysql.status':
                return $ok(['state' => $this->state, 'recovery_configured' => true]);
            case 'mysql.stop':
                $this->close();
                $this->state = 'stopped';
                $this->db->reachable = false;

                return $ok(['state' => 'stopped', 'killed' => false]);
            case 'mysql.start':
                if ($this->server === null) {
                    $this->server = stream_socket_server('tcp://127.0.0.1:' . $this->port, $errno, $errstr);
                }
                $this->state = 'running';
                $this->db->reachable = true;
                $this->db->errorKind = null;

                return $ok(['state' => 'running']);
            case 'datadir.move_aside':
                if (! is_dir($data)) {
                    return $ok(['missing' => true]);
                }
                $this->call('mysql.stop', 60);
                array_pop($this->calls);
                $broken = $data . '-broken-20261210100000';
                rename($data, $broken);

                return $ok(['broken_path' => EdgeMySqlInstance::norm($broken)]);
            case 'datadir.initialize':
                mkdir($data, 0777, true);
                $this->db->freshServer();

                return $ok(['initialized' => true, 'datadir' => $data, 'root_password_file' => 'C:\\ProgramData\\BingooEdge\\config\\selfheal.env']);
            case 'tasks.stop_writers':
                return $ok(['stopped' => ['BingooEdgePrintWorker', 'BingooEdgeSyncSender'], 'missing' => []]);
            default:
                return $ok();
        }
    }
}
