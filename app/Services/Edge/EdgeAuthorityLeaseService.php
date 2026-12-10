<?php

namespace App\Services\Edge;

use App\Models\Master\EdgeDevice;
use App\Models\Tenant\Branch;
use App\Models\Tenant\EdgeBranchAuthorityLease;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Exceptions\EdgeDetachedException;
use App\Exceptions\EdgeStaleHeartbeatException;
use RuntimeException;

/**
 * OFFLINE EDGE — P0 BRANCH AUTHORITY LEASE, Cloud side.
 *
 * The contract (operating-model lock §5–6):
 *  - While Online the CLOUD holds the branch's mutation lease. The branch's appliance renews it by heartbeat;
 *    every accepted heartbeat extends `expires_at` by the TTL (Cloud clock).
 *  - When the lease can no longer be renewed (heartbeats stop reaching the Cloud), the Cloud STOPS accepting the
 *    branch's transactional mutations at `expires_at` — `blocksCloud()` is what the shared fence asks.
 *  - The appliance may assume local authority only after the lease lapsed on ITS clock by TTL + skew margin and
 *    its readiness gates pass; it then reports `edge_state = local_active` and the holder becomes EDGE.
 *  - A resumed heartbeat never bounces authority: while the holder is EDGE, only an explicit, sync-clean HANDBACK
 *    returns the lease to the Cloud. A stale/replayed heartbeat (sequence not increasing) is refused.
 *  - An operator may RELEASE a dead appliance's lease (Cloud CLI, audited) — the only way past a fence when the
 *    appliance will never heartbeat again. Nothing here is "last write wins".
 *
 * EDGE 0.9.1 SELF-HEAL (10 Dec 2026 — a corrupt appliance database silenced the heartbeat and paused the Online POS 34 min):
 *  - K1 HEALTH: a beat may carry the appliance's own health (`health` block, validated apart from the beat by the controller,
 *    an invalid block dropped); it is stored on the lease (ok | sick | healing). A SICK appliance that keeps beating renews the
 *    lease like any standby beat: the Online POS keeps selling. Silence still fences (the split-sale rule).
 *  - K2 DETACH: the Owner may DETACH a branch from its Branch Server (Settings → Offline Edge). It runs the same release as
 *    the operator command and marks the lease; while marked, blocksCloud() answers false FIRST and no later heartbeat can
 *    undo it (unlike a plain release); a detached device's `local_active` is refused. Re-attach clears the mark; the fence is
 *    re-armed by the device's next beat.
 */
class EdgeAuthorityLeaseService
{
    public function ttlSeconds(): int
    {
        return max(15, (int) config('edge.authority.ttl_seconds', 120));
    }

    /** K2 — a beat older than this (or none) means the Branch Server is SILENT (Re-attach warns; the status line says so). */
    public const SILENT_AFTER_SECONDS = 120;

