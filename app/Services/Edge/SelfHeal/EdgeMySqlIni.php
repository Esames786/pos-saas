<?php

namespace App\Services\Edge\SelfHeal;

/**
 * EDGE 0.9.1 SELF-HEAL — a minimal, loss-free reader/editor of the Branch Server's MySQL option file (my.ini).
 *
 * Reads the [mysqld] / [server] / [mysqld-8.0] options the self-heal needs (basedir, datadir, port, log-error, binlog switches)
 * and applies the W6 DURABILITY lines without touching anything else: comments, order, sizes and line endings are kept; a line is
 * replaced in place when its value is wrong, missing lines are appended at the end of the [mysqld] section under one marker
 * comment. Sizes (innodb_buffer_pool_size, max_allowed_packet, ...) are never changed.
 *
 *   innodb_flush_log_at_trx_commit = 1        every commit reaches the redo log on disk
 *   innodb_doublewrite             = ON       torn-page protection (8.0.30 also accepts DETECT_AND_RECOVER, which is ON)
 *   innodb_flush_method            = unbuffered   (Windows only; the Windows default, written explicitly)
 *   skip-log-bin is KEPT; when a binary log is on (explicit log-bin, or no skip-log-bin = the 8.0 default) sync_binlog = 1.
 */
final class EdgeMySqlIni
{
    public const MARKER = '# Bingoo Edge 0.9.1 durability (self-heal W6) - keep these lines';

    private const SECTIONS = ['mysqld', 'server', 'mysqld-8.0'];

