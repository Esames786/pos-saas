<?php

namespace App\Services\Edge\SelfHeal;

use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeWorkerDatabaseLoss;
use App\Support\EdgeRuntime;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use PDOException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — what the Branch Server's own pages show while its local database is down or being rebuilt (owner rule:
 * no screen ends in an error for a reason the system can fix).
 *
 * Built from the K3 state file ONLY (state/authority.json: the `heal` block, `edge_state`, a pending Switch to Offline), never
 * from the database. HTML = the local login layout with this plain notice in place of the form (no login without a database, no
 * new screen); JSON (the cashier page's calls, the status page's switch poll) = 503 {repairing: true, message, step, minutes}.
 *
 * Used by: the exception renderer (bootstrap/app.php) for a database outage on an /edge/local request, EnsureEdgeAuthenticated
 * and the local login while a heal is running (before any query).
 */
final class EdgeLocalRepairNotice
{
    public const STEP_COUNT = 8;

    /** phase => [step number, the words a person reads, typical minutes] in the order a heal runs them. */
    public const STEPS = [
        'detecting' => [1, 'checking the database', 3],
        'stopping' => [2, "saving this PC's own sales and PINs", 1],
        'moving_aside' => [3, 'putting the damaged database aside (it is kept)', 1],
        'initialising' => [4, 'creating a fresh database', 2],
        'schema' => [5, 'building the tables', 3],
        'pulling_cloud' => [6, 'downloading the menu and settings from the Cloud', 5],
        'loading_snapshot' => [6, 'loading the saved menu and settings', 2],
        'restoring_own_data' => [7, "putting back this PC's own sales and PINs", 2],
        'verifying' => [8, 'final check', 1],
    ];

    /** The database is down but no heal has started yet: the 2-minute self-check picks it up (or MySQL restarts by itself). */
    public const NOT_STARTED_MINUTES = 5;

    private readonly array $state;

    private readonly array $heal;

    public function __construct(?array $state, private readonly ?int $now = null)
    {
        $this->state = $state ?? [];
        $this->heal = is_array($this->state['heal'] ?? null) ? $this->state['heal'] : [];
    }

    public static function fromStateFile(?EdgeAuthorityStateFile $file = null): self
    {
        try {
            $state = ($file ?? new EdgeAuthorityStateFile())->read();
        } catch (Throwable) {
            $state = null;
        }

        return new self($state);
    }

    /** A heal is running now (any phase but done / failed). */
    public function healRunning(): bool
    {
        return EdgeAuthorityStateFile::healActive($this->state);
    }

    /** The last heal ended `failed` and no healthy check has been recorded since. */
    public function healUnresolved(): bool
    {
        if (($this->heal['phase'] ?? null) !== 'failed') {
            return false;
        }
        $failedAt = $this->time($this->heal['finished_at'] ?? null) ?? $this->time($this->heal['started_at'] ?? null);
        $goodAt = $this->time($this->heal['last_good_at'] ?? null);

        return $failedAt !== null && ($goodAt === null || $goodAt < $failedAt);
    }

    public function needsHelp(): bool
    {
        return $this->healUnresolved() && ($this->heal['retryable'] ?? null) === false;
    }

    /**
     * Is $e a reason for this notice (and not a genuine bug that must stay visible as one)? A lost / refused database connection
     * always; any other database error only while a heal runs or the last one has not been resolved (tables missing mid-rebuild).
     */
    public function covers(Throwable $e): bool
    {
        if (EdgeWorkerDatabaseLoss::isLoss($e)) {
            return true;
        }

        return self::isDatabaseError($e) && ($this->healRunning() || $this->healUnresolved());
    }

    public static function isDatabaseError(Throwable $e): bool
    {
        for ($cur = $e; $cur !== null; $cur = $cur->getPrevious()) {
            if ($cur instanceof QueryException || $cur instanceof PDOException) {
                return true;
            }
        }

        return false;
    }