    /**
     * Accept (or refuse) one heartbeat from the branch's ACTIVE device and return the lease as the Cloud sees it.
     *
     * EDGE 0.9.1 — $health is the VALIDATED, normalized K1 block (normalizeHealth) or null (a 0.9.0 appliance, or a block that
     * failed validation): null leaves edge_health / _reason / _at exactly as they are. While the branch is DETACHED (K2) the beat
     * is stored as usual but can never fence, and `local_active` is refused (EdgeDetachedException → 409 EDGE_DETACHED).
     *
     * @param  array{edge_health:string, edge_health_reason:?string}|null  $health
     * @return array{holder:string, edge_state:string, lease_ttl_seconds:int, expires_in_seconds:int, seq:int, server_time:string, fenced:bool}
     */
    public function heartbeat(EdgeDevice $device, int $seq, string $edgeState, ?array $health = null): array
    {
        if (! in_array($edgeState, [EdgeBranchAuthorityLease::EDGE_STANDBY, EdgeBranchAuthorityLease::EDGE_LOCAL_ACTIVE, EdgeBranchAuthorityLease::EDGE_HANDING_BACK], true)) {
            throw new RuntimeException('EDGE_STATE_INVALID');
        }

        return DB::connection('tenant')->transaction(function () use ($device, $seq, $edgeState, $health) {
            $lease = $this->lockedLease((int) $device->branch_id, (string) $device->public_uuid);

            // A replayed or out-of-order beat can never extend or move authority.
            $current = (int) $lease->heartbeat_seq;
            if ($lease->last_heartbeat_at !== null && $seq < $current) {
                throw new EdgeStaleHeartbeatException($current);
            }
            if ($lease->last_heartbeat_at !== null && $seq === $current) {
                // P5C HOME LAB (19 Sep 2026) — LOST ACK: the appliance sent THIS beat, the Cloud applied it, the answer never
                // arrived (single-threaded lab Cloud under load; a WAN blip does the same), so the appliance re-sends the same
                // sequence forever and every refusal counted as a lost Cloud — a healthy Cloud reported as CONNECTION_LOST and
                // the supervisor invited to a needless takeover. Re-acknowledge the SAME beat idempotently: nothing extended
                // (timestamps untouched), nothing moved (holder/state untouched) — the appliance just learns the ack it missed
                // and advances. A LOWER sequence is still refused above.
                return $this->view($lease);
            }
            // K2 — the Cloud never hands authority to a DETACHED Branch Server. Refused before anything is written; the answer
            // says when and why (a 0.9.1 appliance shows "Online-only (detached)"; its outbox keeps syncing — ingestion never
            // asks the lease).
            if ($lease->isDetached() && $edgeState === EdgeBranchAuthorityLease::EDGE_LOCAL_ACTIVE) {
                Log::warning('[edge-authority] local_active refused: the branch is DETACHED', [
                    'branch_id' => (int) $lease->branch_id, 'device' => (string) $device->public_uuid, 'seq' => $seq,
                    'detached_at' => $lease->detached_at?->toIso8601String(),
                ]);
                throw new EdgeDetachedException([
                    'detached' => true, 'detached_at' => $lease->detached_at?->toIso8601String(),
                    'detach_reason' => $lease->detach_reason !== null ? (string) $lease->detach_reason : null, 'seq' => $current,
                ]);
            }
            // Another device cannot heartbeat this branch's lease (the active slot is the only device the Cloud pairs).
            if ($lease->device_public_uuid !== (string) $device->public_uuid) {
                $lease->device_public_uuid = (string) $device->public_uuid;
            }

            $now = now();
            // K1 — what the Branch Server says about its own database; a beat without a (valid) block changes nothing here.
            if ($health !== null) {
                $lease->edge_health = $health['edge_health'];
                $lease->edge_health_reason = $health['edge_health_reason'];
                $lease->edge_health_at = $now;
            }
            $ttl = $this->ttlSeconds();
            $lease->heartbeat_seq = $seq;
            $lease->last_heartbeat_at = $now;
            $lease->lease_ttl_seconds = $ttl;
            $lease->expires_at = $now->copy()->addSeconds($ttl);
            $lease->edge_state = $edgeState;
            $lease->released_at = null;
            $lease->release_reason = null;

            if ($edgeState === EdgeBranchAuthorityLease::EDGE_LOCAL_ACTIVE) {
                // The appliance asserts it took over after a safe lapse: the Cloud is fenced until handback.
                $lease->holder = EdgeBranchAuthorityLease::HOLDER_EDGE;
                $lease->fenced_at = $lease->fenced_at ?? $now;
            } elseif ($lease->holder === EdgeBranchAuthorityLease::HOLDER_EDGE) {
                // Network flap: heartbeats resume but the appliance has not handed back — authority does NOT bounce.
                // (holder stays edge; the appliance learns it from the response and must run the handback protocol.)
            } else {
                // Healthy renewal (or the Cloud re-gaining a lapsed lease the appliance never took over).
                $lease->holder = EdgeBranchAuthorityLease::HOLDER_CLOUD;
                $lease->fenced_at = null;
            }
            $lease->save();

            return $this->view($lease);
        });
    }

