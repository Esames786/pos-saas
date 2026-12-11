<?php

namespace App\Console\Commands;

use App\Services\Edge\EdgeAuthorityTick;
use App\Services\Edge\EdgeBranchContext;
use App\Services\Edge\EdgeLocalAuthorityWorkerSupervisor;
use App\Services\Edge\EdgeLocalDbReadiness;
use App\Services\Edge\EdgeOfflineSwitchService;
use App\Services\Edge\EdgeWorkerDatabaseLoss;
use App\Services\Edge\EdgeWorkerSlotPolicy;
use App\Support\EdgeLocalDatabase;
use App\Support\EdgeProcessLiveness;
use App\Support\EdgeRuntime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * OFFLINE EDGE — Q: the ONE supervised authority worker of a Branch Server.
 *
 * Every `edge.authority.interval_seconds` it runs one EdgeAuthorityTick: heartbeat → connection state machine →
 * warm-standby freshness (standby) or outbox drain + reconciliation (local). Single instance (DB singleton with a
 * liveness heartbeat — a duplicate start exits cleanly), cooperative stop (`--stop`), bounded HTTP timeouts, no
 * secrets on the command line (device credentials come from config), safe restart (every fact is persisted; the
 * state machine re-derives), failures recorded. It NEVER changes authority: takeover/handback are supervised commands.
 *
 * 0.8.3 SERVICE RELIABILITY: classified bounded DB wait at start (F-1) AND after a database that disappears mid-run
 * (F-1b: the 30 Oct LAB outage left this worker down for hours — now it waits with the same budget and continues),
 * process-identity-aware slot acquisition (F-G10). Authority semantics are untouched: this only decides which PROCESS
 * runs the ticking loop and whether it survives a DB blip.
 *
 * 0.9.1 SELF-HEAL: the heartbeat is owned by edge:local:heartbeat-loop when that loop is alive (the tick only observes it);
 * the tick has a time budget (edge.authority.tick_budget_seconds); the tick completes a pending Switch to Offline (K8 — the
 * one supervised authority change it performs, because a person asked for it); the worker sleeps on a fixed clock and wakes
 * at once for a new switch request or the end of a switch countdown.
 */
class EdgeLocalAuthorityWorkerCommand extends Command
{
    protected $signature = 'edge:local:authority-worker
        {--once : Run exactly one tick and exit}
        {--max-ticks= : Stop after this many ticks}
        {--interval= : Seconds between ticks (default edge.authority.interval_seconds)}
        {--stop : Request a cooperative stop of the running worker, then wait for it}
        {--stop-wait=30 : Seconds to wait for the running worker to stop (with --stop)}';

    protected $description = 'Branch Server: supervised authority heartbeat + connection state machine + warm-standby freshness worker (one instance)';