    /** @return array<string,string|true> option => value (true for a bare flag); keys normalised to lower case with '_' */
    public static function options(string $content): array
    {
        $out = [];
        $section = null;
        foreach (preg_split('/\r\n|\n|\r/', $content) ?: [] as $line) {
            $t = trim($line);
            if ($t === '' || $t[0] === '#' || $t[0] === ';' || $t[0] === '!') {
                continue;
            }
            if (preg_match('/^\[([^\]]+)\]/', $t, $m)) {
                $section = strtolower(trim($m[1]));
                continue;
            }
            if (! in_array($section, self::SECTIONS, true)) {
                continue;
            }
            [$key, $value] = self::split($t);
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * The durability verdict of the file (non-secret).
     *
     * @return array{ok: bool, has_mysqld_section: bool, binlog: string, lines: array<string,array{want: string, have: ?string, ok: bool}>}
     */
    public static function analyse(string $content, bool $windows = true): array
    {
        $opts = self::options($content);
        $lines = [];
        foreach (self::required($opts, $windows) as $key => $want) {
            $have = array_key_exists($key, $opts) ? ($opts[$key] === true ? 'ON' : (string) $opts[$key]) : null;
            $lines[$key] = ['want' => $want, 'have' => $have, 'ok' => self::satisfies($key, $have, $want)];
        }

        return [
            'ok' => self::hasMysqldSection($content) && ! in_array(false, array_column($lines, 'ok'), true),
            'has_mysqld_section' => self::hasMysqldSection($content),
            'binlog' => self::binlogMode($opts),
            'lines' => $lines,
        ];
    }

    /**
     * Rewrite the durability lines. Returns the new content and whether it changed. Never edits a file without a [mysqld] section
     * (that is not an Edge my.ini — refused with changed=false and an error).
     *
     * @return array{changed: bool, content: string, error: ?string, analysis: array}
     */
    public static function applyDurability(string $content, bool $windows = true): array
    {
        if (! self::hasMysqldSection($content)) {
            return ['changed' => false, 'content' => $content, 'error' => 'NO_MYSQLD_SECTION: the option file has no [mysqld] section.', 'analysis' => self::analyse($content, $windows)];
        }
        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
        $rows = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $trailingNewline = $rows !== [] && end($rows) === '';
        if ($trailingNewline) {
            array_pop($rows);
        }
        $required = self::required(self::options($content), $windows);
        $done = [];
        $section = null;
        $mysqldEnd = null;      // index after the last line of the FIRST [mysqld] section
        $firstMysqld = null;
        foreach ($rows as $i => $line) {
            $t = trim($line);
            if (preg_match('/^\[([^\]]+)\]/', $t, $m)) {
                if ($firstMysqld !== null && $mysqldEnd === null) {
                    $mysqldEnd = $i;
                }
                $section = strtolower(trim($m[1]));
                if ($section === 'mysqld' && $firstMysqld === null) {
                    $firstMysqld = $i;
                }
                continue;
            }
            if ($t === '' || $t[0] === '#' || $t[0] === ';' || ! in_array($section, self::SECTIONS, true)) {
                continue;
            }
            [$key, $value] = self::split($t);
            if (! array_key_exists($key, $required)) {
                continue;
            }
            $have = $value === true ? 'ON' : (string) $value;
            if (! self::satisfies($key, $have, $required[$key])) {
                $rows[$i] = self::render($key, $required[$key]);
            }
            $done[$key] = true;
        }
        $missing = array_diff_key($required, $done);
        if ($missing !== []) {
            $insert = [self::MARKER];
            foreach ($missing as $key => $want) {
                $insert[] = self::render($key, $want);
            }
            $at = $mysqldEnd ?? count($rows);
            // keep a blank line that separates the section from the next header below the inserted block
            while ($at > 0 && trim($rows[$at - 1]) === '' && $at - 1 > (int) $firstMysqld) {
                $at--;
            }
            array_splice($rows, $at, 0, $insert);
        }
        $new = implode($eol, $rows) . ($trailingNewline ? $eol : '');

        return ['changed' => $new !== $content, 'content' => $new, 'error' => null, 'analysis' => self::analyse($new, $windows)];
    }

    public static function hasMysqldSection(string $content): bool
    {
        return preg_match('/^\s*\[mysqld\]\s*$/mi', $content) === 1;
    }

    /** off (skip-log-bin), explicit (log-bin set), default (8.0 default = on). */
    public static function binlogMode(array $opts): string
    {
        foreach (['skip_log_bin', 'disable_log_bin'] as $k) {
            if (array_key_exists($k, $opts)) {
                return 'off';
            }
        }
        if (array_key_exists('log_bin', $opts)) {
            $v = $opts['log_bin'];

            return ($v === true || ! in_array(strtolower((string) $v), ['0', 'off'], true)) ? 'explicit' : 'off';
        }

        return 'default';
    }

    /** @return array<string,string> */
    private static function required(array $opts, bool $windows): array
    {
        $req = [
            'innodb_flush_log_at_trx_commit' => '1',
            'innodb_doublewrite' => 'ON',
        ];
        if ($windows) {
            $req['innodb_flush_method'] = 'unbuffered';
        }
        if (self::binlogMode($opts) === 'off') {
            $req['skip_log_bin'] = 'ON';
        } else {
            $req['sync_binlog'] = '1';
        }

        return $req;
    }

    private static function satisfies(string $key, ?string $have, string $want): bool
    {
        if ($have === null) {
            return false;
        }
        $h = strtolower(trim($have, " \t\"'"));

        return match ($key) {
            'innodb_doublewrite' => in_array($h, ['on', '1', 'true', 'detect_and_recover'], true),
            'skip_log_bin' => true,   // a bare flag
            default => $h === strtolower($want),
        };
    }

    private static function render(string $key, string $want): string
    {
        return match ($key) {
            'skip_log_bin' => 'skip-log-bin',
            default => $key . '=' . $want,
        };
    }

    /** @return array{0: string, 1: string|true} */
    private static function split(string $t): array
    {
        $t = preg_replace('/\s+#.*$/', '', $t) ?? $t;   // trailing comment
        if (str_contains($t, '=')) {
            [$k, $v] = explode('=', $t, 2);

            return [self::key($k), trim(trim($v), "\"'")];
        }

        return [self::key($t), true];
    }

    private static function key(string $k): string
    {
        $k = strtolower(trim($k));
        // MySQL accepts the loose- prefix and '-' / '_' interchangeably.
        $k = preg_replace('/^loose[-_]/', '', $k) ?? $k;

        return str_replace('-', '_', $k);
    }
}
