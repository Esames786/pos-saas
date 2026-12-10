<?php

namespace App\Services\Edge;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — W1: ONE iteration of `edge:local:heartbeat-loop` (the BingooEdgeHeartbeat task).
 *
 * 10 Dec 2026: the heartbeat read its seq/state from MySQL and rode the authority worker's tick, so a dead local database (and,
 * on another day, one slow pull) silenced it and the Cloud fenced the shop's Online POS. This beat needs nothing but the state
 * file and the network:
 *
 *   1. stamp liveness (state file `loop`: pid, beat_at, interval) — the authority worker stops beating while this is fresh;
 *   2. probe the local DB (2 s connect + one-row write, EdgeLocalDbHealthProbe) → the K1 `health` block;
 *   3. DB ok   → EdgeAuthorityService::heartbeat(): seq = max(file, meta) + 1, edge_state from edge_local_meta (authoritative),
 *                `build` block, ack recorded in the file FIRST then in meta (watermarks, capabilities, counters, skew);
 *                a state file that is missing or from another binding is SEEDED from meta first (the first run after 0.9.0);
 *      DB not ok → EdgeAuthorityService::heartbeatFromFile(): seq / edge_state / binding from the file, no `build`;
 *                no usable file → nothing is sent (logged once): a box that never had a file never took over;
 *   4. corruption or a crash loop (2 stops of a reachable server within 10 minutes) → `heal.request` for the SYSTEM
 *      self-heal task (K5). The heal itself is not done here.
 *
 * It never pulls, never takes over, never hands back, and never throws.
 */
class EdgeHeartbeatLoop
{
    public const CRASH_LOOP_WINDOW_SECONDS = 600;

    public const CRASH_LOOP_STOPS = 2;

    /** No second heal.request within this many seconds of the last one this loop wrote. */
    public const HEAL_REQUEST_COOLDOWN_SECONDS = 600;

    private bool $loggedNothingToSend = false;

    public function __construct(
        private readonly EdgeAuthorityService $authority,
        private readonly EdgeBranchContext $context,
        private readonly EdgeLocalDbHealthProbe $probe,
    ) {
    }

    /**
     * @return array{db:string, can_take_over:bool, sent:bool, ok:bool, source:?string, seq:?int, edge_state:?string, reason:?string, heal_requested:?string}
     */
    public function beatOnce(int $intervalSeconds): array
    {
        $file = $this->authority->stateFile();
        $state = $file->read();
        $previousDb = is_array($state['health'] ?? null) ? ($state['health']['db'] ?? null) : null;
        $previousStatus = is_array($state['loop'] ?? null) ? ($state['loop']['db_status'] ?? null) : null;

        $assessment = $this->safeAssess($state);
        $db = $assessment['db'];
        $downEvents = $this->downEvents($state, $previousStatus, (string) ($assessment['facts']['status'] ?? ''));
        $this->stamp($intervalSeconds, $assessment, $downEvents);

        $healRequested = $this->maybeRequestHeal($state, $assessment, $downEvents);
        $health = EdgeLocalDbHealthProbe::toHeartbeatBlock($assessment);

        $r = null;
        $source = null;
        if ($db === EdgeLocalDbHealthProbe::OK) {
            try {
                $meta = $this->context->current();
                if ($meta !== null) {
                    $r = $this->authority->heartbeat($health, \App\Services\Edge\EdgeAuthorityStateFile::WRITER_LOOP);
                    $source = 'db';
                }
            } catch (Throwable $e) {
                // Nothing was sent (EdgeAuthorityService::heartbeat only throws before the beat leaves): the DB answered the
                // probe but not the binding read — beat from the file, and say so in the health block.
                $health = ['db' => EdgeLocalDbHealthProbe::DOWN, 'can_take_over' => false,
                    'reason' => mb_substr('local database answered the probe but not the binding read (' . class_basename($e) . ')', 0, 190),
                    'since' => now()->toIso8601String(), 'heal' => $health['heal']];
            }
        }
        if ($r === null) {
            $r = $this->authority->heartbeatFromFile($health, \App\Services\Edge\EdgeAuthorityStateFile::WRITER_LOOP);
            $source = 'file';
        }
        $sent = (bool) ($r['sent'] ?? true);
        if (! $sent) {
            if (! $this->loggedNothingToSend) {
                Log::warning('[edge-heartbeat-loop] no authority state file for this binding and the local database is ' . $db . ' — nothing sent (a Branch Server that never had a state file never took over)');
                $this->loggedNothingToSend = true;
            }
        } else {
            $this->loggedNothingToSend = false;
        }
        if ($previousDb !== null && $previousDb !== $db) {
            $line = '[edge-heartbeat-loop] local database ' . $previousDb . ' -> ' . $db . ($health['reason'] ? ': ' . $health['reason'] : '');
            $db === EdgeLocalDbHealthProbe::OK ? Log::info($line) : Log::warning($line);
        }

        return [
            'db' => $db,
            'can_take_over' => (bool) $health['can_take_over'],
            'sent' => $sent,
            'ok' => (bool) ($r['ok'] ?? false),
            'source' => $sent ? $source : null,
            'seq' => isset($r['seq']) ? (int) $r['seq'] : null,
            'edge_state' => $r['sent_state'] ?? $r['state'] ?? null,
            'holder' => $r['holder'] ?? null,
            'reason' => $r['ok'] ?? false ? null : (string) ($r['reason'] ?? ''),
            'heal_requested' => $healRequested,
            'health' => $health,
        ];
    }

