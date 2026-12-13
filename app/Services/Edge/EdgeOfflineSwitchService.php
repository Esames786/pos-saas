<?php

namespace App\Services\Edge;

use App\Models\Edge\EdgeLocalMeta;
use App\Models\Edge\EdgeLocalUserCredential;
use App\Models\Tenant\User;
use App\Services\Edge\Continuity\LiveStateMirror;
use App\Support\EdgeUserAuthz;
use App\Support\EdgeRuntime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — K8: "Switch to Offline" that ALWAYS completes (owner, 10 Dec 2026: "offline kabhi bhi on karein to ho jaye,
 * kisi error ki wajah na bane"). A person presses once; the system finishes the job. Automatic takeover stays OFF.
 *
 *   request()   the status-page button: checks only what no waiting can fix (Branch Server, lease mode, bound, not detached),
 *               records the request in state/authority.json `takeover` and returns at once.
 *   advance()   the authority worker, every tick (and at once when a new request appears): completes the request.
 *   status()    the small JSON the page polls (switching / countdown mm:ss / "Branch Server theek ho raha hai…" / done / the ONE
 *               remaining human action).
 *   cancel()    "Return to Online" while a switch is still pending (before the commit starts) withdraws it.
 *
 * The record (takeover): {id, source: switch, status, phase, mode, requested_at, requested_by, requested_by_user_id, deadline_at,
 * message, action, warnings[], attempts, preparing_since, completed_at, updated_at}
 *
 * States (status) and phases:
 *   pending ── phase requested ───────────────► (first worker step decides)
 *           ── phase healing      the local DB is not healthy (probe / self-heal running): wait, then continue by itself
 *           ── phase preparing    a gate the worker's own standby work is fixing (config / stock pull while online), ≤ 5 min
 *           ── phase needs_action a gate nothing automatic can fix: the ONE human action is named; re-checked every tick
 *           ── phase cooperative  last acknowledged beat < 60 s old → ONE direct beat with edge_state=local_active
 *           ── phase countdown    no recent ack → completes by itself at last_ack + TTL + skew (AUTHORITY_TAKEOVER_SAFE)
 *           ── phase finishing    the Cloud said holder=edge (or the lease lapsed): last live-state pull, then the commit
 *   completing                    the commit is running (state file says local_active FIRST, then edge_local_meta)
 *   done                          local_active committed
 *   failed                        ended without switching (detached by the Owner, Return to Online in progress, or the commit refused
 *                                 MAX_FINISH_ATTEMPTS times while the Cloud held the branch for us — then handed back first)
 *   cancelled                     withdrawn by Return to Online before the commit
 *
 * Safety: the ONLY thing that may hold a switch back is the safe moment — the Cloud's cooperative holder=edge acknowledgement or
 * the lapse on this clock. STANDBY_FRESH_ENOUGH is a warning ("data X minute purana hai"), recorded in authority_takeover_freshness.
 * Restart recovery: the Cloud holding the branch FOR a standby appliance finishes a pending switch, or — with nothing pending — is
 * handed back through the handback endpoint (the outbox of a box that never sold is clean; the Cloud refuses an unclean one).
 */
class EdgeOfflineSwitchService
{
    public const PENDING = 'pending';
    public const COMPLETING = 'completing';
    public const DONE = 'done';
    public const FAILED = 'failed';
    public const CANCELLED = 'cancelled';

    public const PHASE_REQUESTED = 'requested';
    public const PHASE_HEALING = 'healing';
    public const PHASE_PREPARING = 'preparing';
    public const PHASE_NEEDS_ACTION = 'needs_action';
    public const PHASE_COOPERATIVE = 'cooperative';
    public const PHASE_COUNTDOWN = 'countdown';
    public const PHASE_FINISHING = 'finishing';

    public const MESSAGE_HEALING = 'Branch Server theek ho raha hai… (the local database is being checked / repaired). The switch continues by itself — nobody needs to press again.';

    /** The readiness gates a switch waits for, in the order the ONE human action is chosen (W5). */
    public const ACTIONS = [
        'LOCAL_DB_HEALTHY' => null, // never a human action: the switch waits for the self-heal
        'BRANCH_BINDING_VALID' => 'This Branch Server is not set up for this branch: run the Bingoo Edge setup on this PC (or call Bingoo support).',
        'SCHEMA_COMPATIBLE' => 'This Branch Server has an unfinished update: run the Bingoo Edge setup (Update) on this PC (or call Bingoo support).',
        'ENTITLEMENT_VALID' => 'The Cloud has never confirmed this Branch Server: connect this PC to the Internet once and wait one minute.',
        'LOCAL_USERS_READY' => 'No user PIN is enrolled on this Branch Server: enrol at least one user in the Bingoo Edge setup (Users step).',
        'CONFIG_COMPATIBLE' => 'This Branch Server has no menu / settings copy yet: connect this PC to the Internet once so it can download them.',
        'STOCK_AUTHORITY_READY' => 'This Branch Server has no stock position yet: connect this PC to the Internet once so it can download it.',
    ];

    /** Gates the worker's own standby work fixes while the Internet is up (config refresh, stock baseline). */
    public const SELF_FIXING_ONLINE = ['CONFIG_COMPATIBLE', 'STOCK_AUTHORITY_READY'];

    public const PREPARING_MAX_SECONDS = 300;

    /** Commit attempts while the Cloud already holds the branch for us; then the branch is handed back (never both sides fenced). */
    public const MAX_FINISH_ATTEMPTS = 3;

    /**
     * 0.9.3 — Switch to Offline pressed WHILE a repair runs. The press cannot reach the database, so EnsureEdgeAuthenticated keeps
     * it in the state file under this key ({user_id, at}); the worker turns it into a normal request once the database answers,
     * for the same person and through the same permission check as the button. A note older than AFTER_REPAIR_TTL_MINUTES is
     * dropped (nobody waits for it any more).
     */
    public const AFTER_REPAIR_KEY = 'switch_after_repair';

    public const AFTER_REPAIR_TTL_MINUTES = 45;

    /** 0.9.3: the warning when the switch carries the last stock position across a menu change (Cloud unreachable). */
    public const WARNING_STOCK_CARRIED = 'Stock: the last stock position from before the latest menu change is used (the Cloud could not send the new one). It is corrected by itself when the Internet is back.';

    public function __construct(
        private readonly EdgeAuthorityService $authority,
        private readonly EdgeBranchContext $context,
        private readonly EdgeLocalDbHealthProbe $probe,
    ) {
    }

    private function file(): EdgeAuthorityStateFile
    {
        return $this->authority->stateFile();
    }

    /** EnsureEdgeAuthenticated, while a repair runs: remember one Switch to Offline press (file only — the database is down). Never throws. */
    public static function noteDuringRepair(int $userId, ?EdgeAuthorityStateFile $file = null): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            ($file ?? new EdgeAuthorityStateFile())->update(function (array $s) use ($userId) {
                $s[self::AFTER_REPAIR_KEY] = ['user_id' => $userId, 'at' => now()->toIso8601String()];

                return $s;
            }, EdgeAuthorityStateFile::WRITER_SWITCH);
            Log::info('[edge-offline-switch] Switch to Offline pressed during a repair: kept, it runs after the repair', ['user_id' => $userId]);

            return true;
        } catch (Throwable $e) {
            Log::warning('[edge-offline-switch] could not keep a press made during a repair', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return false;
        }
    }

    // ───────────────────────────────────────────── the button ─────────────────────────────────────────────

    /**
     * Record a Switch to Offline. Returns at once.
     *
     * @return array{ok:bool, outcome:string, message:string, switch:?array}
     */
    public function request(string $by, ?int $userId = null): array
    {
        if (! EdgeRuntime::isBranchServer()) {
            return $this->answer(false, 'refused', 'Switch to Offline only runs on the Branch Server.');
        }
        if (! $this->authority->leaseModeEnabled()) {
            return $this->answer(false, 'refused', 'This Branch Server is not connected to the Cloud authority (lease mode not provisioned): run the Bingoo Edge setup on this PC.');
        }
        $meta = $this->context->current();
        if (! $meta) {
            return $this->answer(false, 'refused', 'This Branch Server is not set up for a branch yet: run the Bingoo Edge setup on this PC.');
        }
        $state = (string) ($meta->authority_state ?: EdgeAuthorityService::STANDBY);
        if ($state === EdgeAuthorityService::LOCAL_ACTIVE) {
            return $this->answer(true, 'already', 'This Branch Server is already OFFLINE (Local Mode active) — nothing changed.');
        }
        if ($state === EdgeAuthorityService::HANDING_BACK) {
            return $this->answer(false, 'refused', 'Return to Online is still in progress — wait until it finishes, then switch again if needed.');
        }
        if ($this->authority->ensureStateFile($meta, EdgeAuthorityStateFile::WRITER_SWITCH) === null) {
            return $this->answer(false, 'refused', 'This Branch Server cannot write its state file (state folder permissions): run the Bingoo Edge setup (Repair) on this PC.');
        }
        $detached = $this->authority->detachment();
        if ($detached !== null) {
            return $this->answer(false, 'detached', EdgeAuthorityService::detachedMessage($detached, true));
        }

        $file = $this->file()->readFor($meta) ?? [];
        $lastAck = $this->authority->lastAckAt($meta, $file);
        $cooperative = $this->ackIsRecent($lastAck);
        $deadline = $this->authority->lapseAt();
        $record = null;
        $already = null;
        $this->file()->update(function (array $s) use ($by, $userId, $cooperative, $deadline, &$record, &$already) {
            $t = is_array($s['takeover'] ?? null) ? $s['takeover'] : null;
            if ($t !== null && in_array($t['status'] ?? null, [self::PENDING, self::COMPLETING], true)) {
                $already = $t;

                return $s;
            }
            $record = [
                'id' => (string) Str::uuid(),
                'source' => 'switch',
                'status' => self::PENDING,
                'phase' => self::PHASE_REQUESTED,
                'mode' => $cooperative ? 'cooperative' : 'countdown',
                'requested_at' => now()->toIso8601String(),
                'requested_by' => mb_substr($by, 0, 120),
                'requested_by_user_id' => $userId,
                'deadline_at' => $cooperative ? null : $deadline?->toIso8601String(),
                'message' => $cooperative ? 'Switching to Offline — asking the Cloud to hand the branch over…'
                    : 'Switching to Offline — no recent answer from the Cloud: the switch completes by itself when the countdown ends.',
                'action' => null,
                'warnings' => [],
                'attempts' => 0,
                'updated_at' => now()->toIso8601String(),
            ];
            $s['takeover'] = $record;

            return $s;
        }, EdgeAuthorityStateFile::WRITER_SWITCH);
        if ($already !== null) {
            return $this->answer(true, 'already_pending', 'Switch to Offline is already in progress — watch the status below.', $already);
        }
        Log::info('[edge-offline-switch] requested', ['id' => $record['id'], 'by' => $by, 'user_id' => $userId, 'mode' => $record['mode'], 'deadline_at' => $record['deadline_at']]);

        return $this->answer(true, 'recorded', $record['message'], $record);
    }

    /** Withdraw a pending switch (Return to Online before the commit started). */
    public function cancel(string $by): array
    {
        $outcome = 'none';
        $this->file()->update(function (array $s) use ($by, &$outcome) {
            $t = is_array($s['takeover'] ?? null) ? $s['takeover'] : null;
            if ($t === null || ($t['source'] ?? 'switch') !== 'switch') {
                return $s;
            }
            if (($t['status'] ?? null) === self::COMPLETING) {
                $outcome = 'completing';

                return $s;
            }
            if (($t['status'] ?? null) !== self::PENDING) {
                return $s;
            }
            $outcome = 'cancelled';
            $s['takeover'] = array_merge($t, ['status' => self::CANCELLED, 'message' => 'Switch to Offline cancelled by ' . mb_substr($by, 0, 120) . ' — the Cloud keeps selling.',
                'action' => null, 'updated_at' => now()->toIso8601String(), 'completed_at' => now()->toIso8601String()]);

            return $s;
        }, EdgeAuthorityStateFile::WRITER_SWITCH);
        if ($outcome === 'cancelled') {
            Log::info('[edge-offline-switch] cancelled', ['by' => $by]);
        }

        return match ($outcome) {
            'cancelled' => $this->answer(true, 'cancelled', 'Switch to Offline cancelled — the Cloud keeps selling for this branch (ONLINE).'),
            'completing' => $this->answer(false, 'completing', 'The switch to Offline is finishing right now — wait a few seconds, then use Return to Online.'),
            default => $this->answer(true, 'none', 'No Switch to Offline is pending.'),
        };
    }

    /** Is a switch pending (recorded, not finished)? */
    public function pending(): ?array
    {
        $t = $this->file()->read()['takeover'] ?? null;

        return is_array($t) && ($t['source'] ?? 'switch') === 'switch' && in_array($t['status'] ?? null, [self::PENDING, self::COMPLETING], true) ? $t : null;
    }

    // ───────────────────────────────────────────── the page ─────────────────────────────────────────────

    /** The small, non-secret status the page polls. Works from the state file alone when the database cannot be read. */
    public function status(): array
    {
        $meta = null;
        try {
            $meta = $this->context->current();
        } catch (Throwable) {
        }
        $file = ($meta ? $this->file()->readFor($meta) : $this->file()->read()) ?? [];
        $t = is_array($file['takeover'] ?? null) && ($file['takeover']['source'] ?? 'switch') === 'switch' ? $file['takeover'] : null;
        $state = $meta ? (string) ($meta->authority_state ?: EdgeAuthorityService::STANDBY) : ($file['edge_state'] ?? null);
        $lastAck = $this->authority->lastAckAt($meta, $file);
        $view = null;
        if ($t !== null) {
            $remaining = null;
            if (($t['status'] ?? null) === self::PENDING && ($t['phase'] ?? null) === self::PHASE_COUNTDOWN && ! empty($t['deadline_at'])) {
                try {
                    $remaining = max(0, Carbon::parse((string) $t['deadline_at'])->getTimestamp() - now()->getTimestamp());
                } catch (Throwable) {
                }
            }
            $view = [
                'id' => $t['id'] ?? null,
                'status' => $t['status'] ?? null,
                'phase' => $t['phase'] ?? null,
                'mode' => $t['mode'] ?? null,
                'active' => in_array($t['status'] ?? null, [self::PENDING, self::COMPLETING], true),
                'message' => $t['message'] ?? null,
                'action' => $t['action'] ?? null,
                'warnings' => array_values((array) ($t['warnings'] ?? [])),
                'requested_at' => $t['requested_at'] ?? null,
                'requested_by' => $t['requested_by'] ?? null,
                'completed_at' => $t['completed_at'] ?? null,
                'deadline_at' => $t['deadline_at'] ?? null,
                'remaining_seconds' => $remaining,
                'countdown' => $remaining !== null ? sprintf('%02d:%02d', intdiv($remaining, 60), $remaining % 60) : null,
            ];
        }
        $health = is_array($file['health'] ?? null) ? $file['health'] : null;

        return [
            'state' => $state,
            'selling' => $state === EdgeAuthorityService::LOCAL_ACTIVE ? 'branch_server' : 'cloud',
            'switch' => $view,
            'health' => $health ? ['db' => $health['db'] ?? null, 'can_take_over' => (bool) ($health['can_take_over'] ?? false), 'reason' => $health['reason'] ?? null, 'since' => $health['since'] ?? null] : null,
            'healing' => EdgeAuthorityStateFile::healActive($file),
            'detached' => (bool) ($file['detached'] ?? false),
            'detach_reason' => $file['detach_reason'] ?? null,
            'last_ack_at' => $lastAck?->toIso8601String(),
            'last_ack_age_seconds' => $lastAck ? max(0, now()->getTimestamp() - $lastAck->getTimestamp()) : null,
            'heartbeat_loop_alive' => $this->file()->loopAlive($file),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ───────────────────────────────────────────── the worker ─────────────────────────────────────────────

    /** One worker step. Never throws except a database LOSS (the worker waits for the DB and retries). */
    public function advance(string $owner = 'authority-worker'): array
    {
        try {
            return $this->step($owner);
        } catch (Throwable $e) {
            if (EdgeWorkerDatabaseLoss::isLoss($e)) {
                throw $e;
            }
            Log::warning('[edge-offline-switch] worker step failed', ['error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);

            return ['acted' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** @return array{outcome:string, ok?:bool}|null null = no press was kept during a repair */
    private function takeAfterRepairNote(EdgeLocalMeta $meta, string $metaState, ?array $t): ?array
    {
        $note = ($this->file()->read() ?? [])[self::AFTER_REPAIR_KEY] ?? null;
        if (! is_array($note)) {
            return null;
        }
        $this->file()->update(function (array $s) {
            unset($s[self::AFTER_REPAIR_KEY]);

            return $s;
        }, EdgeAuthorityStateFile::WRITER_WORKER);

        $userId = (int) ($note['user_id'] ?? 0);
        $at = strtotime((string) ($note['at'] ?? '')) ?: 0;
        $outcome = null;
        if ($at < now()->subMinutes(self::AFTER_REPAIR_TTL_MINUTES)->getTimestamp()) {
            $outcome = 'expired';
        } elseif ($metaState === EdgeAuthorityService::LOCAL_ACTIVE) {
            $outcome = 'already';
        } elseif ($t !== null && in_array($t['status'] ?? null, [self::PENDING, self::COMPLETING], true)) {
            $outcome = 'already_pending';
        }
        if ($outcome !== null) {
            Log::info('[edge-offline-switch] press kept during a repair: ' . $outcome, ['user_id' => $userId]);

            return ['outcome' => $outcome];
        }

        // the same person, still allowed — the button's own checks (EnsureEdgeAuthenticated freshness + the permission)
        $user = User::on('tenant')->find($userId);
        $cred = $user ? EdgeLocalUserCredential::where('user_id', $user->id)->first() : null;
        $allowed = $user !== null && EdgeUserAuthz::isActive($user) && EdgeUserAuthz::isEdgeLoginEligible($user)
            && EdgeUserAuthz::mayOperateBranch($user, (int) $meta->branch_id)
            && $cred !== null && $cred->isActive() && (int) $cred->branch_id === (int) $meta->branch_id
            && (int) $cred->activation_epoch === (int) $meta->activation_epoch
            && $user->can(\App\Http\Controllers\Edge\EdgeLocalAuthorityControlController::PERMISSION);
        if (! $allowed) {
            Log::warning('[edge-offline-switch] press kept during a repair dropped: that user may not switch this branch now', ['user_id' => $userId]);

            return ['outcome' => 'not_allowed'];
        }
        $by = trim((string) $user->name) . ' (' . trim((string) ($user->employee_code ?? '')) . ')';
        $r = $this->request($by, (int) $user->id);
        Log::info('[edge-offline-switch] press kept during a repair: ' . $r['outcome'], ['user_id' => $userId]);

        return ['outcome' => $r['outcome'] === 'recorded' ? 'requested' : (string) $r['outcome'], 'ok' => (bool) $r['ok']];
    }

    private function step(string $owner): array
    {
        $meta = $this->context->current();
        if (! $meta) {
            return ['acted' => false, 'skipped' => 'not_bound'];
        }
        $this->authority->ensureStateFile($meta, EdgeAuthorityStateFile::WRITER_WORKER);
        $file = $this->file()->readFor($meta) ?? [];
        $t = is_array($file['takeover'] ?? null) ? $file['takeover'] : null;
        $metaState = (string) ($meta->authority_state ?: EdgeAuthorityService::STANDBY);

        // 1. A commit that was interrupted between the state file and the DB (the process died in between).
        if ($t !== null && ($t['status'] ?? null) === self::COMPLETING) {
            if ($metaState === EdgeAuthorityService::LOCAL_ACTIVE) {
                $this->updateRecord(['status' => self::DONE, 'phase' => null, 'completed_at' => now()->toIso8601String(), 'message' => $this->doneMessage([])], $t['id'] ?? null);

                return ['acted' => true, 'status' => self::DONE, 'recovered' => 'commit_finished'];
            }
            if (($t['source'] ?? 'switch') !== 'switch') {
                // An engine takeover (CLI / automatic) died before its DB commit: the DB never switched, so the file follows it.
                $this->file()->update(function (array $s) use ($metaState, $t) {
                    $s['edge_state'] = $metaState;
                    $s['takeover'] = array_merge($t, ['status' => self::FAILED, 'message' => 'Takeover interrupted before it was committed — nothing changed.', 'updated_at' => now()->toIso8601String()]);

                    return $s;
                }, EdgeAuthorityStateFile::WRITER_WORKER);

                return ['acted' => true, 'recovered' => 'engine_takeover_reverted'];
            }
            $t = $this->updateRecord(['status' => self::PENDING, 'phase' => self::PHASE_FINISHING], $t['id'] ?? null) ?? $t; // a switch: finish it below
        }

        // 2. The file's edge_state follows edge_local_meta (authoritative while the DB is healthy) — no commit is running now.
        $this->authority->reconcileStateFile(EdgeAuthorityStateFile::WRITER_WORKER);

        // 2b. 0.9.3: a press kept during a repair becomes a normal request now that the database answers.
        $afterRepair = $this->takeAfterRepairNote($meta, $metaState, $t);
        if (($afterRepair['outcome'] ?? null) === 'requested') {
            $file = $this->file()->readFor($meta) ?? [];
            $t = is_array($file['takeover'] ?? null) ? $file['takeover'] : null;
        }

        $pending = $t !== null && ($t['source'] ?? 'switch') === 'switch' && ($t['status'] ?? null) === self::PENDING;
        if (! $pending) {
            // 3. Restart recovery: the Cloud holds the branch FOR this standby appliance and nobody asked for it → hand it back.
            if ($metaState === EdgeAuthorityService::STANDBY && $this->authority->cloudAcknowledgedEdge($meta)) {
                return $this->releaseOrphan($owner);
            }

            return ['acted' => false, 'status' => $t['status'] ?? null];
        }
        $id = (string) ($t['id'] ?? '');

        if ($metaState === EdgeAuthorityService::LOCAL_ACTIVE) {
            $this->updateRecord(['status' => self::DONE, 'phase' => null, 'completed_at' => now()->toIso8601String(), 'message' => 'This Branch Server is already OFFLINE (Local Mode active).'], $id);

            return ['acted' => true, 'status' => self::DONE, 'already' => true];
        }
        if ($metaState === EdgeAuthorityService::HANDING_BACK) {
            $this->updateRecord(['status' => self::FAILED, 'phase' => null, 'message' => 'Return to Online is in progress — the switch to Offline was not started.'], $id);

            return ['acted' => true, 'status' => self::FAILED, 'reason' => 'handing_back'];
        }
        $detached = $this->authority->detachment();
        if ($detached !== null) {
            return $this->failDetached($id, $detached['reason'] ?? null);
        }

        // The DB as the write probe sees it (a corrupt table answers reads; the readiness gate alone would not see it).
        $check = $this->probe->check($file);
        if ($check['db'] !== EdgeLocalDbHealthProbe::OK) {
            $this->updateRecord(['phase' => self::PHASE_HEALING, 'message' => self::MESSAGE_HEALING, 'action' => null], $id);

            return ['acted' => false, 'status' => self::PENDING, 'phase' => self::PHASE_HEALING, 'db' => $check['db']];
        }

        $gates = $this->authority->gates();
        $blocking = array_values(array_filter(array_keys(self::ACTIONS), fn ($g) => ($gates[$g] ?? true) === false));
        $lastAck = $this->authority->lastAckAt($meta, $file);
        $online = $this->ackIsRecent($lastAck);
        // 0.9.3 (owner rule: offline always works): STOCK_AUTHORITY_READY is false ONLY because a menu change moved the revision past
        // the stock position (its cutover needs the Cloud). Online the worker's own standby work fixes it (preparing, up to
        // PREPARING_MAX_SECONDS); offline — or when that did not help — the switch goes on with the LAST stock position, carried
        // forward at the commit and shown as a warning.
        $carryStock = false;
        if (in_array('STOCK_AUTHORITY_READY', $blocking, true) && app(EdgeOperationalBaselineService::class)->lapsedByRevision() !== null) {
            $since = ! empty($t['preparing_since']) ? Carbon::parse((string) $t['preparing_since'])->getTimestamp() : null;
            if (! $online || ($since !== null && now()->getTimestamp() - $since >= self::PREPARING_MAX_SECONDS)) {
                $blocking = array_values(array_diff($blocking, ['STOCK_AUTHORITY_READY']));
                $carryStock = true;
            }
        }
        if ($blocking !== []) {
            return $this->waitForGates($id, $t, $blocking, $online);
        }
        $warnings = $this->freshnessWarnings();
        if ($carryStock) {
            $warnings[] = self::WARNING_STOCK_CARRIED;
        }

        // Safe moment, form 1: the Cloud already holds the branch for us (an earlier cooperative ack, or a restart mid-switch).
        if ($this->authority->cloudAcknowledgedEdge($meta)) {
            return $this->finish($id, $t, EdgeAuthorityService::SAFE_COOPERATIVE, $warnings, true, $carryStock);
        }
        // Safe moment, form 2: the lease lapsed on this clock (the countdown ended).
        if ($this->authority->cloudLeaseLapsedLocally()) {
            return $this->finish($id, $t, EdgeAuthorityService::SAFE_LAPSED, $warnings, false, $carryStock);
        }

        if ($online) {
            // K8 cooperative: ONE direct beat with edge_state=local_active. The Cloud answers holder=edge and refuses the branch's
            // sales from that instant — the switch is immediate and there is never a second writer.
            $this->updateRecord(['phase' => self::PHASE_COOPERATIVE, 'mode' => 'cooperative', 'deadline_at' => null, 'action' => null, 'warnings' => $warnings,
                'message' => 'Switching to Offline — asking the Cloud to hand the branch over…'], $id);
            $health = EdgeLocalDbHealthProbe::toHeartbeatBlock(['db' => EdgeLocalDbHealthProbe::OK, 'can_take_over' => true, 'reason' => null,
                'since' => $check['since'], 'heal' => EdgeLocalDbHealthProbe::healSummary($file)]);
            $hb = $this->authority->heartbeat($health, EdgeAuthorityStateFile::WRITER_SWITCH, EdgeAuthorityService::LOCAL_ACTIVE);
            if (($hb['ok'] ?? false) && ($hb['holder'] ?? null) === 'edge') {
                return $this->finish($id, $t, EdgeAuthorityService::SAFE_COOPERATIVE, $warnings, true, $carryStock);
            }
            if (! ($hb['ok'] ?? false) && ($hb['failure_code'] ?? null) === 'EDGE_DETACHED') {
                return $this->failDetached($id, null);
            }
            // No (usable) answer: the countdown takes over. If the beat did reach the Cloud, the next acknowledged beat says
            // holder=edge and form 1 finishes the switch.
        }
        $deadline = $this->authority->lapseAt();
        $this->updateRecord(['phase' => self::PHASE_COUNTDOWN, 'mode' => 'countdown', 'deadline_at' => $deadline?->toIso8601String(), 'action' => null, 'warnings' => $warnings,
            'message' => 'No answer from the Cloud (Internet down?). The switch completes by itself when the countdown ends — nobody needs to press again.'], $id);

        return ['acted' => false, 'status' => self::PENDING, 'phase' => self::PHASE_COUNTDOWN, 'deadline_at' => $deadline?->toIso8601String()];
    }

    private function waitForGates(string $id, array $t, array $blocking, bool $online): array
    {
        $first = $blocking[0];
        if ($first === 'LOCAL_DB_HEALTHY') {
            $this->updateRecord(['phase' => self::PHASE_HEALING, 'message' => self::MESSAGE_HEALING, 'action' => null], $id);

            return ['acted' => false, 'status' => self::PENDING, 'phase' => self::PHASE_HEALING, 'gates' => $blocking];
        }
        if ($online && array_diff($blocking, self::SELF_FIXING_ONLINE) === []) {
            $since = ! empty($t['preparing_since']) ? Carbon::parse((string) $t['preparing_since']) : now();
            if (now()->getTimestamp() - $since->getTimestamp() < self::PREPARING_MAX_SECONDS) {
                $this->updateRecord(['phase' => self::PHASE_PREPARING, 'preparing_since' => $since->toIso8601String(), 'action' => null,
                    'message' => 'Getting the latest menu / stock from the Cloud first… the switch continues by itself.'], $id);

                return ['acted' => false, 'status' => self::PENDING, 'phase' => self::PHASE_PREPARING, 'gates' => $blocking];
            }
        }
        $action = (string) self::ACTIONS[$first];
        $this->updateRecord(['phase' => self::PHASE_NEEDS_ACTION, 'action' => $action,
            'message' => 'One thing is needed before the switch can finish. ' . $action . ' The switch then continues by itself.'], $id);

        return ['acted' => false, 'status' => self::PENDING, 'phase' => self::PHASE_NEEDS_ACTION, 'gates' => $blocking, 'action' => $action];
    }

    private function finish(string $id, array $t, string $safeMoment, array $warnings, bool $pullMirror, bool $carryStock = false): array
    {
        $attempts = (int) ($t['attempts'] ?? 0) + 1;
        $this->updateRecord(['phase' => self::PHASE_FINISHING, 'attempts' => $attempts, 'action' => null, 'warnings' => $warnings,
            'message' => $safeMoment === EdgeAuthorityService::SAFE_COOPERATIVE ? 'The Cloud handed the branch over — finishing the switch…' : 'The Cloud lease has ended — finishing the switch…'], $id);
        $mirror = null;
        if ($pullMirror) {
            // The Cloud refuses the branch's sales from the holder=edge ack on, so this copy of the open shifts / tables / held
            // bills is complete. A failure is a fact for the record, never a reason to stop: adoption applies its own freshness rule.
            try {
                $mirror = app(LiveStateMirror::class)->refreshIfDue(true);
            } catch (Throwable $e) {
                $mirror = 'error:' . mb_substr($e->getMessage(), 0, 120);
            }
        }
        try {
            $r = $this->authority->completeSwitch((string) ($t['requested_by'] ?? 'switch'), $safeMoment, ['request_id' => $id, 'warnings' => $warnings, 'live_state' => $mirror, 'carry_stock_forward' => $carryStock]);
        } catch (RuntimeException $e) {
            return $this->finishFailed($id, $t, $safeMoment, $attempts, $e);
        }
        $this->updateRecord(['status' => self::DONE, 'phase' => null, 'completed_at' => now()->toIso8601String(), 'live_state' => $mirror, 'action' => null,
            'message' => $this->doneMessage($warnings)], $id);
        Log::info('[edge-offline-switch] completed', ['id' => $id, 'safe_moment' => $safeMoment, 'already' => (bool) ($r['already'] ?? false),
            'stale_warning' => (bool) ($r['stale_warning'] ?? false), 'live_state' => $mirror, 'by' => $t['requested_by'] ?? null]);

        return ['acted' => true, 'status' => self::DONE, 'safe_moment' => $safeMoment, 'live_state' => $mirror];
    }

    private function finishFailed(string $id, array $t, string $safeMoment, int $attempts, RuntimeException $e): array
    {
        $current = $this->file()->read()['takeover'] ?? null;
        $cancelled = is_array($current) && ($current['status'] ?? null) === self::CANCELLED;
        $gateRefusal = str_starts_with($e->getMessage(), 'Local Mode cannot start — failing gates');
        $holder = $safeMoment === EdgeAuthorityService::SAFE_COOPERATIVE && $this->authority->cloudAcknowledgedEdge();
        Log::warning('[edge-offline-switch] commit refused', ['id' => $id, 'attempt' => $attempts, 'cancelled' => $cancelled, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        if ($cancelled || ($holder && ($gateRefusal || $attempts >= self::MAX_FINISH_ATTEMPTS))) {
            // The Cloud is fenced for us but this box will not sell: give the branch back now — never leave both sides fenced.
            try {
                $this->authority->releaseOrphanEdgeHolder('switch ' . ($cancelled ? 'cancelled' : 'not completed'));
            } catch (Throwable $release) {
                Log::warning('[edge-offline-switch] could not hand the branch back yet (retried next tick)', ['error' => mb_substr($release->getMessage(), 0, 200)]);
            }
        }
        if ($cancelled) {
            return ['acted' => true, 'status' => self::CANCELLED];
        }
        if ($holder && ! $gateRefusal && $attempts >= self::MAX_FINISH_ATTEMPTS) {
            // Ended — never a hand-over / hand-back cycle every tick (each one would pause the Online POS for a moment).
            $this->updateRecord(['status' => self::FAILED, 'phase' => null, 'action' => 'Press Switch to Offline again; if it fails again, call Bingoo support.',
                'message' => 'The switch to Offline could not be completed (' . mb_substr($e->getMessage(), 0, 200) . '). The branch was given back to the Online POS, which keeps selling.'], $id);

            return ['acted' => true, 'status' => self::FAILED, 'reason' => 'commit_refused', 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        $this->updateRecord(['phase' => self::PHASE_NEEDS_ACTION, 'action' => 'If this message stays for more than two minutes, call Bingoo support.',
            'message' => 'The switch could not finish yet (' . mb_substr($e->getMessage(), 0, 200) . '). It is retried by itself.'], $id);

        return ['acted' => false, 'status' => self::PENDING, 'phase' => self::PHASE_NEEDS_ACTION, 'error' => mb_substr($e->getMessage(), 0, 200)];
    }

    private function failDetached(string $id, ?string $reason): array
    {
        $reason ??= $this->authority->detachment()['reason'] ?? null;
        $this->updateRecord(['status' => self::FAILED, 'phase' => null, 'action' => 'The Owner can re-attach this Branch Server on the Cloud (Settings → Offline Edge).',
            'message' => EdgeAuthorityService::detachedMessage(['reason' => $reason]) . ' The switch to Offline was not made.'], $id);

        return ['acted' => true, 'status' => self::FAILED, 'reason' => 'detached'];
    }

    private function releaseOrphan(string $owner): array
    {
        try {
            $this->authority->releaseOrphanEdgeHolder($owner);

            return ['acted' => true, 'recovered' => 'handed_back'];
        } catch (Throwable $e) {
            if (EdgeWorkerDatabaseLoss::isLoss($e)) {
                throw $e;
            }

            return ['acted' => false, 'recovered' => 'handback_failed', 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** W5: STANDBY_FRESH_ENOUGH false → a warning on the switch ("data X minute purana hai"), never a refusal. */
    private function freshnessWarnings(): array
    {
        try {
            $f = $this->authority->freshness();
        } catch (Throwable) {
            return [];
        }
        if ($f['ok']) {
            return [];
        }
        $ref = $f['facts']['stock_as_of'] ?? null ?: ($f['facts']['last_ack_at'] ?? null);
        $minutes = null;
        if ($ref) {
            try {
                $minutes = max(1, (int) ceil((now()->getTimestamp() - Carbon::parse((string) $ref)->getTimestamp()) / 60));
            } catch (Throwable) {
            }
        }

        return [mb_substr(($minutes !== null ? "Data {$minutes} minute purana hai" : 'Data purana ho sakta hai')
            . ' — this Branch Server may not have the very latest menu / stock (' . implode('; ', array_slice((array) $f['reasons'], 0, 3)) . '). The switch goes ahead.', 0, 400)];
    }

    private function doneMessage(array $warnings): string
    {
        return 'OFFLINE — this Branch Server now sells for the branch. Cashiers use the BINGOO Offline POS.' . ($warnings !== [] ? ' ' . $warnings[0] : '');
    }

    private function ackIsRecent(?Carbon $lastAck): bool
    {
        $max = max(5, (int) config('edge.authority.cooperative_ack_max_age_seconds', 60));

        return $lastAck !== null && now()->getTimestamp() - $lastAck->getTimestamp() < $max;
    }

    /** Merge $changes into the takeover record (only when it is still the record $id). Returns the new record or null. */
    private function updateRecord(array $changes, ?string $id): ?array
    {
        $out = null;
        $this->file()->update(function (array $s) use ($changes, $id, &$out) {
            $t = is_array($s['takeover'] ?? null) ? $s['takeover'] : null;
            if ($t === null || ($id !== null && $id !== '' && ($t['id'] ?? null) !== $id)) {
                return $s;
            }
            // A record withdrawn (cancelled) while this step ran stays withdrawn; only the commit path finishes a record.
            if (($t['status'] ?? null) === self::CANCELLED && ($changes['status'] ?? null) !== self::DONE) {
                $out = $t;

                return $s;
            }
            $s['takeover'] = $out = array_merge($t, $changes, ['updated_at' => now()->toIso8601String()]);

            return $s;
        }, EdgeAuthorityStateFile::WRITER_SWITCH);

        return $out;
    }

    private function answer(bool $ok, string $outcome, string $message, ?array $switch = null): array
    {
        return ['ok' => $ok, 'outcome' => $outcome, 'message' => $message, 'switch' => $switch];
    }
}
