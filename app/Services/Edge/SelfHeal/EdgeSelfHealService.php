<?php

namespace App\Services\Edge\SelfHeal;

use App\Services\Edge\EdgeLocalBootstrapImporter;
use App\Support\EdgeLocalDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL (W3, contract K5) — the Branch Server checks its own database and, when it is broken, rebuilds it with no
 * person and no PowerShell (10 Dec 2026: lost writes after a power cut left `sales_orders` pages "in the future"; every INSERT aborted
 * mysqld and nothing repaired it).
 *
 * DETECT (fast when healthy — the task runs every 2 minutes):
 *   - a heal.request from the heartbeat loop (crash loop / failed write probe);
 *   - the MySQL service is stopped and will not start, or runs but refuses connections for 5 minutes;
 *   - corruption / crash markers in mysqld's error log since the last scan (MY-011971 LSN in the future, MY-013183 assertion,
 *     "Database page corruption", "Tablespace ... is missing", ...);
 *   - CHECK TABLE on the busy tables (in a child process with a deadline; "connection lost during CHECK" = corrupt) — after every
 *     mysqld (re)start, once a day, and on --force-check;
 *   - the Edge schema vanished from a box that was bound before; --force.
 *
 * REPAIR, phase by phase (each recorded in authority.json `heal` BEFORE it runs, each safe to run again after a power cut):
 *   stopping            stop + disable the Edge writer tasks; count the old database's own data (unsynced events, PINs, local
 *                       customers) and capture it (K9). Proof = a verified capture, else S4's journal (unsynced events), checked
 *                       again after the restore. Neither (no capture that covers it AND no journal) -> `failed` (unsafe), NOTHING moved.
 *   moving_aside        datadir: stop MySQL, rename the data folder to mysql-data-broken-<ts> (kept; newest 2 kept).
 *                       schema (lighter, MySQL itself healthy): move every Edge table into <db>_broken_<ts>.
 *   initialising        datadir: mysqld --initialize-insecure with the SAME my.ini + a one-time --init-file (new random root
 *                       password -> selfheal.env, SYSTEM/Administrators only; the Edge user/password from appliance.env), start.
 *   schema              edge:local:db-init (child) on the database this heal just created.
 *   pulling_cloud       internet: edge:local:bootstrap-pull (+ recovery-key when missing);
 *   loading_snapshot    no internet: the last kept, verified Cloud snapshot (EdgeKeptSnapshotStore).
 *   restoring_own_data  K9 restore (capture, else backup + journal); must account for every own-data row counted before.
 *   verifying           edge:local:health (child) + CHECK TABLE on the new tables; then the writers start again.
 *   done | failed
 *
 * SAFETY: one heal at a time (lock file); never the shared developer MySQL (EdgeMySqlInstance::assertRepairable, service names
 * BingooEdge* only); never `db-init --fresh`; nothing is deleted except a half-built folder/database this heal created itself and
 * broken artefacts older than the newest 2 whose own data was proven restored.
 */
class EdgeSelfHealService
{
    public const MODE_IF_NEEDED = 'if_needed';
    public const MODE_CHECK_ONLY = 'check_only';
    public const MODE_FORCE = 'force';
    public const MODE_FORCE_CHECK = 'force_check';

    public const PHASES = ['detecting', 'stopping', 'moving_aside', 'initialising', 'schema', 'pulling_cloud', 'loading_snapshot', 'restoring_own_data', 'verifying', 'done', 'failed'];

    /** Execution order; `bootstrap` is recorded as pulling_cloud or loading_snapshot. */
    private const STEPS = ['stopping', 'moving_aside', 'initialising', 'schema', 'bootstrap', 'restoring_own_data', 'verifying'];

    private const KIND_DATADIR = 'datadir';
    private const KIND_SCHEMA = 'schema';

    private const OWN_DATA = [EdgeOwnDataRecoveryContract::COUNT_OUTBOX_UNSYNCED, EdgeOwnDataRecoveryContract::COUNT_CREDENTIALS, EdgeOwnDataRecoveryContract::COUNT_LOCAL_CUSTOMERS];
    private const OWN_DATA_TABLES = ['edge_sync_outbox', 'edge_local_user_credentials', 'customers', 'edge_local_meta'];

    /**
     * Own-data proof when the old database is readable but no verified capture covers it: S4's journal accounts for the unsynced
     * events counted, and the restore (backup + journal) must give back the whole census, counted again in the rebuilt database.
     */
    public const PROVEN_BY_JOURNAL = 'journal_census';

    /** Findings that are evidence of damage (not just "MySQL did not answer"): a retry never re-decides them away. */
    private const EVIDENCE = ['log_marker', 'log_table_marker', 'check_crash', 'check_corrupt', 'check_missing', 'schema_missing', 'forced'];

    private CarbonImmutable $now;

    /** True when the caller fixed the clock (tests): the completion time then stays the fixed time too. */
    private bool $clockFixed = false;

    private string $mode = self::MODE_IF_NEEDED;

    /** @var array<int,string> secrets to scrub from any captured process output */
    private array $redact = [];

    public function __construct(private readonly EdgeSelfHealContext $ctx)
    {
    }

    public function context(): EdgeSelfHealContext
    {
        return $this->ctx;
    }

    /**
     * @param  array{mode?: string, now?: CarbonImmutable, lock_wait_seconds?: int}  $opts
     * @return array{result: string, exit_code: int, phase: ?string, detail: ?string, kind?: ?string, findings?: array, heal_id?: ?string}
     */
    public function run(array $opts = []): array
    {
        $this->mode = (string) ($opts['mode'] ?? self::MODE_IF_NEEDED);
        $this->clockFixed = isset($opts['now']);
        $this->now = $opts['now'] ?? CarbonImmutable::now();
        if (! (bool) config('edge.self_heal.enabled', true)) {
            return $this->out('disabled', 0, null, 'the self-heal is switched off (EDGE_SELF_HEAL_ENABLED=false)');
        }
        $attended = in_array($this->mode, [self::MODE_FORCE, self::MODE_FORCE_CHECK], true);
        if (! $this->ctx->state->acquire((int) ($opts['lock_wait_seconds'] ?? ($attended ? 900 : 0)))) {
            return $this->out('busy', 3, $this->ctx->state->heal()['phase'], 'another self-heal is running');
        }
        try {
            return $this->runLocked();
        } catch (EdgeSelfHealHelperUnavailable $e) {
            // detection needed the SYSTEM helper (MySQL down: is the service running?) and it did not answer - never a guess
            Log::warning('[edge-selfheal] waiting for the self-heal helper', ['detail' => mb_substr($e->getMessage(), 0, 200)]);
            try {
                $this->touchCheck(['result' => 'waiting', 'detail' => mb_substr($e->getMessage(), 0, 160)]);
            } catch (Throwable) {
            }

            return $this->out('waiting', 3, $this->ctx->state->heal()['phase'], mb_substr($e->getMessage(), 0, 190));
        } catch (Throwable $e) {
            Log::error('[edge-selfheal] unexpected failure', ['error' => mb_substr($this->scrub($e->getMessage()), 0, 300)]);

            return $this->out('error', 1, null, mb_substr($this->scrub($e->getMessage()), 0, 190));
        } finally {
            $this->ctx->state->release();
        }
    }

    // ── run ─────────────────────────────────────────────────────────────────

