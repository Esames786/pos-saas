<?php

namespace App\Services\Edge\SelfHeal;

use App\Services\Edge\EdgeSupervisionPlan;
use App\Support\EdgeApplianceLayout;
use Closure;
use Symfony\Component\Process\Process;

/**
 * EDGE 0.9.1 SELF-HEAL — stop / start the Edge WRITER tasks around a repair.
 *
 * Writers = every supervised Bingoo Edge task that writes the local database: print worker, sync sender, authority worker, backup,
 * auto-updater. They are stopped AND disabled (so a periodic trigger cannot start one mid-repair) with the installed
 * Register-EdgeServices.ps1 from the service plan, and enabled + started again at the end. Never stopped: the heartbeat loop (it
 * keeps telling the Cloud "healing" without the DB), the web backends + TLS gateway (the status page keeps answering), the
 * self-heal task itself, and anything that is not a Bingoo Edge task (the Bingoo Print Agent, other software).
 *
 * Modes: 'helper' on an installed appliance where the self-heal runs as LOCAL SERVICE (the 2-minute task): the cooperative stops
 * (`--stop` of the print worker / authority worker) run here, the task Stop+Disable / Enable+Start is the SYSTEM helper's
 * tasks.stop_writers / tasks.start_writers on the fixed names in its helper.json. 'tasks' when this process is elevated (the
 * attended setup): Register-EdgeServices.ps1 directly. 'none' on a developer tree / in tests.
 */
class EdgeWriterTaskControl
{
    /** Commands whose tasks keep running through a heal. */
    public const KEEP_RUNNING_COMMANDS = ['edge:local:heartbeat-loop', 'edge:local:serve', 'edge:local:self-heal'];

    /** Writers that take a cooperative stop request before their task is stopped. */
    private const COOPERATIVE_STOPS = [
        'edge:local:print-worker' => ['edge:local:print-worker', '--stop', '--stop-wait=20'],
        'edge:local:authority-worker' => ['edge:local:authority-worker', '--stop'],
    ];

    private Closure $exec;

