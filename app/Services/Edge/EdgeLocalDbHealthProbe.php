<?php

namespace App\Services\Edge;

use App\Support\EdgeLocalDatabase;
use App\Support\EdgeRuntime;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL (W1 / K1) — how sick is the Edge-local database, in two seconds, without ever hanging the heartbeat.
 *
 * One check = (1) the classified connect probe with a 2 s bound (EdgeLocalDbReadiness::probe(QUICK)), then (2) a WRITE probe:
 * one row upserted into `edge_local_health_probe` on its OWN connection (2 s connect bound, bounded read wait, 2 s lock waits).
 * 10 Dec 2026 showed why a read is not enough: `SELECT 1` answered between restarts while every INSERT killed mysqld.
 *
 *   ok       connect + write succeeded (or the probe table is not there yet: a 0.9.0 schema still upgrading — read-only proof)
 *   down     connect failed (refused / timeout / auth / unknown database / schema absent) — or the server answers but cannot
 *            write for a NON-corruption reason (disk full, read-only, lock wait, privileges): nothing a rebuild would fix
 *   corrupt  the write failed with a storage-engine / crash-class error, or the server dropped the connection during the write
 *            (mysqld died on the insert — the 10 Dec signature). The caller asks the self-heal task to act (heal.request).
 *   healing  the self-heal task is running (state file `heal.phase` not done/failed/null) — no probe is made then
 *
 * assess() turns that into the K1 `health` block: {db, can_take_over, reason, since, heal}. can_take_over is db = ok AND not
 * detached AND bound AND at least one enrolled PIN — the cheap gates; the full readiness gates stay in EdgeAuthorityService.
 * Never throws; never secret (host/port/database and error numbers only, never the user or password).
 */
class EdgeLocalDbHealthProbe
{
    public const OK = 'ok';
    public const DOWN = 'down';
    public const CORRUPT = 'corrupt';
    public const HEALING = 'healing';

    public const TABLE = 'edge_local_health_probe';

    /** MySQL / MariaDB server errors of the storage engine or a broken table: a rebuild is the cure. */
    public const CORRUPTION_ERRNOS = [
        1030, // ER_GET_ERRNO: got error N from storage engine
        1034, // ER_NOT_KEYFILE: incorrect key file
        1035, // ER_OLD_KEYFILE
        1180, // ER_ERROR_DURING_COMMIT
        1181, // ER_ERROR_DURING_ROLLBACK
        1194, // ER_CRASHED_ON_USAGE
        1195, // ER_CRASHED_ON_REPAIR
        1712, // ER_INDEX_CORRUPT
        1812, // ER_TABLESPACE_MISSING
        1874, // ER_INNODB_READ_ONLY (InnoDB forced read-only, e.g. innodb_force_recovery)
        1877, // ER_TABLE_CORRUPT
        1932, // MariaDB: table doesn't exist in engine (.ibd lost)
    ];

    /** Client errors meaning the server went away DURING the write (mysqld crashed on the insert). */
    public const CONNECTION_DROPPED_ERRNOS = [2006, 2013, 2055];

    private const CORRUPTION_WORDS = ['innodb', 'assert', 'corrupt', 'crashed', 'storage engine', 'tablespace'];

    private const DROPPED_WORDS = ['gone away', 'lost connection', 'connection reset', 'broken pipe', 'forcibly closed'];

    /** @var null|callable(): array test seam replacing the write probe: returns {ok:bool, errno:?int, message:?string} */
    private static $fakeWrite = null;

    public function __construct(private readonly EdgeLocalDbReadiness $readiness)
    {
    }

    /** Test seam (null restores the real write probe). */
    public static function fakeWriteProbe(?callable $probe): void
    {
        self::$fakeWrite = $probe;
    }