    /** The exception renderer: a response for a Branch Server page hit by a database outage, else null (normal handling). */
    public static function respond(Throwable $e, Request $request): ?Response
    {
        try {
            if (! EdgeRuntime::isBranchServer() || ! $request->is('edge/local', 'edge/local/*')) {
                return null;
            }
            $notice = self::fromStateFile();

            return $notice->covers($e) ? $notice->toResponse($request) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{repairing:bool, needs_help:bool, title:string, phase:?string, step:?int, steps:int, step_text:?string, minutes:?int, selling:string, switch_pending:bool, lines:list<string>, message:string} */
    public function view(): array
    {
        $phase = $this->healRunning() ? (string) $this->heal['phase'] : null;
        $selling = ($this->state['edge_state'] ?? null) === 'local_active' ? 'branch_server' : 'cloud';
        $t = is_array($this->state['takeover'] ?? null) ? $this->state['takeover'] : null;
        $switchPending = ($t !== null && ($t['source'] ?? 'switch') === 'switch' && in_array($t['status'] ?? null, ['pending', 'completing'], true))
            || is_array($this->state[\App\Services\Edge\EdgeOfflineSwitchService::AFTER_REPAIR_KEY] ?? null); // 0.9.3: pressed during this repair
        $needsHelp = $phase === null && $this->needsHelp();

        $step = null;
        $stepText = null;
        $minutes = null;
        $lines = [];
        if ($needsHelp) {
            $title = 'Branch Server needs help';
            $lines[] = 'It could not repair itself. Nothing was deleted: the damaged database is kept.';
        } else {
            $title = 'Branch Server is repairing itself';
            if ($phase !== null && isset(self::STEPS[$phase])) {
                [$step, $stepText] = self::STEPS[$phase];
                $minutes = $this->remainingMinutes($phase);
                $lines[] = 'Step ' . $step . ' of ' . self::STEP_COUNT . ': ' . $stepText . '. About ' . self::minutesText($minutes) . '.';
            } elseif ($this->healUnresolved() && ($retryAt = $this->time($this->heal['next_retry_at'] ?? null)) !== null) {
                $minutes = max(1, (int) ceil(($retryAt - $this->nowTs()) / 60));
                $lines[] = 'It tries again by itself in about ' . self::minutesText($minutes) . '.';
            } else {
                [$step, $stepText] = self::STEPS['detecting'];
                $minutes = self::NOT_STARTED_MINUTES;
                $lines[] = 'Step 1 of ' . self::STEP_COUNT . ': ' . $stepText . '. About ' . self::minutesText($minutes) . '.';
            }
        }
        $lines[] = $selling === 'cloud' ? 'The Online POS keeps working: keep selling there.' : 'Sales already saved on this Branch Server are kept.';
        if ($switchPending) {
            $lines[] = 'Your Switch to Offline is kept: it finishes by itself after the repair.';
        }
        $lines[] = $needsHelp ? 'Call Bingoo support.' : 'Nothing to press: this page refreshes by itself.';

        return [
            'repairing' => true,
            'needs_help' => $needsHelp,
            'title' => $title,
            'phase' => $phase,
            'step' => $step,
            'steps' => self::STEP_COUNT,
            'step_text' => $stepText,
            'minutes' => $minutes,
            'selling' => $selling,
            'switch_pending' => $switchPending,
            'lines' => $lines,
            'message' => $title . '. ' . implode(' ', $lines),
        ];
    }

    /** 503 + Retry-After: JSON for the page's own calls, the local login layout with the notice for a person. Never throws. */
    public function toResponse(Request $request): Response
    {
        $view = $this->view();
        $headers = ['Retry-After' => '30', 'Cache-Control' => 'no-store, max-age=0'];
        if ($request->expectsJson() || $request->ajax() || $request->is('edge/local/pos/authority/switch-status')) {
            // the status page's switch poll reads `healing` / `switch` (null: it keeps polling and shows the healing line)
            return response()->json(['ok' => false, 'healing' => true, 'switch' => null, 'error' => 'repairing'] + $view, 503, $headers);
        }
        try {
            return response()->view('edge.auth.login', ['branchId' => null, 'repair' => $view], 503, $headers);
        } catch (Throwable) {
            return response($view['message'], 503, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
    }

    private function remainingMinutes(string $phase): int
    {
        $order = ['detecting', 'stopping', 'moving_aside', 'initialising', 'schema', 'pulling_cloud', 'restoring_own_data', 'verifying'];
        $at = array_search($phase === 'loading_snapshot' ? 'pulling_cloud' : $phase, $order, true);
        $sum = 0;
        foreach (array_slice($order, $at === false ? 0 : (int) $at) as $i => $p) {
            $sum += $i === 0 ? self::STEPS[$phase][2] : self::STEPS[$p][2];
        }

        return max(1, $sum);
    }

    private static function minutesText(int $m): string
    {
        return $m . ' minute' . ($m === 1 ? '' : 's');
    }

    private function nowTs(): int
    {
        return $this->now ?? time();
    }

    private function time(mixed $iso): ?int
    {
        if (! is_string($iso) || $iso === '') {
            return null;
        }
        $t = strtotime($iso);

        return $t === false ? null : $t;
    }
}