    public function __construct(private readonly string $mode = 'none', private readonly ?string $planFile = null, ?Closure $exec = null,
        private readonly ?EdgeSelfHealHelperClient $helper = null)
    {
        $this->exec = $exec ?? static function (array $cmd, int $timeout): array {
            $p = new Process($cmd, base_path(), null, null, $timeout);
            try {
                $p->run();
            } catch (\Throwable $e) {
                return [124, $p->getOutput(), $e->getMessage()];
            }

            return [(int) $p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
        };
    }

    public static function fromConfig(): self
    {
        $configured = (string) config('edge.self_heal.writer_control', 'auto');
        $gw = EdgeApplianceLayout::gatewayDir();
        $plan = $gw !== null ? $gw . DIRECTORY_SEPARATOR . 'service-plan.json' : null;
        $mode = match ($configured) {
            'tasks' => 'tasks',
            'none' => 'none',
            'helper' => 'helper',
            default => ($plan !== null && is_file($plan) && DIRECTORY_SEPARATOR === '\\') ? (EdgeSystemTools::isElevated() ? 'tasks' : 'helper') : 'none',
        };

        return new self($mode, $plan, null, $mode === 'helper' ? EdgeSelfHealHelperClient::fromConfig() : null);
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /** @return array{ok: bool, detail: string, stopped: list<string>} */
    public function stop(): array
    {
        if ($this->mode === 'helper') {
            $this->cooperativeStops();
            $r = $this->requireHelper()->call('tasks.stop_writers', 240);

            return ['ok' => $r['ok'], 'detail' => $r['ok'] ? 'writers stopped and disabled (helper)' : 'helper tasks.stop_writers: ' . ($r['error'] ?? 'refused'),
                'stopped' => array_values(array_map('strval', (array) ($r['result']['stopped'] ?? [])))];
        }
        if ($this->mode !== 'tasks') {
            return ['ok' => true, 'detail' => 'no supervised tasks on this machine', 'stopped' => []];
        }
        $keep = $this->keepRunning();
        [$code, $out, $err] = ($this->exec)($this->command('Stop', $keep), 600);

        return ['ok' => $code === 0, 'detail' => $code === 0 ? 'writers stopped and disabled' : 'Register-EdgeServices Stop exited ' . $code . ': ' . mb_substr(trim($err !== '' ? $err : $out), 0, 200), 'stopped' => $this->writerNames()];
    }

    /** @return array{ok: bool, detail: string} */
    public function start(): array
    {
        if ($this->mode === 'helper') {
            $r = $this->requireHelper()->call('tasks.start_writers', 180);

            return ['ok' => $r['ok'], 'detail' => $r['ok'] ? 'writers enabled and started (helper)' : 'helper tasks.start_writers: ' . ($r['error'] ?? 'refused')];
        }
        if ($this->mode !== 'tasks') {
            return ['ok' => true, 'detail' => 'no supervised tasks on this machine'];
        }
        [$code, $out, $err] = ($this->exec)($this->command('Start', $this->keepRunning()), 300);

        return ['ok' => $code === 0, 'detail' => $code === 0 ? 'writers enabled and started' : 'Register-EdgeServices Start exited ' . $code . ': ' . mb_substr(trim($err !== '' ? $err : $out), 0, 200)];
    }

    /** The exact PowerShell invocation (argument array; never a secret). Public for the contract tests. */
    public function command(string $action, array $exclude): array
    {
        $script = base_path('scripts' . DIRECTORY_SEPARATOR . 'edge' . DIRECTORY_SEPARATOR . 'Register-EdgeServices.ps1');
        $cmd = ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $script,
            '-Action', $action, '-PlanFile', (string) $this->planFile, '-StopWaitSeconds', '20'];
        if ($exclude !== []) {
            $cmd[] = '-Exclude';
            $cmd[] = implode(',', $exclude);
        }

        return $cmd;
    }

    /** @return list<string> task names that keep running (heartbeat, web backends, gateway, self-heal) */
    public function keepRunning(): array
    {
        $plan = $this->plan();
        $keep = [EdgeSupervisionPlan::GATEWAY_TASK, EdgeSupervisionPlan::SELF_HEAL_TASK, EdgeSupervisionPlan::SELF_HEAL_HELPER_TASK];
        foreach ((array) ($plan['tasks'] ?? []) as $t) {
            if (in_array((string) ($t['artisan_command'] ?? ''), self::KEEP_RUNNING_COMMANDS, true)) {
                $keep[] = (string) $t['name'];
            }
        }

        return array_values(array_unique($keep));
    }

    /** @return list<string> */
    public function writerNames(): array
    {
        $keep = $this->keepRunning();

        return array_values(array_filter(array_map(fn ($t) => (string) ($t['name'] ?? ''), (array) ($this->plan()['tasks'] ?? [])), fn ($n) => $n !== '' && ! in_array($n, $keep, true)));
    }

    /**
     * Ask the workers that support it to finish their in-flight job and stop (same account; what Register-EdgeServices -Action Stop
     * does first). Best effort: the helper stops the tasks right after. Public for the contract tests.
     *
     * @return list<array> the commands run
     */
    public function cooperativeStops(): array
    {
        $writers = $this->writerNames();
        $run = [];
        foreach ((array) ($this->plan()['tasks'] ?? []) as $t) {
            $cmd = self::COOPERATIVE_STOPS[(string) ($t['artisan_command'] ?? '')] ?? null;
            if ($cmd !== null && in_array((string) ($t['name'] ?? ''), $writers, true)) {
                $argv = array_merge([PHP_BINARY, base_path('artisan')], $cmd);
                ($this->exec)($argv, 90);
                $run[] = $argv;
            }
        }

        return $run;
    }

    private function requireHelper(): EdgeSelfHealHelperClient
    {
        if ($this->helper === null) {
            throw new EdgeSelfHealHelperUnavailable('self-heal helper not configured for the writer tasks');
        }

        return $this->helper;
    }

    private function plan(): array
    {
        if ($this->planFile === null || ! is_file($this->planFile)) {
            return [];
        }
        $raw = (string) file_get_contents($this->planFile);
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;

        return json_decode($raw, true) ?: [];
    }
}