    private function runLocked(): array
    {
        $h = $this->ctx->state->heal();
        $phase = $h['phase'];

        // 1. A heal that was interrupted (power cut, crash, reboot) continues from its recorded phase.
        if ($phase !== null && ! in_array($phase, ['done', 'failed'], true)) {
            if ($this->mode === self::MODE_CHECK_ONLY) {
                return $this->out('healing', 2, $phase, 'a repair is in progress (phase ' . $phase . ') and resumes on the next run');
            }
            Log::warning('[edge-selfheal] resuming an interrupted heal', ['phase' => $phase, 'heal_id' => $h['heal_id']]);

            return $this->repair($this->resumeStep($phase, $h));
        }

        // 2. A failed heal: unsafe waits for a person (--force); a retryable one resumes after its back-off.
        if ($phase === 'failed') {
            if ($h['result'] === 'unsafe' && $h['retryable'] !== true && $this->mode !== self::MODE_FORCE) {
                $this->touchCheck(['result' => 'unsafe']);

                return $this->out('unsafe', 1, 'failed', (string) $h['detail']) + ['moved' => $this->movedAnything(), 'retryable' => false];
            }
            if (in_array($h['result'], ['failed', 'unsafe'], true) && $h['retryable'] === true) {
                $due = $h['next_retry_at'] === null || $this->now->greaterThanOrEqualTo(CarbonImmutable::parse((string) $h['next_retry_at']))
                    || in_array($this->mode, [self::MODE_FORCE, self::MODE_FORCE_CHECK], true);   // a heal.request never skips the back-off
                if (! $due) {
                    $this->touchCheck(['result' => 'waiting']);

                    return $this->out('waiting', 3, 'failed', 'retrying at ' . $h['next_retry_at'] . ': ' . $h['detail']);
                }
                if ($this->mode === self::MODE_CHECK_ONLY) {
                    return $this->out('needed', 2, 'failed', (string) $h['detail']);
                }
                if (! $this->movedAnything() && array_intersect((array) $h['reasons'], self::EVIDENCE) === []) {
                    // Nothing was touched yet and the reason was only "MySQL did not answer": look again first - a database that
                    // came back on its own needs no rebuild. Only a CONCLUSIVE answer counts (server up + a full CHECK TABLE OK);
                    // corruption evidence (log markers, a failed CHECK) is never "forgotten" by a later quiet scan.
                    $det = $this->detect($h);
                    $conclusive = ($det['probe']['reachable'] ?? false) && (($det['integrity']['verdict'] ?? null) === EdgeSelfHealIntegrityProbe::OK);
                    if (! $det['needed'] && $conclusive) {
                        $this->ctx->state->put(['phase' => 'done', 'result' => 'not_needed', 'last_result' => 'not_needed', 'finished_at' => $this->now()->toIso8601String(),
                            'detail' => 'the earlier problem is gone: ' . mb_substr((string) $det['detail'], 0, 150), 'retryable' => null, 'next_retry_at' => null, 'attempts' => 0]);
                        $this->afterHealthyCheck($this->ctx->state->heal(), $det);

                        return $this->out('healthy', 0, 'done', $det['detail'], null, $det['findings']);
                    }
                }
                Log::warning('[edge-selfheal] retrying a heal', ['heal_id' => $h['heal_id'], 'from' => $h['bookmarks']['failed_phase'] ?? null, 'attempt' => (int) $h['attempts'] + 1]);
                $this->ctx->state->put(['result' => null, 'retryable' => null, 'next_retry_at' => null, 'finished_at' => null]);

                return $this->repair($this->resumeStep((string) ($h['bookmarks']['failed_phase'] ?? 'stopping'), $h));
            }
            if ($h['result'] === 'failed' && $this->mode !== self::MODE_FORCE) {
                $this->touchCheck(['result' => 'failed']);

                return $this->out('failed', 1, 'failed', (string) $h['detail']) + ['moved' => $this->movedAnything(), 'retryable' => false];
            }
            // --force after a non-retryable / unsafe failure: a NEW heal from scratch (the safety rules run again)
        }

        // 3. Detect.
        $det = $this->detect($h);
        if (! $det['needed']) {
            $this->afterHealthyCheck($h, $det);
            if (! ($det['probe']['reachable'] ?? false)) {
                // not broken (yet) but not healthy either: a login problem / no service (a person), or a mysqld still recovering
                // after a power cut (looked at again on the next run, repaired after the grace)
                $recovering = ($det['unreachable_since'] ?? null) !== null;

                return $this->out($recovering ? 'recovering' : 'skipped', $recovering ? 3 : 0, $h['phase'], $det['detail'], null, $det['findings']);
            }

            return $this->out('healthy', 0, $h['phase'], $det['detail'] ?? 'the local database is healthy', null, $det['findings']);
        }
        if ($this->mode === self::MODE_CHECK_ONLY) {
            $this->touchCheck(['result' => 'needed', 'findings' => $det['findings']], $det);

            return $this->out('needed', 2, null, $det['detail'], $det['kind'], $det['findings']);
        }
        if ($this->ctx->mysql->mode() === 'none' && $det['kind'] !== self::KIND_SCHEMA) {
            // the data folder cannot be rebuilt without control of the MySQL service (an external MySQL, a developer tree);
            // the lighter schema repair needs SQL only and still runs
            $this->touchCheck(['result' => 'needed', 'findings' => $det['findings']], $det);

            return $this->out('needed', 2, null, 'repair needed but this machine has no MySQL control: ' . $det['detail'], $det['kind'], $det['findings']);
        }

        // 4. Start a new heal.
        $healId = $this->now->format('YmdHis') . '-' . bin2hex(random_bytes(3));
        $this->ctx->state->put([
            'phase' => 'detecting', 'started_at' => $this->now->toIso8601String(), 'finished_at' => null, 'result' => null,
            'detail' => mb_substr($det['detail'], 0, 190), 'heal_id' => $healId, 'kind' => $det['kind'], 'reasons' => array_column($det['findings'], 'what'),
            'attempts' => 0, 'next_retry_at' => null, 'retryable' => null, 'request' => $det['request'], 'bookmarks' => [],
            'own_data' => null, 'log_cursor' => $det['log_cursor'] ?? $h['log_cursor'], 'unreachable_since' => $det['unreachable_since'] ?? null, 'action_needed' => null,
        ]);
        Log::warning('[edge-selfheal] starting a repair', ['heal_id' => $healId, 'kind' => $det['kind'], 'findings' => array_column($det['findings'], 'what')]);

        return $this->repair('stopping');
    }

    private function resumeStep(string $phase, array $h): string
    {
        return match ($phase) {
            'detecting' => 'stopping',
            'pulling_cloud', 'loading_snapshot' => 'bootstrap',
            default => in_array($phase, self::STEPS, true) ? $phase : 'stopping',
        };
    }

    // ── detect ──────────────────────────────────────────────────────────────

    /** @return array{needed: bool, kind: ?string, detail: string, findings: list<array{what: string, kind: string, detail: string}>, request: ?array, log_cursor: ?array, probe: array} */
    private function detect(array $h): array
    {
        $findings = [];
        $add = function (string $what, string $kind, string $detail) use (&$findings) {
            $findings[] = ['what' => $what, 'kind' => $kind, 'detail' => mb_substr($detail, 0, 300)];
        };
        $request = $this->ctx->state->request();
        if ($request !== null) {
            $add('request', 'request', 'heal requested: ' . $request['reason']);
        }

        // MySQL up? (a stopped service is started once before anything is called broken)
        $probe = $this->ctx->db->probe(3);
        $unreachableSince = null;
        if (! $probe['reachable']) {
            if ($probe['error_kind'] === 'access_denied') {
                return ['needed' => false, 'kind' => null, 'detail' => 'the Edge database refused the login (configuration, not corruption) - not repaired', 'findings' => [], 'request' => $request, 'log_cursor' => null, 'probe' => $probe];
            }
            $state = $this->ctx->mysql->state();
            if ($state === EdgeMySqlControl::MISSING) {
                return ['needed' => false, 'kind' => null, 'detail' => 'the MySQL service ' . ($this->ctx->instance?->serviceName ?? '') . ' is not installed (attended setup needed)', 'findings' => [], 'request' => $request, 'log_cursor' => null, 'probe' => $probe];
            }
            // 0.9.3: "cannot tell" is never "down". When the MySQL control does not answer (the helper is not there, sc.exe is
            // refused, or another program holds the port) it cannot stop MySQL or move its folder either: a rebuild would stop
            // half-way and leave the box with no database (Sandbox R2, 11 Dec). Nothing is moved; the next run looks again and
            // the heartbeat keeps reporting sick, so the Cloud keeps selling.
            if ($state === EdgeMySqlControl::UNKNOWN) {
                return ['needed' => false, 'kind' => null, 'detail' => 'the Edge database does not answer and the MySQL control cannot tell whether MySQL runs (' . ($probe['error_kind'] ?? 'unknown') . ') - nothing moved or rebuilt; looked at again on the next run', 'findings' => [], 'request' => $request, 'log_cursor' => null, 'probe' => $probe];
            }
            if ($this->ctx->mysql->mode() !== 'none' && $state === EdgeMySqlControl::STOPPED) {
                $this->ctx->mysql->start(90);
                $probe = $this->ctx->db->probe(3);
                if (! $probe['reachable']) {
                    $add('mysql_wont_start', 'crash', 'the MySQL service does not start');
                }
            } elseif (in_array($state, [EdgeMySqlControl::RUNNING, EdgeMySqlControl::PENDING], true)) {
                // running but refusing connections: a long crash recovery is given 5 minutes before it is called broken
                $grace = (int) config('edge.self_heal.unreachable_grace_seconds', 300);
                $since = $h['unreachable_since'] !== null ? CarbonImmutable::parse((string) $h['unreachable_since']) : $this->now;
                $expired = $this->age($since) >= $grace;
                if (! $expired && in_array($this->mode, [self::MODE_FORCE, self::MODE_FORCE_CHECK], true)) {
                    // attended (the installer / an operator): wait the grace out here instead of over several 2-minute runs
                    $deadline = microtime(true) + ($grace - $this->age($since));
                    while (! $probe['reachable'] && $probe['error_kind'] !== 'access_denied' && microtime(true) < $deadline) {
                        usleep(5_000_000);
                        $probe = $this->ctx->db->probe(3);
                    }
                    $expired = ! $probe['reachable'] && $probe['error_kind'] !== 'access_denied';
                }
                if (! $probe['reachable']) {
                    $unreachableSince = $since->toIso8601String();
                    if ($expired) {
                        $add('mysql_not_accepting', 'crash', 'MySQL runs but has refused connections since ' . $unreachableSince);
                    }
                }
            } else {
                $add('mysql_down', 'crash', 'MySQL is not running (' . $state . ')');
            }
        }

        // The error log since the last scan.
        $scan = $this->ctx->logs->scan($this->ctx->instance?->errorLogPath(), is_array($h['log_cursor']) ? $h['log_cursor'] : null, $this->now->getTimestamp());
        $db = $this->ctx->db->database();
        foreach ($scan['findings'] as $f) {
            if ($f['kind'] === 'crash') {
                $add('log_marker', 'crash', $f['line']);   // InnoDB-wide: the server itself is damaged
            } elseif ($db !== '' && str_contains($f['line'], $db) && ! str_contains($f['line'], $db . '_broken_')) {
                $add('log_table_marker', 'table', $f['line']);   // a damaged Edge table (another schema / a kept broken one: not ours)
            }
        }

        // Schema and integrity (only when the server answers).
        $integrity = null;
        if ($probe['reachable']) {
            $wasBound = $h['last_good_at'] !== null || ($this->ctx->state->stateFile()->read()['device_id'] ?? null) !== null;
            if (! $probe['schema_present'] && $wasBound) {
                $add('schema_missing', 'table', 'the Edge schema is missing tables on a box that was set up before');
            }
            if ($probe['schema_present'] && $this->integrityDue($h, $probe, $findings !== [])) {
                $integrity = $this->ctx->probe->check((int) config('edge.self_heal.integrity_timeout_seconds', 180));
                match ($integrity['verdict']) {
                    EdgeSelfHealIntegrityProbe::CRASH => $add('check_crash', 'crash', 'MySQL died during CHECK TABLE (' . $this->failedTables($integrity) . ')'),
                    EdgeSelfHealIntegrityProbe::CORRUPT => $add('check_corrupt', 'table', 'CHECK TABLE reports corruption: ' . $this->failedTables($integrity)),
                    EdgeSelfHealIntegrityProbe::MISSING => $add('check_missing', 'table', 'tables are missing: ' . $this->failedTables($integrity)),
                    default => null,
                };
            }
        }
        if ($this->mode === self::MODE_FORCE) {
            $add('forced', 'request', 'repair forced by an operator (--force)');
        }

        // A table marker the full CHECK TABLE contradicts is history (the table was repaired / recreated): not a reason to rebuild.
        $checkedOk = $integrity !== null && $integrity['verdict'] === EdgeSelfHealIntegrityProbe::OK;
        $real = array_values(array_filter($findings, fn ($f) => ($f['kind'] !== 'request' || $f['what'] === 'forced') && ! ($checkedOk && $f['what'] === 'log_table_marker')));
        // A request alone with a clean, fully checked database is a false alarm (logged, request cleared). A request while a
        // RUNNING mysqld does not answer yet waits out the grace like everything else: after a power cut InnoDB's own crash
        // recovery can take minutes, and moving its folder away mid-recovery would throw away a database that was about to be fine.
        $falseAlarm = $real === [] && $request !== null && $checkedOk;
        $needed = $real !== [];
        $crash = ! $probe['reachable'] || in_array('crash', array_column($findings, 'kind'), true);
        $kind = $needed ? ($crash ? self::KIND_DATADIR : self::KIND_SCHEMA) : null;
        $detail = match (true) {
            $needed => implode('; ', array_map(fn ($f) => $f['detail'], array_slice($real !== [] ? $real : $findings, 0, 3))),
            $falseAlarm => 'heal request checked: the database is healthy (' . $request['reason'] . ')',
            $unreachableSince !== null => 'MySQL runs but does not answer yet (since ' . $unreachableSince . ', e.g. crash recovery after a power cut) - looked at again on the next run',
            ! $probe['reachable'] => 'the Edge database does not answer (' . ($probe['error_kind'] ?? 'unknown') . ') - not a corruption, not repaired',
            default => 'the local database is healthy',
        };

        return ['needed' => $needed, 'kind' => $kind, 'detail' => $detail, 'findings' => $findings, 'request' => $request, 'false_alarm' => $falseAlarm,
            'log_cursor' => $scan['readable'] ? $scan['cursor'] : null, 'probe' => $probe, 'integrity' => $integrity, 'unreachable_since' => $unreachableSince];
    }

