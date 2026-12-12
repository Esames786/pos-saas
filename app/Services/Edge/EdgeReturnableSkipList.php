<?php

namespace App\Services\Edge;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * EDGE 0.9.3 — the Online sales the returns copy could NOT store (one bad bill never blocks the rest any more).
 *
 *   <state dir>/returnable-skipped.json   {"ids": {"<cloud sale id>": {"error": "...", "at": "..."}}, "full_due_at": "..."}
 *
 * A delta package only resends a sale when it changes, so a skipped sale is picked up by a FULL package: the first one an hour
 * after the first skip, then every 6 hours while any sale is still skipped (12 MB a few times a day, never every 20 seconds).
 * The file is removed as soon as nothing is skipped. It never fails a refresh: an unreadable or unwritable file is ignored.
 */
final class EdgeReturnableSkipList
{
    public const FILE = 'returnable-skipped.json';
    public const FIRST_RETRY_MINUTES = 60;
    public const RETRY_HOURS = 6;

    public function __construct(private readonly ?string $dir = null)
    {
    }

    public function path(): string
    {
        return (new EdgeAuthorityStateFile($this->dir))->directory() . DIRECTORY_SEPARATOR . self::FILE;
    }

    /** @return array{ids: array<int, array{error: string, at: string}>, full_due_at: ?string} */
    public function read(): array
    {
        $empty = ['ids' => [], 'full_due_at' => null];
        try {
            $path = $this->path();
            if (! is_file($path)) {
                return $empty;
            }
            $doc = json_decode((string) file_get_contents($path), true);
            if (! is_array($doc) || ! is_array($doc['ids'] ?? null)) {
                return $empty;
            }
            $ids = [];
            foreach ($doc['ids'] as $id => $row) {
                if ((int) $id > 0) {
                    $ids[(int) $id] = ['error' => (string) ($row['error'] ?? ''), 'at' => (string) ($row['at'] ?? '')];
                }
            }

            return ['ids' => $ids, 'full_due_at' => is_string($doc['full_due_at'] ?? null) ? $doc['full_due_at'] : null];
        } catch (Throwable) {
            return $empty;
        }
    }

    public function count(): int
    {
        return count($this->read()['ids']);
    }

    /** True when a skipped sale waits AND its next full package is due: the client then sends no cursor. */
    public function fullPullDue(): bool
    {
        $doc = $this->read();
        if ($doc['ids'] === [] || $doc['full_due_at'] === null) {
            return false;
        }
        try {
            return now()->greaterThanOrEqualTo(Carbon::parse($doc['full_due_at']));
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * After a package was stored. $skipped = [cloud sale id => error]; $stored = the cloud sale ids stored by this package.
     * A full package IS the population, so its skips replace the list; a delta adds its skips and clears what it stored.
     */
    public function record(string $mode, array $skipped, array $stored): void
    {
        try {
            $old = $this->read();
            $ids = $mode === EdgeReturnableSaleCacheService::MODE_FULL ? [] : $old['ids'];
            foreach ($stored as $id) {
                unset($ids[(int) $id]);
            }
            $at = now()->toIso8601String();
            foreach ($skipped as $id => $error) {
                $ids[(int) $id] = ['error' => mb_substr((string) $error, 0, 300), 'at' => $at];
            }
            $path = $this->path();
            if ($ids === []) {
                if (is_file($path)) {
                    @unlink($path);
                }

                return;
            }
            $due = match (true) {
                $old['ids'] === [] || $old['full_due_at'] === null => now()->addMinutes(self::FIRST_RETRY_MINUTES), // first skip
                $mode === EdgeReturnableSaleCacheService::MODE_FULL => now()->addHours(self::RETRY_HOURS), // a retry still skipped
                default => Carbon::parse($old['full_due_at']), // a delta keeps the planned retry
            };
            ksort($ids);
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $tmp = $path . '.tmp';
            if (file_put_contents($tmp, json_encode(['ids' => $ids, 'full_due_at' => $due->toIso8601String()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false || ! @rename($tmp, $path)) {
                @unlink($tmp);
                Log::warning('Returnable skip list could not be written.', ['path' => $path]);
            }
        } catch (Throwable $e) {
            Log::warning('Returnable skip list could not be updated.', ['error' => $e->getMessage()]);
        }
    }
}
