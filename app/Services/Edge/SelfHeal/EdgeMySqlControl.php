<?php

namespace App\Services\Edge\SelfHeal;

/**
 * EDGE 0.9.1 SELF-HEAL — how the self-heal starts and stops the Branch Server's OWN MySQL.
 *
 *   service  EdgeWindowsServiceMySqlControl: the BingooEdgeMySQL Windows service (sc.exe), the appliance.
 *   process  EdgeProcessMySqlControl: a throwaway mysqld started as a plain process (rehearsal / LAB without elevation).
 *   none     EdgeNoMySqlControl: a developer tree — detection only, never a repair.
 */
interface EdgeMySqlControl
{
    public const RUNNING = 'running';
    public const STOPPED = 'stopped';
    public const PENDING = 'pending';
    public const MISSING = 'missing';
    public const UNKNOWN = 'unknown';

    public function mode(): string;

    /** running | stopped | pending | missing | unknown (the process/service, not whether it accepts connections). */
    public function state(): string;

    /** Start and wait until the TCP port accepts connections; true on success. */
    public function start(int $timeoutSeconds): bool;

    /** Stop and wait until the process is gone; true on success. */
    public function stop(int $timeoutSeconds): bool;

    /** While the data folder is being replaced, Windows must not restart the service on its own (sc failure actions). */
    public function suspendRecovery(): void;

    /** Put the restart-on-crash actions back (always called at the end of a heal, also after a failure). */
    public function restoreRecovery(): void;

    /** Are the restart-on-crash actions configured? null when unknown / not applicable. */
    public function recoveryConfigured(): ?bool;
}
