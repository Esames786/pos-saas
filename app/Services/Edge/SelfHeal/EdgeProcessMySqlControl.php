<?php

namespace App\Services\Edge\SelfHeal;

use RuntimeException;

/**
 * EDGE 0.9.1 SELF-HEAL — a mysqld run as a PLAIN PROCESS (no Windows service): the real-mysqld rehearsal and a LAB box without
 * elevation. It starts `mysqld --defaults-file=<my.ini>` directly (no shell). On Windows MySQL 8 that process is the monitor, which
 * runs the server as its child ("starting as process <child>" in the error log), so stop() kills ONLY that PID and its tree
 * (taskkill /PID <pid> /T /F) — never by image name, so another mysqld on the machine is never touched.
 */
final class EdgeProcessMySqlControl implements EdgeMySqlControl
{
    /** @var resource|null */
    private $proc = null;

    private ?int $pid = null;

    public function __construct(private readonly EdgeMySqlInstance $instance, private readonly ?string $stdoutLog = null)
    {
    }

    public function mode(): string
    {
        return 'process';
    }

    public function pid(): ?int
    {
        return $this->pid;
    }

    public function state(): string
    {
        if ($this->alive()) {
            return self::RUNNING;
        }

        return EdgeTcpProbe::open('127.0.0.1', $this->instance->port, 0.3) ? self::UNKNOWN : self::STOPPED;
    }

    public function start(int $timeoutSeconds): bool
    {
        if ($this->alive() && EdgeTcpProbe::open('127.0.0.1', $this->instance->port)) {
            return true;
        }
        if (EdgeTcpProbe::open('127.0.0.1', $this->instance->port, 0.3)) {
            throw new RuntimeException('SELF_HEAL_PORT_BUSY: another process already listens on ' . $this->instance->port . '.');
        }
        $this->release();
        $log = $this->stdoutLog ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'edge-selfheal-mysqld-' . $this->instance->port . '.out');
        $spec = [0 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
        $cmd = [$this->instance->mysqldExe(), '--defaults-file=' . $this->instance->iniPath];
        $proc = proc_open($cmd, $spec, $pipes, null, null, ['bypass_shell' => true]);
        if (! is_resource($proc)) {
            throw new RuntimeException('SELF_HEAL_MYSQLD_START: could not start ' . $this->instance->mysqldExe() . '.');
        }
        $this->proc = $proc;
        $this->pid = (int) (proc_get_status($proc)['pid'] ?? 0) ?: null;

        return EdgeTcpProbe::waitOpen('127.0.0.1', $this->instance->port, $timeoutSeconds, fn () => $this->alive());
    }

    public function stop(int $timeoutSeconds): bool
    {
        if ($this->pid !== null && $this->alive()) {
            if (DIRECTORY_SEPARATOR === '\\') {
                @exec(EdgeSystemTools::quoted('taskkill.exe') . ' /PID ' . (int) $this->pid . ' /T /F 2>NUL');
            } else {
                @posix_kill($this->pid, 9);
            }
        }
        $deadline = microtime(true) + max(2, $timeoutSeconds);
        while ($this->alive() && microtime(true) < $deadline) {
            usleep(200_000);
        }
        $this->release();

        return EdgeTcpProbe::waitClosed('127.0.0.1', $this->instance->port, max(2, $timeoutSeconds));
    }

    public function suspendRecovery(): void
    {
    }

    public function restoreRecovery(): void
    {
    }

    public function recoveryConfigured(): ?bool
    {
        return null;
    }

    private function alive(): bool
    {
        if (! is_resource($this->proc)) {
            return false;
        }

        return (bool) (proc_get_status($this->proc)['running'] ?? false);
    }

    private function release(): void
    {
        if (is_resource($this->proc) && ! $this->alive()) {
            proc_close($this->proc);    // returns at once: the process has exited
        }
        if (! $this->alive()) {
            $this->proc = null;
        }
    }

    public function __destruct()
    {
        // Never leave a throwaway mysqld behind (and never block PHP's shutdown in proc_close on a live child).
        if ($this->alive()) {
            $this->stop(10);
        }
    }
}
