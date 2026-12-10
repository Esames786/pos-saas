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
    ];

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

    private function ensureDirectory(): string
    {
        $dir = $this->directory();
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new RuntimeException('EDGE_STATE_FILE: cannot create ' . $dir);
        }

        return $dir;
    }
}
