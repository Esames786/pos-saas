<?php

namespace App\Services\Edge\SelfHeal;

use App\Services\Edge\EdgeBackupKeyProvider;
use App\Support\EdgeApplianceLayout;
use App\Support\EdgeRuntime;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL (W3 step 8) — the LAST VERIFIED Cloud configuration snapshot, kept on disk so a database rebuilt with NO
 * internet still gets its menu, users, roles, printers, tables and terminals back.
 *
 * Every time the appliance imports a Cloud bootstrap (edge:local:bootstrap-pull / bootstrap-import) or applies a newer config
 * revision (the standby refresh), the package it has just VERIFIED (manifest + every section hash, binding, scoping — all checked by
 * the importer before this is called) is sealed here:
 *
 *   <data_root>/snapshots/edge-snapshot-<YmdHis>-r<revision>-<rand>.enc     (newest KEEP files kept)
 *
 * Same envelope crypto as EdgeBackupService: a random data key encrypts the payload (AES-256-GCM), the branch RECOVERY key wraps
 * the data key — so a snapshot stays readable after the database (and APP_KEY) are gone. Written temp-first, read back and verified,
 * then renamed. Keeping a snapshot never fails the import that produced it (a failure is logged and the import stands).
 * The stock baseline is not in a config package: the offline heal gets it from the own-data restore (backup).
 */
class EdgeKeptSnapshotStore
{
    public const FORMAT = 'edge-kept-snapshot-v1';
    private const CIPHER = 'aes-256-gcm';

    public function __construct(private readonly EdgeBackupKeyProvider $keys, private readonly ?string $dir = null)
    {
    }

    public function directory(): string
    {
        if ($this->dir !== null && $this->dir !== '') {
            return rtrim($this->dir, "/\\");
        }
        $configured = (string) (config('edge.self_heal.snapshot_dir') ?? '');
        if ($configured !== '') {
            return rtrim($configured, "/\\");
        }
        $root = EdgeApplianceLayout::dataRoot();
        if ($root !== null) {
            return $root . DIRECTORY_SEPARATOR . 'snapshots';
        }

        // a developer tree: never inside the working copy while the test suites import packages all day
        return app()->runningUnitTests() ? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'edge-snapshots-tests' : storage_path('app' . DIRECTORY_SEPARATOR . 'edge-snapshots');
    }

    public function keepCount(): int
    {
        return max(1, (int) config('edge.self_heal.keep_snapshots', 2));
    }

