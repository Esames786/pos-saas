<?php

namespace App\Services\Edge\SelfHeal;

use Illuminate\Support\Facades\Log;

/**
 * EDGE 0.9.1 SELF-HEAL — the appliance's MySQL controlled THROUGH the SYSTEM helper (mode 'helper', the installed appliance).
 *
 * The self-heal runs as LOCAL SERVICE and executes nothing privileged itself: starting/stopping BingooEdgeMySQL, its restart-on-crash
 * actions, moving the data folder aside, re-initialising it (the helper writes the one-time init file and the new root password into
 * selfheal.env, which LOCAL SERVICE cannot read), pruning old broken folders and the my.ini durability lines are helper actions
 * (EdgeSelfHealHelperClient::ACTIONS). Whether MySQL accepts connections is still checked here, over TCP, like the other controls.
 *
 * A helper that does not answer raises EdgeSelfHealHelperUnavailable: the heal waits (result `waiting`) and resumes; a facts-only
 * question (recoveryConfigured) answers null instead.
 */
final class EdgeHelperMySqlControl implements EdgeMySqlControl
{
    public function __construct(private readonly EdgeSelfHealHelperClient $helper, private readonly int $port)
    {
    }

    public function mode(): string
    {
        return 'helper';
    }

    public function helper(): EdgeSelfHealHelperClient
    {
        return $this->helper;
    }

    public function state(): string
    {
        $r = $this->helper->call('mysql.status', 60);
        $s = $r['ok'] ? (string) ($r['result']['state'] ?? '') : '';

        return in_array($s, [self::RUNNING, self::STOPPED, self::PENDING, self::MISSING], true) ? $s : self::UNKNOWN;
    }

    public function start(int $timeoutSeconds): bool
    {
        $r = $this->helper->call('mysql.start', $timeoutSeconds + 60);
        if (! $r['ok']) {
            Log::warning('[edge-selfheal] the helper could not start MySQL', ['error' => $r['error']]);

            return false;
        }

        return EdgeTcpProbe::waitOpen('127.0.0.1', $this->port, $timeoutSeconds);
    }

    public function stop(int $timeoutSeconds): bool
    {
        $r = $this->helper->call('mysql.stop', $timeoutSeconds + 90);
        if (! $r['ok'] || ($r['result']['state'] ?? null) !== self::STOPPED) {
            Log::warning('[edge-selfheal] the helper could not stop MySQL', ['error' => $r['error'], 'state' => $r['result']['state'] ?? null]);

            return false;
        }

        return EdgeTcpProbe::waitClosed('127.0.0.1', $this->port, 15);
    }

    public function suspendRecovery(): void
    {
        $this->expect('mysql.suspend_recovery');
    }

    public function restoreRecovery(): void
    {
        $this->expect('mysql.restore_recovery');
    }

    public function recoveryConfigured(): ?bool
    {
        // a facts question never waits out a pickup timeout: only ask a helper that beat recently
        $s = $this->helper->status();
        $beat = is_array($s) && isset($s['beat_at']) ? strtotime((string) $s['beat_at']) : false;
        if ($beat === false || time() - $beat > 180) {
            return null;
        }
        try {
            $r = $this->helper->call('mysql.status', 30);
        } catch (EdgeSelfHealHelperUnavailable) {
            return null;
        }
        $v = $r['ok'] ? ($r['result']['recovery_configured'] ?? null) : null;

        return is_bool($v) ? $v : null;
    }

    /**
     * datadir.move_aside: the helper stops MySQL, picks mysql-data-broken-<time> and renames. After a power cut it answers the folder
     * it already moved. null = there was no data folder to move.
     */
    public function moveDataAside(): ?string
    {
        $r = $this->helper->call('datadir.move_aside', 600);
        if (! $r['ok']) {
            throw EdgeSelfHealFailure::retry('the data folder was not moved: ' . ($r['error'] ?? 'helper refused'));
        }
        if (($r['result']['missing'] ?? false) === true) {
            return null;
        }
        $path = (string) ($r['result']['broken_path'] ?? '');
        if ($path === '') {
            throw EdgeSelfHealFailure::retry('the helper moved the data folder but did not say where');
        }

        return $path;
    }

    /**
     * datadir.initialize: a fresh data folder with the SAME my.ini; the Edge user from appliance.env, a new random root password in
     * selfheal.env (SYSTEM + Administrators only). The helper refuses a data folder it did not start to build itself.
     */
    public function initialiseDataFolder(): void
    {
        $r = $this->helper->call('datadir.initialize', 1500);
        if ($r['ok']) {
            return;
        }
        $err = (string) ($r['error'] ?? 'helper refused');
        if (str_starts_with($err, 'datadir_exists') || str_starts_with($err, 'not_protected')) {
            throw EdgeSelfHealFailure::attended('the data folder was not initialised: ' . $err);
        }
        throw EdgeSelfHealFailure::retry('the data folder was not initialised: ' . $err);
    }

    /**
     * datadir.prune_broken for these moved-aside folders (the self-heal decided they may go: older than the newest kept ones and
     * their own data proven). The helper deletes only folders beside its datadir with the broken-folder name, never its newest two.
     *
     * @param  list<string>  $paths
     * @return list<string> the paths deleted
     */
    public function pruneBroken(array $paths): array
    {
        $byName = [];
        foreach ($paths as $p) {
            $byName[basename(str_replace('\\', '/', $p))] = $p;
        }
        if ($byName === []) {
            return [];
        }
        $r = $this->helper->call('datadir.prune_broken', 600, ['names' => array_keys($byName)]);
        if (! $r['ok']) {
            Log::warning('[edge-selfheal] the helper did not prune old broken folders', ['error' => $r['error']]);

            return [];
        }

        return array_values(array_filter(array_map(fn ($n) => $byName[(string) $n] ?? null, (array) ($r['result']['deleted'] ?? []))));
    }

    /** mysql.ensure_durability: the W6 lines into the helper's my.ini; MySQL restarts once if they changed. */
    public function ensureDurability(): array
    {
        $r = $this->helper->call('mysql.ensure_durability', 600);

        return ['ok' => $r['ok'], 'changed' => (bool) ($r['result']['changed'] ?? false), 'missing_before' => array_values((array) ($r['result']['missing_before'] ?? [])),
            'restarted' => (bool) ($r['result']['restarted'] ?? false), 'error' => $r['error']];
    }

    private function expect(string $action): void
    {
        $r = $this->helper->call($action, 60);
        if (! $r['ok']) {
            // same as sc.exe failing in the service control: logged, never fatal (the heal itself decides on start/stop results)
            Log::warning('[edge-selfheal] helper action failed', ['action' => $action, 'error' => $r['error']]);
        }
    }
}
