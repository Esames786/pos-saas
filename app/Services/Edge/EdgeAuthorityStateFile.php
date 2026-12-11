<?php

namespace App\Services\Edge;

use App\Support\EdgeApplianceLayout;
use RuntimeException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — K3: the appliance's authority state OUTSIDE MySQL.
 *
 * 10 Dec 2026 (a pilot shop): the local InnoDB `sales_orders` broke, mysqld died on every insert, and because the heartbeat read
 * its seq/state from `edge_local_meta` the Branch Server went SILENT, so the Cloud fenced the shop's Online POS. This file
 * lets the heartbeat (and the self-heal) know who holds authority without the database:
 *
 *   <data_root>/state/authority.json   (dev/tests: config edge.state.dir, else storage/app/edge-state)
 *
 * Rules (docs/plans/edge-branch-server-self-heal-2026-12-10.md §8 K3):
 *  - `edge_local_meta` stays authoritative while the DB is healthy; every writer of authority state ALSO writes this file.
 *  - A takeover writes edge_state=local_active HERE FIRST (durably), then commits the DB. A missing file means "never
 *    bound / never took over" and the heartbeat loop sends nothing.
 *  - Writes are atomic (temp file in the same dir, flush + fsync, rename over) under an exclusive lock file, so a power
 *    cut leaves either the old or the new state, never half a file.
 *  - Never holds a secret: ids, states, times and counters only.
 *  - read() never throws (an unreadable or invalid file reads as null); update() throws only when it cannot persist.
 */
class EdgeAuthorityStateFile
{
    public const VERSION = 1;

    public const FILE = 'authority.json';

    public const LOCK = 'authority.lock';

    private const LOCK_WAIT_MS = 5000;

    /** The keys K3 defines; update() keeps unknown keys (forward compatible) but always stamps these. */
    public const DEFAULTS = [
        'v' => self::VERSION,
        'device_id' => null,
        'tenant' => null,
        'branch_id' => null,
        'activation_epoch' => null,
        'edge_state' => null,          // standby | local_active | handing_back (null = never bound)
        'seq' => 0,                    // last heartbeat seq the Cloud acknowledged or that we adopted on STALE_HEARTBEAT
        'last_ack_at' => null,         // ISO-8601, APPLIANCE clock (same meaning as edge_local_meta.authority_last_ack_at)
        'lease_ttl_seconds' => null,
        'holder_seen' => null,         // cloud | edge, as the last ack said
        'detached' => false,           // the Cloud's Owner detached this Branch Server (no takeover until re-attached)
        'detached_seen_at' => null,
        'takeover' => null,            // {requested_at, requested_by, mode: cooperative|countdown, deadline_at} while a switch is pending
        'health' => null,              // {db: ok|down|corrupt|healing, can_take_over: bool, reason, since}
        'heal' => null,                // {phase, started_at, finished_at, result, detail}
        'updated_at' => null,
        'writer' => null,              // worker | loop | selfheal | takeover | handback | install
        // S2 additions (compatible: optional keys, readers default them).
        'seq_sent' => 0,               // highest seq handed to ANY sender (loop, worker fallback, switch beat): two senders never reuse one
        'detach_reason' => null,       // the Cloud's detach reason as the last ack said (K1)
        'detached_at' => null,         // the Cloud's own detach time (Cloud clock, as the K1 answer said)
        'stand_down' => null,          // K2: {at, reason, detach_reason, detached_at, from_state, by} — the last stand-down after a Cloud detach
        'loop' => null,                // the heartbeat loop's liveness: {pid, beat_at, interval_seconds, db, result, down_events}
    ];

    /** Who wrote the state (the `writer` stamp). */
    public const WRITER_LOOP = 'loop';

    public const WRITER_WORKER = 'worker';

    public const WRITER_TAKEOVER = 'takeover';

    public const WRITER_HANDBACK = 'handback';

    public const WRITER_SWITCH = 'switch';

    /** K5: the request file the heartbeat loop writes for the SYSTEM self-heal task (`<state dir>/heal.request`). */
    public const HEAL_REQUEST = 'heal.request';

    /** Heal phases after which no heal is running (K5). */
    public const HEAL_IDLE_PHASES = ['done', 'failed'];

    public function __construct(private readonly ?string $dir = null)
    {
    }

