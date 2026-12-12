<?php

namespace Tests\MySql;

use App\Services\Edge\EdgeAuthorityService;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeHeartbeatLoop;
use App\Services\Edge\EdgeOfflineSwitchService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\MySql\Support\EdgeSelfHealHarness;

/**
 * 0.9.1 SELF-HEAL — K8 "Switch to Offline" that always completes (owner: "offline kabhi bhi on karein to ho jaye, kisi error ki
 * wajah na bane"). A person presses ONCE; the worker finishes the job; the safe moment is never skipped:
 *
 *   cooperative  the Cloud answered within 60 s → one direct beat with edge_state=local_active → holder=edge → commit (immediate);
 *   countdown    no answer → completes BY ITSELF at last ack + TTL + skew, without a second press;
 *   warnings     stale menu / stock is a warning recorded with the switch, never a refusal;
 *   detached     the owner detached this Branch Server on the Cloud → refused with a clear message;
 *   K3           takeover writes local_active to the state file FIRST, then commits edge_local_meta (fails closed without a file);
 *   restart      the Cloud holds the branch for a STANDBY box → a pending switch is finished; with none pending the branch is handed back.
 */
class EdgeOfflineSwitchMySqlTest extends MySqlTenantTestCase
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

    private function switch(): EdgeOfflineSwitchService
    {
        return app()->make(EdgeOfflineSwitchService::class);
    }

    private function authority(): EdgeAuthorityService
    {
        return app()->make(EdgeAuthorityService::class);
    }

    private function beat(): array
    {
        return app()->make(EdgeHeartbeatLoop::class)->beatOnce(20);
    }

    private function state(): string
    {
        return (string) $this->meta()->authority_state;
    }

    private function freshnessRecord(): array
    {
        return (array) json_decode((string) $this->meta()->authority_takeover_freshness, true);
    }

    public function test_cooperative_switch_completes_at_once_while_the_cloud_answers(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->at(5);

        $r = $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $this->assertSame(['recorded', true], [$r['outcome'], $r['ok']]);
        $this->assertSame('standby', $this->state(), 'the button only records the request');
        $this->assertSame('pending', $this->file()['takeover']['status']);
        $this->assertSame('cooperative', $this->file()['takeover']['mode']);
        $this->assertSame('already_pending', $this->switch()->request('Someone Else (SH2)', null)['outcome'], 'a second press is idempotent');

        $step = $this->switch()->advance('test-worker');

        $this->assertSame(['done', 'cooperative'], [$step['status'], $step['safe_moment']], json_encode($step));
        $this->assertSame('local_active', $this->state());
        $this->assertSame('local_active', $this->lastBeat()['edge_state'], 'ONE direct beat asserted local_active');
        $this->assertSame('edge', $this->cloudLease()->holder);
        $this->assertTrue($this->cloudFenced(), 'the Cloud refuses the branch from the cooperative ack on');
        $f = $this->freshnessRecord();
        $this->assertSame(['switch', 'cooperative', false], [$f['source'], $f['safe_moment'], $f['stale_warning']]);
        $this->assertSame($r['switch']['id'], $f['switch_request_id']);
        $this->assertStringContainsString('Switch Owner (SH1)', (string) $this->meta()->authority_state_reason);
        $this->assertSame(['local_active', 'done'], [$this->file()['edge_state'], $this->file()['takeover']['status']]);

        $status = $this->switch()->status();
        $this->assertSame(['local_active', 'branch_server', 'done', false], [$status['state'], $status['selling'], $status['switch']['status'], $status['switch']['active']]);
        $this->assertStringStartsWith('OFFLINE', (string) $status['switch']['message']);
        $this->assertSame('already', $this->switch()->request('Switch Owner (SH1)', $this->userId)['outcome']);
    }

    public function test_countdown_completes_by_itself_without_a_second_press(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->online = false;                     // the shop's Internet just died
        $this->at(70);                             // last ack 70 s ago → no cooperative hand-over possible
        $this->assertFalse($this->beat()['ok']);

        $r = $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $this->assertSame('countdown', $r['switch']['mode']);
        $step = $this->switch()->advance('test-worker');
        $this->assertSame('countdown', $step['phase']);
        $status = $this->switch()->status();
        $this->assertSame('countdown', $status['switch']['phase']);
        $this->assertSame(20, $status['switch']['remaining_seconds'], 'last ack + TTL 60 + skew 30 = 90 s; 70 s have passed');
        $this->assertSame('00:20', $status['switch']['countdown']);
        $this->assertTrue($status['switch']['active']);
        $this->assertSame('standby', $this->state(), 'never before the safe moment');

        $this->at(10);
        $this->assertSame('countdown', $this->switch()->advance('test-worker')['phase']);
        $this->assertSame('standby', $this->state());

        $this->at(10);                             // the countdown ends — nobody presses anything
        $step = $this->switch()->advance('test-worker');
        $this->assertSame(['done', 'lapsed'], [$step['status'], $step['safe_moment']], json_encode($step));
        $this->assertSame('local_active', $this->state());
        $this->assertSame(['switch', 'lapsed'], [$this->freshnessRecord()['source'], $this->freshnessRecord()['safe_moment']]);

        // The Internet returns: the next beat tells the Cloud, which keeps the branch fenced for the Branch Server.
        $this->online = true;
        $this->at(20);
        $this->assertTrue($this->beat()['ok']);
        $this->assertSame(['local_active', 'edge'], [$this->lastBeat()['edge_state'], $this->cloudLease()->holder]);
    }

    public function test_stale_standby_data_is_a_warning_on_the_switch_not_a_refusal(): void
    {
        // The Cloud advertises a newer stock position than this Branch Server holds (its pull failed): STANDBY_FRESH_ENOUGH = false.
        $this->stockWatermark = 'sw:cloud-2';
        $this->assertTrue($this->beat()['ok']);
        $this->assertFalse($this->authority()->gates()['STANDBY_FRESH_ENOUGH']);
        // The engine path (CLI) still refuses without a supervisor reason — only the K8 switch treats it as a warning.
        try {
            $this->online = false;
            $this->at(100);
            $this->authority()->takeOver(true, 'cli', false, null);
            $this->fail('the engine path keeps the hard freshness gate');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('STANDBY_FRESH_ENOUGH', $e->getMessage());
        }
        $this->assertSame('standby', $this->state());
        $this->assertNull($this->file()['takeover']['status'] ?? null, 'a refused engine takeover leaves no takeover in the file');
        $this->assertSame('standby', $this->file()['edge_state']);

        $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $step = $this->switch()->advance('test-worker');

        $this->assertSame('done', $step['status'] ?? null, json_encode($step));
        $this->assertSame('local_active', $this->state());
        $f = $this->freshnessRecord();
        $this->assertTrue($f['stale_warning']);
        $this->assertFalse($f['fresh']);
        $this->assertNotEmpty($f['warnings']);
        $this->assertStringContainsString('minute purana hai', $f['warnings'][0]);
        $this->assertStringContainsString('The switch goes ahead', $f['warnings'][0]);
        $this->assertStringContainsString('minute purana hai', (string) $this->switch()->status()['switch']['message'], 'the done message carries the warning');
    }

    public function test_a_detached_branch_server_is_refused_with_a_clear_message(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->detachOnCloud();
        $this->at(20);
        $this->assertTrue($this->beat()['ok']);
        $this->assertTrue($this->file()['detached'], 'the K1 ack said detached — kept in the state file');
        $this->assertSame('owner chose Online-only', $this->file()['detach_reason']);
        $this->assertNotNull($this->file()['detached_at'], 'the Cloud\'s own detach time is kept too');
        $this->at(20);
        $this->beat();
        $this->assertFalse($this->lastBeat()['health']['can_take_over'], 'a detached box never offers to take over');
        $this->assertSame('ok', $this->cloudLease()->edge_health, 'the real Cloud stored the K1 health block of the beat');

        $r = $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $this->assertSame(['detached', false], [$r['outcome'], $r['ok']]);
        $this->assertStringStartsWith(EdgeAuthorityService::DETACHED_MESSAGE, $r['message']);
        $this->assertStringContainsString('Reason: owner chose Online-only.', $r['message']);
        $this->assertStringContainsString('re-attaches', $r['message']);

        $this->online = false;
        $this->at(200);
        try {
            $this->authority()->takeOver(true, 'cli', false, null);
            $this->fail('a detached Branch Server never takes over');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith('The Owner detached this Branch Server on the Cloud — use the Online POS.', $e->getMessage());
        }
        $this->assertSame('standby', $this->state());
        $this->assertSame('cloud', $this->cloudLease()->holder, 'the branch never moved to this box');
        $this->assertNotContains('local_active', array_column($this->beats, 'edge_state'));
    }

    public function test_a_switch_pending_when_the_owner_detaches_ends_as_failed_with_the_reason(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $this->detachOnCloud();      // the owner detached it between the press and the worker's step (Cloud answers 409 EDGE_DETACHED)
        $step = $this->switch()->advance('test-worker');
        $this->assertSame(['failed', 'detached'], [$step['status'], $step['reason']], json_encode($step));
        $this->assertSame('local_active', $this->lastBeat()['edge_state'], 'the cooperative beat was the one refused');
        $this->assertSame('standby', $this->state());
        $message = (string) $this->switch()->status()['switch']['message'];
        $this->assertStringStartsWith(EdgeAuthorityService::DETACHED_MESSAGE, $message);
        $this->assertStringContainsString('owner chose Online-only', $message, 'the reason came with the 409 answer');
        $this->assertSame('cloud', $this->cloudLease()->holder);
    }

    public function test_a_detach_seen_while_the_database_is_down_stands_the_file_down_first_and_the_database_follows(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->online = false;
        $this->at(91);
        $this->authority()->takeOver(true, 'cli supervisor', false, null);
        $this->assertSame('local_active', $this->state());

        // The Internet is back and the Owner detaches this box — while its own MySQL is down (the loop beats from the file).
        $this->online = true;
        $this->detachOnCloud('PC failing');
        $this->localDatabaseDown();
        $this->at(20);
        $this->beat();
        $this->assertSame('local_active', $this->lastBeat()['edge_state']);
        $file = $this->file();
        $this->assertSame(['standby', true, 'PC failing'], [$file['edge_state'], $file['detached'], $file['detach_reason']], 'the FILE stood down on the 409');
        $this->assertSame(['detached by Owner on the Cloud', 'local_active'], [$file['stand_down']['reason'], $file['stand_down']['from_state']]);
        $this->at(20);
        $this->assertTrue($this->beat()['ok'], 'the next beat is a plain standby beat — no 409 loop');
        $this->assertSame('standby', $this->lastBeat()['edge_state']);

        // The DB is back: the till already refuses (the file says detached) before edge_local_meta catches up …
        $this->localDatabaseUp();
        $this->assertSame('local_active', $this->state());
        try {
            $this->authority()->assertLocalMutationAllowed();
            $this->fail('a detached Branch Server never sells');
        } catch (\RuntimeException $e) {
            $this->assertStringStartsWith(EdgeAuthorityService::DETACHED_MESSAGE, $e->getMessage());
        }
        // … and the worker's reconcile finishes the stand-down in edge_local_meta (never copies local_active back into the file).
        $this->assertSame('stood_down', $this->authority()->reconcileStateFile());
        $this->assertSame('standby', $this->state());
        $this->assertStringStartsWith('detached by Owner on the Cloud: PC failing', (string) $this->meta()->authority_state_reason);
        $this->at(20);
        $this->assertTrue($this->beat()['ok']);
        $this->assertSame('standby', $this->lastBeat()['edge_state']);
        $this->assertSame(1, count(array_filter($this->beats, fn (array $b) => ($b['edge_state'] ?? null) === 'local_active')), 'one refused local_active beat, then standby');
        $this->assertSame('cloud', $this->cloudLease()->holder);
        $this->assertFalse($this->cloudFenced());
    }

    public function test_takeover_writes_the_state_file_before_the_database_and_fails_closed_without_it(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->online = false;
        $this->at(91);

        $fileAtCommit = null;
        DB::listen(function (QueryExecuted $q) use (&$fileAtCommit) {
            if ($fileAtCommit === null && str_contains($q->sql, 'update `edge_local_meta`') && in_array('local_active', $q->bindings, true)) {
                $fileAtCommit = (new EdgeAuthorityStateFile())->read();
            }
        });
        $this->authority()->takeOver(true, 'cli supervisor', false, null);
        $this->assertNotNull($fileAtCommit, 'the meta UPDATE was observed');
        $this->assertSame('local_active', $fileAtCommit['edge_state'], 'the state file said local_active BEFORE edge_local_meta was written');
        $this->assertSame(['completing', 'engine'], [$fileAtCommit['takeover']['status'], $fileAtCommit['takeover']['source']]);
        $this->assertSame(['local_active', 'done'], [$this->file()['edge_state'], $this->file()['takeover']['status']]);
        $this->assertSame('local_active', $this->state());
    }

    public function test_a_takeover_without_a_writable_state_file_is_refused_and_changes_nothing(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->online = false;
        $this->at(91);
        // The state folder is unusable (a FILE where the folder should be).
        $blocker = $this->edgeStateDir() . '-blocked';
        file_put_contents($blocker, 'x');
        config(['edge.state.dir' => $blocker]);
        try {
            $this->authority()->takeOver(true, 'cli supervisor', false, null);
            $this->fail('fail closed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot write its authority state file', $e->getMessage());
        } finally {
            config(['edge.state.dir' => $this->edgeStateDir()]);
            @unlink($blocker);
        }
        $this->assertSame('standby', $this->state());
    }

    public function test_the_database_unhealthy_switch_waits_for_the_heal_then_completes_by_itself(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $this->stateFile()->merge(['heal' => ['phase' => 'rebuilding', 'started_at' => now()->toIso8601String()]], 'heal');

        $step = $this->switch()->advance('test-worker');
        $this->assertSame('healing', $step['phase']);
        $status = $this->switch()->status();
        $this->assertSame(EdgeOfflineSwitchService::MESSAGE_HEALING, $status['switch']['message']);
        $this->assertTrue($status['healing']);
        $this->assertNull($status['switch']['action'], 'no human action while the system heals itself');
        $this->assertSame('standby', $this->state());

        $this->stateFile()->merge(['heal' => ['phase' => 'done', 'result' => 'healed', 'finished_at' => now()->toIso8601String()]], 'heal');
        $this->at(5);
        $this->assertTrue($this->beat()['ok']);
        $step = $this->switch()->advance('test-worker');
        $this->assertSame('done', $step['status'] ?? null, json_encode($step));
        $this->assertSame('local_active', $this->state());
    }

    public function test_a_gate_nothing_automatic_can_fix_names_the_one_human_action(): void
    {
        $this->assertTrue($this->beat()['ok']);
        DB::connection('tenant')->table('edge_local_user_credentials')->update(['status' => 'disabled']);
        $this->switch()->request('Switch Owner (SH1)', $this->userId);

        $step = $this->switch()->advance('test-worker');
        $this->assertSame('needs_action', $step['phase']);
        $this->assertStringContainsString('enrol at least one user', (string) $step['action']);
        $this->assertSame('standby', $this->state());
        $this->assertSame('standby', $this->lastBeat()['edge_state'], 'the Cloud was never asked to hand over while a gate is open');

        // The person does the one thing; the switch continues by itself.
        DB::connection('tenant')->table('edge_local_user_credentials')->update(['status' => 'active']);
        $this->at(5);
        $this->assertSame('done', $this->switch()->advance('test-worker')['status'] ?? null);
        $this->assertSame('local_active', $this->state());
    }

    public function test_return_to_online_withdraws_a_pending_switch(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->online = false;
        $this->at(70);
        $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $this->switch()->advance('test-worker');

        $c = $this->switch()->cancel('Switch Owner (SH1)');
        $this->assertSame('cancelled', $c['outcome']);
        $this->at(60);                             // past the countdown: nothing happens any more
        $this->assertFalse($this->switch()->advance('test-worker')['acted']);
        $this->assertSame('standby', $this->state());
        $this->assertSame('cancelled', $this->switch()->status()['switch']['status']);
    }

    public function test_restart_with_the_cloud_holding_for_a_standby_box_finishes_a_pending_switch(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->switch()->request('Switch Owner (SH1)', $this->userId);
        // The worker sent the cooperative beat and died before it could commit.
        $this->authority()->heartbeat(null, EdgeAuthorityStateFile::WRITER_SWITCH, EdgeAuthorityService::LOCAL_ACTIVE);
        $this->assertSame('edge', $this->cloudLease()->holder);
        $this->assertSame('standby', $this->state());

        // The restarted worker: the Cloud already holds the branch for us → finish (no second cooperative beat needed).
        $this->at(30);
        $beatsBefore = count($this->beats);
        $step = $this->switch()->advance('test-worker');
        $this->assertSame(['done', 'cooperative'], [$step['status'], $step['safe_moment']], json_encode($step));
        $this->assertSame($beatsBefore, count($this->beats));
        $this->assertSame('local_active', $this->state());
    }

    public function test_restart_with_the_cloud_holding_for_a_standby_box_and_nothing_pending_hands_the_branch_back(): void
    {
        $this->assertTrue($this->beat()['ok']);
        // A cooperative beat whose switch record is gone (e.g. the record was withdrawn, or an older build): the Cloud is fenced
        // for a box that is NOT selling — the worst outcome (nobody can sell). The worker gives the branch back.
        $this->authority()->heartbeat(null, EdgeAuthorityStateFile::WRITER_SWITCH, EdgeAuthorityService::LOCAL_ACTIVE);
        $this->assertTrue($this->cloudFenced());

        $step = $this->switch()->advance('test-worker');
        $this->assertSame('handed_back', $step['recovered'] ?? null, json_encode($step));
        $this->assertSame([['outbox_pending' => 0, 'failed_permanent' => 0]], $this->handbacks);
        $this->assertSame('cloud', $this->cloudLease()->holder);
        $this->assertFalse($this->cloudFenced(), 'the Cloud sells again');
        $this->assertSame('cloud', (string) $this->meta()->authority_cloud_holder_seen);
        $this->assertSame(['cloud', 'standby'], [$this->file()['holder_seen'], $this->file()['edge_state']]);
        $this->assertSame('standby', $this->state());
    }

    private function allowSwitch(): void
    {
        $user = \App\Models\Tenant\User::on('tenant')->findOrFail($this->userId);
        $user->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate(\App\Http\Controllers\Edge\EdgeLocalAuthorityControlController::PERMISSION, 'tenant'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** 0.9.3 — a press kept during a repair (EnsureEdgeAuthenticated) is done by the worker once the database answers: ONE press. */
    public function test_a_press_kept_during_a_repair_becomes_the_switch_after_it(): void
    {
        $this->allowSwitch();
        $this->assertTrue($this->beat()['ok']);
        $this->stateFile()->merge(['heal' => ['phase' => 'schema', 'started_at' => now()->toIso8601String()]], 'heal');
        $this->assertTrue(EdgeOfflineSwitchService::noteDuringRepair($this->userId, $this->stateFile()));
        $this->stateFile()->merge(['heal' => ['phase' => 'done', 'result' => 'healed', 'finished_at' => now()->toIso8601String()]], 'heal');
        $this->at(5);
        $this->assertTrue($this->beat()['ok']);

        $step = $this->switch()->advance('test-worker');

        $this->assertSame('done', $step['status'] ?? null, json_encode($step));
        $this->assertSame('local_active', $this->state());
        $this->assertArrayNotHasKey(EdgeOfflineSwitchService::AFTER_REPAIR_KEY, $this->file(), 'taken once');
        $this->assertStringContainsString('Switch Owner', (string) $this->file()['takeover']['requested_by']);
        $this->assertSame($this->userId, (int) $this->file()['takeover']['requested_by_user_id']);
    }

    public function test_a_press_kept_during_a_repair_is_dropped_for_a_user_who_may_not_switch_or_when_too_old(): void
    {
        $this->assertTrue($this->beat()['ok']);
        // no permission: dropped, nothing requested
        EdgeOfflineSwitchService::noteDuringRepair($this->userId, $this->stateFile());
        $this->switch()->advance('test-worker');
        $this->assertSame('standby', $this->state());
        $this->assertNull($this->switch()->pending());
        $this->assertArrayNotHasKey(EdgeOfflineSwitchService::AFTER_REPAIR_KEY, $this->file());

        // allowed, but pressed more than AFTER_REPAIR_TTL_MINUTES ago (a repair that took hours): nobody waits for it any more
        $this->allowSwitch();
        EdgeOfflineSwitchService::noteDuringRepair($this->userId, $this->stateFile());
        $this->at(EdgeOfflineSwitchService::AFTER_REPAIR_TTL_MINUTES * 60 + 60);
        $this->assertTrue($this->beat()['ok']);
        $this->switch()->advance('test-worker');
        $this->assertSame('standby', $this->state());
        $this->assertNull($this->switch()->pending());
        $this->assertArrayNotHasKey(EdgeOfflineSwitchService::AFTER_REPAIR_KEY, $this->file());
    }

    /** A config refresh applied just now: the accepted stock position belongs to the previous menu revision (cutover pending). */
    private function menuChangedBeforeStockCutover(): void
    {
        DB::connection('tenant')->table('edge_local_meta')->update(['source_revision' => 'rev-after-menu-change-' . uniqid()]);
        $this->assertFalse($this->authority()->gates()['STOCK_AUTHORITY_READY'], 'the stock position lapsed with the menu revision');
    }

    private function acceptedBaseline(): object
    {
        return DB::connection('tenant')->table('edge_operational_stock_baselines')->where('status', 'accepted')->first();
    }

    /**
     * 0.9.3 — the owner changed a price, the Branch Server applied the new menu, and the Internet died before the stock cutover for
     * that revision could be fetched. STOCK_AUTHORITY_READY can never come back without the Cloud — before, the switch stopped at
     * "connect this PC to the Internet". Now it completes with the last stock position, carried forward and shown as a warning.
     */
    public function test_a_menu_change_just_before_the_internet_dies_never_blocks_the_switch(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $before = $this->acceptedBaseline();
        $this->menuChangedBeforeStockCutover();
        $this->online = false;
        $this->at(70);
        $this->assertFalse($this->beat()['ok']);

        $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $this->assertSame('countdown', $this->switch()->advance('test-worker')['phase'] ?? null);
        $this->at(25);                             // the countdown ends — nobody presses anything
        $step = $this->switch()->advance('test-worker');

        $this->assertSame('done', $step['status'] ?? null, json_encode($step));
        $this->assertSame('local_active', $this->state());
        $after = $this->acceptedBaseline();
        $this->assertSame([(string) $before->baseline_uuid, (string) $this->meta()->source_revision, 'carried_forward'],
            [(string) $after->baseline_uuid, (string) $after->source_revision, (string) $after->freshness_kind], 'the same baseline, carried to the new revision');
        $this->assertTrue($this->authority()->gates()['STOCK_AUTHORITY_READY'], 'the Branch Server can sell (stock position = the last known one)');
        $this->assertSame((string) $before->source_revision, $this->freshnessRecord()['stock_carried_forward']['from_revision'] ?? null);
        $this->assertContains(EdgeOfflineSwitchService::WARNING_STOCK_CARRIED, $this->file()['takeover']['warnings'] ?? []);
    }

    public function test_online_a_lapsed_stock_position_waits_for_the_cloud_first_then_is_carried_forward(): void
    {
        $this->assertTrue($this->beat()['ok']);
        $this->menuChangedBeforeStockCutover();
        $this->switch()->request('Switch Owner (SH1)', $this->userId);

        $this->assertSame('preparing', $this->switch()->advance('test-worker')['phase'] ?? null, 'online: the Cloud gets its chance to send the new stock position');
        $this->assertSame('standby', $this->state());

        $this->at(EdgeOfflineSwitchService::PREPARING_MAX_SECONDS + 5);
        $this->assertTrue($this->beat()['ok']);
        $step = $this->switch()->advance('test-worker');
        $this->assertSame('done', $step['status'] ?? null, json_encode($step));
        $this->assertSame('local_active', $this->state());
        $this->assertSame('carried_forward', (string) $this->acceptedBaseline()->freshness_kind);
    }

    public function test_a_stock_position_that_was_never_there_is_still_the_one_human_action(): void
    {
        // Carrying forward needs a LAST position: a box that never had one still names the action (connect to the Internet once).
        DB::connection('tenant')->table('edge_operational_stock_baselines')->update(['status' => 'superseded', 'superseded_at' => now()]);
        $this->assertTrue($this->beat()['ok']);
        $this->online = false;
        $this->at(70);
        $this->switch()->request('Switch Owner (SH1)', $this->userId);
        $step = $this->switch()->advance('test-worker');
        $this->assertSame('needs_action', $step['phase'] ?? null, json_encode($step));
        $this->assertStringContainsString('no stock position yet', (string) $step['action']);
        $this->assertSame('standby', $this->state());
    }
}
