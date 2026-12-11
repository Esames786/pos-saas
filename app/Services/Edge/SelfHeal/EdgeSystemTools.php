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

    private static ?bool $elevated = null;

    /**
     * Does this process run with a High or System integrity level (an elevated administrator, or SYSTEM)? The attended setup does;
     * the scheduled self-heal (LOCAL SERVICE) and a UAC-filtered developer token do not. Cached for the process.
     */
    public static function isElevated(): bool
    {
        if (self::$elevated !== null) {
            return self::$elevated;
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return self::$elevated = function_exists('posix_geteuid') && posix_geteuid() === 0;
        }
        @exec(self::quoted('whoami.exe') . ' /groups /fo csv /nh 2>NUL', $out, $code);

        // S-1-16-12288 High Mandatory Level, S-1-16-16384 System Mandatory Level
        return self::$elevated = $code === 0 && preg_match('/"S-1-16-(12288|16384)"/', implode("\n", $out)) === 1;
    }
}