    private function integrityDue(array $h, array $probe, bool $suspicious): bool
    {
        if (in_array($this->mode, [self::MODE_FORCE, self::MODE_FORCE_CHECK], true) || $suspicious) {
            return true;
        }
        if ($h['last_integrity_at'] === null) {
            return true;
        }
        $last = CarbonImmutable::parse((string) $h['last_integrity_at']);
        $age = $this->age($last);
        if ($probe['uptime'] !== null && $probe['uptime'] < $age) {
            return true;   // mysqld (re)started since the last check: power cut, crash, reboot
        }

        return $age >= 3600 * max(1, (int) config('edge.self_heal.integrity_every_hours', 24));
    }

    private function failedTables(array $integrity): string
    {
        $bad = array_filter($integrity['results'] ?? [], fn ($r) => ! in_array($r['status'] ?? '', ['ok', 'absent'], true));

        return implode(', ', array_map(fn ($r) => $r['table'] . ' ' . $r['status'], array_slice($bad, 0, 5))) ?: (string) ($integrity['detail'] ?? '');
    }

    private function afterHealthyCheck(array $h, array $det): void
    {
        $values = ['unreachable_since' => $det['unreachable_since'] ?? null];
        $write = $h['unreachable_since'] !== ($det['unreachable_since'] ?? null);
        if (($det['integrity'] ?? null) !== null) {
            $values['last_integrity_at'] = $this->now->toIso8601String();
            $values['last_integrity'] = ['verdict' => $det['integrity']['verdict'], 'seconds' => $det['integrity']['seconds'], 'tables' => count($det['integrity']['results'])];
            $write = true;
        }
        if (($det['probe']['reachable'] ?? false) && ($det['probe']['bound'] ?? false)) {
            $values['last_good_at'] = $this->now->toIso8601String();
            $this->seedAuthorityState();
        }
        // The request is consumed only by a conclusive answer: a clean full check (false alarm) or a box with no Edge schema to
        // check. While MySQL is still recovering or the check was inconclusive it stays, and the next run looks again.
        $unbound = ($det['probe']['reachable'] ?? false) && ! ($det['probe']['schema_present'] ?? false);
        if ($this->mode !== self::MODE_CHECK_ONLY && $det['request'] !== null && (($det['false_alarm'] ?? false) || $unbound)) {
            $this->ctx->state->clearRequest($det['request']);
            $values['last_check'] = ['result' => 'false_alarm', 'detail' => $det['detail']];
            $write = true;
        }
        $check = $values['last_check'] ?? ['result' => 'healthy'];
        unset($values['last_check']);
        $this->touchCheck($check, $det, $values, $write);
    }

    /** Seconds since $then (never negative: Carbon 3 diffs are signed). */
    private function age(CarbonImmutable $then): int
    {
        return max(0, $this->now()->getTimestamp() - $then->getTimestamp());
    }

    /** Record that the check ran (throttled to one write per 5 minutes unless something changed). */
    private function touchCheck(array $check, ?array $det = null, array $values = [], bool $force = false): void
    {
        $h = $this->ctx->state->heal();
        $last = $h['last_check_at'] !== null ? CarbonImmutable::parse((string) $h['last_check_at']) : null;
        $due = $force || $last === null || $this->age($last) >= 300;
        if (! $due) {
            return;
        }
        $values['last_check_at'] = $this->now->toIso8601String();
        $values['last_check'] = array_merge(['mode' => $this->mode], $check);
        if ($det !== null && ($det['log_cursor'] ?? null) !== null) {
            $values['log_cursor'] = $det['log_cursor'];
        }
        if ($last === null || $this->age($last) >= 600 || $force) {
            $values['facts'] = $this->facts();
        }
        $this->ctx->state->put($values);
    }

    /** Non-secret facts for the health report (cached by the self-heal; on the appliance the helper answers the service facts). */
    private function facts(): array
    {
        $facts = ['mysql_control' => $this->ctx->mysql->mode(), 'checked_at' => $this->now->toIso8601String(), 'recovery_configured' => null, 'fast_startup_off' => null];
        try {
            $facts['recovery_configured'] = $this->ctx->mysql->recoveryConfigured();
        } catch (Throwable) {
        }
        if (in_array($this->ctx->mysql->mode(), ['service', 'helper'], true)) {
            $facts['fast_startup_off'] = self::fastStartupOff();
        }

        return $facts;
    }

