<?php

namespace App\Services\Edge\SelfHeal;

use RuntimeException;

/**
 * EDGE 0.9.1 SELF-HEAL — a file holding a secret (the one-time MySQL --init-file, the new root password in selfheal.env), readable
 * only by SYSTEM, the Administrators group and the process that wrote it (SYSTEM on the appliance; the developer in a rehearsal,
 * so the throwaway mysqld can read its init file). Inheritance is removed with icacls BEFORE the secret is written: the file is
 * created empty, restricted, then filled. The secret never reaches a command line or a log.
 */
final class EdgeSecretFile
{
    private static ?string $mySid = null;

    /** Create $path restricted, then write $content (no BOM, no newline added). */
    public static function write(string $path, string $content): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('SELF_HEAL_SECRET_DIR: cannot create ' . $dir);
        }
        if (@file_put_contents($path, '') === false) {
            throw new RuntimeException('SELF_HEAL_SECRET_FILE: cannot create ' . $path);
        }
        self::restrict($path);
        // write into the restricted file in place (a temp + rename would inherit the directory ACL again)
        $h = @fopen($path, 'wb');
        if ($h === false) {
            throw new RuntimeException('SELF_HEAL_SECRET_FILE: cannot open ' . $path);
        }
        try {
            fwrite($h, $content);
            fflush($h);
            if (function_exists('fsync')) {
                @fsync($h);
            }
        } finally {
            fclose($h);
        }
    }

    public static function delete(?string $path): void
    {
        if ($path === null || ! is_file($path)) {
            return;
        }
        // overwrite before unlinking (a deleted file's clusters can be read back on a stolen disk)
        $size = (int) @filesize($path);
        if ($size > 0 && ($h = @fopen($path, 'r+b')) !== false) {
            fwrite($h, str_repeat("\0", $size));
            fflush($h);
            fclose($h);
        }
        @unlink($path);
    }

    /** SYSTEM + Administrators + the current identity only (Windows); 0600 elsewhere. Best effort, never throws. */
    public static function restrict(string $path): bool
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return @chmod($path, 0600);
        }
        $grants = ['*S-1-5-18:F', '*S-1-5-32-544:F'];
        $me = self::currentSid();
        if ($me !== null && ! in_array($me, ['S-1-5-18'], true)) {
            $grants[] = '*' . $me . ':F';
        }
        $cmd = EdgeSystemTools::quoted('icacls.exe') . ' ' . escapeshellarg($path) . ' /inheritance:r /grant:r ' . implode(' ', $grants) . ' 2>&1';
        @exec($cmd, $out, $code);

        return $code === 0;
    }

    public static function currentSid(): ?string
    {
        if (self::$mySid !== null) {
            return self::$mySid;
        }
        @exec(EdgeSystemTools::quoted('whoami.exe') . ' /user /fo csv /nh 2>NUL', $out, $code);
        if ($code === 0 && isset($out[0]) && preg_match('/"(S-1-[0-9-]+)"/', $out[0], $m)) {
            return self::$mySid = $m[1];
        }

        return null;
    }

    /** Read KEY=value lines (for selfheal.env); the values are returned to the caller only, never logged. */
    public static function readEnv(string $path): array
    {
        $out = [];
        foreach (@file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $m)) {
                $out[$m[1]] = $m[2];
            }
        }

        return $out;
    }
}