    public function handle(EdgeAuthorityTick $tick, EdgeBranchContext $context, EdgeLocalAuthorityWorkerSupervisor $supervisor, EdgeLocalDbReadiness $readiness, EdgeOfflineSwitchService $switch): int
    {
        if (! EdgeRuntime::isBranchServer()) {
            $this->error('edge:local:authority-worker only runs on a Branch Server (APP_ROLE=branch_server).');

            return self::FAILURE;
        }
        EdgeLocalDatabase::useAsTenantConnection();
        if ($this->option('stop')) {
            return $this->requestStopAndWait($supervisor);
        }
        if (! $this->waitForDatabase($context, $readiness)) {
            return self::FAILURE;
        }
        $workerUuid = (string) Str::uuid();
        $identity = EdgeProcessLiveness::self();
        if (! $supervisor->acquire($workerUuid, (string) config('edge.app_version'), $identity)) {
            $d = $supervisor->lastDecision() ?? ['takeover' => false, 'reason' => 'unknown', 'heartbeat_age_seconds' => null, 'liveness' => null];
            $this->warn('another authority worker is already RUNNING (fresh heartbeat) — exiting cleanly (one-worker topology). ' . EdgeWorkerSlotPolicy::describe($d, $d['previous_worker_uuid'] ?? null));
            Log::info('edge authority-worker duplicate start refused', ['reason' => $d['reason'], 'heartbeat_age_seconds' => $d['heartbeat_age_seconds'], 'liveness' => $d['liveness']['status'] ?? null, 'pid' => $identity['pid']]);

            return self::SUCCESS;
        }
        $d = $supervisor->lastDecision();
        if ($d && $d['reason'] !== EdgeWorkerSlotPolicy::TAKEOVER_SLOT_FREE) {
            $this->warn(EdgeWorkerSlotPolicy::describe($d, $d['previous_worker_uuid'] ?? null));
            Log::warning('edge authority-worker took over the worker slot', ['reason' => $d['reason'], 'previous_worker' => $d['previous_worker_uuid'] ?? null, 'heartbeat_age_seconds' => $d['heartbeat_age_seconds'], 'liveness' => $d['liveness']['status'] ?? null, 'pid' => $identity['pid']]);
        }
        $interval = max(5, (int) ($this->option('interval') ?: config('edge.authority.interval_seconds', 20)));
        $maxTicks = $this->option('max-ticks') !== null && $this->option('max-ticks') !== '' ? max(1, (int) $this->option('max-ticks')) : null;
        $this->info("authority-worker {$workerUuid} started (pid {$identity['pid']}, interval {$interval}s).");
        $ticks = 0;
        $graceful = true;
        $lastError = null;
        $dbLost = false;
        $say = fn (string $line) => $this->warn($line);
        try {
            do {
                try {
                    if (! $supervisor->beat($workerUuid)) {
                        $this->warn('worker slot was taken over (stale heartbeat assumed) — exiting.');
                        Log::warning('edge authority-worker superseded — exiting', ['worker' => $workerUuid, 'pid' => $identity['pid']]);
                        break;
                    }
                    if ($supervisor->shouldStop($workerUuid)) {
                        $this->info('cooperative stop requested — exiting.');
                        break;
                    }
                } catch (Throwable $e) {
                    if (! EdgeWorkerDatabaseLoss::isLoss($e)) {
                        throw $e;
                    }
                    if (! EdgeWorkerDatabaseLoss::recover($readiness, 'authority-worker', $e, $say)) {
                        $lastError = 'database lost: ' . $e->getMessage();
                        $dbLost = true;
                        break;
                    }
                    continue;
                }
                $ticks++;
                $tickStarted = microtime(true);
                try {
                    $r = $tick->run('authority-worker:' . substr($workerUuid, 0, 8));
                    $outcome = ($r['heartbeat']['ok'] ? 'ack' : 'miss') . ' ' . $r['state']['state'] . ' ' . json_encode($r['work']);
                    $supervisor->recordTick($workerUuid, $outcome);
                    $this->line("tick {$ticks}: {$outcome}");
                } catch (Throwable $e) {
                    if (EdgeWorkerDatabaseLoss::isLoss($e)) {
                        // the tick's own DB writes failed because the server is gone — wait for it, never crash out
                        if (! EdgeWorkerDatabaseLoss::recover($readiness, 'authority-worker', $e, $say)) {
                            $lastError = 'database lost: ' . $e->getMessage();
                            $dbLost = true;
                            break;
                        }
                        continue;
                    }
                    $lastError = $e->getMessage();
                    try {
                        $supervisor->recordTick($workerUuid, 'error', $e->getMessage());
                    } catch (Throwable) {
                    }
                    $this->error("tick {$ticks}: " . $e->getMessage());
                }
                if ($this->option('once') || ($maxTicks !== null && $ticks >= $maxTicks)) {
                    break;
                }
                $this->sleepUntilNextTick($tickStarted + $interval, $switch);
            } while (true);
        } catch (Throwable $e) {
            $graceful = false;
            $lastError = $e->getMessage();
            Log::error('edge authority-worker crashed', ['worker' => $workerUuid, 'error' => class_basename($e) . ': ' . $e->getMessage()]);
            throw $e;
        } finally {
            try {
                $supervisor->markStopped($workerUuid, $graceful && ! $dbLost, $lastError);
            } catch (Throwable $e) {
                Log::error('edge authority-worker could not record its stop (database unavailable); the slot row keeps this pid for the OS check', ['worker' => $workerUuid, 'pid' => $identity['pid']]);
            }
        }
        if ($dbLost) {
            $this->error('authority-worker ' . $workerUuid . ' exiting: the Edge-local database did not come back; the supervisor will restart this worker.');

            return self::FAILURE;
        }
        $this->info("authority-worker {$workerUuid} stopped after {$ticks} tick(s).");

        return self::SUCCESS;
    }