    /**
     * Seal a VERIFIED package. Never throws; returns the kept file's description, or null when nothing was kept (not a Branch
     * Server, switched off, no recovery key, not a package, or the same package is already the newest kept one).
     */
    public function keep(array $package, string $source): ?array
    {
        try {
            if (! EdgeRuntime::isBranchServer() || ! (bool) config('edge.self_heal.keep_snapshot_enabled', true)) {
                return null;
            }
            $manifest = $package['manifest'] ?? null;
            $sections = $package['sections'] ?? null;
            if (! is_array($manifest) || ! is_array($sections) || ($manifest['manifest_hash'] ?? '') === '') {
                return null;
            }
            try {
                $this->keys->wrappingKey();   // the current key must exist (currentKeyId() alone never fails)
            } catch (Throwable) {
                return null;   // no recovery key yet (before pairing): nothing can be sealed - quietly, this runs on every refresh
            }
            $summary = self::summary($manifest);
            $newest = $this->listing()[0] ?? null;
            if ($newest !== null && ($newest['manifest_hash'] ?? null) === $summary['manifest_hash']) {
                return null;   // already the newest kept snapshot
            }
            // A config revision can change every few minutes (table occupancy in the watermark): seal at most one refresh per
            // interval. A first bootstrap is always kept.
            $minMinutes = max(0, (int) config('edge.self_heal.keep_snapshot_min_minutes', 30));
            if ($source !== 'bootstrap' && $newest !== null && $minMinutes > 0 && (int) @filemtime($newest['file']) > time() - $minMinutes * 60) {
                return null;
            }
            $dir = $this->directory();
            if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
                throw new \RuntimeException('cannot create ' . $dir);
            }
            $body = json_encode(['manifest' => $manifest, 'sections' => $sections], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $dek = random_bytes(32);
            $keyId = $this->keys->currentKeyId();
            $envelope = [
                'format_version' => self::FORMAT,
                'kept_at' => now()->toIso8601String(),
                'source' => mb_substr($source, 0, 40),
                'manifest' => $summary,
                'checksum' => hash('sha256', $body),
                'key_id' => $keyId,
                'wrapped_dek' => (new Encrypter($this->keys->wrappingKey($keyId), self::CIPHER))->encryptString(base64_encode($dek)),
                'payload' => (new Encrypter($dek, self::CIPHER))->encryptString($body),
            ];
            $name = 'edge-snapshot-' . now()->format('YmdHis') . '-r' . (int) ($summary['config_revision'] ?? 0) . '-' . bin2hex(random_bytes(3)) . '.enc';
            $final = $dir . DIRECTORY_SEPARATOR . $name;
            $tmp = $final . '.tmp';
            $h = fopen($tmp, 'wb');
            fwrite($h, json_encode($envelope, JSON_UNESCAPED_SLASHES));
            fflush($h);
            if (function_exists('fsync')) {
                @fsync($h);
            }
            fclose($h);
            $this->open($tmp);   // read back + verify before it can be used
            if (! @rename($tmp, $final)) {
                @unlink($tmp);
                throw new \RuntimeException('cannot promote ' . $final);
            }
            $this->prune();

            return ['file' => $final, 'config_revision' => $summary['config_revision'], 'snapshot_uuid' => $summary['snapshot_uuid'], 'source' => $source];
        } catch (Throwable $e) {
            Log::warning('[edge-selfheal] could not keep the verified Cloud snapshot (the import itself stands)', ['error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /**
     * The newest kept snapshot that decrypts and verifies (older ones are tried when the newest is damaged).
     *
     * @return array{package: array{manifest: array, sections: array}, file: string, kept_at: ?string, source: ?string, config_revision: ?int}|null
     */
    public function latest(): ?array
    {
        foreach ($this->listing() as $row) {
            try {
                $doc = $this->open($row['file']);

                return ['package' => $doc['package'], 'file' => $row['file'], 'kept_at' => $doc['kept_at'], 'source' => $doc['source'], 'config_revision' => $doc['config_revision']];
            } catch (Throwable $e) {
                Log::warning('[edge-selfheal] a kept snapshot does not verify; trying an older one', ['file' => basename($row['file']), 'error' => mb_substr($e->getMessage(), 0, 160)]);
            }
        }

        return null;
    }

    /**
     * Every kept snapshot that decrypts and verifies, newest first (the offline heal tries them in turn).
     *
     * @return list<array{package: array, file: string, kept_at: ?string, source: ?string, config_revision: ?int}>
     */
    public function candidates(): array
    {
        $out = [];
        foreach ($this->listing() as $row) {
            try {
                $doc = $this->open($row['file']);
                $out[] = ['package' => $doc['package'], 'file' => $row['file'], 'kept_at' => $doc['kept_at'], 'source' => $doc['source'], 'config_revision' => $doc['config_revision']];
            } catch (Throwable $e) {
                Log::warning('[edge-selfheal] a kept snapshot does not verify', ['file' => basename($row['file']), 'error' => mb_substr($e->getMessage(), 0, 160)]);
            }
        }

        return $out;
    }

    /** @return list<array{file: string, size: int, kept_at: ?string, config_revision: ?int, snapshot_uuid: ?string, manifest_hash: ?string}> newest first, non-secret */
    public function listing(): array
    {
        $files = glob($this->directory() . DIRECTORY_SEPARATOR . 'edge-snapshot-*.enc') ?: [];
        rsort($files, SORT_STRING);
        $out = [];
        foreach ($files as $f) {
            $env = json_decode((string) @file_get_contents($f), true);
            $out[] = ['file' => $f, 'size' => (int) @filesize($f), 'kept_at' => is_array($env) ? ($env['kept_at'] ?? null) : null,
                'config_revision' => is_array($env) && isset($env['manifest']['config_revision']) ? (int) $env['manifest']['config_revision'] : null,
                'snapshot_uuid' => is_array($env) ? ($env['manifest']['snapshot_uuid'] ?? null) : null,
                'manifest_hash' => is_array($env) ? ($env['manifest']['manifest_hash'] ?? null) : null];
        }

        return $out;
    }

    /** @return array{package: array, kept_at: ?string, source: ?string, config_revision: ?int} */
    public function open(string $file): array
    {
        $env = json_decode((string) @file_get_contents($file), true);
        if (! is_array($env) || ($env['format_version'] ?? null) !== self::FORMAT) {
            throw new \RuntimeException('SNAPSHOT_UNSUPPORTED: not a kept snapshot');
        }
        try {
            $dek = base64_decode((new Encrypter($this->keys->wrappingKey((string) ($env['key_id'] ?? '')), self::CIPHER))->decryptString((string) $env['wrapped_dek']), true);
            if ($dek === false || strlen($dek) !== 32) {
                throw new \RuntimeException('bad data key');
            }
            $body = (new Encrypter($dek, self::CIPHER))->decryptString((string) $env['payload']);
        } catch (Throwable) {
            throw new \RuntimeException('SNAPSHOT_CORRUPT: the kept snapshot could not be decrypted (damaged, or another recovery key).');
        }
        if (! hash_equals((string) ($env['checksum'] ?? ''), hash('sha256', $body))) {
            throw new \RuntimeException('SNAPSHOT_INTEGRITY: the kept snapshot checksum does not match.');
        }
        $package = json_decode($body, true);
        if (! is_array($package) || ! is_array($package['manifest'] ?? null) || ! is_array($package['sections'] ?? null)) {
            throw new \RuntimeException('SNAPSHOT_INTEGRITY: the kept snapshot is not a package.');
        }

        return ['package' => $package, 'kept_at' => $env['kept_at'] ?? null, 'source' => $env['source'] ?? null,
            'config_revision' => isset($env['manifest']['config_revision']) ? (int) $env['manifest']['config_revision'] : null];
    }

    private function prune(): void
    {
        $files = glob($this->directory() . DIRECTORY_SEPARATOR . 'edge-snapshot-*.enc') ?: [];
        rsort($files, SORT_STRING);
        foreach (array_slice($files, $this->keepCount()) as $old) {
            @unlink($old);
        }
        foreach (glob($this->directory() . DIRECTORY_SEPARATOR . 'edge-snapshot-*.tmp') ?: [] as $stale) {
            if (@filemtime($stale) < time() - 3600) {
                @unlink($stale);
            }
        }
    }

    private static function summary(array $manifest): array
    {
        return [
            'snapshot_uuid' => isset($manifest['snapshot_uuid']) ? (string) $manifest['snapshot_uuid'] : null,
            'manifest_hash' => (string) ($manifest['manifest_hash'] ?? ''),
            'config_revision' => isset($manifest['config_revision']) ? (int) $manifest['config_revision'] : null,
            'schema_version' => isset($manifest['schema_version']) ? (string) $manifest['schema_version'] : null,
            'tenant_id' => isset($manifest['tenant_id']) ? (int) $manifest['tenant_id'] : null,
            'branch_id' => isset($manifest['branch_id']) ? (int) $manifest['branch_id'] : null,
        ];
    }
}
