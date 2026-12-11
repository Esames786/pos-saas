<?php

namespace App\Services\Edge\SelfHeal;

/**
 * EDGE 0.9.1 SELF-HEAL — no control over MySQL (a developer tree, a test, an appliance whose my.ini is missing): the self-heal
 * still DETECTS (port, error log, integrity) but never stops, moves or re-initialises anything.
 */
final class EdgeNoMySqlControl implements EdgeMySqlControl
{
    public function __construct(private readonly int $port, private readonly string $reason = 'no MySQL control on this machine')
    {
    }

    public function mode(): string
    {
        return 'none';
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function state(): string
    {
        return EdgeTcpProbe::open('127.0.0.1', $this->port, 0.5) ? self::RUNNING : self::STOPPED;
    }

    public function start(int $timeoutSeconds): bool
    {
        return EdgeTcpProbe::open('127.0.0.1', $this->port, 0.5);
    }

    public function stop(int $timeoutSeconds): bool
    {
        return false;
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
}
