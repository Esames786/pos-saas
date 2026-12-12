<?php

namespace App\Services\Edge;

use App\Models\Edge\EdgeSyncOutbox;
use Throwable;

/**
 * OFFLINE EDGE — Q: ONE tick of the supervised authority worker. Deterministic, restart-safe, bounded work:
 *
 *   1. heartbeat (P lease renewal; a failure is recorded, never acted on) — 0.9.1: ONLY when the heartbeat loop
 *      (edge:local:heartbeat-loop) is not alive. While the loop beats (its stamp in state/authority.json is younger than
 *      2 × interval) the worker reads the last observed outcome instead of sending a second beat (mixed install / loop dead
 *      → the worker beats itself, exactly as in 0.9.0);
 *   2. 0.9.1 K8: advance a pending Switch to Offline (EdgeOfflineSwitchService — never throws into the tick);
 *   3. connection state machine evaluation (persisted + audited);
 *   4. STANDBY and acknowledged → warm-standby freshness (config refresh when behind, stock baseline when behind);
 *      LOCAL and acknowledged → resume authenticated sync: drain a bounded batch of the outbox, and once drained run a
 *      reconciliation pass (lost ACKs recovered exactly-once; divergences surfaced, never repaired) — the appliance
 *      REMAINS the writer throughout;
 *   5. evaluate again so the persisted state reflects what this tick changed.
 *
 * 0.9.1 per-tick time budget (edge.authority.tick_budget_seconds, default 60): the pulls of step 4 run one after another and
 * stop at the budget — the remaining areas are skipped ('skipped:budget') and simply run on the next tick. Between areas a
 * fallback heartbeat is sent when the worker owns the beat and an interval has passed, so a slow pull can no longer starve
 * the lease (10 Dec: 4 m 43 s without a beat).
 *
 * Nothing here changes authority_state except the operator-requested K8 switch it completes (a person pressed Switch to
 * Offline; the system finishes it) and the optional auto-takeover (default OFF).
 */
class EdgeAuthorityTick
{
    public function __construct(
        private readonly EdgeBranchContext $context,
        private readonly EdgeAuthorityService $authority,
        private readonly EdgeConnectionStateMachine $states,
        private readonly EdgeStandbyFreshnessService $freshness,
        private readonly EdgeSyncSender $sender,
        private readonly EdgeSyncReconciliationClient $reconClient,
        private readonly EdgeSyncReconciliationService $recon,
        private readonly ?EdgeOfflineSwitchService $switch = null,
        private readonly ?EdgeLocalDbHealthProbe $probe = null,
    ) {
    }