    /**
     * 0.9.1: a fixed clock (interval minus the tick's own time, at least 1 s) instead of a flat sleep after a slow tick, in
     * 1 s slices that wake the worker AT ONCE when a person presses Switch to Offline (a new pending switch in the state file)
     * or when a running switch countdown reaches its end — the switch never waits a whole interval for the worker. Reading
     * the state file is a tiny local read; it never needs the database.
     */
    private function sleepUntilNextTick(float $until, EdgeOfflineSwitchService $switch): void
    {
        $until = max($until, microtime(true) + 1.0);
        $seen = $this->switchMarker($switch);
        while (($left = $until - microtime(true)) > 0) {
            usleep((int) (min(1.0, $left) * 1_000_000));
            $now = $this->switchMarker($switch);
            if ($now === null) {
                continue;
            }
            if ($now['id'] !== ($seen['id'] ?? null)) {
                return; // a new Switch to Offline was pressed
            }
            if ($now['due'] !== null && ($seen['due'] ?? null) !== null && $seen['due'] > $seen['at'] && microtime(true) >= $now['due']) {
                return; // the countdown that was still running when this sleep began has just ended
            }
        }
    }

    /** @return array{id:?string, due:?float, at:float}|null */
    private function switchMarker(EdgeOfflineSwitchService $switch): ?array
    {
        try {
            $p = $switch->pending();
        } catch (Throwable) {
            return null;
        }
        if ($p === null) {
            return null;
        }
        $due = null;
        if (! empty($p['deadline_at'])) {
            $ts = strtotime((string) $p['deadline_at']);
            $due = $ts !== false ? (float) $ts : null;
        }

        return ['id' => isset($p['id']) ? (string) $p['id'] : null, 'due' => $due, 'at' => microtime(true)];
    }

    private function requestStopAndWait(EdgeLocalAuthorityWorkerSupervisor $supervisor): int
    {
        if (! $supervisor->requestStop()) {
            $this->info('no running authority worker — nothing to stop.');

            return self::SUCCESS;
        }
        $deadline = microtime(true) + max(1, (int) $this->option('stop-wait'));
        while (microtime(true) < $deadline) {
            $h = $supervisor->health(probeProcess: false);
            if (($h['state'] ?? 'stopped') !== 'running') {
                $this->info('authority worker stopped gracefully.');

                return self::SUCCESS;
            }
            usleep(500_000);
        }
        $this->warn('worker did not confirm a graceful stop in time — if the process is dead, its heartbeat goes stale and a supervised restart takes the slot.');

        return self::SUCCESS;
    }

    /** Bounded, classified wait for the Edge-local DB (see EdgeLocalPrintWorkerCommand::waitForDatabase). */
    private function waitForDatabase(EdgeBranchContext $context, EdgeLocalDbReadiness $readiness): bool
    {
        $budget = (int) config('edge.workers.db_startup_wait_seconds', 180);
        $interval = (int) config('edge.workers.db_startup_interval_seconds', 3);
        $result = $readiness->await($budget, $interval, function (array $r, int $attempt) {
            if (! $r['ready']) {
                $this->line("waiting for the Edge-local database (attempt {$attempt}): {$r['status']} - {$r['detail']}");
            }
        });
        if (! $result['ready']) {
            $last = $result['last'];
            $this->error('Edge-local database ' . ($last['retryable'] ? "did not become available within {$result['waited_seconds']} s ({$last['status']}: {$last['detail']}); the supervisor will restart this worker." : "is not usable ({$last['status']}: {$last['detail']}) - fix the configuration; restarting will not help."));
            Log::error('edge authority-worker: database not ready', ['status' => $last['status'], 'retryable' => $last['retryable'], 'waited_seconds' => $result['waited_seconds'], 'attempts' => $result['attempts']]);

            return false;
        }
        try {
            $context->requireCurrent();

            return true;
        } catch (Throwable $e) {
            $this->error('Branch Server is not bootstrapped (no Edge binding) — refusing to run.');

            return false;
        }
    }
}
