<?php

namespace App\Services\Edge\SelfHeal;

/**
 * EDGE 0.9.1 SELF-HEAL — Windows tools (sc, icacls, whoami, taskkill, reg) by their absolute System32 path. The self-heal runs as
 * SYSTEM: a tool found through PATH could be a planted copy, or (on a developer machine) Git's coreutils `whoami`, which does not
 * know `/user`. Falls back to the bare name only when System32 is not where Windows says it is.
 */
final class EdgeSystemTools
{
    public static function path(string $exe): string
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return $exe;
        }
        $root = (string) (getenv('SystemRoot') ?: getenv('windir') ?: 'C:\\Windows');
        $full = rtrim($root, '\\/') . '\\System32\\' . $exe;

        return is_file($full) ? $full : $exe;
    }

    /** The path quoted for a cmd.exe command line (exec()). */
    public static function quoted(string $exe): string
    {
        return '"' . self::path($exe) . '"';
    }
}