    /**
     * W-F VERSION REPORTING — the build facts an appliance may report on a heartbeat, with their bounds. Anything else in
     * the block is ignored (a newer appliance may add keys; this Cloud records what it understands).
     */
    public const BUILD_STRING_FIELDS = [
        'edge_app_version' => 64,
        'git_commit' => 64,
        'artifact_version' => 64,
        'bootstrap_schema' => 64,
        'config_schema' => 64,
        'edge_schema_version' => 190,
        'applied_edge_schema_version' => 190,
    ];

    /** List members of the build block: [max items, max length per item]. */
    public const BUILD_LIST_FIELDS = [
        'envelope_versions' => [20, 64],
        'capabilities' => [100, 100],
    ];

    /** K1 — the appliance's `health.db` values and how the Cloud stores each. */
    public const HEALTH_DB_MAP = [
        'ok' => EdgeBranchAuthorityLease::HEALTH_OK,
        'down' => EdgeBranchAuthorityLease::HEALTH_SICK,
        'corrupt' => EdgeBranchAuthorityLease::HEALTH_SICK,
        'healing' => EdgeBranchAuthorityLease::HEALTH_HEALING,
    ];

    public const HEALTH_REASON_MAX = 190;

    /**
     * K1 — the stored form of an ALREADY VALIDATED health block: {db, reason, …} → edge_health + edge_health_reason. Only
     * `db` and `reason` are stored; can_take_over / since / heal are the appliance's own business (validated, not kept).
     *
     * @return array{edge_health:string, edge_health_reason:?string}|null  null when `db` is not a known value
     */
    public static function normalizeHealth(array $health): ?array
    {
        $stored = self::HEALTH_DB_MAP[(string) ($health['db'] ?? '')] ?? null;
        if ($stored === null) {
            return null;
        }
        $reason = $health['reason'] ?? null;
        $reason = is_scalar($reason) && trim((string) $reason) !== '' ? mb_substr(trim((string) $reason), 0, self::HEALTH_REASON_MAX) : null;

        return ['edge_health' => $stored, 'edge_health_reason' => $reason];
    }

    /**
     * The canonical (allowlisted, ordered) form of an ALREADY VALIDATED build block — the thing that is hashed and stored.
     */
    public function normalizeBuild(array $build): array
    {
        $out = [];
        foreach (self::BUILD_STRING_FIELDS as $key => $max) {
            $v = $build[$key] ?? null;
            $out[$key] = is_scalar($v) && trim((string) $v) !== '' ? mb_substr(trim((string) $v), 0, $max) : null;
        }
        foreach (self::BUILD_LIST_FIELDS as $key => [$maxItems, $maxLen]) {
            $list = [];
            foreach (array_values(is_array($build[$key] ?? null) ? $build[$key] : []) as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') {
                    $list[] = mb_substr(trim((string) $item), 0, $maxLen);
                }
            }
            $out[$key] = array_slice($list, 0, $maxItems);
        }

