<?php

namespace App\Services\Edge\SelfHeal;

/** EDGE 0.9.1 SELF-HEAL — bounded TCP probes (never a byte written). */
final class EdgeTcpProbe
{
    public static function open(string $host, int $port, float $timeout = 0.5): bool
    {
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (is_resource($fp)) {
            fclose($fp);

            return true;
        }

        return false;
    }

    /** Poll until the port is open (true) or the deadline passes (false). */
    public static function waitOpen(string $host, int $port, int $timeoutSeconds, ?callable $alive = null): bool
    {
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        do {
            if (self::open($host, $port)) {
                return true;
            }
            if ($alive !== null && ! $alive()) {
                return false;   // the process died while starting: no point waiting out the deadline
            }
            usleep(500_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public static function waitClosed(string $host, int $port, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        do {
            if (! self::open($host, $port, 0.3)) {
                return true;
            }
            usleep(500_000);
        } while (microtime(true) < $deadline);

        return false;
    }
}
