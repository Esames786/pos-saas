<?php

namespace App\Services\Edge\SelfHeal;

/**
 * EDGE 0.9.1 SELF-HEAL — find corruption / crash markers in mysqld's error log SINCE THE LAST SCAN (a cursor kept in the heal
 * state), so a marker from a crash the heal already repaired never triggers a second heal.
 *
 * crash  — InnoDB itself is inconsistent (lost writes, torn pages, an assertion, mysqld aborted): the WHOLE data folder is rebuilt.
 *          10 Dec 2026: "[ERROR] [MY-011971] [InnoDB] ... log sequence number ... is in the future!" then MY-013183 assertion.
 * table  — one table's files are missing/damaged while the server itself is fine: only the Edge schema is rebuilt (lighter path).
 *
 * Bounded: reads at most MAX_BYTES from the cursor (a first scan reads the last MAX_BYTES only); a log that shrank (rotated,
 * truncated, a new data folder) is read from its start. A FIRST scan (no cursor yet: the first run after the 0.9.1 install)
 * ignores markers older than FIRST_SCAN_MAX_AGE_SECONDS, so a crash repaired by hand weeks ago does not rebuild a healthy
 * database (that first run's CHECK TABLE still finds older damage).
 */
final class EdgeMySqlErrorLogScanner
{
    public const MAX_BYTES = 4 * 1024 * 1024;

    public const FIRST_SCAN_MAX_AGE_SECONDS = 86400;

    /** [kind, regex] — tested against [ERROR] / [System] / assertion lines only (warnings are not corruption). */
    public const MARKERS = [
        ['crash', '/MY-011971|log sequence number \d+ is in the future/i'],
        ['crash', '/MY-013183|Assertion failure/i'],
        ['crash', '/Database page corruption|page[^\n]{0,80}is corrupt|Corruption of an index tree|Data structure corruption/i'],
        ['crash', '/Your database may be corrupt|InnoDB:? .{0,40}(?:is|are) corrupted/i'],
        ['crash', '/mysqld got (?:exception|signal)/i'],
        ['crash', '/Missing MLOG_CHECKPOINT|redo log .{0,60}corrupt|Log scan aborted/i'],
        ['table', '/Tablespace .{0,200}(?:is missing|was not found|cannot be opened)|Cannot open datafile/i'],
        ['table', '/Table .{0,200}(?:is marked as crashed|doesn\'t exist in engine)|Incorrect information in file/i'],
    ];

    /**
     * @param  array{offset?: int, size?: int}|null  $cursor
     * @param  int|null  $now  unix time (tests); only used to age the markers of a first scan
     * @return array{findings: list<array{kind: string, line: string}>, crash: bool, table: bool, cursor: array{offset: int, size: int}, path: ?string, readable: bool}
     */
    public function scan(?string $path, ?array $cursor, ?int $now = null): array
    {
        $empty = ['findings' => [], 'crash' => false, 'table' => false, 'cursor' => ['offset' => 0, 'size' => 0], 'path' => $path, 'readable' => false];
        if ($path === null || ! is_file($path)) {
            return $empty;
        }
        clearstatcache(true, $path);
        $size = (int) @filesize($path);
        $offset = $cursor === null ? -1 : (int) ($cursor['offset'] ?? 0);
        if ($offset < 0) {
            $offset = max(0, $size - self::MAX_BYTES);   // first scan: the recent part only
        } elseif ($offset > $size) {
            $offset = 0;                                  // the log shrank (rotated / new data folder): read it from its start
        }
        if ($size - $offset > self::MAX_BYTES) {
            $offset = $size - self::MAX_BYTES;
        }
        $h = @fopen($path, 'rb');
        if ($h === false) {
            return ['cursor' => ['offset' => (int) ($cursor['offset'] ?? 0), 'size' => $size]] + $empty;
        }
        fseek($h, $offset);
        $chunk = (string) stream_get_contents($h, $size - $offset);
        fclose($h);

        $findings = [];
        $notBefore = $cursor === null ? ($now ?? time()) - self::FIRST_SCAN_MAX_AGE_SECONDS : null;
        $lineTime = null;   // the time of the last stamped line (InnoDB continuation lines carry none)
        foreach (preg_split('/\r\n|\n|\r/', $chunk) ?: [] as $line) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(\.\d+)?(Z|[+-]\d{2}:?\d{2})?/', $line, $ts)) {
                $lineTime = strtotime($ts[1] . 'T' . $ts[2] . ($ts[4] ?? '')) ?: $lineTime;
            }
            if ($notBefore !== null && $lineTime !== null && $lineTime < $notBefore) {
                continue;
            }
            if ($line === '' || ! preg_match('/\[ERROR\]|\[System\]|Assertion|got (?:exception|signal)|InnoDB:/i', $line)) {
                continue;
            }
            foreach (self::MARKERS as [$kind, $re]) {
                if (preg_match($re, $line)) {
                    $findings[] = ['kind' => $kind, 'line' => mb_substr(trim($line), 0, 300)];
                    break;
                }
            }
            if (count($findings) >= 20) {
                break;
            }
        }

        return [
            'findings' => $findings,
            'crash' => in_array('crash', array_column($findings, 'kind'), true),
            'table' => in_array('table', array_column($findings, 'kind'), true),
            'cursor' => ['offset' => $size, 'size' => $size],
            'path' => $path,
            'readable' => true,
        ];
    }

    /** A cursor at the CURRENT end of the log (after a heal: markers already handled are never read again). */
    public function endCursor(?string $path): array
    {
        if ($path === null || ! is_file($path)) {
            return ['offset' => 0, 'size' => 0];
        }
        clearstatcache(true, $path);
        $size = (int) @filesize($path);

        return ['offset' => $size, 'size' => $size];
    }
}