        return $out;
    }

    /**
     * W-F — record the build an appliance reported on an ACCEPTED heartbeat, on the MASTER device row, only when it changed
     * (sha256 of the canonical block differs from `build_reported_hash`). Informational and idempotent:
     *  - it runs AFTER (and outside) the tenant lease transaction and never touches the lease, the fence or edge_state;
     *  - the write is conditional in SQL too (a concurrent identical beat updates nothing);
     *  - it can never fail a heartbeat — every failure is swallowed and logged.
     *
     * @return bool true when the device row was written
     */
    public function recordBuildReport(EdgeDevice $device, ?array $build): bool
    {
        if ($build === null) {
            return false; // an old appliance (or one whose facts were unavailable) — nothing to record
        }
        try {
            $build = $this->normalizeBuild($build);
            $hash = EdgeCanonicalJson::hash($build);
            $known = (string) ($device->getAttribute('build_reported_hash') ?? '');
            if ($known !== '' && hash_equals($known, $hash)) {
                return false;
            }
            $now = now();
            $manifest = $build + [
                // Aliases in the compatibility-report vocabulary so EdgeCompatibilityService::classify() reads either source.
                'bootstrap_schema_version' => $build['bootstrap_schema'],
                'config_schema_version' => $build['config_schema'],
                'reported_via' => 'heartbeat',
            ];
            $update = [
                'compatibility_manifest' => json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'compatibility_reported_at' => $now,
                'build_reported_hash' => $hash,
                'build_reported_at' => $now,
                'updated_at' => $now,
            ];
            if ($build['edge_app_version'] !== null) {
                $update['app_version'] = mb_substr($build['edge_app_version'], 0, 64);
            }
            if ($build['bootstrap_schema'] !== null) {
                $update['schema_version'] = mb_substr($build['bootstrap_schema'], 0, 64);
            }
            $written = DB::connection($device->getConnectionName() ?: 'master')->table('edge_devices')
                ->where('id', (int) $device->getKey())
                ->where(fn ($q) => $q->whereNull('build_reported_hash')->orWhere('build_reported_hash', '!=', $hash))
                ->update($update);
            $device->setAttribute('build_reported_hash', $hash);

            return $written > 0;
        } catch (\Throwable $e) {
            Log::warning('[edge-authority] build report not recorded (heartbeat unaffected)', [
                'device' => (string) $device->public_uuid, 'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return false;
        }
    }

    /**
     * The appliance hands authority back — only when it certifies its sync is clean (nothing pending, nothing
     * permanently failed) and it currently holds the lease. The Cloud then becomes the writer again.
     */
    public function handback(EdgeDevice $device, int $outboxPending, int $failedPermanent): array
    {
        if ($outboxPending !== 0 || $failedPermanent !== 0) {
            throw new RuntimeException('HANDBACK_NOT_CLEAN');
        }

        return DB::connection('tenant')->transaction(function () use ($device) {
            $lease = $this->lockedLease((int) $device->branch_id, (string) $device->public_uuid);
            if ($lease->holder !== EdgeBranchAuthorityLease::HOLDER_EDGE) {
                throw new RuntimeException('HANDBACK_NOT_HOLDER');
            }
            $now = now();
            $lease->holder = EdgeBranchAuthorityLease::HOLDER_CLOUD;
            $lease->edge_state = EdgeBranchAuthorityLease::EDGE_STANDBY;
            $lease->fenced_at = null;
            $lease->last_heartbeat_at = $now;
            $lease->expires_at = $now->copy()->addSeconds($this->ttlSeconds());
            $lease->save();

            return $this->view($lease);
        });
    }

    /** Refusal codes of an operator release (see releaseRefusal()). */
    public const RELEASE_ALREADY_RELEASED = 'ALREADY_RELEASED';
    public const RELEASE_NEVER_HEARTBEATED = 'NEVER_HEARTBEATED';
    public const RELEASE_LEASE_LIVE = 'LEASE_LIVE';
    public const RELEASE_EDGE_HOLDS_AUTHORITY = 'EDGE_HOLDS_AUTHORITY';

    /**
     * Why an operator release of this lease must be refused right now (null = it may be released). Pure: writes nothing.
     *   ALREADY_RELEASED      nothing to release.
     *   NEVER_HEARTBEATED     no lease was ever granted, so the Cloud is not fenced.
     *   LEASE_LIVE            the appliance heartbeated within the TTL, so it is ALIVE: in standby the Cloud already writes; in
     *                         local_active the appliance is the writer and a release would split the brain. Never overridable.
     *   EDGE_HOLDS_AUTHORITY  the appliance took over and then went silent: its offline sales exist only on it. Released only
     *                         when the operator confirms the Branch Server is stopped and will not sell again ($edgeStoppedConfirmed).
     */
    public function releaseRefusal(EdgeBranchAuthorityLease $lease, bool $edgeStoppedConfirmed = false): ?string
    {
        if ($lease->isReleased()) {
            return self::RELEASE_ALREADY_RELEASED;
        }
        if ($lease->last_heartbeat_at === null) {
            return self::RELEASE_NEVER_HEARTBEATED;
        }
        if (! $lease->isExpired()) {
            return self::RELEASE_LEASE_LIVE;
        }
        if ($lease->holder === EdgeBranchAuthorityLease::HOLDER_EDGE && ! $edgeStoppedConfirmed) {
            return self::RELEASE_EDGE_HOLDS_AUTHORITY;
        }

        return null;
    }

    /**
     * Operator release of a DEAD appliance's lease (Cloud CLI, audited). The Cloud becomes the writer again.
     * The preconditions (releaseRefusal) are checked UNDER the row lock, so a heartbeat that lands between the operator's look and
     * the release wins: a live lease is never released. A refusal throws RuntimeException(<code>) and writes nothing.
     * Every release and refusal is logged (the lease row's release_reason is cleared by the next heartbeat, the log line is not).
     */
    public function release(int $branchId, string $reason, ?string $by = null, bool $edgeStoppedConfirmed = false): ?array
    {
        return DB::connection('tenant')->transaction(function () use ($branchId, $reason, $by, $edgeStoppedConfirmed) {
            $lease = EdgeBranchAuthorityLease::on('tenant')->where('branch_id', $branchId)->lockForUpdate()->first();
            if (! $lease) {
                return null;
            }
            $facts = [
                'branch_id' => $branchId, 'device' => (string) $lease->device_public_uuid, 'holder' => (string) $lease->holder,
                'edge_state' => (string) $lease->edge_state, 'seq' => (int) $lease->heartbeat_seq,
                'last_heartbeat_at' => $lease->last_heartbeat_at?->toIso8601String(), 'reason' => mb_substr(trim($reason), 0, 200), 'by' => $by,
                'edge_stopped_confirmed' => $edgeStoppedConfirmed,
            ];
            $refusal = $this->releaseRefusal($lease, $edgeStoppedConfirmed);
            if ($refusal !== null) {
                Log::warning('[edge-authority] operator lease release REFUSED: ' . $refusal, $facts);
                throw new RuntimeException($refusal);
            }
            Log::warning('[edge-authority] operator lease RELEASED (the Cloud is the branch writer again)', $facts);
            $this->applyRelease($lease, trim($reason) . ($by ? " (by {$by})" : ''));

            return $this->view($lease);
        });
    }

    /** The release itself (operator command AND Owner Detach): the Cloud is the writer, no live lease until the next beat. */
    private function applyRelease(EdgeBranchAuthorityLease $lease, string $reasonText): void
    {
        $lease->holder = EdgeBranchAuthorityLease::HOLDER_CLOUD;
        $lease->edge_state = EdgeBranchAuthorityLease::EDGE_STANDBY;
        $lease->fenced_at = null;
        $lease->released_at = now();
        $lease->release_reason = mb_substr($reasonText, 0, 255);
        $lease->expires_at = null; // no live lease until the appliance heartbeats again
        $lease->save();
    }

    /** Refusal codes of an Owner Detach / Re-attach (K2). */
    public const DETACH_ALREADY_DETACHED = 'ALREADY_DETACHED';
    public const DETACH_NEEDS_TYPED_CONFIRMATION = 'DETACH_NEEDS_TYPED_CONFIRMATION';
    public const DETACH_NO_BRANCH_SERVER = 'NO_BRANCH_SERVER';
    public const REATTACH_NOT_DETACHED = 'NOT_DETACHED';

    /**
     * K2 — the Owner DETACHES a branch from its Branch Server: the Online POS never waits for it again until Re-attach.
     *
     * Under the row lock: refuse when already detached; when the Branch Server HOLDS authority (it is selling offline) refuse
     * unless the Owner typed the second confirmation ($typedConfirmation); then mark detached_at / _by / reason and run the same
     * release as the operator command. The release preconditions of the command are deliberately NOT applied: a live lease is
     * what an owner detaches when the PC is sick but still beating, and the mark itself is what keeps the branch safe afterwards —
     * the Cloud refuses `local_active` from a detached device, so authority can never move to it. The device's outbox is
     * untouched: sale / return / supplier-finance / purchase-return ingestion never consults the lease.
     * A branch whose paired device never beat gets a lease row created already detached ($deviceUuid names that device).
     *
     * @return array{lease:array, was_edge_holder:bool, last_heartbeat_at:?string}
     */
    public function detach(int $branchId, string $deviceUuid, int $userId, ?string $reason, bool $typedConfirmation): array
    {
        return DB::connection('tenant')->transaction(function () use ($branchId, $deviceUuid, $userId, $reason, $typedConfirmation) {
            $lease = EdgeBranchAuthorityLease::on('tenant')->where('branch_id', $branchId)->lockForUpdate()->first();
            if (! $lease) {
                if (trim($deviceUuid) === '') {
                    throw new RuntimeException(self::DETACH_NO_BRANCH_SERVER);
                }
                $lease = $this->lockedLease($branchId, $deviceUuid);
            }
            if ($lease->isDetached()) {
                throw new RuntimeException(self::DETACH_ALREADY_DETACHED);
            }
            $wasEdgeHolder = $lease->holder === EdgeBranchAuthorityLease::HOLDER_EDGE;
            if ($wasEdgeHolder && ! $typedConfirmation) {
                throw new RuntimeException(self::DETACH_NEEDS_TYPED_CONFIRMATION);
            }
            $reason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 190) : null;
            $facts = [
                'branch_id' => $branchId, 'device' => (string) $lease->device_public_uuid, 'holder' => (string) $lease->holder,
                'edge_state' => (string) $lease->edge_state, 'seq' => (int) $lease->heartbeat_seq,
                'last_heartbeat_at' => $lease->last_heartbeat_at?->toIso8601String(), 'reason' => $reason, 'by_user_id' => $userId,
                'typed_confirmation' => $typedConfirmation,
            ];
            Log::warning('[edge-authority] lease RELEASED by Owner DETACH (the Cloud is the branch writer; never fenced until Re-attach)', $facts);
            $lease->detached_at = now();
            $lease->detached_by_user_id = $userId;
            $lease->detach_reason = $reason;
            $this->applyRelease($lease, 'Detached by the owner' . ($reason ? ': ' . $reason : '') . " (by user #{$userId})");

            return ['lease' => $this->view($lease), 'was_edge_holder' => $wasEdgeHolder, 'last_heartbeat_at' => $facts['last_heartbeat_at']];
        });
    }

    /**
     * K2 — Re-attach: clear the three detach columns. Never refused for silence (the caller warns): a SILENT device's lease is
     * left released (no live lease), so the fence is re-armed by that device's NEXT beat, exactly as after a release — the Online
     * POS is not paused by the click itself. A device that is beating keeps its live lease and is protected again at once.
     *
     * @return array{lease:array, silent_seconds:?int, last_heartbeat_at:?string}  silent_seconds = age of the last beat (null = never)
     */
    public function reattach(int $branchId, int $userId): array
    {
        return DB::connection('tenant')->transaction(function () use ($branchId, $userId) {
            $lease = EdgeBranchAuthorityLease::on('tenant')->where('branch_id', $branchId)->lockForUpdate()->first();
            if (! $lease || ! $lease->isDetached()) {
                throw new RuntimeException(self::REATTACH_NOT_DETACHED);
            }
            $silent = $lease->last_heartbeat_at ? max(0, now()->getTimestamp() - $lease->last_heartbeat_at->getTimestamp()) : null;
            Log::warning('[edge-authority] Owner RE-ATTACH (the lease fences again from the Branch Server\'s next beat)', [
                'branch_id' => $branchId, 'device' => (string) $lease->device_public_uuid, 'by_user_id' => $userId,
                'detached_at' => $lease->detached_at?->toIso8601String(), 'last_heartbeat_at' => $lease->last_heartbeat_at?->toIso8601String(),
                'silent_seconds' => $silent,
            ]);
            $lease->detached_at = null;
            $lease->detached_by_user_id = null;
            $lease->detach_reason = null;
            if ($lease->last_heartbeat_at === null || $lease->isExpired()) {
                // No live lease: stay released until the device beats again (never fence on the click).
                $this->applyRelease($lease, "Re-attached by the owner (by user #{$userId}); protection resumes at the next heartbeat");
            } else {
                $lease->save();
            }

            return ['lease' => $this->view($lease), 'silent_seconds' => $silent, 'last_heartbeat_at' => $lease->last_heartbeat_at?->toIso8601String()];
        });
    }

    /**
     * THE fence question on the Cloud: must this branch's transactional mutations be refused because a paired
     * appliance holds — or may be about to hold — the branch's authority?
     *   holder = edge            → yes (the appliance is the writer until handback)
     *   lease lapsed (expired)   → yes (the Cloud can no longer prove it is the sole writer)
     *   released / no lease row  → no  (no appliance in the picture, or an operator released a dead one)
     *   detached (K2)            → no, FIRST — the Owner detached the Branch Server; no heartbeat undoes it
     */
    public function blocksCloud(Branch $branch): bool
    {
        $lease = EdgeBranchAuthorityLease::on('tenant')->where('branch_id', (int) $branch->id)->first();
        if (! $lease || $lease->isDetached()) {
            return false;
        }
        if ($lease->isReleased()) {
            return false;
        }
        if ($lease->holder === EdgeBranchAuthorityLease::HOLDER_EDGE) {
            return true;
        }
        if ($lease->last_heartbeat_at === null) {
            return false; // never heartbeated: no lease was ever granted, nothing to lose
        }
        if ($lease->isExpired()) {
            if ($lease->fenced_at === null) {
                $lease->forceFill(['fenced_at' => now()])->save(); // audit the first refusal
            }

            return true;
        }

        return false;
    }

    public function status(Branch $branch): ?array
    {
        $lease = EdgeBranchAuthorityLease::on('tenant')->where('branch_id', (int) $branch->id)->first();

        return $lease ? $this->view($lease) : null;
    }

    private function lockedLease(int $branchId, string $deviceUuid): EdgeBranchAuthorityLease
    {
        $lease = EdgeBranchAuthorityLease::on('tenant')->where('branch_id', $branchId)->lockForUpdate()->first();
        if (! $lease) {
            $lease = new EdgeBranchAuthorityLease([
                'branch_id' => $branchId, 'device_public_uuid' => $deviceUuid,
                'holder' => EdgeBranchAuthorityLease::HOLDER_CLOUD, 'edge_state' => EdgeBranchAuthorityLease::EDGE_STANDBY,
                'heartbeat_seq' => 0, 'lease_ttl_seconds' => $this->ttlSeconds(),
            ]);
            $lease->save();
            $lease = EdgeBranchAuthorityLease::on('tenant')->where('branch_id', $branchId)->lockForUpdate()->first();
        }

        return $lease;
    }

    private function view(EdgeBranchAuthorityLease $lease): array
    {
        $now = now();

        return [
            'branch_id' => (int) $lease->branch_id,
            'holder' => (string) $lease->holder,
            'edge_state' => (string) $lease->edge_state,
            'lease_ttl_seconds' => (int) $lease->lease_ttl_seconds,
            'expires_in_seconds' => $lease->expires_at ? max(0, $lease->expires_at->getTimestamp() - $now->getTimestamp()) : 0,
            'seq' => (int) $lease->heartbeat_seq,
            'server_time' => $now->toIso8601String(),
            'fenced' => ! $lease->isDetached()
                && ($lease->holder === EdgeBranchAuthorityLease::HOLDER_EDGE || ($lease->last_heartbeat_at !== null && $lease->isExpired() && ! $lease->isReleased())),
            'released' => $lease->isReleased(),
            // K1 — the Owner's Detach, told to the appliance on every answer (a 0.9.0 appliance ignores these keys).
            'detached' => $lease->isDetached(),
            'detached_at' => $lease->detached_at?->toIso8601String(),
            'detach_reason' => $lease->detach_reason !== null ? (string) $lease->detach_reason : null,
        ];
    }
}
