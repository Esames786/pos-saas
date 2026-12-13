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
     * Is this process an elevated administrator or SYSTEM? The attended setup is; the scheduled self-heal (LOCAL SERVICE) and a
     * UAC-filtered developer token are not. Cached for the process.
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

        return self::$elevated = $code === 0 && self::elevatedFromWhoamiGroups(implode("\n", $out));
    }

    /**
     * Decide from `whoami /groups /fo csv /nh` output. Both must hold:
     *  - integrity High (S-1-16-12288) or System (S-1-16-16384), and
     *  - membership of BUILTIN\Administrators (S-1-5-32-544).
     * LOCAL SERVICE runs at System integrity but is NOT in Administrators: integrity alone sent the 2-minute self-heal down the
     * direct sc.exe / rename path, which Windows refuses, instead of asking the SYSTEM helper. SIDs are never translated, so this
     * holds on every Windows language. A UAC-filtered administrator lists S-1-5-32-544 (deny only) but runs at Medium integrity.
     */
    public static function elevatedFromWhoamiGroups(string $csv): bool
    {
        return preg_match('/"S-1-16-(12288|16384)"/', $csv) === 1
            && preg_match('/"S-1-5-32-544"/', $csv) === 1;
    }
}