    public static function fastStartupOff(): ?bool
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return null;
        }
        @exec(EdgeSystemTools::quoted('reg.exe') . ' query "HKLM\\SYSTEM\\CurrentControlSet\\Control\\Session Manager\\Power" /v HiberbootEnabled 2>NUL', $out, $code);
        if ($code !== 0) {
            return null;
        }

        return preg_match('/HiberbootEnabled\s+REG_DWORD\s+0x0\b/i', implode("\n", $out)) === 1;
    }

    // ── repair ──────────────────────────────────────────────────────────────

    private function repair(string $from): array
    {
        $start = array_search($from, self::STEPS, true);
        $start = $start === false ? 0 : $start;
        try {
            if ($start > array_search('initialising', self::STEPS, true)) {
                $this->ensureNewServerRunning();   // a resume after a reboot / power cut: the rebuilt server may not be up yet
            }
            foreach (array_slice(self::STEPS, $start) as $step) {
                if ($step !== 'bootstrap') {
                    $this->ctx->state->put(['phase' => $step]);
                }
                match ($step) {
                    'stopping' => $this->stepStopping(),
                    'moving_aside' => $this->stepMovingAside(),
                    'initialising' => $this->stepInitialising(),
                    'schema' => $this->stepSchema(),
                    'bootstrap' => $this->stepBootstrap(),
                    'restoring_own_data' => $this->stepRestore(),
                    'verifying' => $this->stepVerify(),
                };
            }

            return $this->finish();
        } catch (EdgeSelfHealFailure $e) {
            return $this->fail($e);
        } catch (EdgeSelfHealHelperUnavailable $e) {
            return $this->fail(EdgeSelfHealFailure::waiting($e->getMessage()));
        } catch (Throwable $e) {
            return $this->fail(EdgeSelfHealFailure::retry('unexpected: ' . $e->getMessage()));
        }
    }

    /** Steps after `initialising` talk to the NEW server: start it when a resume finds it stopped. */
    private function ensureNewServerRunning(): void
    {
        if ($this->ctx->db->probe(3)['reachable']) {
            return;
        }
        if ($this->ctx->mysql->mode() !== 'none' && $this->ctx->mysql->state() === EdgeMySqlControl::STOPPED) {
            $this->ctx->mysql->start(180);
        }
        if (! $this->ctx->db->probe(5)['reachable']) {
            throw EdgeSelfHealFailure::retry('the rebuilt MySQL does not answer yet - the repair continues on the next run');
        }
    }

    private function bm(string $key, mixed $default = null): mixed
    {
        $b = $this->ctx->state->heal()['bookmarks'];

        return is_array($b) && array_key_exists($key, $b) ? $b[$key] : $default;
    }

    /** Has this heal moved the old data (folder renamed, schema moved) or found it gone? Before that, nothing was changed. */
    private function movedAnything(): bool
    {
        $broken = $this->bm('broken_path');

        return ($broken !== null && is_dir((string) $broken)) || $this->bm('schema_moved', false) || $this->bm('datadir_was_missing', false)
            || $this->bm('init_started', false);
    }

    private function kind(): string
    {
        return (string) ($this->ctx->state->heal()['kind'] ?? self::KIND_DATADIR);
    }

    /** stopping: writers stop; the old database's own data is counted, captured and PROVEN keepable before anything moves. */
    private function stepStopping(): void
    {
        if (! $this->bm('writers_stopped', false)) {
            $r = $this->ctx->writers->stop();
            $this->ctx->state->put(['writers_stopped' => true]);
            $this->ctx->state->bookmark('writers_stopped', true);
            if (! $r['ok']) {
                Log::warning('[edge-selfheal] writer tasks did not confirm the stop (continuing: the database is replaced underneath them)', ['detail' => $r['detail']]);
            }
        }
        // Always (re)proven here: this step only ever runs while the old database is still in place (a heal that moved something
        // resumes AFTER this step), and writers may have added events since an earlier attempt's capture.
        $probe = $this->ctx->db->probe(3);
        if (! $probe['reachable'] && $this->ctx->mysql->mode() !== 'none' && $this->ctx->mysql->state() === EdgeMySqlControl::STOPPED) {
            // mysqld died on the damaged table (10 Dec: every INSERT into sales_orders aborted it) - the OTHER tables, the own data
            // among them, usually still read fine after a restart: try once before calling the old database unreadable.
            try {
                $this->ctx->mysql->start(120);
            } catch (Throwable) {
            }
            $probe = $this->ctx->db->probe(5);
        }
        $readable = $probe['reachable'] && (bool) $probe['schema_present'];
        $census = null;
        $capture = null;
        if ($readable) {
            $census = $this->ctx->db->census(5);
            $capture = $this->captureOwnData();
        }
        $complete = $census !== null && ! in_array(null, array_map(fn ($k) => $census[$k], self::OWN_DATA), true);
        $capCounts = $capture !== null ? self::ownCounts((array) ($capture['counts'] ?? [])) : [];
        $own = ['readable' => $readable, 'census' => $census !== null ? array_intersect_key($census, array_flip(self::OWN_DATA)) : null,
            'capture' => $capture !== null ? ['ok' => (bool) ($capture['ok'] ?? false), 'file' => $capture['file'] ?? null, 'counts' => $capCounts, 'unreadable_tables' => array_values((array) ($capture['unreadable_tables'] ?? []))] : null,
            'journal_unsynced' => null, 'proven' => false];
        if ($complete) {
            $risky = [];
            foreach (self::OWN_DATA as $k) {
                if ((int) $census[$k] === 0) {
                    continue;
                }
                $covered = $capture !== null && ($capture['ok'] ?? false) === true && ($capCounts[$k] ?? -1) >= (int) $census[$k]
                    && array_intersect(self::OWN_DATA_TABLES, (array) ($capture['unreadable_tables'] ?? [])) === [];
                if (! $covered) {
                    $risky[] = $census[$k] . ' ' . str_replace('_', ' ', $k);
                }
            }
            if ($risky !== []) {
                // No verified capture of them: the journal (DB-independent) is the other proof. It must account for at least the
                // unsynced events counted here; the restore (backup + journal) must then give back the WHOLE census (checked in
                // the rebuilt database; a shortfall keeps the broken folder for a person, nothing is ever deleted unproven).
                $journal = $this->journalUnsynced();
                $own['journal_unsynced'] = $journal;
                if ($journal === null || $journal < (int) $census[EdgeOwnDataRecoveryContract::COUNT_OUTBOX_UNSYNCED]) {
                    $this->ctx->state->bookmark('own_data', $own);
                    throw EdgeSelfHealFailure::unsafe('own data not provably kept (' . implode(', ', $risky) . ' in the old database, not in a verified capture'
                        . ($journal === null ? ', no journal' : ', the journal has only ' . $journal . ' unsynced') . ') - nothing was moved');
                }
                $own['proven'] = self::PROVEN_BY_JOURNAL;
            } else {
                $own['proven'] = true;
            }
        } else {
            // The old database cannot be read: only the journal (DB-independent) can account for unsynced events.
            $journal = $this->journalUnsynced();
            $own['journal_unsynced'] = $journal;
            if ($journal === null) {
                $this->ctx->state->bookmark('own_data', $own);
                throw EdgeSelfHealFailure::unsafe('the old database cannot be read and there is no journal to prove its unsynced sales - nothing was moved');
            }
            $own['proven'] = 'after_restore';
        }
        $this->ctx->state->bookmark('own_data', $own);
        $this->ctx->state->put(['own_data' => ['proven' => $own['proven'], 'census' => $own['census'], 'journal_unsynced' => $own['journal_unsynced'], 'capture_ok' => $own['capture']['ok'] ?? null]]);
    }

    /** S4's journal: unsynced events it accounts for, or null when there is no (readable) journal. */
    private function journalUnsynced(): ?int
    {
        try {
            $this->bindTenant();

            return $this->ctx->ownData->unsyncedEventCount();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * K9 capture counts per census category: the category keys, or the table names the S4 capture reports (its edge_sync_outbox
     * count is the UNSYNCED rows; customers counts every captured customer, a superset of the local ones).
     *
     * @return array<string,int>
     */
    public static function ownCounts(array $counts): array
    {
        $pick = fn (string $key, string $table) => isset($counts[$key]) ? (int) $counts[$key] : (isset($counts[$table]) ? (int) $counts[$table] : null);
        $out = [
            EdgeOwnDataRecoveryContract::COUNT_OUTBOX_UNSYNCED => $pick(EdgeOwnDataRecoveryContract::COUNT_OUTBOX_UNSYNCED, 'edge_sync_outbox'),
            EdgeOwnDataRecoveryContract::COUNT_CREDENTIALS => $pick(EdgeOwnDataRecoveryContract::COUNT_CREDENTIALS, 'edge_local_user_credentials'),
            EdgeOwnDataRecoveryContract::COUNT_LOCAL_CUSTOMERS => $pick(EdgeOwnDataRecoveryContract::COUNT_LOCAL_CUSTOMERS, 'customers'),
        ];

        return array_filter($out, fn ($v) => $v !== null);
    }

    private function captureOwnData(): array
    {
        try {
            $this->bindTenant();

            return $this->ctx->ownData->captureFromLiveDb();
        } catch (Throwable $e) {
            return ['ok' => false, 'file' => null, 'counts' => [], 'unreadable_tables' => [], 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** moving_aside: the broken data is renamed, never deleted. */
    private function stepMovingAside(): void
    {
        if ($this->kind() === self::KIND_SCHEMA) {
            if ($this->moveSchemaAside()) {
                return;
            }
            // not feasible (no privilege to create the broken schema, a table would not move): the full rebuild instead
            $this->ctx->state->put(['kind' => self::KIND_DATADIR]);
            $this->ctx->state->bookmark('escalated_from_schema', true);
        }
        $inst = $this->requireInstance();
        if ($this->ctx->mysql instanceof EdgeHelperMySqlControl) {
            $this->moveAsideThroughHelper($inst, $this->ctx->mysql);

            return;
        }
        $broken = $this->bm('broken_path');
        if ($broken === null) {
            $broken = $inst->newBrokenPath($this->now);
            $this->ctx->state->bookmark('broken_path', $broken);   // recorded BEFORE the rename
        }
        if (is_dir($broken) && ! is_dir($inst->datadir)) {
            $this->registerKept(['kind' => self::KIND_DATADIR, 'path' => $broken]);   // moved already (resume after a power cut)

            return;
        }
        if (is_dir($broken)) {
            throw EdgeSelfHealFailure::attended('both ' . $inst->datadir . ' and ' . $broken . ' exist - refusing to guess which one is the broken data');
        }
        if (! is_dir($inst->datadir)) {
            $this->ctx->state->bookmark('broken_path', null);       // nothing to move (the folder was already gone)
            $this->ctx->state->bookmark('datadir_was_missing', true);

            return;
        }
        $this->ctx->mysql->suspendRecovery();
        $this->ctx->state->bookmark('recovery_suspended', true);
        $this->ctx->state->bookmark('mysql_stopped', true);
        if (! $this->ctx->mysql->stop(180)) {
            throw EdgeSelfHealFailure::retry('MySQL did not stop - the data folder was not moved');
        }
        $ok = false;
        for ($i = 0; $i < 20 && ! $ok; $i++) {
            $ok = @rename($inst->datadir, $broken);
            if (! $ok) {
                usleep(500_000);   // Windows: a file handle closes a moment after the process ends
            }
        }
        if (! $ok) {
            throw EdgeSelfHealFailure::retry('the data folder could not be renamed (still in use)');
        }
        $this->registerKept(['kind' => self::KIND_DATADIR, 'path' => $broken]);
        Log::warning('[edge-selfheal] data folder moved aside', ['to' => $broken]);
    }

    /**
     * moving_aside on the appliance (LOCAL SERVICE): the SYSTEM helper stops MySQL, chooses mysql-data-broken-<time> and renames the
     * folder; asked again after a power cut it answers the folder it already moved. Nothing is renamed by this process.
     */
    private function moveAsideThroughHelper(EdgeMySqlInstance $inst, EdgeHelperMySqlControl $mysql): void
    {
        $known = $this->bm('broken_path');
        if ($known !== null && is_dir((string) $known) && ! is_dir($inst->datadir)) {
            $this->registerKept(['kind' => self::KIND_DATADIR, 'path' => (string) $known]);   // moved already (resume)

            return;
        }
        if (! $this->bm('recovery_suspended', false)) {
            $mysql->suspendRecovery();
            $this->ctx->state->bookmark('recovery_suspended', true);
        }
        $this->ctx->state->bookmark('mysql_stopped', true);
        $broken = $mysql->moveDataAside();
        if ($broken === null) {
            $this->ctx->state->bookmark('broken_path', null);       // nothing to move (the folder was already gone)
            $this->ctx->state->bookmark('datadir_was_missing', true);

            return;
        }
        $this->ctx->state->bookmark('broken_path', $broken);
        $this->registerKept(['kind' => self::KIND_DATADIR, 'path' => $broken]);
        Log::warning('[edge-selfheal] data folder moved aside by the helper', ['to' => $broken]);
    }

    /** The lighter path: every Edge table into <db>_broken_<ts> (same server). false = not feasible here. */
    private function moveSchemaAside(): bool
    {
        if ($this->bm('schema_moved', false)) {
            return true;   // resume: moved already
        }
        $db = $this->ctx->db->database();
        if (! EdgeLocalDatabase::isEdgeDatabaseName($db) || ! EdgeLocalDatabase::isLoopbackHost($this->ctx->db->host())) {
            Log::warning('[edge-selfheal] the schema repair only ever moves a dedicated, local Edge database', ['database' => $db]);

            return false;   // never a Cloud / tenant / shared database
        }
        $broken = $this->bm('broken_schema') ?? substr($db, 0, 40) . '_broken_' . $this->now->format('YmdHis');
        $this->ctx->state->bookmark('broken_schema', $broken);
        try {
            $pdo = $this->ctx->db->connect(false, 5);
            $pdo->exec('CREATE DATABASE IF NOT EXISTS ' . self::ident($broken) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $st = $pdo->prepare('SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
            $st->execute([$db]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $pairs = [];
            foreach ($rows as $r) {
                if (strtoupper((string) $r['TABLE_TYPE']) === 'VIEW') {
                    $pdo->exec('DROP VIEW IF EXISTS ' . self::ident($db) . '.' . self::ident((string) $r['TABLE_NAME']));   // a view holds no data
                    continue;
                }
                $pairs[] = self::ident($db) . '.' . self::ident((string) $r['TABLE_NAME']) . ' TO ' . self::ident($broken) . '.' . self::ident((string) $r['TABLE_NAME']);
            }
            if ($pairs !== []) {
                $pdo->exec('SET SESSION foreign_key_checks = 0');
                $pdo->exec('RENAME TABLE ' . implode(', ', $pairs));   // atomic DDL in MySQL 8: all or nothing
            } else {
                $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
                $st->execute([$broken]);
                if ((int) $st->fetchColumn() === 0) {
                    // nothing to keep (the Edge schema had no tables): no empty broken schema is left behind
                    $pdo->exec('DROP DATABASE IF EXISTS ' . self::ident($broken));
                    $this->ctx->state->bookmark('broken_schema', null);
                    $this->ctx->state->bookmark('schema_moved', true);

                    return true;
                }
            }
        } catch (Throwable $e) {
            Log::warning('[edge-selfheal] the schema-only repair is not feasible here; rebuilding the data folder instead', ['error' => mb_substr($this->scrub($e->getMessage()), 0, 200)]);
            try {
                $pdo = $this->ctx->db->connect(false, 5);
                $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?');
                $st->execute([$broken]);
                if ((int) $st->fetchColumn() === 0) {
                    $pdo->exec('DROP DATABASE IF EXISTS ' . self::ident($broken));   // our own empty broken schema
                }
            } catch (Throwable) {
            }
            $this->ctx->state->bookmark('broken_schema', null);

            return false;
        }
        $this->registerKept(['kind' => self::KIND_SCHEMA, 'schema' => $broken]);
        $this->ctx->state->bookmark('schema_moved', true);
        Log::warning('[edge-selfheal] Edge schema moved aside', ['to' => $broken]);

        return true;
    }

    /** initialising: a fresh data folder with the same my.ini and the Edge user from appliance.env. */
    private function stepInitialising(): void
    {
        if ($this->kind() === self::KIND_SCHEMA) {
            try {
                $this->ctx->db->connect(false, 5)->exec('CREATE DATABASE IF NOT EXISTS ' . self::ident($this->ctx->db->database()) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            } catch (Throwable $e) {
                throw EdgeSelfHealFailure::retry('MySQL stopped answering during the schema repair (' . mb_substr($this->scrub($e->getMessage()), 0, 80) . ')');
            }

            return;
        }
        $inst = $this->requireInstance();
        if (! $this->bm('init_done', false) && $this->ctx->mysql instanceof EdgeHelperMySqlControl) {
            // the appliance: the SYSTEM helper builds the folder (init file, Edge user from appliance.env, new root password into
            // selfheal.env - nothing secret passes through this LOCAL SERVICE process). It rebuilds a half-built folder only when it
            // started that folder itself (its marker file) and refuses any other existing data folder.
            if (! $this->bm('recovery_suspended', false)) {
                $this->ctx->mysql->suspendRecovery();
                $this->ctx->state->bookmark('recovery_suspended', true);
            }
            $this->ctx->state->bookmark('init_started', true);
            $this->ctx->mysql->initialiseDataFolder();
            $this->ctx->state->bookmark('init_done', true);
        }
        if (! $this->bm('init_done', false)) {
            if (is_dir($inst->datadir)) {
                // Only a half-built folder from THIS heal's own earlier --initialize may be removed (the original is safe aside).
                $broken = $this->bm('broken_path');
                $ours = $this->bm('init_started', false) && ($broken === null ? $this->bm('datadir_was_missing', false) : is_dir((string) $broken));
                if (! $ours) {
                    throw EdgeSelfHealFailure::attended('an unexpected data folder exists at ' . $inst->datadir . ' - refusing to touch it');
                }
                if (! $this->ctx->mysql->stop(120)) {
                    throw EdgeSelfHealFailure::retry('MySQL did not stop before re-initialising');
                }
                self::removeTree($inst->datadir);
            }
            if (! $this->bm('recovery_suspended', false)) {
                $this->ctx->mysql->suspendRecovery();
                $this->ctx->state->bookmark('recovery_suspended', true);
            }
            $this->initialiseDataFolder($inst);
            $this->ctx->state->bookmark('init_done', true);
        }
        if (! $this->ctx->mysql->start(180)) {
            throw EdgeSelfHealFailure::retry('the new MySQL data folder does not start');
        }
        $this->ctx->mysql->restoreRecovery();
        $this->ctx->state->bookmark('recovery_suspended', false);
        $p = $this->ctx->db->probe(5);
        if (! $p['reachable'] || ! $p['database_exists']) {
            throw EdgeSelfHealFailure::retry('the new MySQL does not accept the Edge login (' . ($p['error_kind'] ?? 'no database') . ')');
        }
    }

    /** The one step that runs mysqld --initialize (a seam: the fake-driven tests replace it; the rehearsal runs it for real). */
    protected function initialiseDataFolder(EdgeMySqlInstance $inst): void
    {
        $user = $this->ctx->db->username();
        $edgePw = $this->ctx->db->password();
        $rootPw = strtolower($user) === 'root' ? $edgePw : self::randomPassword();
        $this->redact = array_values(array_filter([$edgePw, $rootPw]));
        if (strtolower($user) !== 'root') {
            EdgeSecretFile::write($this->ctx->secretsFile, "# Bingoo Edge self-heal: MySQL root of the rebuilt data folder (SYSTEM + Administrators only)\r\n"
                . 'MYSQL_ROOT_PASSWORD=' . $rootPw . "\r\nMYSQL_ROOT_SET_AT=" . $this->now->toIso8601String() . "\r\nMYSQL_DATADIR=" . $inst->datadir . "\r\n");
        }
        $init = $this->ctx->workDir . DIRECTORY_SEPARATOR . 'init-' . bin2hex(random_bytes(6)) . '.sql';
        $this->ctx->state->bookmark('init_started', true);
        try {
            EdgeSecretFile::write($init, $this->initSql($rootPw));
            $p = new Process([$inst->mysqldExe(), '--defaults-file=' . $inst->iniPath, '--initialize-insecure', '--init-file=' . $init, '--console'], $inst->basedir, null, null, 900);
            $p->run();
            $out = $p->getOutput() . "\n" . $p->getErrorOutput();
        } catch (Throwable $e) {
            throw EdgeSelfHealFailure::retry('mysqld --initialize could not run: ' . $this->scrub($e->getMessage()));
        } finally {
            EdgeSecretFile::delete($init);
            $rootPw = null;
        }
        $errors = array_values(array_filter(preg_split('/\r?\n/', $out) ?: [], fn ($l) => str_contains($l, '[ERROR]')));
        if ($p->getExitCode() !== 0 || $errors !== []) {
            throw EdgeSelfHealFailure::retry('mysqld --initialize failed (exit ' . $p->getExitCode() . '): ' . $this->scrub(mb_substr(implode(' | ', array_slice($errors, 0, 2)), 0, 160)));
        }
    }

    private function initSql(string $rootPw): string
    {
        $q = fn (string $s) => str_replace(['\\', "'"], ['\\\\', "''"], $s);
        $db = $this->ctx->db->database();
        $user = $this->ctx->db->username();
        $pw = $this->ctx->db->password();
        $lines = [
            "ALTER USER 'root'@'localhost' IDENTIFIED BY '" . $q($rootPw) . "';",
            "CREATE USER IF NOT EXISTS 'root'@'127.0.0.1' IDENTIFIED BY '" . $q($rootPw) . "';",
            "GRANT ALL PRIVILEGES ON *.* TO 'root'@'127.0.0.1' WITH GRANT OPTION;",
            'CREATE DATABASE IF NOT EXISTS ' . self::ident($db) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
        ];
        if (strtolower($user) !== 'root') {
            $brokenPattern = str_replace('_', '\\_', substr($db, 0, 40)) . '\\_broken\\_%';
            foreach (['127.0.0.1', 'localhost'] as $host) {
                $lines[] = "CREATE USER IF NOT EXISTS '" . $q($user) . "'@'{$host}' IDENTIFIED BY '" . $q($pw) . "';";
                $lines[] = 'GRANT ALL PRIVILEGES ON ' . self::ident($db) . ".* TO '" . $q($user) . "'@'{$host}';";
                // lets a later LIGHTER repair move a damaged Edge schema aside without the root password
                $lines[] = 'GRANT ALL PRIVILEGES ON `' . $brokenPattern . "`.* TO '" . $q($user) . "'@'{$host}';";
            }
        }
        $lines[] = 'FLUSH PRIVILEGES;';

        return implode("\n", $lines) . "\n";
    }

    /** schema: edge:local:db-init on the database THIS heal created (never --fresh, never on a database we did not create). */
    private function stepSchema(): void
    {
        if ($this->bm('schema_done', false)) {
            return;
        }
        $pdo = $this->ctx->db->connect(true, 5);
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($tables !== []) {
            if (! $this->bm('schema_started', false)) {
                throw EdgeSelfHealFailure::attended('the new Edge database is not empty (' . count($tables) . ' tables) - refusing to build the schema over it');
            }
            // a db-init that was cut off half-way in THIS heal: start the schema again on the same fresh database
            $pdo->exec('SET SESSION foreign_key_checks = 0');
            foreach ($tables as $t) {
                $pdo->exec('DROP TABLE IF EXISTS ' . self::ident((string) $t));
            }
        }
        $this->ctx->state->bookmark('schema_started', true);
        [$code, $out, $err] = $this->ctx->runner->artisan(['edge:local:db-init'], (int) config('edge.self_heal.db_init_timeout_seconds', 1800));
        if ($code !== 0) {
            throw EdgeSelfHealFailure::retry('edge:local:db-init failed (exit ' . $code . '): ' . $this->tail($err !== '' ? $err : $out));
        }
        $this->ctx->state->bookmark('schema_done', true);
    }

    /** pulling_cloud (internet) or loading_snapshot (none): menu, users, roles, printers, tables back. */
    private function stepBootstrap(): void
    {
        $p = $this->ctx->db->probe(5);
        if ($p['bound'] === true) {
            return;   // imported already (resume)
        }
        if (trim((string) config('edge.sync.device_id', '')) === '' || trim((string) config('edge.sync.device_secret', '')) === '') {
            $this->ctx->state->bookmark('bootstrap', ['source' => 'none', 'detail' => 'not paired yet: nothing to pull']);

            return;
        }
        $this->ctx->state->put(['phase' => 'pulling_cloud']);
        $pullError = null;
        if (trim((string) config('edge.backup.recovery_key', '')) === '') {
            $this->ctx->runner->artisan(['edge:local:recovery-key', '--json'], 120);   // best effort: backups/snapshots need it
        }
        [$code, $out, $err] = $this->ctx->runner->artisan(['edge:local:bootstrap-pull'], (int) config('edge.self_heal.bootstrap_timeout_seconds', 900));
        if ($code === 0) {
            $this->ctx->state->bookmark('bootstrap', ['source' => 'cloud']);

            return;
        }
        $pullError = $this->tail($err !== '' ? $err : $out);
        $this->ctx->state->put(['phase' => 'loading_snapshot']);
        $candidates = $this->ctx->snapshots->candidates();
        if ($candidates === []) {
            throw EdgeSelfHealFailure::retry('no internet (' . mb_substr($pullError, 0, 80) . ') and no kept Cloud snapshot - waiting for the internet');
        }
        $errors = [];
        foreach ($candidates as $snap) {
            try {
                // the importer validates the package again (schema, contract, hashes, binding, scoping) - one transaction
                $this->bindTenant();
                app(EdgeLocalBootstrapImporter::class)->import($snap['package']);
                $this->ctx->state->bookmark('bootstrap', ['source' => 'snapshot', 'file' => basename((string) $snap['file']), 'config_revision' => $snap['config_revision'], 'pull_error' => mb_substr($pullError, 0, 120)]);

                return;
            } catch (Throwable $e) {
                $errors[] = basename((string) $snap['file']) . ': ' . mb_substr($e->getMessage(), 0, 80);
                Log::warning('[edge-selfheal] a kept snapshot could not be loaded; trying an older one', ['file' => basename((string) $snap['file']), 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }
        throw EdgeSelfHealFailure::retry('no internet and no kept snapshot could be loaded (' . mb_substr(implode('; ', $errors), 0, 120) . ')');
    }

    /** restoring_own_data: K9 must give back everything counted before the move. */
    private function stepRestore(): void
    {
        if ($this->bm('restore_done', false)) {
            return;
        }
        $own = (array) $this->bm('own_data', []);
        $census = is_array($own['census'] ?? null) ? $own['census'] : [];
        $nothingOwned = ($own['proven'] ?? false) === true && array_sum(array_map('intval', $census)) === 0;
        $byJournal = ($own['proven'] ?? false) === self::PROVEN_BY_JOURNAL;
        // a capture that fell short of the census is not restored from: backup + journal instead
        $capFile = ($own['capture']['ok'] ?? false) && ! $byJournal ? ($own['capture']['file'] ?? null) : null;
        try {
            $this->bindTenant();
            $r = $this->ctx->ownData->restoreInto($capFile);
        } catch (Throwable $e) {
            $r = ['ok' => false, 'source' => null, 'counts' => [], 'missing' => [], 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        // Counted again in the REBUILT database (the same census as before the move): the proof does not rest on K9's own report.
        $after = $this->ctx->db->census(5);
        $notes = array_values(array_map(fn ($m) => mb_substr((string) $m, 0, 240), array_slice((array) ($r['missing'] ?? []), 0, 12)));
        $summary = ['ok' => (bool) ($r['ok'] ?? false), 'source' => $r['source'] ?? null, 'present' => array_intersect_key($after, array_flip(self::OWN_DATA)),
            'notes' => $notes, 'error' => isset($r['error']) ? mb_substr((string) $r['error'], 0, 200) : null];
        // the one human action K9 can report: PINs of an older activation generation (kept, refused at login) -> re-enrol
        $stale = array_values(array_filter($notes, fn ($m) => str_starts_with($m, 'credentials_stale_epoch')));
        $summary['action_needed'] = $stale !== [] ? 're-enrol the PIN users in the setup wizard (user step): ' . mb_substr($stale[0], 0, 160) : null;
        $this->ctx->state->bookmark('restore', $summary);
        if (! $nothingOwned) {
            $short = [];
            if (! $summary['ok']) {
                $short[] = 'restore not complete' . ($summary['error'] ? ' (' . mb_substr((string) $summary['error'], 0, 80) . ')' : ($notes !== [] ? ' (' . mb_substr($notes[0], 0, 80) . ')' : ''));
            }
            foreach (self::OWN_DATA as $k) {
                $need = ($own['proven'] ?? false) === true || $byJournal ? (int) ($census[$k] ?? 0) : ($k === EdgeOwnDataRecoveryContract::COUNT_OUTBOX_UNSYNCED ? (int) ($own['journal_unsynced'] ?? 0) : 0);
                if ($need > 0 && ($after[$k] ?? null) === null) {
                    $short[] = $k . ' unreadable after the restore';
                } elseif ($need > 0 && (int) $after[$k] < $need) {
                    $short[] = $k . ' ' . (int) $after[$k] . '/' . $need;
                }
            }
            if ($short !== []) {
                throw EdgeSelfHealFailure::unsafe('own data not fully restored (' . implode('; ', $short) . ') - the broken data is kept for a person');
            }
        }
        $this->seedAuthorityState();
        $this->ctx->state->bookmark('restore_done', true);
    }

    /** verifying: the health report from a fresh process + CHECK TABLE on the new tables. */
    private function stepVerify(): void
    {
        [$code, $out] = $this->ctx->runner->artisan(['edge:local:health', '--json'], 300);
        $doc = EdgeSelfHealStepRunner::lastJson($out);
        if (! is_array($doc)) {
            throw EdgeSelfHealFailure::retry('edge:local:health gave no report (exit ' . $code . ')');
        }
        if (! ($doc['database']['reachable'] ?? false) || ! ($doc['database']['schema_present'] ?? false)) {
            throw EdgeSelfHealFailure::retry('health after the repair: the local database is not reachable / has no schema');
        }
        $paired = trim((string) config('edge.sync.device_id', '')) !== '';
        if ($paired && ($this->bm('bootstrap')['source'] ?? null) !== 'none' && ! ($doc['binding']['bound'] ?? false)) {
            throw EdgeSelfHealFailure::retry('health after the repair: the appliance is not bound');
        }
        $check = $this->ctx->probe->check((int) config('edge.self_heal.integrity_timeout_seconds', 180));
        if (in_array($check['verdict'], [EdgeSelfHealIntegrityProbe::CRASH, EdgeSelfHealIntegrityProbe::CORRUPT], true)) {
            throw EdgeSelfHealFailure::retry('CHECK TABLE after the repair: ' . $check['verdict']);
        }
        $this->ctx->state->bookmark('verify', ['health_status' => $doc['status'] ?? null, 'check' => $check['verdict'], 'check_seconds' => $check['seconds']]);
    }

    private function finish(): array
    {
        $h = $this->ctx->state->heal();
        // K6: the journal is re-seeded from the rebuilt database BEFORE the writers append to it again (best effort; the hourly
        // backup maintains it too)
        [$jCode] = $this->ctx->runner->artisan(['edge:local:journal', '--checkpoint', '--json'], 300);
        $writers = ['ok' => true, 'detail' => 'not stopped'];
        if ($this->bm('writers_stopped', false)) {
            $writers = $this->ctx->writers->start();
        }
        if ($this->bm('recovery_suspended', false)) {
            $this->ctx->mysql->restoreRecovery();
        }
        $this->markKeptProven((string) $h['heal_id']);
        $pruned = $this->pruneKept();
        // every request that led here is served by the rebuild (the backup appends updates to the same file meanwhile)
        $this->ctx->state->serveRequest((string) $h['heal_id']);
        $source = (string) (($this->bm('bootstrap') ?? [])['source'] ?? 'none');
        $action = ($this->bm('restore') ?? [])['action_needed'] ?? null;
        $detail = 'database rebuilt (' . $h['kind'] . ', ' . ($source === 'snapshot' ? 'kept snapshot - the Cloud refreshes it when the internet is back' : ($source === 'cloud' ? 'Cloud data' : 'not paired')) . ')'
            . ($writers['ok'] ? '' : '; writers did not restart: ' . $writers['detail'])
            . ($action !== null ? '; ACTION: ' . $action : '');
        // the COMPLETION time: a rebuild takes a minute or more and run() froze the clock at its start
        $done = ($this->clockFixed ? $this->now() : CarbonImmutable::now())->toIso8601String();
        $values = [
            'phase' => 'done', 'result' => 'healed', 'last_result' => 'healed', 'finished_at' => $done, 'last_heal_at' => $done,
            // by this moment the database was REPLACED (edge_consumed_assertions starts empty): enrolment assertions issued
            // before it can be refused later on this basis
            'rebuilt_at' => $done, 'action_needed' => $action, 'journal_checkpoint' => $jCode === 0 ? 'ok' : 'failed (exit ' . $jCode . ')',
            'detail' => mb_substr($detail, 0, 190), 'attempts' => 0, 'next_retry_at' => null, 'retryable' => null, 'writers_stopped' => ! $writers['ok'],
            'last_good_at' => $this->now()->toIso8601String(), 'last_integrity_at' => $this->now()->toIso8601String(), 'unreachable_since' => null,
            'log_cursor' => $this->ctx->logs->endCursor($this->ctx->instance?->errorLogPath()), 'request' => null,
            'own_data' => array_merge((array) $h['own_data'], ['restore' => $this->bm('restore')]),
            'bookmarks' => ['summary' => ['broken_path' => $this->bm('broken_path'), 'broken_schema' => $this->bm('broken_schema'), 'bootstrap' => $this->bm('bootstrap'), 'verify' => $this->bm('verify'), 'pruned' => $pruned]],
            'facts' => $this->facts(),
        ];
        $this->ctx->state->put($values);
        Log::warning('[edge-selfheal] repair finished', ['heal_id' => $h['heal_id'], 'kind' => $h['kind'], 'source' => $source]);

        return $this->out('healed', 0, 'done', $detail, (string) $h['kind'], null, (string) $h['heal_id']);
    }

    private function fail(EdgeSelfHealFailure $e): array
    {
        $h = $this->ctx->state->heal();
        if ($e->waiting) {
            // The SYSTEM helper does not answer: the step is neither skipped nor failed. The phase stays as it is (like a power cut
            // mid-heal) and the next 2-minute run resumes it; no clean-up (that would be helper requests too), no back-off.
            $detail = mb_substr($this->scrub($e->getMessage()), 0, 190);
            $this->ctx->state->put(['result' => 'waiting', 'detail' => $detail]);
            Log::warning('[edge-selfheal] waiting for the self-heal helper', ['phase' => $h['phase'], 'detail' => $detail]);

            return $this->out('waiting', 3, $h['phase'], $detail, $h['kind'], null, $h['heal_id']);
        }
        $moved = $this->movedAnything();
        try {
            if ($this->bm('recovery_suspended', false) && ($this->bm('init_done', false) || ! $moved)) {
                $this->ctx->mysql->restoreRecovery();   // the service's normal restart policy is back (new folder, or nothing moved)
                $this->ctx->state->bookmark('recovery_suspended', false);
            }
            if (! $moved) {
                // Nothing was moved: the appliance is exactly as before the heal. MySQL (if this heal stopped it) and the writers
                // run again - the sync sender may still drain the very events that made the heal unsafe; the heal retries later.
                if ($this->ctx->mysql->mode() !== 'none' && $this->ctx->mysql->state() === EdgeMySqlControl::STOPPED && $this->bm('mysql_stopped', false)) {
                    $this->ctx->mysql->start(120);
                }
                if ($this->bm('writers_stopped', false)) {
                    $w = $this->ctx->writers->start();
                    $this->ctx->state->bookmark('writers_stopped', ! $w['ok']);
                    $this->ctx->state->put(['writers_stopped' => ! $w['ok']]);
                }
            }
        } catch (Throwable $t) {
            Log::warning('[edge-selfheal] clean-up after a failed step did not finish', ['error' => mb_substr($this->scrub($t->getMessage()), 0, 160)]);
        }
        // unsafe BEFORE anything moved is re-checked after the back-off (the outbox may drain, K9 may become able to capture);
        // unsafe AFTER the move keeps the broken data for a person (only --force starts a new heal, under the same rules).
        $retryable = $e->retryable || ($e->unsafe && ! $moved);
        $attempts = (int) $h['attempts'] + 1;
        $retryAt = null;
        if ($retryable) {
            $minutes = min((int) config('edge.self_heal.retry_max_minutes', 360), (int) config('edge.self_heal.retry_base_minutes', 5) * (2 ** min(10, $attempts - 1)));
            $retryAt = $this->now()->addMinutes(max(1, $minutes))->toIso8601String();
        }
        // Nothing moved -> the retry starts from the top (the writers ran again meanwhile: the own-data proof must be redone).
        $failedPhase = ! $moved ? 'stopping' : (in_array($h['phase'], ['pulling_cloud', 'loading_snapshot'], true) ? 'bootstrap' : (string) $h['phase']);
        $this->ctx->state->bookmark('failed_phase', $failedPhase);
        $result = $e->unsafe ? 'unsafe' : 'failed';
        $detail = mb_substr($this->scrub($e->getMessage()), 0, 190);
        $this->ctx->state->put([
            'phase' => 'failed', 'result' => $result, 'last_result' => $result, 'finished_at' => $this->now()->toIso8601String(), 'last_heal_at' => $this->now()->toIso8601String(),
            'detail' => $detail, 'attempts' => $attempts, 'retryable' => $retryable, 'next_retry_at' => $retryAt,
        ]);
        Log::error('[edge-selfheal] repair stopped', ['phase' => $h['phase'], 'result' => $result, 'retryable' => $retryable, 'moved' => $moved, 'detail' => $detail]);

        // moved / retryable: the setup wizard words a refusal from them ("nothing was moved" vs "kept aside", "try again")
        return $this->out($result, 1, 'failed', $detail . ($retryAt ? ' (retry at ' . $retryAt . ')' : ''), $h['kind'], null, $h['heal_id'])
            + ['moved' => $moved, 'retryable' => $retryable];
    }

    // ── kept broken artefacts ───────────────────────────────────────────────

    private function registerKept(array $item): void
    {
        $kept = (array) $this->ctx->state->heal()['kept'];
        foreach ($kept as $k) {
            if (($k['path'] ?? null) === ($item['path'] ?? null) && ($k['schema'] ?? null) === ($item['schema'] ?? null)) {
                return;   // resume: registered already
            }
        }
        $kept[] = $item + ['created_at' => $this->now()->toIso8601String(), 'heal_id' => $this->ctx->state->heal()['heal_id'], 'own_data_proven' => false];
        $this->ctx->state->put(['kept' => array_values($kept)]);
    }

    private function markKeptProven(string $healId): void
    {
        $kept = array_map(fn ($k) => ($k['heal_id'] ?? null) === $healId ? array_merge($k, ['own_data_proven' => true]) : $k, (array) $this->ctx->state->heal()['kept']);
        $this->ctx->state->put(['kept' => array_values($kept)]);
    }

    /**
     * Keep the newest N broken artefacts; delete older ones ONLY when their heal proved the own data restored. Folders found on
     * disk that no heal recorded (a manual rename) are listed as unproven and never deleted.
     *
     * @return list<string> what was deleted
     */
    public function pruneKept(): array
    {
        $kept = (array) $this->ctx->state->heal()['kept'];
        $known = array_filter(array_map(fn ($k) => isset($k['path']) ? strtolower(EdgeMySqlInstance::norm((string) $k['path'])) : null, $kept));
        foreach ($this->ctx->instance?->brokenFolders() ?? [] as $dir) {
            if (! in_array(strtolower($dir), $known, true)) {
                $kept[] = ['kind' => self::KIND_DATADIR, 'path' => $dir, 'created_at' => date('c', (int) @filemtime($dir)), 'heal_id' => null, 'own_data_proven' => false, 'found_on_disk' => true];
            }
        }
        $kept = array_values(array_filter($kept, function ($k) {
            if (($k['kind'] ?? '') === self::KIND_DATADIR) {
                return isset($k['path']) && is_dir((string) $k['path']);
            }

            return true;
        }));
        usort($kept, fn ($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        $keepN = max(1, (int) config('edge.self_heal.keep_broken', 2));
        $deleted = [];
        $left = [];
        $viaHelper = [];
        $provenKept = 0;
        foreach ($kept as $k) {
            // unproven artefacts (a heal that stopped, a folder renamed by hand) are never deleted and take no "newest N" slot
            if (($k['own_data_proven'] ?? false) !== true || $provenKept < $keepN) {
                $provenKept += ($k['own_data_proven'] ?? false) === true ? 1 : 0;
                $left[] = $k;
                continue;
            }
            if (($k['kind'] ?? '') === self::KIND_DATADIR && $this->ctx->mysql instanceof EdgeHelperMySqlControl) {
                $viaHelper[] = $k;   // the folders belong to SYSTEM: the helper deletes them (datadir.prune_broken)
                continue;
            }
            try {
                if (($k['kind'] ?? '') === self::KIND_DATADIR) {
                    self::removeTree((string) $k['path']);
                    $deleted[] = (string) $k['path'];
                } elseif (($k['kind'] ?? '') === self::KIND_SCHEMA && str_contains((string) ($k['schema'] ?? ''), '_broken_')) {
                    $this->ctx->db->connect(false, 5)->exec('DROP DATABASE IF EXISTS ' . self::ident((string) $k['schema']));
                    $deleted[] = (string) $k['schema'];
                } else {
                    $left[] = $k;
                }
            } catch (Throwable $e) {
                $left[] = $k;
                Log::warning('[edge-selfheal] could not delete an old broken artefact', ['what' => $k['path'] ?? $k['schema'] ?? '?', 'error' => mb_substr($e->getMessage(), 0, 120)]);
            }
        }
        if ($viaHelper !== [] && $this->ctx->mysql instanceof EdgeHelperMySqlControl) {
            try {
                $gone = $this->ctx->mysql->pruneBroken(array_map(fn ($k) => (string) $k['path'], $viaHelper));
            } catch (Throwable $e) {
                $gone = [];
                Log::warning('[edge-selfheal] the helper did not prune old broken folders', ['error' => mb_substr($e->getMessage(), 0, 120)]);
            }
            foreach ($viaHelper as $k) {
                if (in_array((string) $k['path'], $gone, true)) {
                    $deleted[] = (string) $k['path'];
                } else {
                    $left[] = $k;
                }
            }
        }
        $this->ctx->state->put(['kept' => $left]);

        return $deleted;
    }

    // ── K3 seed ─────────────────────────────────────────────────────────────

    /**
     * An appliance bound before 0.9.1 has no state/authority.json yet: seed it ONCE from edge_local_meta (binding + authority), so
     * the heartbeat loop can beat without the database. Never overwrites what a K3 writer already wrote.
     */
    public function seedAuthorityState(): bool
    {
        $file = $this->ctx->state->stateFile();
        $cur = $file->read();
        if ($cur !== null && ($cur['device_id'] !== null || $cur['edge_state'] !== null)) {
            return false;
        }
        try {
            $row = $this->ctx->db->connect(true, 3)->query("SELECT tenant_code, branch_id, device_uuid, activation_epoch, authority_state, authority_heartbeat_seq,
                authority_last_ack_at, authority_lease_ttl_seconds, authority_cloud_holder_seen FROM edge_local_meta WHERE singleton_guard = 1 AND runtime_state = 'bootstrapped' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return false;
        }
        if (! is_array($row) || ($row['device_uuid'] ?? null) === null) {
            return false;
        }
        $state = in_array((string) $row['authority_state'], ['local_active', 'handing_back'], true) ? (string) $row['authority_state'] : 'standby';
        $seeded = false;
        $file->update(function (array $s) use ($row, $state, &$seeded) {
            if ($s['device_id'] !== null || $s['edge_state'] !== null) {
                return $s;
            }
            $seeded = true;

            return array_merge($s, [
                'device_id' => (string) $row['device_uuid'], 'tenant' => $row['tenant_code'], 'branch_id' => (int) $row['branch_id'],
                'activation_epoch' => $row['activation_epoch'] !== null ? (int) $row['activation_epoch'] : null, 'edge_state' => $state,
                'seq' => (int) ($row['authority_heartbeat_seq'] ?? 0),
                'last_ack_at' => $row['authority_last_ack_at'] ? \Illuminate\Support\Carbon::parse((string) $row['authority_last_ack_at'])->toIso8601String() : null,
                'lease_ttl_seconds' => $row['authority_lease_ttl_seconds'] !== null ? (int) $row['authority_lease_ttl_seconds'] : null,
                'holder_seen' => $row['authority_cloud_holder_seen'],
            ]);
        }, $this->mode === self::MODE_FORCE_CHECK ? 'install' : EdgeSelfHealState::WRITER);

        return $seeded;
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function requireInstance(): EdgeMySqlInstance
    {
        $inst = $this->ctx->instance;
        if ($inst === null) {
            throw EdgeSelfHealFailure::attended('no MySQL option file to rebuild from: ' . ($this->ctx->instanceProblem ?? 'unknown'));
        }
        if ($this->ctx->mysql->mode() === 'none') {
            throw EdgeSelfHealFailure::attended('this machine has no MySQL control - the data folder cannot be rebuilt here');
        }
        try {
            $inst->assertRepairable($this->ctx->db->port());
        } catch (Throwable $e) {
            throw EdgeSelfHealFailure::attended($e->getMessage());
        }

        return $inst;
    }

    private function bindTenant(): void
    {
        if (\App\Support\EdgeRuntime::isBranchServer()) {
            EdgeLocalDatabase::useAsTenantConnection();
        }
        DB::purge('tenant');
        DB::purge(EdgeLocalDatabase::CONNECTION);
    }

    private function now(): CarbonImmutable
    {
        return $this->now ?? CarbonImmutable::now();
    }

    private function tail(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $this->scrub($text)) ?: [])));

        return mb_substr(implode(' | ', array_slice($lines, -2)), 0, 160);
    }

    private function scrub(string $text): string
    {
        foreach ($this->redact as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }

        return $text;
    }

    private function out(string $result, int $exit, ?string $phase, ?string $detail, ?string $kind = null, ?array $findings = null, ?string $healId = null): array
    {
        return array_filter(['result' => $result, 'exit_code' => $exit, 'phase' => $phase, 'detail' => $detail, 'kind' => $kind, 'findings' => $findings, 'heal_id' => $healId],
            fn ($v, $k) => $v !== null || in_array($k, ['phase', 'detail'], true), ARRAY_FILTER_USE_BOTH);
    }

    public static function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public static function randomPassword(int $length = 28): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    public static function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && ! $f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
