<?php

namespace App\Console\Commands;

use App\Services\Edge\EdgeAuthorityService;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeHeartbeatLoop;
use App\Support\EdgeLocalDatabase;
use App\Support\EdgeRuntime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — W1: `edge:local:heartbeat-loop`, the Branch Server's heartbeat on its OWN fixed clock (task
 * BingooEdgeHeartbeat, registered by the installer). Every edge.authority.interval_seconds (default 20 s; the sleep is the interval
 * minus the time the beat took) it runs one EdgeHeartbeatLoop iteration: probe the local DB, beat from edge_local_meta when it is
 * healthy or from state/authority.json when it is not. It never pulls, never takes over, never needs the database to keep beating.
 *
 * Single instance WITHOUT the database: an exclusive lock on `<state dir>/heartbeat-loop.lock`, held for the life of the process
 * (the OS releases it when the process dies, however it dies). A second start exits 0 at once. Cooperative stop: `--stop` (writes
 * `<state dir>/heartbeat-loop.stop` and waits for the lock), Ctrl+C / Ctrl+Break on Windows, SIGTERM / SIGINT where pcntl exists;
 * the loop checks between beats and while it sleeps (½ s slices).
 *
 * Exit codes:
 *   0  stopped as asked (--once, --max-beats, --stop, a signal) · another loop already runs · lease mode not provisioned (nothing to
 *      send: an appliance without the Cloud authority URLs keeps the manual Local-Mode switch)
 *   1  not a Branch Server · the state dir or its lock file cannot be created (an install defect: restarting will not help until
 *      the folder's permissions are fixed)
 * One failed iteration never ends the loop (logged, rate-limited). Never prints a secret.
 */
class EdgeLocalHeartbeatLoopCommand extends Command
{
    public const LOCK_FILE = 'heartbeat-loop.lock';

    public const STOP_FILE = 'heartbeat-loop.stop';

    protected $signature = 'edge:local:heartbeat-loop
        {--once : Run exactly one beat and exit}
        {--max-beats= : Stop after this many beats}
        {--interval= : Seconds between beats (default edge.authority.interval_seconds)}
        {--stop : Ask the running loop to stop, then wait for it}
        {--stop-wait=30 : Seconds to wait for the running loop to stop (with --stop)}';

    protected $description = 'Branch Server: the authority heartbeat on its own clock — keeps beating (with a health block) when the local database is down';

    private bool $stopping = false;

    public function handle(EdgeHeartbeatLoop $loop, EdgeAuthorityService $authority): int
    {
        if (! EdgeRuntime::isBranchServer()) {
            $this->error('edge:local:heartbeat-loop only runs on a Branch Server (APP_ROLE=branch_server).');

            return self::FAILURE;
        }
        EdgeLocalDatabase::useAsTenantConnection();
        $dir = $authority->stateFile()->directory();
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            $this->error("cannot create the state folder {$dir} - fix its permissions (the heartbeat needs it).");
            Log::error('[edge-heartbeat-loop] state folder cannot be created', ['dir' => $dir]);

            return self::FAILURE;
        }
        $stopFile = $dir . DIRECTORY_SEPARATOR . self::STOP_FILE;
        if ($this->option('stop')) {
            return $this->requestStop($dir, $stopFile);
        }

        $lock = @fopen($dir . DIRECTORY_SEPARATOR . self::LOCK_FILE, 'c+');
        if ($lock === false) {
            $this->error("cannot open the heartbeat lock in {$dir} - fix the folder's permissions.");
            Log::error('[edge-heartbeat-loop] lock file cannot be opened', ['dir' => $dir]);

            return self::FAILURE;
        }
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $this->warn('another heartbeat loop is already running - exiting cleanly (one loop per Branch Server).');
            Log::info('[edge-heartbeat-loop] duplicate start refused', ['pid' => getmypid()]);

            return self::SUCCESS;
        }
        @ftruncate($lock, 0);
        @fwrite($lock, (string) getmypid());
        @fflush($lock);
        @unlink($stopFile);

        try {
            if (! $authority->leaseModeEnabled()) {
                $this->warn('lease mode is not provisioned on this Branch Server (no Cloud authority URL) - nothing to send; exiting.');
                Log::info('[edge-heartbeat-loop] lease mode not provisioned - exiting');

                return self::SUCCESS;
            }
            if (! $this->option('once')) {
                $this->trapStops(); // a single beat has nothing to interrupt
            }
            $interval = max(5, (int) ($this->option('interval') ?: config('edge.authority.interval_seconds', 20)));
            $maxBeats = $this->option('max-beats') !== null && $this->option('max-beats') !== '' ? max(1, (int) $this->option('max-beats')) : null;
            $this->info('heartbeat loop started (pid ' . getmypid() . ", interval {$interval}s, state {$dir}).");
            Log::info('[edge-heartbeat-loop] started', ['pid' => getmypid(), 'interval' => $interval]);

            $beats = 0;
            $last = null;
            $lastErrorLogAt = 0;
            while (! $this->stopping) {
                $started = microtime(true);
                try {
                    $r = $loop->beatOnce($interval);
                    $line = sprintf('beat %d: db=%s %s seq=%s state=%s%s%s', $beats + 1, $r['db'], $r['sent'] ? ($r['ok'] ? 'ack' : 'miss') : 'not-sent',
                        $r['seq'] ?? '-', $r['edge_state'] ?? '-', $r['source'] ? ' via ' . $r['source'] : '', $r['heal_requested'] ? ' HEAL REQUESTED' : '');
                    $signature = $r['db'] . '|' . ($r['sent'] ? ($r['ok'] ? 'ack' : 'miss') : 'none') . '|' . ($r['source'] ?? '');
                    if ($signature !== $last || $this->output->isVerbose() || $r['heal_requested']) {
                        $this->line($line . (! $r['ok'] && $r['reason'] ? ' (' . mb_substr((string) $r['reason'], 0, 160) . ')' : ''));
                        $last = $signature;
                    }
                } catch (Throwable $e) {
                    // EdgeHeartbeatLoop never throws by design; a defect here must still not end the heartbeat.
                    $this->error('beat ' . ($beats + 1) . ' error: ' . class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200));
                    if (time() - $lastErrorLogAt >= 300) {
                        Log::error('[edge-heartbeat-loop] iteration failed', ['error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);
                        $lastErrorLogAt = time();
                    }
                }
                $beats++;
                if ($this->option('once') || ($maxBeats !== null && $beats >= $maxBeats)) {
                    break;
                }
                $this->sleepUntil($started + $interval, $stopFile);
            }
            $this->info("heartbeat loop stopped after {$beats} beat(s).");
            Log::info('[edge-heartbeat-loop] stopped', ['beats' => $beats, 'pid' => getmypid()]);

            return self::SUCCESS;
        } finally {
            @unlink($stopFile);
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    /** Sleep until $until (microtime), in ½ s slices, waking for a stop request. At least ½ s between beats. */
    private function sleepUntil(float $until, string $stopFile): void
    {
        $until = max($until, microtime(true) + 0.5);
        while (! $this->stopping && microtime(true) < $until) {
            if (is_file($stopFile)) {
                $this->stopping = true;
                $this->info('stop requested - exiting.');
                break;
            }
            usleep((int) (min(0.5, max(0.01, $until - microtime(true))) * 1_000_000));
        }
    }

    private function trapStops(): void
    {
        $stop = function () {
            $this->stopping = true;
        };
        if (function_exists('sapi_windows_set_ctrl_handler') && PHP_OS_FAMILY === 'Windows') {
            @sapi_windows_set_ctrl_handler(function (int $event) use ($stop) {
                $stop();
            });
        }
        if (extension_loaded('pcntl') && defined('SIGTERM') && defined('SIGINT')) {
            $this->trap([SIGTERM, SIGINT], $stop);
        }
    }

    private function requestStop(string $dir, string $stopFile): int
    {
        $lockPath = $dir . DIRECTORY_SEPARATOR . self::LOCK_FILE;
        $probe = @fopen($lockPath, 'c+');
        if ($probe !== false && flock($probe, LOCK_EX | LOCK_NB)) {
            flock($probe, LOCK_UN);
            fclose($probe);
            $this->info('no running heartbeat loop - nothing to stop.');

            return self::SUCCESS;
        }
        if ($probe !== false) {
            fclose($probe);
        }
        @file_put_contents($stopFile, now()->toIso8601String());
        $deadline = microtime(true) + max(1, (int) $this->option('stop-wait'));
        while (microtime(true) < $deadline) {
            $h = @fopen($lockPath, 'c+');
            if ($h !== false && flock($h, LOCK_EX | LOCK_NB)) {
                flock($h, LOCK_UN);
                fclose($h);
                @unlink($stopFile);
                $this->info('heartbeat loop stopped.');

                return self::SUCCESS;
            }
            if ($h !== false) {
                fclose($h);
            }
            usleep(500_000);
        }
        $this->warn('the heartbeat loop did not confirm the stop in time (it checks between beats; the stop request stays in place).');

        return self::SUCCESS;
    }
}
