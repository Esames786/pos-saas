<?php

namespace App\Services\Edge;

use App\Exceptions\EdgeAuthorityRefusedException;
use App\Models\Edge\EdgeLocalMeta;
use App\Support\EdgeRuntime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * OFFLINE EDGE — P0 BRANCH AUTHORITY, appliance side.
 *
 * The appliance reasons ONLY on its own clock and its own observations:
 *  - Each acknowledged heartbeat records `authority_last_ack_at` (local clock) and the Cloud TTL.
 *  - The Cloud's lease is considered LAPSED locally only when local now() ≥ last_ack + TTL + skew margin — i.e.
 *    strictly after the moment the Cloud fenced itself, whatever the clock skew within the margin. One failed
 *    request is never a takeover signal; a lease that was never granted can never be taken over.
 *  - LOCAL authority is assumed only when the lease has lapsed AND every readiness gate passes AND (pilot posture)
 *    a supervisor confirmed. Until then the appliance is STANDBY and refuses local mutations (fail closed).
 *  - Handback goes through the Cloud only when the outbox is clean (pending 0, permanent failures 0).
 *  - Lease mode is ON only when the appliance is provisioned with the Cloud authority URLs; an appliance without
 *    them keeps the manual Local-Mode switch (branch handed to its server) — no change for it.
 *
 * 0.9.1 SELF-HEAL (docs/plans/edge-branch-server-self-heal-2026-12-10.md, K1/K3/K8):
 *  - Every writer of authority state ALSO writes state/authority.json (EdgeAuthorityStateFile): heartbeat acks (seq, last ack,
 *    TTL, holder, detached), STALE resyncs, takeover (the file FIRST, then the DB commit), handback. `edge_local_meta` stays
 *    authoritative while the DB is healthy; the file is what the heartbeat loop beats from when it is not.
 *  - Sequences are allocated through the file (max(file.seq, file.seq_sent, meta.seq) + 1) so the heartbeat loop, a fallback
 *    worker beat and the switch's direct beat never send the same number.
 *  - The lapse check uses the LATER of file.last_ack_at and meta.authority_last_ack_at.
 *  - A Branch Server the Cloud's owner DETACHED (K1 answer, kept in the file) never takes over. One that was SELLING (local_active)
 *    or handing back when the Owner detached it STANDS DOWN on the Cloud's answer (409 EDGE_DETACHED / a detached ack): standby,
 *    the state file first, then edge_local_meta, audited "detached by Owner on the Cloud"; its outbox keeps draining under normal
 *    standby beats (the Cloud ingests a detached device's sales exactly once); the handback endpoint is not used.
 *  - completeSwitch(): the K8 Switch to Offline commit — the safe moment is the lapse OR the Cloud's cooperative holder=edge
 *    acknowledgement; standby freshness is a recorded WARNING there, never a refusal.
 */
class EdgeAuthorityService
{
    public const STANDBY = 'standby';
    public const LOCAL_ACTIVE = 'local_active';
    public const HANDING_BACK = 'handing_back';

    /** K8 safe moments of a Switch to Offline. */
    public const SAFE_LAPSED = 'lapsed';
    public const SAFE_COOPERATIVE = 'cooperative';

    /** K2 — what a person sees while the Owner has DETACHED this Branch Server on the Cloud (till, switch, status page). */
    public const DETACHED_MESSAGE = 'The Owner detached this Branch Server on the Cloud — use the Online POS.';

    /** K2 — the audit reason of a stand-down after the Cloud answered EDGE_DETACHED (or acknowledged a detached handback beat). */
    public const STAND_DOWN_REASON = 'detached by Owner on the Cloud';

    private ?EdgeAuthorityStateFile $stateFile;

    public function __construct(
        private readonly EdgeBranchContext $context,
        private readonly EdgeAuthorityLeaseClient $client,
        private readonly EdgeLocalReadiness $readiness,
        private readonly EdgeOperationalBaselineService $baselines,
        private readonly EdgeSyncStatusService $sync,
        private readonly EdgeStandbyFreshnessService $freshness,
        ?EdgeAuthorityStateFile $stateFile = null,
    ) {
        $this->stateFile = $stateFile;
    }

    public function stateFile(): EdgeAuthorityStateFile
    {
        return $this->stateFile ??= new EdgeAuthorityStateFile();
    }

    public function leaseModeEnabled(): bool
    {
        return trim((string) config('edge.authority.heartbeat_url', '')) !== '';
    }

    public function state(): string
    {
        $meta = $this->context->current();

        return (string) ($meta?->authority_state ?? self::STANDBY);
    }

    /**
     * One heartbeat while the local DB answers: send, record the ack (state file FIRST, then edge_local_meta) — or record the
     * failure. Never throws on transport.
     *
     * A database error BEFORE the beat leaves (reading the binding) propagates — nothing was sent, so the heartbeat loop falls
     * back to heartbeatFromFile(). A database error AFTER the Cloud answered is swallowed and reported (`meta_recorded` false):
     * the ack is already in the state file and the beat must not be sent twice.
     *
     * @param  array|null  $health  the K1 health block (null = omitted, the 0.9.0 body)
     * @param  string|null  $edgeState  K8 cooperative switch: the ONE direct beat with local_active (null = meta's state)
     */
    public function heartbeat(?array $health = null, string $writer = EdgeAuthorityStateFile::WRITER_WORKER, ?string $edgeState = null): array
    {
        $meta = $this->context->requireCurrent();
        $this->ensureStateFile($meta, $writer);
        $state = $edgeState ?? (string) ($meta->authority_state ?: self::STANDBY);
        $seq = $this->allocateSeq($meta, $writer);
        try {
            // W-F: the informational build block rides every beat (buildReport() never throws; null when unavailable).
            $ack = $this->client->heartbeat($seq, $state, $this->client->buildReport($meta), $health);
        } catch (RuntimeException $e) {
            return $this->recordFailure($meta, $e, $seq, $writer);
        }
        $this->recordAckInFile($ack, $seq, $writer, $meta);
        try {
            $this->recordAckInMeta($meta, $ack, $seq);
            // K2: the Owner detached this Branch Server while it was handing the branch back — the Cloud already holds it
            // (Detach released the lease) and would answer the handback HANDBACK_NOT_HOLDER forever: stand down instead.
            if ((bool) ($ack['detached'] ?? false) && in_array((string) $meta->authority_state, [self::LOCAL_ACTIVE, self::HANDING_BACK], true)) {
                $this->standDownDetached($ack, $writer);
            }
        } catch (Throwable $e) {
            Log::warning('[edge-authority] heartbeat acknowledged but edge_local_meta could not record it (kept in the state file)', [
                'seq' => $seq, 'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200),
            ]);

            return ['ok' => true, 'holder' => $ack['holder'] ?? null, 'cloud_edge_state' => $ack['edge_state'] ?? null, 'state' => $state, 'seq' => $seq,
                'sent_state' => $state, 'meta_recorded' => false, 'detached' => (bool) ($ack['detached'] ?? false)];
        }

        return [
            'ok' => true, 'holder' => $ack['holder'] ?? null, 'cloud_edge_state' => $ack['edge_state'] ?? null, 'state' => $this->state(), 'seq' => $seq,
            'sent_state' => $state, 'meta_recorded' => true, 'detached' => (bool) ($ack['detached'] ?? false),
            'consecutive_acks' => (int) $meta->heartbeat_consecutive_acks,
            'advertised' => ['config_revision' => $ack['cloud_config_revision'] ?? null, 'stock_watermark' => $ack['stock_watermark'] ?? null, 'stock_as_of' => $ack['stock_as_of'] ?? null,
                'capabilities' => EdgeCloudCapabilities::normalizeAck($ack['capabilities'] ?? null)],
        ];
    }

    /**
     * 0.9.1 W1 — one heartbeat WITHOUT the local database (it is down, corrupt or being healed): seq, edge_state and the binding
     * come from the state file; no `build` block (it needs the DB). A missing / unbound file sends NOTHING (fresh install: nothing
     * was ever taken over). An ack updates the file only; a STALE_HEARTBEAT adopts the Cloud's sequence into the file.
     */
    public function heartbeatFromFile(?array $health, string $writer = EdgeAuthorityStateFile::WRITER_LOOP): array
    {
        $file = $this->stateFile();
        $s = $file->read();
        if ($s === null || (string) ($s['device_id'] ?? '') === '') {
            return ['ok' => false, 'sent' => false, 'reason' => 'NO_STATE_FILE', 'state' => null, 'seq' => null];
        }
        $state = in_array($s['edge_state'] ?? null, [self::STANDBY, self::LOCAL_ACTIVE, self::HANDING_BACK], true) ? (string) $s['edge_state'] : self::STANDBY;
        $seq = $file->allocateSeq(0, $writer);
        try {
            $ack = $this->client->heartbeat($seq, $state, null, $health);
        } catch (RuntimeException $e) {
            $resynced = $this->staleSeq($e, $seq);
            if ($resynced !== null) {
                $this->adoptSeqInFile($resynced, $writer);
            }
            $this->noteDetachedRefusal($e, $writer);
            $stoodDown = false;
            if ($this->isDetachedRefusal($e) && in_array($state, [self::LOCAL_ACTIVE, self::HANDING_BACK], true)) {
                // K2 with the DB down: the FILE stands down now (the loop's next beats say standby); edge_local_meta follows on the
                // first beat after the DB is back (it still says local_active → 409 EDGE_DETACHED → the full stand-down).
                $this->standDownDetached($e->body, $writer, false);
                $stoodDown = true;
            }

            return ['ok' => false, 'sent' => true, 'reason' => $e->getMessage(), 'state' => $stoodDown ? self::STANDBY : $state, 'seq' => $seq, 'resynced_seq' => $resynced, 'source' => 'file',
                'failure_code' => $e instanceof EdgeAuthorityRefusedException ? $e->failureCode() : null, 'stood_down' => $stoodDown];
        }
        $this->recordAckInFile($ack, $seq, $writer, null);
        if ((bool) ($ack['detached'] ?? false) && in_array($state, [self::LOCAL_ACTIVE, self::HANDING_BACK], true)) {
            $this->standDownDetached($ack, $writer, false);
            $state = self::STANDBY;
        }

        return ['ok' => true, 'sent' => true, 'holder' => $ack['holder'] ?? null, 'state' => $state, 'seq' => $seq, 'source' => 'file', 'detached' => (bool) ($ack['detached'] ?? false)];
    }

    /**
     * 0.9.1 — the heartbeat as OBSERVED when the heartbeat loop owns the beat: the worker reads the last outcome instead of
     * sending one. "ok" = the last beat was acknowledged (no failure since) within max(45 s, 3 × interval).
     */
    public function observedHeartbeat(): array
    {
        $meta = $this->context->requireCurrent();
        $file = $this->stateFile()->readFor($meta);
        $lastAck = $this->lastAckAt($meta, $file);
        $window = max(45, 3 * max(1, (int) config('edge.authority.interval_seconds', 20)));
        $fresh = $lastAck !== null && now()->getTimestamp() - $lastAck->getTimestamp() <= $window;
        $failures = (int) $meta->heartbeat_consecutive_failures;

        return [
            'ok' => $fresh && $failures === 0, 'observed' => true, 'holder' => $meta->authority_cloud_holder_seen ?? ($file['holder_seen'] ?? null),
            'state' => (string) ($meta->authority_state ?: self::STANDBY), 'seq' => max((int) $meta->authority_heartbeat_seq, (int) ($file['seq'] ?? 0)),
            'consecutive_acks' => (int) $meta->heartbeat_consecutive_acks, 'consecutive_failures' => $failures,
            'last_ack_at' => $lastAck?->toIso8601String(),
        ];
    }

    /**
     * K3 first run: make sure state/authority.json describes THIS binding — seeded from edge_local_meta when it is missing or
     * belongs to another binding (the first run after upgrading from 0.9.0; a re-bind). Never fails a beat: an unwritable
     * state dir is logged (takeover itself fails closed on it).
     */
    public function ensureStateFile(EdgeLocalMeta $meta, string $writer): ?array
    {
        try {
            $current = $this->stateFile()->read();
            if ($current !== null && EdgeAuthorityStateFile::sameBinding($current, $meta)) {
                return $current;
            }

            return $this->seedStateFile($meta, $writer);
        } catch (Throwable $e) {
            Log::warning('[edge-authority] state file not writable', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** Seed (or re-seed) the state file from edge_local_meta. The machine-level blocks (heal, loop, health) are kept. */
    public function seedStateFile(EdgeLocalMeta $meta, string $writer): array
    {
        return $this->stateFile()->update(function (array $s) use ($meta) {
            $seq = (int) $meta->authority_heartbeat_seq;

            return array_merge(EdgeAuthorityStateFile::DEFAULTS, [
                'heal' => $s['heal'] ?? null,
                'loop' => $s['loop'] ?? null,
                'health' => $s['health'] ?? null,
                'device_id' => (string) $meta->device_uuid,
                'tenant' => $meta->tenant_code !== null ? (string) $meta->tenant_code : null,
                'branch_id' => (int) $meta->branch_id,
                'activation_epoch' => $meta->activation_epoch !== null ? (int) $meta->activation_epoch : null,
                'edge_state' => (string) ($meta->authority_state ?: self::STANDBY),
                'seq' => $seq,
                'seq_sent' => $seq,
                'last_ack_at' => $meta->authority_last_ack_at ? Carbon::parse($meta->authority_last_ack_at)->toIso8601String() : null,
                'lease_ttl_seconds' => $meta->authority_lease_ttl_seconds !== null ? (int) $meta->authority_lease_ttl_seconds : null,
                'holder_seen' => $meta->authority_cloud_holder_seen,
            ]);
        }, $writer);
    }

    /**
     * K3: bring the file's edge_state to edge_local_meta's (authoritative while the DB is healthy). Skipped while a takeover is
     * mid-commit (`takeover.status = completing`: the file is written FIRST by design) and while a self-heal runs. The meta
     * value is re-read INSIDE the file lock, so a commit that finishes concurrently is never undone.
     */
    public function reconcileStateFile(string $writer = EdgeAuthorityStateFile::WRITER_WORKER): ?string
    {
        $meta = $this->context->current();
        if (! $meta) {
            return null;
        }
        $file = $this->stateFile();
        $s = $file->readFor($meta);
        if ($s === null) {
            $this->ensureStateFile($meta, $writer);

            return 'seeded';
        }
        if (EdgeAuthorityStateFile::healActive($s) || (($s['takeover']['status'] ?? null) === 'completing')) {
            return null;
        }
        if ((string) ($s['edge_state'] ?? '') === (string) ($meta->authority_state ?: self::STANDBY)) {
            return null;
        }
        // K2: the file stood down after a Cloud DETACH while the DB was unwell — finish it in edge_local_meta; never copy the old
        // local_active back into the file.
        if ((bool) ($s['detached'] ?? false) && is_array($s['stand_down'] ?? null) && ($s['edge_state'] ?? null) === self::STANDBY
            && in_array((string) $meta->authority_state, [self::LOCAL_ACTIVE, self::HANDING_BACK], true)) {
            $this->standDownDetached(['detach_reason' => $s['detach_reason'] ?? null, 'detached_at' => $s['detached_at'] ?? null], $writer);

            return 'stood_down';
        }
        $changed = null;
        $file->update(function (array $cur) use (&$changed) {
            if (EdgeAuthorityStateFile::healActive($cur) || (($cur['takeover']['status'] ?? null) === 'completing')) {
                return $cur;
            }
            $now = (string) (DB::connection('tenant')->table('edge_local_meta')->value('authority_state') ?: self::STANDBY);
            if ((string) ($cur['edge_state'] ?? '') !== $now) {
                $changed = ($cur['edge_state'] ?? 'null') . '->' . $now;
                $cur['edge_state'] = $now;
            }

            return $cur;
        }, $writer);
        if ($changed !== null) {
            Log::warning('[edge-authority] state file edge_state brought in line with edge_local_meta', ['change' => $changed]);
        }

        return $changed;
    }

    /** The later of the DB's and the state file's last acknowledged heartbeat (appliance clock), or null when never acked. */
    public function lastAckAt(?EdgeLocalMeta $meta, ?array $file = null): ?Carbon
    {
        $times = [];
        if ($meta && $meta->authority_last_ack_at) {
            $times[] = Carbon::parse($meta->authority_last_ack_at);
        }
        if ($file !== null && ! empty($file['last_ack_at'])) {
            try {
                $times[] = Carbon::parse((string) $file['last_ack_at']);
            } catch (Throwable) {
            }
        }
        if ($times === []) {
            return null;
        }
        usort($times, fn (Carbon $a, Carbon $b) => $b->getTimestamp() <=> $a->getTimestamp());

        return $times[0];
    }

    /** The instant (appliance clock) at which the Cloud lease is lapsed locally: last ack + TTL + skew margin; null = never granted. */
    public function lapseAt(): ?Carbon
    {
        $meta = $this->context->current();
        if (! $meta) {
            return null;
        }
        $file = $this->stateFile()->readFor($meta);
        $lastAck = $this->lastAckAt($meta, $file);
        if ($lastAck === null) {
            return null;
        }
        $ttl = max((int) ($meta->authority_lease_ttl_seconds ?: 0), (int) ($file['lease_ttl_seconds'] ?? 0));
        $ttl = $ttl > 0 ? $ttl : (int) config('edge.authority.ttl_seconds', 120);
        $margin = max(0, (int) config('edge.authority.skew_margin_seconds', 30));

        return $lastAck->copy()->addSeconds($ttl + $margin);
    }

    /** The Cloud lease has lapsed on the appliance's own clock (TTL + skew margin after the LATER of the file's and the DB's last ack). */
    public function cloudLeaseLapsedLocally(): bool
    {
        $at = $this->lapseAt();
        if ($at === null) {
            return false; // never granted → nothing has lapsed → no takeover (fail closed)
        }

        return now()->getTimestamp() >= $at->getTimestamp();
    }

    /** The Owner detached this Branch Server on the Cloud (K1 answer kept in the state file): null = not detached. */
    public function detachment(): ?array
    {
        try {
            $s = $this->stateFile()->readFor($this->context->current());
        } catch (Throwable) {
            $s = $this->stateFile()->read();
        }
        if (! (bool) ($s['detached'] ?? false)) {
            return null;
        }

        return ['since' => $s['detached_seen_at'] ?? null, 'reason' => $s['detach_reason'] ?? null];
    }

    /**
     * The readiness gates for a local takeover — every one must be true. Reported by name so the supervisor
     * (and the tests) see exactly which condition holds the appliance in standby.
     *
     * @return array<string, bool>
     */
    public function gates(): array
    {
        $meta = $this->context->current();
        $report = $this->readiness->report();
        $credentials = $meta ? DB::connection('tenant')->table('edge_local_user_credentials')
            ->where('branch_id', (int) $meta->branch_id)->where('activation_epoch', (int) $meta->activation_epoch)
            ->where('status', 'active')->count() : 0;
        $file = $meta ? $this->stateFile()->readFor($meta) : null;

        return [
            'LOCAL_DB_HEALTHY' => ($report['local_database'] ?? null) === 'ready',
            'CONFIG_COMPATIBLE' => (bool) ($report['config_ready'] ?? false) && (int) ($meta?->last_applied_config_revision ?? 0) >= 1,
            'SCHEMA_COMPATIBLE' => $meta !== null && (string) $meta->bootstrap_schema === (string) config('edge.bootstrap_schema') && (string) $meta->config_schema_version === (string) config('edge.config_schema'),
            'BRANCH_BINDING_VALID' => ($report['bootstrap_binding'] ?? null) === 'ready' && $meta !== null && $meta->runtime_state === EdgeLocalMeta::STATE_BOOTSTRAPPED,
            'LOCAL_USERS_READY' => $credentials > 0,
            'STOCK_AUTHORITY_READY' => $this->baselines->currentAccepted() !== null,
            // 0.9.1 (W5): the last ack survives in the state file, so a rebuilt DB does not lose the entitlement proof.
            'ENTITLEMENT_VALID' => $this->leaseModeEnabled() && trim((string) config('edge.sync.device_id', '')) !== '' && $meta !== null && $this->lastAckAt($meta, $file) !== null,
            'AUTHORITY_TAKEOVER_SAFE' => $this->cloudLeaseLapsedLocally(),
            // Q — WARM STANDBY FRESHNESS: the standby provably equals the Cloud's last advertised config revision and
            // official-stock position (or holds a baseline issued after the last acknowledged heartbeat).
            'STANDBY_FRESH_ENOUGH' => $this->freshness->freshEnough()['ok'],
        ];
    }

    /** The freshness proof behind the STANDBY_FRESH_ENOUGH gate (facts + reasons), for the supervisor and the audit. */
    public function freshness(): array
    {
        return $this->freshness->freshEnough();
    }

    public function canTakeOver(): bool
    {
        return ! in_array(false, $this->gates(), true);
    }

    /**
     * Assume LOCAL authority. Pilot posture: a supervisor must confirm (config edge.authority.require_confirmation).
     * Fails closed on any gate; idempotent when already local_active. (CLI `edge:local:authority-takeover` and the optional
     * automatic takeover; the status-page button records a K8 switch instead — see completeSwitch().)
     */
    public function takeOver(bool $confirmed, ?string $by = null, bool $acceptStale = false, ?string $staleReason = null): array
    {
        return $this->commitTakeover($confirmed, $by, $acceptStale, $staleReason, null);
    }

    /**
     * K8 — complete a recorded Switch to Offline (EdgeOfflineSwitchService, run by the authority worker). The ONE safe-moment
     * rule still holds, in one of two forms:
     *   lapsed       the Cloud lease lapsed on this clock (AUTHORITY_TAKEOVER_SAFE), or
     *   cooperative  the Cloud acknowledged edge_state=local_active with holder=edge (from then on it refuses the branch's sales).
     * STANDBY_FRESH_ENOUGH is a WARNING here — recorded in authority_takeover_freshness, no supervisor reason needed. Every other
     * gate must pass (the switch service waits for the ones the system fixes itself and names the one human action otherwise).
     */
    public function completeSwitch(string $by, string $safeMoment, array $audit = []): array
    {
        if (! in_array($safeMoment, [self::SAFE_LAPSED, self::SAFE_COOPERATIVE], true)) {
            throw new RuntimeException('Unknown safe moment for a Switch to Offline: ' . $safeMoment);
        }

        return $this->commitTakeover(true, $by, false, null, ['safe_moment' => $safeMoment] + $audit);
    }

    /** A clear refusal when the Cloud's owner detached this Branch Server (K1/K2). */
    public function assertNotDetached(): void
    {
        $d = $this->detachment();
        if ($d !== null) {
            throw new RuntimeException(self::detachedMessage($d, true));
        }
    }

    /**
     * K2 — the plain message for a DETACHED Branch Server: "The Owner detached this Branch Server on the Cloud — use the Online
     * POS." + the Owner's reason when one was given (+ how Offline comes back, on the switch / status page).
     *
     * @param  array{reason?:?string}|null  $detachment  detachment()
     */
    public static function detachedMessage(?array $detachment = null, bool $forSwitch = false): string
    {
        $reason = trim(rtrim(trim((string) ($detachment['reason'] ?? '')), '.'));

        return self::DETACHED_MESSAGE
            . ($reason !== '' ? ' Reason: ' . mb_substr($reason, 0, 190) . '.' : '')
            . ($forSwitch ? ' Switch to Offline works again after the Owner re-attaches it (Cloud: Settings → Offline Edge).' : '');
    }

    /**
     * K2 STAND-DOWN — the Owner detached this Branch Server on the Cloud while it was the branch writer (local_active) or was
     * handing the branch back. The Cloud answered 409 EDGE_DETACHED (or acknowledged a detached handing_back beat): Detach already
     * released the lease, the Online POS sells, and the handback endpoint would answer HANDBACK_NOT_HOLDER forever. So:
     *   1. the state FILE first: edge_state standby, holder cloud, the detach facts, a `stand_down` record; a pending switch fails;
     *   2. then edge_local_meta (when $useDatabase): authority_state standby, reason "detached by Owner on the Cloud[: reason]",
     *      the Cloud's answer is not a heartbeat failure, and ONE audited connection transition carrying that reason;
     *   3. the local POS refuses new sales from that moment (assertLocalMutationAllowed → DETACHED_MESSAGE);
     *   4. the outbox is NOT touched: it keeps draining under normal standby beats (EdgeAuthorityTick) — the Cloud ingests a detached
     *      device's sales / returns exactly once.
     * Never throws (a stand-down that cannot reach the DB is completed by the next DB-ok beat: meta still says local_active → 409).
     *
     * @param  array  $facts  the Cloud's answer (detached_at, detach_reason)
     * @return array{stood_down:bool, file_recorded:bool, meta_recorded:bool, from:?string, reason:string}
     */
    public function standDownDetached(array $facts, string $writer, bool $useDatabase = true): array
    {
        $detachReason = isset($facts['detach_reason']) && is_scalar($facts['detach_reason']) && trim((string) $facts['detach_reason']) !== ''
            ? mb_substr(trim((string) $facts['detach_reason']), 0, 190) : null;
        $cloudDetachedAt = isset($facts['detached_at']) && is_string($facts['detached_at']) && $facts['detached_at'] !== '' ? mb_substr($facts['detached_at'], 0, 64) : null;
        $audit = self::STAND_DOWN_REASON . ($detachReason !== null ? ': ' . $detachReason : '');
        $from = null;

        // 1. The state file FIRST (the heartbeat loop beats from it while the DB is unwell).
        $fileDone = $this->writeFileQuietly(function (array $s) use ($detachReason, $cloudDetachedAt, $writer, &$from) {
            $from = (string) ($s['edge_state'] ?? '') ?: null;
            $s['edge_state'] = self::STANDBY;
            $s['holder_seen'] = 'cloud';
            $s['detached'] = true;
            $s['detached_seen_at'] = ! empty($s['detached_seen_at']) ? $s['detached_seen_at'] : now()->toIso8601String();
            $s['detach_reason'] = $detachReason ?? ($s['detach_reason'] ?? null);
            $s['detached_at'] = $cloudDetachedAt ?? ($s['detached_at'] ?? null);
            $s['stand_down'] = ['at' => now()->toIso8601String(), 'reason' => self::STAND_DOWN_REASON, 'detach_reason' => $detachReason,
                'detached_at' => $cloudDetachedAt, 'from_state' => $from, 'by' => $writer];
            $t = is_array($s['takeover'] ?? null) ? $s['takeover'] : null;
            if ($t !== null && in_array($t['status'] ?? null, ['pending', 'completing'], true)) {
                $s['takeover'] = array_merge($t, ['status' => 'failed', 'phase' => null, 'action' => null,
                    'message' => self::detachedMessage(['reason' => $detachReason], true), 'updated_at' => now()->toIso8601String()]);
            }

            return $s;
        }, $writer);

        // 2. Then edge_local_meta, with ONE audited transition (connection_state + edge_local_connection_transitions).
        $metaDone = false;
        if ($useDatabase) {
            try {
                DB::connection('tenant')->transaction(function () use ($audit, &$from, &$metaDone) {
                    $locked = EdgeLocalMeta::on('tenant')->where('id', EdgeLocalMeta::SINGLETON)->lockForUpdate()->first();
                    if (! $locked) {
                        return;
                    }
                    $was = (string) ($locked->authority_state ?: self::STANDBY);
                    $from ??= $was;
                    $previousConnection = (string) ($locked->connection_state ?: EdgeConnectionStateMachine::ONLINE);
                    $locked->forceFill([
                        'authority_state' => self::STANDBY,
                        'authority_state_reason' => mb_substr($audit . " (was {$was})", 0, 255),
                        'authority_cloud_holder_seen' => 'cloud',
                        'heartbeat_consecutive_failures' => 0,   // the Cloud answered: this is not a lost connection
                        'reconcile_clean_at' => null,
                        'handback_blocked_reason' => null,
                        'connection_state' => EdgeConnectionStateMachine::ONLINE,
                        'connection_state_since' => now(),
                        'connection_state_reason' => mb_substr($audit, 0, 255),
                    ])->save();
                    DB::connection('tenant')->table('edge_local_connection_transitions')->insert([
                        'from_state' => $previousConnection,
                        'to_state' => EdgeConnectionStateMachine::ONLINE,
                        'authority_state' => self::STANDBY,
                        'reason' => mb_substr($audit . " — Branch Server stood down from {$was}; offline sales keep syncing to the Cloud", 0, 500),
                        'occurred_at' => now(),
                    ]);
                    $metaDone = true;
                });
            } catch (Throwable $e) {
                Log::warning('[edge-authority] stand-down could not be recorded in edge_local_meta yet (the next beat completes it)', [
                    'error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200),
                ]);
            }
        }
        Log::warning('[edge-authority] STOOD DOWN — ' . $audit . ' (the Online POS sells; offline sales keep syncing)', [
            'from' => $from, 'detached_at' => $cloudDetachedAt, 'by' => $writer, 'file' => $fileDone, 'meta' => $metaDone,
        ]);

        return ['stood_down' => true, 'file_recorded' => $fileDone, 'meta_recorded' => $metaDone, 'from' => $from, 'reason' => $audit];
    }

    private function isDetachedRefusal(Throwable $e): bool
    {
        return $e instanceof EdgeAuthorityRefusedException && $e->failureCode() === 'EDGE_DETACHED';
    }

    private function commitTakeover(bool $confirmed, ?string $by, bool $acceptStale, ?string $staleReason, ?array $switch): array
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new RuntimeException('Local authority can only be assumed on a Branch Server.');
        }
        if (! $this->leaseModeEnabled()) {
            throw new RuntimeException('Lease mode is not provisioned on this appliance (no Cloud authority URL).');
        }
        if ((bool) config('edge.authority.require_confirmation', true) && ! $confirmed) {
            throw new RuntimeException('Supervisor confirmation is required to activate Local Mode.');
        }
        if ($acceptStale && trim((string) $staleReason) === '') {
            throw new RuntimeException('Accepting a stale standby requires a supervisor reason (audited).');
        }
        $this->assertNotDetached();

        $previousFile = null;
        try {
            $result = DB::connection('tenant')->transaction(function () use ($by, $acceptStale, $staleReason, $switch, &$previousFile) {
                $meta = EdgeLocalMeta::on('tenant')->where('id', EdgeLocalMeta::SINGLETON)->lockForUpdate()->firstOrFail();
                if ((string) $meta->authority_state === self::LOCAL_ACTIVE) {
                    return ['state' => self::LOCAL_ACTIVE, 'gates' => $this->gates(), 'already' => true];
                }
                $gates = $this->gates();
                $freshness = $this->freshness->freshEnough();
                $failed = array_keys(array_filter($gates, fn ($ok) => ! $ok));
                $staleAccepted = false;
                $staleWarning = false;
                $stockCarried = null;
                if ($switch !== null) {
                    // W5: freshness is a warning on the Switch to Offline, never a refusal.
                    $staleWarning = ! $freshness['ok'];
                    $failed = array_values(array_diff($failed, ['STANDBY_FRESH_ENOUGH']));
                    // 0.9.3: the switch decided the stock position lapsed only by a menu change the Cloud cannot repair now — the last
                    // known position is carried to the current revision (EdgeOperationalBaselineService::carryForwardLapsed), never refused.
                    if (! empty($switch['carry_stock_forward']) && in_array('STOCK_AUTHORITY_READY', $failed, true)) {
                        $stockCarried = $this->baselines->carryForwardLapsed();
                        if ($stockCarried !== null) {
                            $failed = array_values(array_diff($failed, ['STOCK_AUTHORITY_READY']));
                        }
                    }
                    if ($switch['safe_moment'] === self::SAFE_COOPERATIVE) {
                        if (! $this->cloudAcknowledgedEdge($meta)) {
                            throw new RuntimeException('Local Mode cannot start — the Cloud has not acknowledged the cooperative switch (holder edge).');
                        }
                        $failed = array_values(array_diff($failed, ['AUTHORITY_TAKEOVER_SAFE']));
                    }
                } elseif ($failed === ['STANDBY_FRESH_ENOUGH'] && $acceptStale) {
                    // Q — freshness is the ONE gate a supervisor may consciously override (audited reason), never the others.
                    $failed = [];
                    $staleAccepted = true;
                }
                if ($failed !== []) {
                    $detail = in_array('STANDBY_FRESH_ENOUGH', $failed, true) && $freshness['reasons'] !== [] ? ' [' . implode('; ', $freshness['reasons']) . ']' : '';
                    throw new RuntimeException('Local Mode cannot start — failing gates: ' . implode(', ', $failed) . $detail);
                }
                // K3: the state file says local_active BEFORE the DB does (fail closed when it cannot be written).
                $previousFile = $this->markFileTakingOver($meta, $by, $switch);
                $reason = $switch === null
                    ? 'Cloud lease lapsed; local readiness verified'
                    : ($switch['safe_moment'] === self::SAFE_COOPERATIVE ? 'Switch to Offline: the Cloud acknowledged (holder edge); local readiness verified' : 'Switch to Offline: Cloud lease lapsed; local readiness verified');
                $meta->forceFill([
                    'authority_state' => self::LOCAL_ACTIVE,
                    'authority_takeover_at' => now(),
                    'authority_state_reason' => mb_substr($reason . ($by ? "; confirmed by {$by}" : '') . ($staleAccepted ? '; STALE STANDBY ACCEPTED: ' . trim((string) $staleReason) : '') . ($staleWarning ? '; standby data not provably fresh (warning)' : ''), 0, 255),
                    // The provable freshness at the moment of takeover — what the local selling position is based on.
                    'authority_takeover_freshness' => json_encode([
                        'fresh' => $freshness['ok'],
                        'stale_accepted' => $staleAccepted,
                        'stale_reason' => $staleAccepted ? trim((string) $staleReason) : null,
                        // 0.9.1 K8: a Switch to Offline proceeds on stale data with a WARNING (W5) — recorded here, never silent.
                        'stale_warning' => $staleWarning,
                        'source' => $switch !== null ? 'switch' : 'engine',
                        'safe_moment' => $switch['safe_moment'] ?? self::SAFE_LAPSED,
                        'switch_request_id' => $switch['request_id'] ?? null,
                        'warnings' => $switch['warnings'] ?? [],
                        'stock_carried_forward' => $stockCarried,
                        'confirmed_by' => $by,
                        'reasons' => $freshness['reasons'],
                        // F1 — RETURN_CACHE_WATERMARK at takeover: which returnable-sale truth offline returns validate against.
                        'return_cache_watermark' => $meta->returnable_cache_watermark,
                        'return_cache_as_of' => $meta->returnable_cache_as_of ? Carbon::parse($meta->returnable_cache_as_of)->toIso8601String() : null,
                        'return_cache_advertised' => $meta->standby_returnable_watermark_seen,
                        'return_cache_fresh' => app(EdgeReturnableSaleCacheService::class)->freshness()['ok'],
                        // F2 — SUPPLIER_FINANCE_CACHE_CURRENT at takeover: which supplier-finance truth offline payments / AP journals
                        // validate against. Stale or unknown → those actions fail closed (selling is not held hostage).
                        'supplier_finance_cache_watermark' => $meta->supplier_finance_cache_watermark,
                        'supplier_finance_cache_as_of' => $meta->supplier_finance_cache_as_of ? Carbon::parse($meta->supplier_finance_cache_as_of)->toIso8601String() : null,
                        'supplier_finance_cache_advertised' => $meta->standby_supplier_finance_watermark_seen,
                        'supplier_finance_cache_current' => app(EdgeSupplierFinanceCacheService::class)->freshness()['ok'],
                        // F3 — PURCHASE_RETURN_CACHE_CURRENT at takeover: stale → offline purchase returns fail closed.
                        'purchase_return_cache_watermark' => $meta->purchase_return_cache_watermark,
                        'purchase_return_cache_advertised' => $meta->standby_purchase_return_watermark_seen,
                        'purchase_return_cache_current' => app(EdgePurchaseReturnCacheService::class)->freshness()['ok'],
                    ] + $freshness['facts']),
                ])->save();

                return ['state' => self::LOCAL_ACTIVE, 'gates' => $gates, 'already' => false, 'freshness' => $freshness, 'stale_accepted' => $staleAccepted, 'stale_warning' => $staleWarning];
            });
        } catch (Throwable $e) {
            if ($previousFile !== null) {
                $this->revertFileTakeover($previousFile);
            }
            throw $e;
        }
        $this->markFileTakeoverCommitted();
        // Q: an authority change is persisted as a connection-state transition at once (restart-safe, audited).
        app(EdgeConnectionStateMachine::class)->evaluate();

        return $result;
    }

    /** Did the Cloud's last acknowledgement name this appliance the holder (holder = edge), in the DB or the state file? */
    public function cloudAcknowledgedEdge(?EdgeLocalMeta $meta = null): bool
    {
        $meta ??= $this->context->current();
        if (! $meta) {
            return false;
        }
        if ((string) $meta->authority_cloud_holder_seen === 'edge') {
            return true;
        }
        $file = $this->stateFile()->readFor($meta);

        return ($file['holder_seen'] ?? null) === 'edge';
    }

    /**
     * Return authority to the Cloud — only with a clean outbox, only through the Cloud's acknowledgement.
     * $afterFence runs once the appliance has fenced itself (handing_back) and BEFORE the Cloud is asked — the Q
     * orchestrator uses it to persist/audit the HANDING_BACK connection state while both sides are fenced.
     */
    public function handback(?string $by = null, ?callable $afterFence = null): array
    {
        $meta = $this->context->requireCurrent();
        if ((string) $meta->authority_state !== self::LOCAL_ACTIVE && (string) $meta->authority_state !== self::HANDING_BACK) {
            throw new RuntimeException('Nothing to hand back — the appliance is not the branch writer.');
        }
        $snap = $this->sync->snapshot();
        $pending = (int) ($snap['outbox']['pending'] ?? 0) + (int) ($snap['outbox']['leased'] ?? 0);
        $failed = (int) ($snap['outbox']['failed_permanent'] ?? 0);
        if ($pending > 0 || $failed > 0) {
            throw new RuntimeException("Handback refused — sync is not clean (pending {$pending}, needs attention {$failed}).");
        }
        $meta->forceFill(['authority_state' => self::HANDING_BACK, 'authority_state_reason' => 'handback in progress'])->save();
        $this->writeFileQuietly(fn (array $s) => array_merge($s, ['edge_state' => self::HANDING_BACK]), EdgeAuthorityStateFile::WRITER_HANDBACK, $meta);
        if ($afterFence !== null) {
            $afterFence();
        }
        try {
            $ack = $this->client->handback($pending, $failed);
        } catch (RuntimeException $e) {
            // stay handing_back (fenced on both sides) — never flip to standby on a failed call.
            throw new RuntimeException('Handback not acknowledged by the Cloud: ' . $e->getMessage());
        }
        if (($ack['holder'] ?? null) !== 'cloud') {
            throw new RuntimeException('Handback not accepted by the Cloud (holder ' . (string) ($ack['holder'] ?? '?') . ').');
        }
        $meta->forceFill([
            'authority_state' => self::STANDBY,
            'authority_last_ack_at' => now(),
            'authority_cloud_holder_seen' => 'cloud',
            'reconcile_clean_at' => null,
            'handback_blocked_reason' => null,
            'authority_state_reason' => mb_substr('handed back to Cloud' . ($by ? " by {$by}" : ''), 0, 255),
        ])->save();
        $this->writeFileQuietly(fn (array $s) => array_merge($s, [
            'edge_state' => self::STANDBY, 'holder_seen' => 'cloud', 'last_ack_at' => now()->toIso8601String(), 'takeover' => null,
        ]), EdgeAuthorityStateFile::WRITER_HANDBACK, $meta);
        app(EdgeConnectionStateMachine::class)->evaluate();

        return ['state' => self::STANDBY, 'cloud' => $ack];
    }

    /**
     * K8 restart recovery: the Cloud says holder = edge but this appliance is STANDBY and no switch is pending (a cooperative beat
     * whose takeover never committed). Give the branch back to the Cloud through the handback endpoint — the appliance never
     * sold, so its outbox is clean; the Cloud refuses a handback that is not (HANDBACK_NOT_CLEAN), which keeps a box with real
     * offline sales fenced. Returns the Cloud's answer; throws when it did not accept.
     */
    public function releaseOrphanEdgeHolder(?string $by = null): array
    {
        $meta = $this->context->requireCurrent();
        if ((string) ($meta->authority_state ?: self::STANDBY) !== self::STANDBY) {
            throw new RuntimeException('Not standby — the normal handback governs.');
        }
        $snap = $this->sync->snapshot();
        $pending = (int) ($snap['outbox']['pending'] ?? 0) + (int) ($snap['outbox']['leased'] ?? 0);
        $failed = (int) ($snap['outbox']['failed_permanent'] ?? 0);
        $ack = $this->client->handback($pending, $failed);
        if (($ack['holder'] ?? null) !== 'cloud') {
            throw new RuntimeException('Handback not accepted by the Cloud (holder ' . (string) ($ack['holder'] ?? '?') . ').');
        }
        $meta->forceFill(['authority_cloud_holder_seen' => 'cloud', 'authority_last_ack_at' => now(),
            'authority_state_reason' => mb_substr('Cloud holder released after an unfinished switch' . ($by ? " ({$by})" : ''), 0, 255)])->save();
        $this->writeFileQuietly(fn (array $s) => array_merge($s, ['holder_seen' => 'cloud', 'last_ack_at' => now()->toIso8601String(), 'edge_state' => self::STANDBY]),
            EdgeAuthorityStateFile::WRITER_HANDBACK, $meta);
        Log::warning('[edge-authority] the Cloud held the branch for this STANDBY Branch Server with no switch pending — handed back', ['by' => $by]);

        return $ack;
    }

    /**
     * THE local fence: in lease mode the appliance mutates branch state only while it is the writer.
     * Without lease mode (manual Local Mode) this is a no-op — the existing hand-to-server switch governs.
     */
    public function assertLocalMutationAllowed(): void
    {
        if (! $this->leaseModeEnabled()) {
            return;
        }
        // K2: a Branch Server the Owner DETACHED on the Cloud never sells — also in the seconds between the Cloud's answer and
        // edge_local_meta catching up (a stand-down recorded in the state file while the DB was unwell). The till says so plainly.
        $detached = null;
        try {
            $detached = $this->detachment();
        } catch (Throwable) {
        }
        if ($detached !== null) {
            throw new RuntimeException(self::detachedMessage($detached));
        }
        if ($this->state() !== self::LOCAL_ACTIVE) {
            throw new RuntimeException('Local Mode is not active — the Cloud POS is the active writer for this branch (standby).');
        }
    }

    /**
     * Business-friendly state for the till: what the cashier should see. Q: derived by the connection state machine
     * from the persisted facts (no internals: no timestamps, uuids, hashes, epochs, baseline identifiers).
     */
    public function cashierState(): array
    {
        if (! $this->leaseModeEnabled()) {
            return ['label' => 'ONLINE', 'mode' => 'manual', 'state' => $this->state(), 'connection' => EdgeConnectionStateMachine::ONLINE];
        }
        $derived = app(EdgeConnectionStateMachine::class)->derive();

        return ['label' => EdgeConnectionStateMachine::label($derived['state']), 'mode' => 'lease', 'state' => $this->state(), 'connection' => $derived['state'], 'pending' => $derived['pending']];
    }

    // ─────────────────────────────── heartbeat bookkeeping (shared by the loop, the worker and the switch) ───────────────────────────────

    private function allocateSeq(EdgeLocalMeta $meta, string $writer): int
    {
        try {
            return $this->stateFile()->allocateSeq((int) $meta->authority_heartbeat_seq, $writer);
        } catch (Throwable $e) {
            // An unwritable state dir must not silence the beat: the 0.9.0 rule (meta only) still yields a valid sequence.
            Log::warning('[edge-authority] state file unavailable for the sequence; using edge_local_meta', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return (int) $meta->authority_heartbeat_seq + 1;
        }
    }

    /** A failure is RECORDED (counters drive the connection state), never acted on. */
    private function recordFailure(EdgeLocalMeta $meta, RuntimeException $e, int $seq, string $writer): array
    {
        // K2: the Cloud refused this writer's local_active because the Owner DETACHED it — the Cloud answered (not a lost
        // connection) and the branch is the Online POS's again: stand down (file first, then meta, audited). No retry loop.
        if ($this->isDetachedRefusal($e) && in_array((string) ($meta->authority_state ?: self::STANDBY), [self::LOCAL_ACTIVE, self::HANDING_BACK], true)) {
            $down = $this->standDownDetached($e instanceof EdgeAuthorityRefusedException ? $e->body : [], $writer);

            return ['ok' => false, 'reason' => $e->getMessage(), 'state' => $down['meta_recorded'] ? self::STANDBY : (string) $meta->authority_state,
                'consecutive_failures' => 0, 'resynced_seq' => null, 'seq' => $seq, 'failure_code' => 'EDGE_DETACHED', 'stood_down' => true];
        }
        // Q: a lost connection also invalidates any earlier "reconciliation clean" — it must be re-proven once the Cloud answers.
        $fill = [
            'authority_last_failure_at' => now(),
            'heartbeat_consecutive_failures' => (int) $meta->heartbeat_consecutive_failures + 1,
            'heartbeat_consecutive_acks' => 0,
            'reconcile_clean_at' => null,
        ];
        // P5C HOME LAB (19 Sep 2026) — SEQUENCE RESYNC: the Cloud is AHEAD of us (a beat whose ack we never saw, or this
        // appliance was restored from an older backup / is a replacement machine). Adopt the Cloud's sequence so the next
        // beat is acceptable; this beat stays a recorded failure — the counters, not this code, drive the connection state.
        // 0.9.1 K3: adopted into BOTH the state file and edge_local_meta.
        $resynced = $this->staleSeq($e, $seq);
        if ($resynced !== null) {
            $fill['authority_heartbeat_seq'] = $resynced;
            $this->adoptSeqInFile($resynced, $writer);
        }
        $this->noteDetachedRefusal($e, $writer);
        try {
            $meta->forceFill($fill)->save();
        } catch (Throwable $dbError) {
            Log::warning('[edge-authority] heartbeat failure could not be recorded in edge_local_meta', ['error' => class_basename($dbError)]);
        }

        return ['ok' => false, 'reason' => $e->getMessage(), 'state' => (string) ($meta->authority_state ?: self::STANDBY), 'consecutive_failures' => (int) $meta->heartbeat_consecutive_failures,
            'resynced_seq' => $resynced, 'seq' => $seq, 'failure_code' => $e instanceof EdgeAuthorityRefusedException ? $e->failureCode() : null];
    }

    private function staleSeq(RuntimeException $e, int $seq): ?int
    {
        if ($e instanceof EdgeAuthorityRefusedException && $e->failureCode() === 'STALE_HEARTBEAT'
            && is_numeric($e->body['seq'] ?? null) && (int) $e->body['seq'] >= $seq) {
            return (int) $e->body['seq'];
        }

        return null;
    }

    private function adoptSeqInFile(int $cloudSeq, string $writer): void
    {
        $this->writeFileQuietly(function (array $s) use ($cloudSeq) {
            $s['seq'] = max((int) ($s['seq'] ?? 0), $cloudSeq);

            return $s;
        }, $writer);
    }

    /** K2: the Cloud refuses local_active from a detached Branch Server with 409 EDGE_DETACHED — remember it. */
    private function noteDetachedRefusal(RuntimeException $e, string $writer): void
    {
        if ($e instanceof EdgeAuthorityRefusedException && $e->failureCode() === 'EDGE_DETACHED') {
            $this->writeFileQuietly(fn (array $s) => array_merge($s, [
                'detached' => true,
                'detached_seen_at' => $s['detached_seen_at'] ?? now()->toIso8601String(),
                'detach_reason' => isset($e->body['detach_reason']) ? mb_substr((string) $e->body['detach_reason'], 0, 190) : ($s['detach_reason'] ?? null),
                'detached_at' => isset($e->body['detached_at']) && is_string($e->body['detached_at']) ? mb_substr($e->body['detached_at'], 0, 64) : ($s['detached_at'] ?? null),
            ]), $writer);
        }
    }

    /** K3 heartbeat ack → state file: seq, last ack (appliance clock), TTL, holder, detached (+ the binding while the DB answers). */
    private function recordAckInFile(array $ack, int $seq, string $writer, ?EdgeLocalMeta $meta): void
    {
        $this->writeFileQuietly(function (array $s) use ($ack, $seq, $meta) {
            if ($meta !== null) {
                $s['device_id'] = (string) $meta->device_uuid;
                $s['tenant'] = $meta->tenant_code !== null ? (string) $meta->tenant_code : ($s['tenant'] ?? null);
                $s['branch_id'] = (int) $meta->branch_id;
                $s['activation_epoch'] = $meta->activation_epoch !== null ? (int) $meta->activation_epoch : null;
                if (($s['edge_state'] ?? null) === null) {
                    $s['edge_state'] = (string) ($meta->authority_state ?: self::STANDBY);
                }
            }
            $s['seq'] = max((int) ($s['seq'] ?? 0), $seq);
            $s['last_ack_at'] = now()->toIso8601String();          // APPLIANCE clock, deliberately
            $s['lease_ttl_seconds'] = (int) ($ack['lease_ttl_seconds'] ?? config('edge.authority.ttl_seconds', 120));
            if (isset($ack['holder'])) {
                $s['holder_seen'] = (string) $ack['holder'];
            }
            // K1: a Cloud without the detach feature omits the key — that is "not detached".
            $detached = (bool) ($ack['detached'] ?? false);
            $s['detached_seen_at'] = $detached ? ((bool) ($s['detached'] ?? false) && ! empty($s['detached_seen_at']) ? $s['detached_seen_at'] : now()->toIso8601String()) : null;
            $s['detached'] = $detached;
            $s['detach_reason'] = $detached && isset($ack['detach_reason']) ? mb_substr((string) $ack['detach_reason'], 0, 190) : null;
            $s['detached_at'] = $detached && isset($ack['detached_at']) && is_string($ack['detached_at']) ? mb_substr($ack['detached_at'], 0, 64) : null;

            return $s;
        }, $writer);
    }

    private function recordAckInMeta(EdgeLocalMeta $meta, array $ack, int $seq): void
    {
        $meta->forceFill([
            'authority_heartbeat_seq' => $seq,
            'authority_last_ack_at' => now(),                       // APPLIANCE clock, deliberately
            'authority_lease_ttl_seconds' => (int) ($ack['lease_ttl_seconds'] ?? config('edge.authority.ttl_seconds', 120)),
            'heartbeat_consecutive_failures' => 0,
            'heartbeat_consecutive_acks' => (int) $meta->heartbeat_consecutive_acks + 1,
            'authority_cloud_holder_seen' => isset($ack['holder']) ? (string) $ack['holder'] : $meta->authority_cloud_holder_seen,
            // Q — WARM STANDBY FRESHNESS: what the Cloud advertised on this beat (the appliance's freshness targets).
            'standby_config_revision_seen' => isset($ack['cloud_config_revision']) ? (int) $ack['cloud_config_revision'] : $meta->standby_config_revision_seen,
            'standby_stock_watermark_seen' => isset($ack['stock_watermark']) ? (string) $ack['stock_watermark'] : $meta->standby_stock_watermark_seen,
            'standby_stock_as_of_seen' => isset($ack['stock_as_of']) ? Carbon::parse($ack['stock_as_of']) : $meta->standby_stock_as_of_seen,
            // F1 — the returnable-sale watermark the Cloud advertised (the return cache's freshness target).
            'standby_returnable_watermark_seen' => isset($ack['returnable_watermark']) ? (string) $ack['returnable_watermark'] : $meta->standby_returnable_watermark_seen,
            'standby_returnable_as_of_seen' => isset($ack['returnable_as_of']) ? Carbon::parse($ack['returnable_as_of']) : $meta->standby_returnable_as_of_seen,
            // F2 — the supplier-finance watermark the Cloud advertised (the supplier-finance projection's freshness target).
            'standby_supplier_finance_watermark_seen' => isset($ack['supplier_finance_watermark']) ? (string) $ack['supplier_finance_watermark'] : $meta->standby_supplier_finance_watermark_seen,
            'standby_supplier_finance_as_of_seen' => isset($ack['supplier_finance_as_of']) ? Carbon::parse($ack['supplier_finance_as_of']) : $meta->standby_supplier_finance_as_of_seen,
            // F3 — the purchase-return watermark the Cloud advertised (the purchase-return projection's freshness target).
            'standby_purchase_return_watermark_seen' => isset($ack['purchase_return_watermark']) ? (string) $ack['purchase_return_watermark'] : $meta->standby_purchase_return_watermark_seen,
            'standby_purchase_return_as_of_seen' => isset($ack['purchase_return_as_of']) ? Carbon::parse($ack['purchase_return_as_of']) : $meta->standby_purchase_return_as_of_seen,
            // EDGE PHASE 4 — the Cloud's capability advertisement (W-F `capabilities`). Stored on EVERY accepted beat as the
            // Cloud sent it; an old Cloud that omits the key advertises NOTHING (fail closed: every capability reads false),
            // so an appliance never emits an envelope kind the Cloud has not confirmed it can ingest (EdgeCloudCapabilities).
            'cloud_capabilities_seen' => EdgeCloudCapabilities::normalizeAck($ack['capabilities'] ?? null),
            'cloud_capabilities_seen_at' => now(),
        ])->save();

        // EDGE 0.9 — the auto-takeover CLOCK GUARD input: Cloud server_time vs this appliance's clock at an accepted ack.
        try {
            app(\App\Services\Edge\AutoTakeover\AutoTakeoverEvaluator::class)->recordCloudSkew(isset($ack['server_time']) ? (string) $ack['server_time'] : null);
        } catch (Throwable) {
            // recording a measurement must never fail an accepted heartbeat; an unknown skew keeps auto-takeover refused
        }
    }

    /**
     * K3 takeover, step 1: the file says local_active (and the switch record `completing`) BEFORE the DB commit. Throws when the
     * file cannot be written — a takeover the file does not know about would beat `standby` from the file if the DB died next.
     *
     * @return array{edge_state:mixed, takeover:mixed} what to restore if the commit fails
     */
    private function markFileTakingOver(EdgeLocalMeta $meta, ?string $by, ?array $switch): array
    {
        $previous = null;
        $withdrawn = false;
        try {
            $this->stateFile()->update(function (array $s) use ($meta, $by, $switch, &$previous, &$withdrawn) {
                if ($switch !== null && is_array($s['takeover'] ?? null) && in_array($s['takeover']['status'] ?? null, ['cancelled', 'failed'], true)) {
                    $withdrawn = true; // Return to Online withdrew the switch while this step ran: nothing is written

                    return $s;
                }
                if (! EdgeAuthorityStateFile::sameBinding($s, $meta)) {
                    $s['device_id'] = (string) $meta->device_uuid;
                    $s['tenant'] = $meta->tenant_code !== null ? (string) $meta->tenant_code : null;
                    $s['branch_id'] = (int) $meta->branch_id;
                    $s['activation_epoch'] = $meta->activation_epoch !== null ? (int) $meta->activation_epoch : null;
                    $s['seq'] = max((int) ($s['seq'] ?? 0), (int) $meta->authority_heartbeat_seq);
                }
                $previous = ['edge_state' => $s['edge_state'] ?? null, 'takeover' => $s['takeover'] ?? null];
                $takeover = is_array($s['takeover'] ?? null) && $switch !== null ? $s['takeover'] : [
                    'id' => (string) Str::uuid(), 'source' => $switch !== null ? 'switch' : ($by === \App\Services\Edge\AutoTakeover\AutoTakeoverEvaluator::BY ? 'auto' : 'engine'),
                    'requested_at' => now()->toIso8601String(), 'requested_by' => $by,
                ];
                $takeover['status'] = 'completing';
                $takeover['safe_moment'] = $switch['safe_moment'] ?? self::SAFE_LAPSED;
                $takeover['updated_at'] = now()->toIso8601String();
                $s['takeover'] = $takeover;
                $s['edge_state'] = self::LOCAL_ACTIVE;

                return $s;
            }, EdgeAuthorityStateFile::WRITER_TAKEOVER);
        } catch (Throwable $e) {
            throw new RuntimeException('Local Mode cannot start — the Branch Server cannot write its authority state file (' . mb_substr($e->getMessage(), 0, 160) . ').', 0, $e);
        }
        if ($withdrawn) {
            throw new RuntimeException('Local Mode cannot start — the Switch to Offline was withdrawn (Return to Online).');
        }

        return $previous ?? ['edge_state' => null, 'takeover' => null];
    }

    private function revertFileTakeover(array $previous): void
    {
        $this->writeFileQuietly(function (array $s) use ($previous) {
            $s['edge_state'] = $previous['edge_state'];
            $s['takeover'] = $previous['takeover'];

            return $s;
        }, EdgeAuthorityStateFile::WRITER_TAKEOVER);
    }

    private function markFileTakeoverCommitted(): void
    {
        $this->writeFileQuietly(function (array $s) {
            $s['edge_state'] = self::LOCAL_ACTIVE;
            if (is_array($s['takeover'] ?? null)) {
                $s['takeover']['status'] = 'done';
                $s['takeover']['completed_at'] = now()->toIso8601String();
                $s['takeover']['updated_at'] = now()->toIso8601String();
            }

            return $s;
        }, EdgeAuthorityStateFile::WRITER_TAKEOVER);
    }

    /** A mirror write that must never fail the authority action it records (logged instead). */
    /** @return bool true when the file was written */
    private function writeFileQuietly(callable $mutator, string $writer, ?EdgeLocalMeta $meta = null): bool
    {
        try {
            if ($meta !== null) {
                $this->ensureStateFile($meta, $writer);
            }
            $this->stateFile()->update($mutator, $writer);

            return true;
        } catch (Throwable $e) {
            Log::warning('[edge-authority] state file not updated', ['writer' => $writer, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return false;
        }
    }
}
