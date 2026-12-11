<?php

namespace App\Services\Edge\SelfHeal;

use App\Services\Edge\EdgeAuthorityStateFile;
use Closure;
use InvalidArgumentException;

/**
 * EDGE 0.9.1 SELF-HEAL — the LOCAL SERVICE side of the file protocol with the SYSTEM helper
 * (scripts/edge/selfheal/Invoke-EdgeSelfHealHelper.ps1, task BingooEdgeSelfHealHelper).
 *
 * The self-heal itself runs as LOCAL SERVICE; the few steps that need SYSTEM (the MySQL service, its data folder, the writer tasks)
 * are REQUESTS to the helper, which only knows a fixed list of actions and takes every path from its own protected helper.json:
 *
 *   <state dir>/helper/request-<id>.json   {v:1, id, action, requested_at[, names]}   written here (temp file + rename)
 *   <state dir>/helper/response-<id>.json  {v:1, id, ok, result, error, finished_at}   written by the helper (atomic), read + deleted here
 *
 * The helper deletes a request as soon as it has read it (the "picked up" signal) and works on one request at a time. No pickup
 * within the pickup time = the helper is not running; no answer within the action's time = it hangs. Both raise
 * EdgeSelfHealHelperUnavailable (the heal waits and resumes later; it never skips the step). A response that is not a valid answer
 * to THIS request is reported as a failed action ("invalid helper response"), never trusted.
 */
class EdgeSelfHealHelperClient
{
    public const ACTIONS = [
        'mysql.status', 'mysql.start', 'mysql.stop', 'mysql.suspend_recovery', 'mysql.restore_recovery', 'mysql.ensure_durability',
        'datadir.move_aside', 'datadir.initialize', 'datadir.prune_broken',
        'tasks.stop_writers', 'tasks.start_writers',
    ];

    /** The only parameter any action takes: basenames of moved-aside folders (the helper re-validates them against its datadir). */
    public const PARAMS = ['datadir.prune_broken' => ['names']];

    public const STATUS_FILE = 'helper-status.json';

    private Closure $sleep;

    public function __construct(private readonly string $ipcDir, private readonly int $pickupSeconds = 20, ?Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $ms): void {
            usleep($ms * 1000);
        };
    }

    public static function fromConfig(): static
    {
        $dir = (string) (config('edge.self_heal.helper_ipc_dir') ?? '');
        if ($dir === '') {
            $dir = (new EdgeAuthorityStateFile())->directory() . DIRECTORY_SEPARATOR . 'helper';
        }

        return new static(rtrim($dir, "/\\"), max(3, (int) config('edge.self_heal.helper_pickup_seconds', 20)));
    }

    public function ipcDir(): string
    {
        return $this->ipcDir;
    }

    /**
     * @return array{ok: bool, result: array, error: ?string}
     *
     * @throws EdgeSelfHealHelperUnavailable no pickup / no answer in time
     */
    public function call(string $action, int $timeoutSeconds, array $params = []): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException('SELF_HEAL_HELPER_ACTION: [' . $action . '] is not a helper action.');
        }
        $extra = array_diff(array_keys($params), self::PARAMS[$action] ?? []);
        if ($extra !== []) {
            throw new InvalidArgumentException('SELF_HEAL_HELPER_PARAMS: ' . $action . ' takes no ' . implode(', ', $extra) . '.');
        }
        if (! is_dir($this->ipcDir)) {
            throw new EdgeSelfHealHelperUnavailable('self-heal helper not running (no request folder ' . $this->ipcDir . ' - attended setup needed)');
        }
        $id = gmdate('YmdHis') . '-' . bin2hex(random_bytes(6));
        $req = $this->ipcDir . DIRECTORY_SEPARATOR . 'request-' . $id . '.json';
        $resp = $this->ipcDir . DIRECTORY_SEPARATOR . 'response-' . $id . '.json';
        // never named request-*: the helper only reads complete requests (it removes a stray .tmp after 10 minutes)
        $tmp = $this->ipcDir . DIRECTORY_SEPARATOR . '.req-' . bin2hex(random_bytes(6)) . '.tmp';
        $body = json_encode(['v' => 1, 'id' => $id, 'action' => $action, 'requested_at' => gmdate('Y-m-d\TH:i:s\Z')] + $params, JSON_UNESCAPED_SLASHES);
        if (@file_put_contents($tmp, $body) === false || ! @rename($tmp, $req)) {
            @unlink($tmp);
            throw new EdgeSelfHealHelperUnavailable('self-heal helper not reachable (cannot write a request into ' . $this->ipcDir . ')');
        }

        // 1. picked up? (the helper deletes the request once it has read it)
        $deadline = microtime(true) + max(1, $this->pickupSeconds);
        while (is_file($req) && ! is_file($resp)) {
            if (microtime(true) >= $deadline) {
                @unlink($req);
                throw new EdgeSelfHealHelperUnavailable('self-heal helper not running (' . $action . ' not picked up within ' . $this->pickupSeconds . ' s)');
            }
            ($this->sleep)(250);
            clearstatcache(true, $req);
        }
        // 2. answered?
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        while (! is_file($resp)) {
            if (microtime(true) >= $deadline) {
                throw new EdgeSelfHealHelperUnavailable('self-heal helper did not answer ' . $action . ' within ' . $timeoutSeconds . ' s');
            }
            ($this->sleep)(250);
            clearstatcache(true, $resp);
        }
        $raw = (string) @file_get_contents($resp);
        @unlink($resp);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        $r = json_decode($raw, true);
        if (! is_array($r) || ($r['v'] ?? null) !== 1 || ($r['id'] ?? null) !== $id || ! is_bool($r['ok'] ?? null)
            || (isset($r['result']) && ! is_array($r['result']))) {
            return ['ok' => false, 'result' => [], 'error' => 'invalid helper response'];
        }

        return ['ok' => $r['ok'], 'result' => (array) ($r['result'] ?? []), 'error' => isset($r['error']) ? mb_substr((string) $r['error'], 0, 300) : null];
    }

    /** The helper's own heartbeat (non-secret): {v, pid, started_at, beat_at, acl_ok, refused}, or null when it never ran. */
    public function status(): ?array
    {
        $f = $this->ipcDir . DIRECTORY_SEPARATOR . self::STATUS_FILE;
        if (! is_file($f)) {
            return null;
        }
        $raw = (string) @file_get_contents($f);
        $s = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw, true);

        return is_array($s) ? $s : null;
    }
}
