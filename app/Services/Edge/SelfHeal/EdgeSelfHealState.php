<?php

namespace App\Services\Edge\SelfHeal;

use App\Services\Edge\EdgeAuthorityStateFile;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — the self-heal's own state, kept OUTSIDE MySQL:
 *
 *   <state dir>/authority.json  `heal` block (K3/K5): phase, result, detail, times, the resume bookmarks of an interrupted heal,
 *                               the error-log cursor, the kept broken artefacts. The heartbeat loop (S2) reads phase/result from it.
 *   <state dir>/heal.request    written by the heartbeat loop on a crash loop / failed write probe: JSON {requested_at, reason}.
 *   <state dir>/selfheal.lock   one heal at a time (the 2-minute task, the installer's --force-check and an operator run).
 *
 * Non-secret by construction: no password, key or token is ever written here.
 */
class EdgeSelfHealState
{
    public const REQUEST_FILE = 'heal.request';
    public const LOCK_FILE = 'selfheal.lock';
    public const WRITER = 'selfheal';

    /** The keys of the heal block (forward compatible: unknown keys are kept). */
    public const DEFAULTS = [
        'phase' => null,            // detecting | stopping | moving_aside | initialising | schema | pulling_cloud | loading_snapshot | restoring_own_data | verifying | done | failed
        'started_at' => null,
        'finished_at' => null,
        'result' => null,           // healed | failed | unsafe (failed + broken data kept on purpose)
        'detail' => null,           // a plain sentence for the status page / Cloud (<= 190 chars)
        'last_result' => null,      // K1: the result of the last FINISHED heal
        'last_heal_at' => null,     // K1
        'heal_id' => null,
        'kind' => null,             // datadir | schema
        'reasons' => [],
        'attempts' => 0,
        'next_retry_at' => null,
        'retryable' => null,
        'writers_stopped' => false,
        'request' => null,          // the heal.request consumed by this heal
        'bookmarks' => [],          // resume points of the running heal (broken path, init done, own-data proof, ...)
        'own_data' => null,
        'last_check_at' => null,    // the last --if-needed run (the health report shows whether the task runs)
        'last_check' => null,
        'last_integrity_at' => null,
        'last_integrity' => null,
        'log_cursor' => null,
        'unreachable_since' => null,
        'last_good_at' => null,
        'rebuilt_at' => null,       // when the local database was last REPLACED (done): enrolment assertions issued before it are stale
        'action_needed' => null,    // the one thing a person must do after a heal (e.g. re-enrol PINs of an older activation)
        'journal_checkpoint' => null,
        'facts' => [],              // cached non-secret facts for the health report (service recovery, my.ini durability)
        'kept' => [],               // broken artefacts kept: [{kind, path|schema, created_at, heal_id, own_data_proven}]
    ];

    private $lock = null;

    public function __construct(private readonly EdgeAuthorityStateFile $file)
    {
    }

    public function stateFile(): EdgeAuthorityStateFile
    {
        return $this->file;
    }

    public function heal(): array
    {
        $s = $this->file->read();
        $h = is_array($s['heal'] ?? null) ? $s['heal'] : [];

        return array_merge(self::DEFAULTS, $h);
    }

    /** Merge $values into the heal block (atomic, under the K3 lock). */
    public function put(array $values): array
    {
        $next = $this->file->update(function (array $s) use ($values) {
            $h = array_merge(self::DEFAULTS, is_array($s['heal'] ?? null) ? $s['heal'] : []);
            $s['heal'] = array_merge($h, $values);

            return $s;
        }, self::WRITER);

        return array_merge(self::DEFAULTS, (array) $next['heal']);
    }

    public function bookmark(string $key, mixed $value): void
    {
        $h = $this->heal();
        $b = is_array($h['bookmarks']) ? $h['bookmarks'] : [];
        $b[$key] = $value;
        $this->put(['bookmarks' => $b]);
    }

    public function requestPath(): string
    {
        return $this->file->directory() . DIRECTORY_SEPARATOR . self::REQUEST_FILE;
    }

    /**
     * The pending heal request, or null. Only the file's existence and `reason` are relied on: the heartbeat loop writes
     * {requested_at, reason}, the backup {v, requested_at, requested_by, reason, updates[]} and appends to an existing one.
     * An unreadable request file still counts (reason "unreadable request file").
     */
    public function request(): ?array
    {
        $p = $this->requestPath();
        clearstatcache(true, $p);
        if (! is_file($p)) {
            return null;
        }
        $doc = json_decode((string) @file_get_contents($p), true);
        if (! is_array($doc)) {
            return ['requested_at' => null, 'reason' => 'unreadable request file', 'by' => null, 'mtime' => @filemtime($p) ?: null];
        }
        $reason = is_scalar($doc['reason'] ?? null) && trim((string) $doc['reason']) !== '' ? (string) $doc['reason'] : 'requested';

        return ['requested_at' => is_scalar($doc['requested_at'] ?? null) ? (string) $doc['requested_at'] : null,
            'reason' => mb_substr($reason, 0, 190), 'by' => is_scalar($doc['requested_by'] ?? null) ? mb_substr((string) $doc['requested_by'], 0, 40) : null,
            'mtime' => @filemtime($p) ?: null];
    }

    /** A completed rebuild serves every request: the file is renamed to heal.request.served (kept, the newest only). */
    public function serveRequest(string $healId): void
    {
        $p = $this->requestPath();
        if (! is_file($p)) {
            return;
        }
        $served = $p . '.served';
        @unlink($served);
        if (! @rename($p, $served)) {
            @unlink($p);
        }
    }

    /** Remove the request this heal consumed — never a NEWER one the heartbeat loop wrote meanwhile. */
    public function clearRequest(?array $consumed): void
    {
        $now = $this->request();
        if ($now === null) {
            return;
        }
        if ($consumed === null || ($now['requested_at'] === $consumed['requested_at'] && $now['mtime'] === $consumed['mtime'])) {
            @unlink($this->requestPath());
        }
    }

    /** One heal at a time. $waitSeconds 0 = do not wait. */
    public function acquire(int $waitSeconds = 0): bool
    {
        $dir = $this->file->directory();
        if (! is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        $h = @fopen($dir . DIRECTORY_SEPARATOR . self::LOCK_FILE, 'c');
        if ($h === false) {
            return false;
        }
        $deadline = microtime(true) + $waitSeconds;
        while (! flock($h, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($h);

                return false;
            }
            usleep(500_000);
        }
        $this->lock = $h;

        return true;
    }

    public function release(): void
    {
        if (is_resource($this->lock)) {
            try {
                flock($this->lock, LOCK_UN);
                fclose($this->lock);
            } catch (Throwable) {
            }
        }
        $this->lock = null;
    }
}