    public function directory(): string
    {
        if ($this->dir !== null && $this->dir !== '') {
            return rtrim($this->dir, "/\\");
        }
        $configured = (string) (config('edge.state.dir') ?? '');
        if ($configured !== '') {
            return rtrim($configured, "/\\");
        }
        $root = EdgeApplianceLayout::dataRoot();

        return $root !== null ? $root . DIRECTORY_SEPARATOR . 'state' : storage_path('app' . DIRECTORY_SEPARATOR . 'edge-state');
    }

    public function path(): string
    {
        return $this->directory() . DIRECTORY_SEPARATOR . self::FILE;
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    /** The current state merged over DEFAULTS, or null when the file is missing, unreadable or not a K3 document. */
    public function read(): ?array
    {
        try {
            $path = $this->path();
            if (! is_file($path)) {
                return null;
            }
            $raw = @file_get_contents($path);
            if ($raw === false || trim($raw) === '') {
                return null;
            }
            $data = json_decode($raw, true);
            if (! is_array($data) || (int) ($data['v'] ?? 0) < 1) {
                return null;
            }

            return array_merge(self::DEFAULTS, $data);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Read-modify-write under the exclusive lock. The mutator receives the current state (DEFAULTS when the file is
     * missing) and returns the new state; `v`, `updated_at` and `writer` are stamped here.
     *
     * @param  callable(array): array  $mutator
     */
    public function update(callable $mutator, string $writer): array
    {
        return $this->locked(function () use ($mutator, $writer) {
            $current = $this->read() ?? self::DEFAULTS;
            $next = $mutator($current);
            if (! is_array($next)) {
                throw new RuntimeException('EDGE_STATE_FILE: the mutator must return an array.');
            }
            $next = array_merge(self::DEFAULTS, $next);
            $next['v'] = self::VERSION;
            $next['updated_at'] = now()->toIso8601String();
            $next['writer'] = $writer;
            $this->writeAtomic($next);

            return $next;
        });
    }

    /** Merge the given keys into the state (convenience over update()). */
    public function merge(array $values, string $writer): array
    {
        return $this->update(fn (array $s) => array_merge($s, $values), $writer);
    }

    /**
     * The state ONLY when it belongs to the given binding (edge_local_meta row: same device and activation epoch, and the same
     * branch when the file names one); null when the file is missing, unbound or from another binding. A null $meta (the
     * database is unavailable) returns the file as it is — then it is the only truth there is.
     */
    public function readFor(?object $meta): ?array
    {
        $state = $this->read();
        if ($state === null || $meta === null) {
            return $state;
        }

        return self::sameBinding($state, $meta) ? $state : null;
    }

    /** Does the file describe the binding of this edge_local_meta row? */
    public static function sameBinding(array $state, object $meta): bool
    {
        $device = (string) ($state['device_id'] ?? '');
        if ($device === '' || $device !== (string) ($meta->device_uuid ?? '')) {
            return false;
        }
        if ((int) ($state['activation_epoch'] ?? -1) !== (int) ($meta->activation_epoch ?? -2)) {
            return false;
        }

        return ($state['branch_id'] ?? null) === null || (int) $state['branch_id'] === (int) ($meta->branch_id ?? 0);
    }

    /**
     * Hand out the next heartbeat sequence under the lock: max(seq, seq_sent, $floor) + 1, recorded in `seq_sent` before the
     * beat leaves, so the loop, a fallback worker beat and the switch's direct beat can never send the same number (the Cloud
     * treats an equal sequence as a lost-ack replay and would not apply the second one). $also may add keys in the same write.
     *
     * @param  null|callable(array): array  $also
     */
    public function allocateSeq(int $floor, string $writer, ?callable $also = null): int
    {
        $next = 0;
        $this->update(function (array $s) use ($floor, $also, &$next) {
            $next = max((int) ($s['seq'] ?? 0), (int) ($s['seq_sent'] ?? 0), $floor) + 1;
            $s['seq_sent'] = $next;

            return $also !== null ? $also($s) : $s;
        }, $writer);

        return $next;
    }

    /** Is the heartbeat loop alive — its last iteration stamp is at most 2 × its interval old (appliance clock)? */
    public function loopAlive(?array $state = null, ?int $intervalSeconds = null): bool
    {
        $state ??= $this->read();
        $loop = is_array($state['loop'] ?? null) ? $state['loop'] : null;
        if ($loop === null || empty($loop['beat_at'])) {
            return false;
        }
        $interval = $intervalSeconds ?? (int) ($loop['interval_seconds'] ?? 0);
        $interval = max(1, $interval > 0 ? $interval : (int) config('edge.authority.interval_seconds', 20));
        try {
            $age = now()->getTimestamp() - \Illuminate\Support\Carbon::parse((string) $loop['beat_at'])->getTimestamp();
        } catch (Throwable) {
            return false;
        }

        return $age >= -5 && $age <= 2 * $interval;
    }

    /** Is a self-heal running (K5: `heal.phase` set and not done/failed)? */
    public static function healActive(?array $state): bool
    {
        $phase = is_array($state['heal'] ?? null) ? ($state['heal']['phase'] ?? null) : null;

        return $phase !== null && $phase !== '' && ! in_array((string) $phase, self::HEAL_IDLE_PHASES, true);
    }

    public function healRequestPath(): string
    {
        return $this->directory() . DIRECTORY_SEPARATOR . self::HEAL_REQUEST;
    }

    /**
     * K5: ask the SYSTEM self-heal task to act — `<state dir>/heal.request` = {requested_at, reason, ...facts}. Written atomically
     * and only when no request is waiting already (the self-heal task removes it when it takes it). TRUE when written.
     */
    public function requestHeal(string $reason, array $facts = []): bool
    {
        return $this->locked(function () use ($reason, $facts) {
            $path = $this->healRequestPath();
            if (is_file($path)) {
                return false;
            }
            $body = json_encode(['requested_at' => now()->toIso8601String(), 'reason' => mb_substr($reason, 0, 190)] + $facts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $this->writeFileAtomic($path, $body . "\n");

            return true;
        });
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function locked(callable $fn): mixed
    {
        $dir = $this->ensureDirectory();
        $lock = @fopen($dir . DIRECTORY_SEPARATOR . self::LOCK, 'c');
        if ($lock === false) {
            throw new RuntimeException('EDGE_STATE_FILE: cannot open the lock file in ' . $dir);
        }
        try {
            $waited = 0;
            while (! flock($lock, LOCK_EX | LOCK_NB)) {
                if ($waited >= self::LOCK_WAIT_MS) {
                    throw new RuntimeException('EDGE_STATE_FILE: the state lock is busy (another Edge process holds it).');
                }
                usleep(50_000);
                $waited += 50;
            }

            return $fn();
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function writeAtomic(array $state): void
    {
        $dir = $this->ensureDirectory();
        $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tmp = $dir . DIRECTORY_SEPARATOR . self::FILE . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $h = @fopen($tmp, 'wb');
        if ($h === false) {
            throw new RuntimeException('EDGE_STATE_FILE: cannot create a temp file in ' . $dir);
        }
        try {
            if (fwrite($h, $json . "\n") === false) {
                throw new RuntimeException('EDGE_STATE_FILE: write failed');
            }
            fflush($h);
            if (function_exists('fsync')) {
                @fsync($h);
            }
        } finally {
            fclose($h);
        }
        // PHP's rename() replaces an existing target on Windows (MoveFileEx REPLACE_EXISTING) and on POSIX (atomic).
        if (! @rename($tmp, $this->path())) {
            @unlink($tmp);
            throw new RuntimeException('EDGE_STATE_FILE: cannot replace ' . $this->path());
        }
    }

    /** Same temp + flush + fsync + rename discipline as writeAtomic(), for a sibling file of the state dir (heal.request). */
    private function writeFileAtomic(string $path, string $content): void
    {
        $dir = $this->ensureDirectory();
        $tmp = $dir . DIRECTORY_SEPARATOR . basename($path) . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $h = @fopen($tmp, 'wb');
        if ($h === false) {
            throw new RuntimeException('EDGE_STATE_FILE: cannot create a temp file in ' . $dir);
        }
        try {
            if (fwrite($h, $content) === false) {
                throw new RuntimeException('EDGE_STATE_FILE: write failed');
            }
            fflush($h);
            if (function_exists('fsync')) {
                @fsync($h);
            }
        } finally {
            fclose($h);
        }
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('EDGE_STATE_FILE: cannot replace ' . $path);
        }
    }

    private function ensureDirectory(): string
    {
        $dir = $this->directory();
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new RuntimeException('EDGE_STATE_FILE: cannot create ' . $dir);
        }

        return $dir;
    }
}