    /** @return array{heartbeat:array, state:array, work:array} */
    public function run(string $owner = 'authority-worker'): array
    {
        $interval = max(1, (int) config('edge.authority.interval_seconds', 20));
        $budget = max(5, (int) config('edge.authority.tick_budget_seconds', 60));
        $deadline = microtime(true) + $budget;

        $loopAlive = $this->loopAlive($interval);
        $hb = $loopAlive
            ? $this->authority->observedHeartbeat()
            : $this->authority->heartbeat($this->health(), EdgeAuthorityStateFile::WRITER_WORKER);
        $hb['by'] = $loopAlive ? 'heartbeat-loop' : 'worker';
        $lastBeat = microtime(true);

        // Fallback beats between slow pulls — only when the worker owns the beat (no live loop).
        $between = function () use ($loopAlive, $interval, &$lastBeat): void {
            if ($loopAlive || microtime(true) - $lastBeat < $interval) {
                return;
            }
            try {
                $this->authority->heartbeat($this->health(), EdgeAuthorityStateFile::WRITER_WORKER);
            } catch (Throwable) {
                // recorded by the next tick's own heartbeat; never thrown into the pull sequence
            }
            $lastBeat = microtime(true);
        };

        // K8: a pending Switch to Offline is completed by the worker (cooperative / countdown / after a heal).
        $switch = ($this->switch ?? app(EdgeOfflineSwitchService::class))->advance($owner);

        $before = $this->states->evaluate();
        $work = ['kind' => 'none'];

        if ($hb['ok'] && $this->authority->state() === EdgeAuthorityService::STANDBY) {
            $open = $this->openOutbox();
            if ($open > 0) {
                // K2: sales made offline before the Owner DETACHED this Branch Server (it stood down to standby) keep syncing
                // under normal standby beats — the Cloud ingests a detached device's outbox exactly once. The standby refresh
                // waits until they are all sent (nothing is pulled over a position whose sales are still on their way).
                $work = ['kind' => 'standby_drain', 'open' => $open] + $this->drainAndReconcile($owner, $deadline);
                $work['freshness'] = 'skipped:outbox_open';
            } else {
                $work = ['kind' => 'standby_freshness'] + $this->freshness->tick('authority-worker', $deadline, $between);
                $work['live_state'] = microtime(true) < $deadline ? $this->mirrorLiveState() : 'skipped:budget';
            }
        } elseif ($hb['ok'] && $this->authority->state() === EdgeAuthorityService::LOCAL_ACTIVE) {
            $work = ['kind' => 'local_sync'] + $this->drainAndReconcile($owner, $deadline);
        }
        $work['switch'] = $switch;

        // EDGE 0.9 — OPTIONAL AUTOMATIC OFFLINE TAKEOVER (default OFF; effective only when the Cloud branch setting AND the appliance
        // allowance are both on). Runs on standby ticks whether or not this beat was acknowledged — a lapse is exactly when it can
        // matter. It decides through the SAME gates and calls the SAME EdgeAuthorityService::takeOver under the SAME lock as the
        // status-page button; it never throws into the tick.
        if ($this->authority->state() === EdgeAuthorityService::STANDBY) {
            try {
                $work['auto_takeover'] = app(\App\Services\Edge\AutoTakeover\AutoTakeoverEvaluator::class)->evaluateAndAct();
            } catch (\Throwable $e) {
                $work['auto_takeover'] = ['acted' => false, 'error' => $e->getMessage()];
            }
        }

        $after = $this->states->evaluate();

        return ['heartbeat' => $hb, 'state' => $after, 'state_before_work' => $before['state'], 'work' => $work];
    }

    /** Outbox rows still to send (pending + leased). Normally 0 in standby; > 0 after a stand-down (K2). */
    private function openOutbox(): int
    {
        return EdgeSyncOutbox::on('tenant')->whereIn('state', [EdgeSyncOutbox::STATE_PENDING, EdgeSyncOutbox::STATE_LEASED])->count();
    }