    /**
     * The database classification alone. $state = the authority state file (for the heal phase and the previous `since`).
     *
     * @return array{db:string, reason:?string, since:string, detail:array}
     */
    public function check(?array $state = null): array
    {
        $previous = is_array($state['health'] ?? null) ? $state['health'] : null;
        if (EdgeAuthorityStateFile::healActive($state)) {
            $phase = (string) $state['heal']['phase'];

            return $this->result(self::HEALING, "the Branch Server is repairing its database (self-heal phase {$phase})", $previous, ['phase' => $phase]);
        }
        try {
            $probe = $this->readiness->probe(EdgeLocalDbReadiness::QUICK_CONNECT_TIMEOUT_SECONDS);
        } catch (Throwable $e) {
            $probe = ['ready' => false, 'status' => EdgeLocalDbReadiness::ERROR, 'detail' => 'probe error (' . class_basename($e) . ')', 'errno' => null, 'latency_ms' => 0];
        }
        if (! ($probe['ready'] ?? false)) {
            return $this->result(self::DOWN, 'local database not reachable: ' . (string) ($probe['status'] ?? 'error') . (! empty($probe['detail']) ? ' - ' . $probe['detail'] : ''), $previous,
                ['status' => $probe['status'] ?? null, 'errno' => $probe['errno'] ?? null, 'latency_ms' => $probe['latency_ms'] ?? null]);
        }
        $write = $this->writeProbe();
        if ($write['ok']) {
            return $this->result(self::OK, $write['note'] ?? null, $previous, ['status' => 'ready', 'latency_ms' => $probe['latency_ms'] ?? null, 'write' => 'ok']);
        }
        [$db, $why] = self::classifyWriteFailure($write['errno'] ?? null, (string) ($write['message'] ?? ''));

        return $this->result($db, $why, $previous, ['status' => 'write_failed', 'errno' => $write['errno'] ?? null]);
    }

    /**
     * The K1 `health` block for a beat (+ `facts` for the caller, stripped by toHeartbeatBlock()).
     *
     * @param  array|null  $state  the authority state file as read (detached, heal, previous health)
     * @param  bool  $useDatabase  false = never touch the Laravel connection (the loop's DB-down path)
     * @return array{db:string, can_take_over:bool, reason:?string, since:string, heal:?array, facts:array}
     */
    public function assess(?array $state = null, bool $useDatabase = true): array
    {
        $check = $this->check($state);
        $reason = $check['reason'];
        $can = $check['db'] === self::OK;
        if ($can && (bool) ($state['detached'] ?? false)) {
            $can = false;
            $reason = 'detached by the owner on the Cloud (Online-only until re-attached)';
        }
        if ($can && $useDatabase) {
            try {
                $meta = EdgeRuntime::isBranchServer() ? app(EdgeBranchContext::class)->current() : null;
                if (! $meta) {
                    $can = false;
                    $reason = 'this Branch Server is not bound to a branch';
                } elseif (DB::connection('tenant')->table('edge_local_user_credentials')->where('branch_id', (int) $meta->branch_id)
                    ->where('activation_epoch', (int) $meta->activation_epoch)->where('status', 'active')->count() === 0) {
                    $can = false;
                    $reason = 'no user PIN is enrolled on this Branch Server';
                }
            } catch (Throwable $e) {
                $can = false;
                $reason = 'local database answered the probe but not the binding read (' . class_basename($e) . ')';
            }
        } elseif ($can) {
            $can = false;
            $reason = $reason ?? 'binding not verified';
        }

        return [
            'db' => $check['db'],
            'can_take_over' => $can,
            'reason' => $reason !== null ? mb_substr($reason, 0, 190) : null,
            'since' => $check['since'],
            'heal' => self::healSummary($state),
            'facts' => $check['detail'],
        ];
    }

    /** The exact K1 block (no internal facts). */
    public static function toHeartbeatBlock(array $assessment): array
    {
        return [
            'db' => (string) $assessment['db'],
            'can_take_over' => (bool) $assessment['can_take_over'],
            'reason' => isset($assessment['reason']) && $assessment['reason'] !== null ? mb_substr((string) $assessment['reason'], 0, 190) : null,
            'since' => $assessment['since'] ?? null,
            'heal' => $assessment['heal'] ?? null,
        ];
    }

    /** K1 `heal` = {phase, last_result, last_heal_at} from the state file's heal block (K5), or null. */
    public static function healSummary(?array $state): ?array
    {
        $heal = is_array($state['heal'] ?? null) ? $state['heal'] : null;
        if ($heal === null) {
            return null;
        }

        return [
            'phase' => isset($heal['phase']) ? mb_substr((string) $heal['phase'], 0, 40) : null, // the Cloud validates ≤ 40
            'last_result' => isset($heal['result']) ? mb_substr((string) $heal['result'], 0, 64) : null,
            'last_heal_at' => $heal['finished_at'] ?? $heal['started_at'] ?? null,
        ];
    }