    private function safeAssess(?array $state): array
    {
        try {
            return $this->probe->assess($state, true);
        } catch (Throwable $e) {
            return ['db' => EdgeLocalDbHealthProbe::DOWN, 'can_take_over' => false, 'reason' => 'health probe error (' . class_basename($e) . ')',
                'since' => now()->toIso8601String(), 'heal' => EdgeLocalDbHealthProbe::healSummary($state), 'facts' => ['status' => 'probe_error']];
        }
    }

    /**
     * Times (ISO) at which a REACHABLE server stopped answering the connect (a mysqld stop/crash), kept for the crash-loop window.
     *
     * @return list<string>
     */
    private function downEvents(?array $state, ?string $previousStatus, string $status): array
    {
        $events = array_values(array_filter((array) ($state['loop']['down_events'] ?? []), 'is_string'));
        $reachable = fn (?string $s) => in_array($s, ['ready', 'write_failed'], true);
        $connectFailed = $status !== '' && ! $reachable($status) && $status !== 'probe_error';
        if ($reachable($previousStatus) && $connectFailed) {
            $events[] = now()->toIso8601String();
        }
        $cut = now()->getTimestamp() - self::CRASH_LOOP_WINDOW_SECONDS;

        return array_values(array_filter($events, function (string $at) use ($cut) {
            try {
                return Carbon::parse($at)->getTimestamp() >= $cut;
            } catch (Throwable) {
                return false;
            }
        }));
    }

    /** K5: corruption, or a crash loop, writes heal.request (once; never while a heal runs; cooled down). */
    private function maybeRequestHeal(?array $state, array $assessment, array $downEvents): ?string
    {
        if ($assessment['db'] === EdgeLocalDbHealthProbe::HEALING || EdgeAuthorityStateFile::healActive($state)) {
            return null;
        }
        $reason = null;
        if ($assessment['db'] === EdgeLocalDbHealthProbe::CORRUPT) {
            $reason = 'write_probe_failed: ' . (string) ($assessment['reason'] ?? '');
        } elseif (count($downEvents) >= self::CRASH_LOOP_STOPS) {
            $reason = 'crash_loop: the local database stopped ' . count($downEvents) . ' times within ' . (self::CRASH_LOOP_WINDOW_SECONDS / 60) . ' minutes';
        }
        if ($reason === null) {
            return null;
        }
        $last = $state['loop']['heal_requested_at'] ?? null;
        try {
            if ($last && now()->getTimestamp() - Carbon::parse((string) $last)->getTimestamp() < self::HEAL_REQUEST_COOLDOWN_SECONDS) {
                return null;
            }
        } catch (Throwable) {
        }
        try {
            $file = $this->authority->stateFile();
            if (! $file->requestHeal($reason, ['db' => $assessment['db'], 'errno' => $assessment['facts']['errno'] ?? null, 'by' => 'heartbeat-loop'])) {
                return null; // a request is already waiting for the self-heal task
            }
            $file->update(function (array $s) {
                $s['loop'] = array_merge(is_array($s['loop'] ?? null) ? $s['loop'] : [], ['heal_requested_at' => now()->toIso8601String()]);

                return $s;
            }, EdgeAuthorityStateFile::WRITER_LOOP);
            Log::warning('[edge-heartbeat-loop] heal requested: ' . $reason);

            return $reason;
        } catch (Throwable $e) {
            Log::error('[edge-heartbeat-loop] could not write heal.request', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** Liveness + the last health, in one state-file write (before the beat: a slow Cloud answer never makes the loop look dead). */
    private function stamp(int $intervalSeconds, array $assessment, array $downEvents): void
    {
        try {
            $this->authority->stateFile()->update(function (array $s) use ($intervalSeconds, $assessment, $downEvents) {
                $loop = is_array($s['loop'] ?? null) ? $s['loop'] : [];
                $s['loop'] = array_merge($loop, [
                    'pid' => (int) getmypid(),
                    'beat_at' => now()->toIso8601String(),
                    'interval_seconds' => $intervalSeconds,
                    'db_status' => (string) ($assessment['facts']['status'] ?? ''),
                    'down_events' => $downEvents,
                ]);
                $s['health'] = EdgeLocalDbHealthProbe::toHeartbeatBlock($assessment) + ['checked_at' => now()->toIso8601String()];

                return $s;
            }, EdgeAuthorityStateFile::WRITER_LOOP);
        } catch (Throwable $e) {
            Log::warning('[edge-heartbeat-loop] state file not writable (liveness not stamped)', ['error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }
}
