<?php

namespace App\Services\Edge\SelfHeal;

use Closure;
use Symfony\Component\Process\Process;

/**
 * EDGE 0.9.1 SELF-HEAL — the appliance's MySQL as the Windows service BingooEdgeMySQL, driven with sc.exe (the self-heal task runs
 * as SYSTEM; the wizard runs elevated). Only the service NAMED in the config is ever touched, and only a name that starts with
 * "BingooEdge" is accepted, so a shop's other MySQL (or a developer's Laragon) can never be stopped by mistake.
 *
 * The restart-on-crash actions (W3 "service recovery") are the ones Register-EdgeServices.ps1 sets; they are suspended while the
 * data folder is replaced (so Windows does not start mysqld on a half-built folder) and always put back.
 */
final class EdgeWindowsServiceMySqlControl implements EdgeMySqlControl
{
    /** sc failure: restart after 5 s, 10 s, 30 s; the failure count resets after a day. Same line as Register-EdgeServices.ps1. */
    public const FAILURE_RESET_SECONDS = 86400;
    public const FAILURE_ACTIONS = 'restart/5000/restart/10000/restart/30000';

    private Closure $exec;

    public function __construct(private readonly string $service, private readonly int $port, ?Closure $exec = null)
    {
        if (! preg_match('/^BingooEdge[A-Za-z0-9_]*$/', $service)) {
            throw new \RuntimeException("SELF_HEAL_UNSAFE_SERVICE: [{$service}] is not a Bingoo Edge service name - refusing to control it.");
        }
        $this->exec = $exec ?? static function (array $cmd, int $timeout): array {
            $p = new Process($cmd, null, null, null, $timeout);
            try {
                $p->run();
            } catch (\Throwable $e) {
                return [124, $p->getOutput(), $e->getMessage()];
            }

            return [(int) $p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
        };
    }

    public function mode(): string
    {
        return 'service';
    }

    public function state(): string
    {
        [$code, $out] = ($this->exec)([EdgeSystemTools::path('sc.exe'), 'queryex', $this->service], 20);
        if ($code === 1060 || str_contains($out, '1060')) {
            return self::MISSING;
        }
        if (! preg_match('/STATE\s*:\s*\d+\s+(\w+)/', $out, $m)) {
            return self::UNKNOWN;
        }

        return match (strtoupper($m[1])) {
            'RUNNING' => self::RUNNING,
            'STOPPED' => self::STOPPED,
            'START_PENDING', 'STOP_PENDING', 'CONTINUE_PENDING', 'PAUSE_PENDING' => self::PENDING,
            default => self::UNKNOWN,
        };
    }

    public function start(int $timeoutSeconds): bool
    {
        if ($this->state() === self::RUNNING && EdgeTcpProbe::open('127.0.0.1', $this->port)) {
            return true;
        }
        ($this->exec)([EdgeSystemTools::path('sc.exe'), 'start', $this->service], 30);

        return EdgeTcpProbe::waitOpen('127.0.0.1', $this->port, $timeoutSeconds, fn () => in_array($this->state(), [self::RUNNING, self::PENDING], true));
    }

    public function stop(int $timeoutSeconds): bool
    {
        $pid = $this->pid();
        if ($this->state() !== self::STOPPED) {
            ($this->exec)([EdgeSystemTools::path('sc.exe'), 'stop', $this->service], 30);
        }
        $deadline = time() + max(5, $timeoutSeconds);
        while (time() < $deadline) {
            if ($this->state() === self::STOPPED) {
                return EdgeTcpProbe::waitClosed('127.0.0.1', $this->port, 15);
            }
            usleep(500_000);
        }
        // A wedged mysqld (corrupt page, hung shutdown): end THIS service's process only, by its PID from the service manager.
        if ($pid !== null && $pid > 0) {
            ($this->exec)(['taskkill.exe', '/PID', (string) $pid, '/T', '/F'], 30);
            usleep(1_000_000);
        }

        return $this->state() === self::STOPPED && EdgeTcpProbe::waitClosed('127.0.0.1', $this->port, 15);
    }

    public function suspendRecovery(): void
    {
        ($this->exec)([EdgeSystemTools::path('sc.exe'), 'failure', $this->service, 'reset=', '0', 'actions=', ''], 20);
    }

    public function restoreRecovery(): void
    {
        ($this->exec)([EdgeSystemTools::path('sc.exe'), 'failure', $this->service, 'reset=', (string) self::FAILURE_RESET_SECONDS, 'actions=', self::FAILURE_ACTIONS], 20);
        ($this->exec)([EdgeSystemTools::path('sc.exe'), 'failureflag', $this->service, '1'], 20);
    }

    public function recoveryConfigured(): ?bool
    {
        [$code, $out] = ($this->exec)([EdgeSystemTools::path('sc.exe'), 'qfailure', $this->service], 20);
        if ($code !== 0) {
            return null;
        }

        return preg_match_all('/RESTART\b/i', $out) >= 1;
    }

    private function pid(): ?int
    {
        [, $out] = ($this->exec)([EdgeSystemTools::path('sc.exe'), 'queryex', $this->service], 20);

        return preg_match('/PID\s*:\s*(\d+)/', $out, $m) ? (int) $m[1] : null;
    }
}