    /**
     * A failed write probe → [db, reason]. Crash / storage-engine class or a dropped connection = corrupt; anything else the
     * server reports (disk full, read-only, lock wait, privileges) = down: the database cannot take writes, a rebuild would
     * not help, a person (or the disk) must.
     *
     * @return array{0:string, 1:string}
     */
    public static function classifyWriteFailure(?int $errno, string $message): array
    {
        $msg = strtolower($message);
        $code = $errno !== null ? " (errno {$errno})" : '';
        if ($errno === 1030 && preg_match('/\berror 28\b/', $msg)) {
            return [self::DOWN, 'local database cannot write: the disk is full' . $code]; // OS errno 28 = ENOSPC, not corruption
        }
        if (($errno !== null && in_array($errno, self::CONNECTION_DROPPED_ERRNOS, true)) || self::containsAny($msg, self::DROPPED_WORDS)) {
            return [self::CORRUPT, 'the local database server dropped the connection during the write probe' . $code . ' - it is crashing on writes'];
        }
        if (($errno !== null && in_array($errno, self::CORRUPTION_ERRNOS, true)) || self::containsAny($msg, self::CORRUPTION_WORDS)) {
            return [self::CORRUPT, 'the local database refused the write probe with a storage-engine error' . $code];
        }
        $why = match ($errno) {
            1021, 1114 => 'the disk or the table is full',
            1036, 1290 => 'the database is read-only',
            1205, 1213 => 'the write probe waited too long for a lock',
            1142, 1044, 1045 => 'the Edge database user may not write',
            default => 'the write probe failed',
        };

        return [self::DOWN, 'local database cannot write: ' . $why . $code];
    }

    /**
     * Upsert the one probe row on a dedicated connection. Bounded: 2 s connect, a bounded network read (mysqlnd), 2 s lock
     * waits. Never throws.
     *
     * @return array{ok:bool, errno:?int, message:?string, note?:string}
     */
    private function writeProbe(): array
    {
        if (self::$fakeWrite !== null) {
            return (self::$fakeWrite)() + ['ok' => false, 'errno' => null, 'message' => null];
        }
        $cfg = (array) config('database.connections.' . EdgeLocalDatabase::CONNECTION, []);
        $host = (string) ($cfg['host'] ?? '');
        $port = (int) ($cfg['port'] ?? 3306);
        $database = (string) ($cfg['database'] ?? '');
        $timeout = EdgeLocalDbReadiness::QUICK_CONNECT_TIMEOUT_SECONDS;
        $previousReadTimeout = ini_get('mysqlnd.net_read_timeout');
        @ini_set('mysqlnd.net_read_timeout', (string) ($timeout * 3));
        $pdo = null;
        try {
            $pdo = new PDO("mysql:host={$host};port={$port};dbname={$database}", (string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''),
                [PDO::ATTR_TIMEOUT => $timeout, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            try {
                $pdo->exec('SET SESSION innodb_lock_wait_timeout = 2');
                $pdo->exec('SET SESSION lock_wait_timeout = 2');
            } catch (PDOException) {
                // an engine without these variables still gets the bounded read; the write below is the probe
            }
            $stmt = $pdo->prepare('INSERT INTO ' . self::TABLE . ' (singleton_guard, probed_at, probe_count, probe_pid, created_at, updated_at)'
                . ' VALUES (1, NOW(6), 1, ?, NOW(), NOW())'
                . ' ON DUPLICATE KEY UPDATE probed_at = NOW(6), probe_count = probe_count + 1, probe_pid = ?, updated_at = NOW()');
            $pid = (int) getmypid();
            $stmt->execute([$pid, $pid]);

            return ['ok' => true, 'errno' => null, 'message' => null];
        } catch (PDOException $e) {
            $errno = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : (is_numeric($e->getCode()) ? (int) $e->getCode() : null);
            if ($errno === 1146) {
                // The probe table is not there yet (a 0.9.0 schema during the upgrade): the connect + SELECT proved the server
                // answers; nothing here proves corruption. Reported as ok with the reason.
                return ['ok' => true, 'errno' => null, 'message' => null, 'note' => 'write probe table absent (schema upgrade pending) - read probe only'];
            }

            return ['ok' => false, 'errno' => $errno, 'message' => mb_substr($e->getMessage(), 0, 300)];
        } catch (Throwable $e) {
            return ['ok' => false, 'errno' => null, 'message' => 'probe error (' . class_basename($e) . ')'];
        } finally {
            $pdo = null;
            if ($previousReadTimeout !== false) {
                @ini_set('mysqlnd.net_read_timeout', (string) $previousReadTimeout);
            }
        }
    }

    private function result(string $db, ?string $reason, ?array $previous, array $detail): array
    {
        $since = ($previous !== null && ($previous['db'] ?? null) === $db && ! empty($previous['since'])) ? (string) $previous['since'] : now()->toIso8601String();

        return ['db' => $db, 'reason' => $reason !== null ? mb_substr($reason, 0, 190) : null, 'since' => $since, 'detail' => $detail];
    }

    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $n) {
            if (str_contains($haystack, $n)) {
                return true;
            }
        }

        return false;
    }
}