    /** The heartbeat loop stamped state/authority.json within 2 × interval (an unreadable file = not alive → the worker beats). */
    private function loopAlive(int $interval): bool
    {
        try {
            return $this->authority->stateFile()->loopAlive(null, $interval);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The K1 health block for a worker-sent (fallback) beat. Always present (the Cloud shows "Unknown (old Branch Server version)"
     * for a beat without one): when the assessment itself fails the block says so (db down, cannot take over).
     */
    private function health(): array
    {
        $state = null;
        try {
            $state = $this->authority->stateFile()->readFor($this->context->current());
        } catch (Throwable) {
            // no state file view: assess() still probes the database itself
        }
        try {
            $probe = $this->probe ?? app(EdgeLocalDbHealthProbe::class);

            return EdgeLocalDbHealthProbe::toHeartbeatBlock($probe->assess($state, true));
        } catch (Throwable $e) {
            return ['db' => EdgeLocalDbHealthProbe::DOWN, 'can_take_over' => false, 'reason' => 'health check failed (' . class_basename($e) . ')',
                'since' => now()->toIso8601String(), 'heal' => null];
        }
    }

    /**
     * EDGE 0.9 CONTINUITY — the ONE guarded hook of the STANDBY phase: keep the read-only live-state mirror (open shifts, open
     * tables, held bills) current. Runs only after an acknowledged heartbeat while standby, AFTER the freshness work; rate-limited
     * and time-boxed inside LiveStateMirror (bounded client timeouts); it never throws, never writes edge_local_meta and never
     * changes the heartbeat, the lease, authority_state or the connection state — a failure is a string in this tick's report.
     */
    private function mirrorLiveState(): string
    {
        try {
            return app(\App\Services\Edge\Continuity\LiveStateMirror::class)->refreshIfDue();
        } catch (Throwable $e) {
            return 'error:' . mb_substr($e->getMessage(), 0, 120);
        }
    }

    /**
     * Drain a bounded batch; when the outbox is fully drained run one reconciliation pass and record whether it is
     * clean. The reconciliation is READ-ONLY except for the exactly-once lost-ACK recovery.
     *
     * 0.9.1: an optional deadline (microtime) stops the drain early (`outcomes.budget`); the rest is sent on the next tick.
     *
     * @return array{drained:int, outcomes:array<string,int>, reconciled:bool, clean:?bool, findings:array<string,int>, error:?string}
     */
    public function drainAndReconcile(string $owner, ?float $deadline = null): array
    {
        $batch = max(1, (int) config('edge.authority.drain_batch', 25));
        $outcomes = [];
        $sent = 0;
        for ($i = 0; $i < $batch; $i++) {
            if ($deadline !== null && $i > 0 && microtime(true) >= $deadline) {
                $outcomes['budget'] = 1; // the per-tick budget is spent — continue next tick
                break;
            }
            try {
                $outcome = $this->sender->sendNext($owner);
            } catch (Throwable $e) {
                $outcomes['error'] = ($outcomes['error'] ?? 0) + 1;
                break;
            }
            $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
            if ($outcome === 'idle' || $outcome === 'retry' || $outcome === 'reject') {
                break; // nothing to send, or a transport problem — do not spin inside one tick
            }
            // 0.9.3 'deferred': that event stepped aside (the Cloud did not accept it yet) — the next one goes now
            $sent++;
        }

        $meta = $this->context->requireCurrent();

        // Reconcile EVERY tick the Cloud answers: a lost ACK is, by definition, a row still pending/leased locally that
        // the Cloud already applied — recovered exactly once WITHOUT a repost. Divergences are surfaced, never repaired.
        // 0.9.3: every row not acknowledged yet + the newest acknowledged ones, asked in chunks the Cloud accepts; only those judged.
        $uuids = $this->recon->uuidsToCheck();
        try {
            $statuses = [];
            foreach (array_chunk($uuids, EdgeSyncReconciliationService::QUERY_CHUNK) as $chunk) {
                $statuses += $this->reconClient->fetchStatuses($chunk);
            }
            $findings = $this->recon->reconcile($statuses, $uuids);
            $summary = [];
            $divergent = false;
            foreach ($findings as $f) {
                $class = (string) $f['classification'];
                $summary[$class] = ($summary[$class] ?? 0) + 1;
                if ($class === EdgeSyncReconciliationService::RECOVERABLE_LOST_ACK) {
                    $uuid = (string) $f['sale_uuid'];
                    $this->recon->recoverLostAck($uuid, array_merge(['sale_uuid' => $uuid], (array) ($statuses[$uuid] ?? [])), $owner);
                    $summary['recovered_lost_ack'] = ($summary['recovered_lost_ack'] ?? 0) + 1;
                } elseif ($class !== EdgeSyncReconciliationService::IN_SYNC && $class !== EdgeSyncReconciliationService::PENDING_UNSENT) {
                    $divergent = true; // hash divergence, terminal failure, orphan, local-ack-cloud-missing — never auto-repaired
                }
            }
        } catch (Throwable $e) {
            $meta->forceFill(['reconcile_clean_at' => null])->save();

            return ['drained' => $sent, 'outcomes' => $outcomes, 'reconciled' => false, 'clean' => null, 'findings' => [], 'error' => mb_substr($e->getMessage(), 0, 200)];
        }

        $open = EdgeSyncOutbox::on('tenant')->whereIn('state', [EdgeSyncOutbox::STATE_PENDING, EdgeSyncOutbox::STATE_LEASED])->count();
        $failed = EdgeSyncOutbox::on('tenant')->where('state', EdgeSyncOutbox::STATE_FAILED_PERMANENT)->count();
        $clean = $open === 0 && $failed === 0 && ! $divergent;
        $meta->forceFill(['reconcile_clean_at' => $clean ? now() : null])->save();

        return ['drained' => $sent, 'outcomes' => $outcomes, 'reconciled' => true, 'clean' => $clean, 'open' => $open, 'findings' => $summary, 'error' => null];
    }
}
