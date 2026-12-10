<?php

namespace App\Services\Edge;

use App\Services\Edge\SelfHeal\EdgeJournal;
use App\Services\Edge\SelfHeal\EdgeTolerantTableReader;
use App\Support\EdgeRuntime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * OFFLINE EDGE PRODUCTIZATION — the appliance's encrypted local BACKUP authority (portable across machine loss).
 *
 * Captures a CONSISTENT logical snapshot (one REPEATABLE-READ transaction) of the appliance's RECOVERABLE
 * local state, checksums it, encrypts it, writes it temp-first, verifies it reads back, atomically promotes
 * it, audit-logs it, and prunes to a rolling window (never below the last known-good). A single-writer lock
 * means two overlapping runs never corrupt a backup. Read-only; never blocks a sale.
 *
 * PORTABILITY: a backup is NOT encrypted with APP_KEY. Each backup carries a random data-encryption key (DEK)
 * that encrypts the payload; the DEK is wrapped by the recovery key resolved through EdgeBackupKeyProvider —
 * a key provisioned per branch from the Cloud recovery authority and recoverable on a REPLACEMENT machine
 * independently of the dead appliance. The backup stamps the key_id it was wrapped under, so keys rotate and
 * older backups stay recoverable; an unknown/revoked key_id fails closed (never a plaintext fallback).
 *
 * What is captured (recoverable, NOT re-derivable from Cloud): the binding, local users, local sales, the
 * sync OUTBOX (un-synced sales), the operational baseline, and the cutover audit. The config catalog
 * (products/…) is excluded — a replacement box re-derives it from the Cloud bootstrap BEFORE restore.
 *
 * 0.9.1 SELF-HEAL (10 Dec 2026, a local InnoDB table broke and the hourly backup died reading it):
 *  - the snapshot reads TABLE BY TABLE (EdgeTolerantTableReader): one unreadable table is skipped and recorded
 *    (`unreadable_tables` in the manifest, audit status `partial`), the rest is still backed up; a non-transient read
 *    failure writes the K5 heal request `<state dir>/heal.request` so the self-heal looks at the database;
 *  - prune never deletes the newest COMPLETE backup (a run of partial backups cannot push the last good one out);
 *  - after the backup, the K6 journal is maintained (seeded/re-seeded from the DB when needed, compacted when due) —
 *    best-effort, never fails the backup.
 */
class EdgeBackupService
{
    public const FORMAT = 'edge-backup-v2';
    public const CONN = 'tenant';

    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PARTIAL = 'partial';

    /** The K5 heal request file name inside EdgeAuthorityStateFile::directory(). */
    public const HEAL_REQUEST_FILE = 'heal.request';

    /**
     * Tables backed up only PARTLY: [column, value] — the rows the appliance itself created. Cloud-derived rows of the
     * same table come back from the bootstrap/config refresh and are neither captured nor deleted by a restore.
     */
    public const TABLE_FILTERS = [
        'customers' => ['edge_origin', 'local'],          // PHASE 4 offline add-customer (customer_uuid identity)
        'customer_addresses' => ['edge_origin', 'local'], // addresses added at the till (address_uuid identity)
    ];

    /**
     * Recoverable local-state tables, PARENTS-BEFORE-CHILDREN for a clean FK-coherent restore.
     * Coverage decided by the state census (docs/design/EDGE_BACKUP_STATE_CENSUS.md): anything whose loss
     * could change money, stock, shift, dine-in/table, KOT, printing correctness, or exactly-once behaviour
     * is captured. Config catalog (products/tables/printers/…) is excluded — re-derivable from Cloud
     * bootstrap. Ephemeral worker/audit state (print worker lease, auth audit, consumed assertions, the
     * backup log itself) is excluded — safely rebuilt.
     */
    public const TABLES = [
        'edge_local_meta',
        'edge_local_user_credentials',
        // 0.9.1: appliance-written rows the census had missed (docs/design/EDGE_BACKUP_STATE_CENSUS.md).
        'customers',                       // local-origin rows only (TABLE_FILTERS) — parent of sales_orders.customer_id
        'customer_addresses',              // local-origin rows only (TABLE_FILTERS)
        'manager_approvals',               // offline manager approvals — parent of sales_orders / lines / cancellations
        'shifts',                          // money: open shift + cash reconciliation
        'cash_count_lines',                // money: shift-close denomination count (source = the shift)
        'restaurant_table_sessions',       // dine-in: active table sessions
        'edge_local_table_reservations',   // dine-in: table reservations (+ customer carry-over)
        'sales_orders',                    // sales incl. held/draft (status='held', is_draft)
        'sales_order_lines',
        'sale_payments',
        'kot_batches',                     // KOT state (reprint correctness)
        'kot_batch_lines',
        'sales_order_line_cancellations',  // KOT item cancellations (after kot_batches + lines; manager approval + reason)
        'print_jobs',                      // local print queue + printed history (no duplicate print)
        'edge_local_print_deliveries',     // Edge print delivery state
        'edge_operational_stock_baselines',
        'edge_operational_stock_balances',
        'edge_operational_stock_movements',
        'edge_baseline_cutovers',
        'edge_sync_outbox',                // pending/leased/acknowledged/failed_permanent (sales AND F1 return events)
        // F1 SALES RETURNS: the local return documents (money + returned_quantity truth), and the returnable-sale
        // warm cache (shadow Cloud sales the appliance may still be returning against).
        'sales_returns',
        'sales_return_lines',
        'edge_returnable_sales',
        'edge_returnable_sale_lines',
        // F2 — the supplier-finance projection and the appliance's pending supplier-finance events (exact bytes / hash).
        'edge_supplier_finance_suppliers',
        'edge_supplier_finance_bills',
        'edge_supplier_finance_cash_bank_accounts',
        'edge_supplier_finance_accounts',
        'edge_supplier_finance_ledger_entries',
        'edge_supplier_finance_applied_events',
        'edge_local_supplier_finance_events',
        'edge_local_supplier_finance_effects',
        // F3 — the purchase-return projection and the appliance's pending purchase-return events.
        'edge_purchase_return_grns',
        'edge_purchase_return_grn_lines',
        'edge_purchase_return_applied_events',
        'edge_local_purchase_return_events',
        'edge_local_purchase_return_lines',
    ];

    public function __construct(private readonly EdgeBackupKeyProvider $keys)
    {
    }

    /** Create an encrypted backup and return its audit row. */
    public function backup(): object
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new RuntimeException('BACKUP_NOT_BRANCH_SERVER: appliance backup runs only on a Branch Server.');
        }

        $dir = $this->dir();
        $lock = $this->acquireLock($dir); // single writer — a concurrent run defers rather than corrupts
        try {
            $startedAt = now();
            $read = $this->snapshot();
            $tables = $read['tables'];
            $counts = $read['counts'];
            $unreadable = $read['unreadable'];
            if ($read['corruption'] !== []) {
                // K5: a table the database could not read is a reason to look at it — the self-heal decides.
                $this->requestHeal('BACKUP_TABLE_UNREADABLE: ' . implode(', ', $read['corruption']), $unreadable);
            }
            $binding = $this->binding($tables);
            $checksum = hash('sha256', json_encode($tables));

            $payload = [
                'format_version' => self::FORMAT,
                'software_version' => (string) config('edge.app_version'),
                'schema_generation' => (string) config('edge.config_schema'),
                'created_at' => $startedAt->toIso8601String(),
                'binding' => $binding,
                'checksum' => $checksum,
                'table_counts' => $counts,
                // 0.9.1: what could NOT be read (table => short error) and whether all tables came from one snapshot.
                'unreadable_tables' => $unreadable,
                'consistent' => $read['consistent'],
                'tables' => $tables,
            ];

            $backupUuid = (string) Str::ulid();
            $final = $dir . DIRECTORY_SEPARATOR . 'edge-backup-' . now()->format('Ymd_His') . '-' . Str::lower(Str::random(6)) . '.enc';
            $tmp = $final . '.tmp';

            // Write temp-first, then verify it reads back and its checksum matches — never promote a partial file.
            file_put_contents($tmp, $this->seal($payload));
            $this->verifyFile($tmp, $checksum);
            if (! @rename($tmp, $final)) {              // atomic promote on the same filesystem
                @unlink($tmp);
                throw new RuntimeException('BACKUP_PROMOTE_FAILED: could not atomically promote the verified backup.');
            }

            $row = (object) [
                'backup_uuid' => $backupUuid,
                'path' => $final,
                'format_version' => self::FORMAT,
                'software_version' => $payload['software_version'],
                'schema_generation' => $payload['schema_generation'],
                'tenant_id' => $binding['tenant_id'] ?? null,
                'branch_id' => $binding['branch_id'] ?? null,
                'device_uuid' => $binding['device_uuid'] ?? null,
                'activation_epoch' => $binding['activation_epoch'] ?? null,
                'checksum' => $checksum,
                'size_bytes' => (int) filesize($final),
                'table_counts' => $counts,
                'status' => $unreadable === [] ? self::STATUS_COMPLETED : self::STATUS_PARTIAL,
            ];
            $row->unreadable_tables = $unreadable;
            try {
                DB::connection(self::CONN)->table('edge_local_backups')->insert(array_merge(array_diff_key((array) $row, ['unreadable_tables' => true]), [
                    'table_counts' => json_encode($counts), 'created_at' => now(), 'updated_at' => now(),
                ]));
                $this->prune();
            } catch (Throwable $e) {
                // The verified file is already on disk; a broken audit table must not lose it (restore scans the folder).
                if ($unreadable === []) {
                    throw $e;
                }
                Log::warning('[edge-backup] audit row not written for a partial backup', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            }

            $this->maintainJournal();

            return $row;
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Backup files in the backup folder, NEWEST first (by the timestamp in the name, then mtime). The folder — not the
     * audit table — is the truth here, so a heal can find backups when the local DB is gone.
     *
     * @return list<string>
     */
    public function backupFiles(): array
    {
        $dir = rtrim((string) config('edge.backup.path'), DIRECTORY_SEPARATOR . '/');
        if ($dir === '' || ! is_dir($dir)) {
            return [];
        }
        $files = glob($dir . DIRECTORY_SEPARATOR . 'edge-backup-*.enc') ?: [];
        usort($files, function (string $a, string $b) {
            $byName = strcmp(basename($b), basename($a));

            return $byName !== 0 ? $byName : ((int) @filemtime($b) <=> (int) @filemtime($a));
        });

        return array_values($files);
    }

    /** The K5 heal request file path (state dir from EdgeAuthorityStateFile). */
    public static function healRequestPath(): string
    {
        return (new EdgeAuthorityStateFile())->directory() . DIRECTORY_SEPARATOR . self::HEAL_REQUEST_FILE;
    }

    /**
     * Write `<state dir>/heal.request` (atomic temp + fsync + rename; non-secret: reason, time, table errors). An existing
     * request is kept as the first reason and this one appended, so nothing that asked for a heal is lost.
     */
    public function requestHeal(string $reason, array $detail = []): void
    {
        try {
            $path = self::healRequestPath();
            $dir = dirname($path);
            if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
                throw new RuntimeException('cannot create ' . $dir);
            }
            $existing = is_file($path) ? (json_decode((string) @file_get_contents($path), true) ?: []) : [];
            $doc = [
                'v' => 1,
                'requested_at' => $existing['requested_at'] ?? now()->toIso8601String(),
                'requested_by' => $existing['requested_by'] ?? 'backup',
                'reason' => $existing['reason'] ?? mb_substr($reason, 0, 190),
                'updates' => array_slice(array_merge((array) ($existing['updates'] ?? []), [[
                    'at' => now()->toIso8601String(), 'by' => 'backup', 'reason' => mb_substr($reason, 0, 190),
                    'tables' => array_map(fn ($v) => mb_substr((string) $v, 0, 190), $detail),
                ]]), -10),
            ];
            $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $h = @fopen($tmp, 'wb');
            if ($h === false) {
                throw new RuntimeException('cannot write ' . $tmp);
            }
            fwrite($h, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            fflush($h);
            @fsync($h);
            fclose($h);
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('cannot replace ' . $path);
            }
            Log::warning('[edge-backup] heal requested', ['reason' => mb_substr($reason, 0, 190)]);
        } catch (Throwable $e) {
            Log::error('[edge-backup] could not write the heal request', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /** K6 journal upkeep after a backup: seed/re-seed from the DB when needed, compact when due. Never fails the backup. */
    private function maintainJournal(): void
    {
        try {
            app(EdgeJournal::class)->maintain();
        } catch (Throwable $e) {
            Log::warning('[edge-journal] maintenance after backup failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /** Decrypt + integrity-verify a backup file, returning its manifest (WITHOUT the table data). */
    public function inspect(string $path): array
    {
        $payload = $this->decodeAndVerify($path);
        unset($payload['tables']);

        return $payload;
    }

    /** Recent backup audit rows, newest first. */
    public function recent(int $limit = 20): array
    {
        return DB::connection(self::CONN)->table('edge_local_backups')
            ->orderByDesc('id')->limit(max(1, $limit))->get()->all();
    }

    /**
     * Decrypt, parse, and verify a backup's integrity. Resolves the wrapping key by the backup's key_id
     * through EdgeBackupKeyProvider (NOT APP_KEY), unwraps the DEK, decrypts, then checks the content
     * checksum. Any tampering, truncation, unknown key, or checksum mismatch fails closed.
     */
    public function decodeAndVerify(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('BACKUP_NOT_FOUND: ' . $path);
        }
        $envelope = json_decode((string) file_get_contents($path), true);
        if (! is_array($envelope) || ($envelope['format_version'] ?? null) !== self::FORMAT) {
            throw new RuntimeException('BACKUP_UNSUPPORTED: unrecognised backup format.');
        }

        // Resolve the recovery wrapping key for the key_id this backup was sealed under (throws if unknown), then decrypt.
        try {
            $plain = $this->crypto()->open((string) ($envelope['key_id'] ?? ''), (string) ($envelope['wrapped_dek'] ?? ''), (string) ($envelope['payload'] ?? ''));
        } catch (RuntimeException $e) {
            if (! str_starts_with($e->getMessage(), 'ENVELOPE_CORRUPT')) {
                throw $e; // BACKUP_KEY_UNKNOWN / BACKUP_KEY_INVALID from the key provider — unchanged
            }
            // A tampered/truncated ciphertext, or the wrong recovery key, fails the authenticated-encryption MAC.
            throw new RuntimeException('BACKUP_CORRUPT: the backup could not be decrypted (tampered, partial, or wrong recovery key).');
        }

        $payload = json_decode($plain, true);
        $tables = $payload['tables'] ?? null;
        if (! is_array($payload) || ! is_array($tables)
            || ! hash_equals((string) ($payload['checksum'] ?? ''), hash('sha256', json_encode($tables)))) {
            throw new RuntimeException('BACKUP_INTEGRITY: the backup checksum does not match its contents (corrupt or partial).');
        }

        return $payload;
    }

    /** Encrypt the payload: random DEK encrypts the data; the recovery key wraps the DEK (EdgeRecoveryEnvelope). */
    private function seal(array $payload): string
    {
        $sealed = $this->crypto()->seal(json_encode($payload));

        return json_encode([
            'format_version' => self::FORMAT,
            'key_id' => $sealed['key_id'],
            'wrapped_dek' => $sealed['wrapped_dek'],
            'payload' => $sealed['payload'],
        ]);
    }

    private function crypto(): EdgeRecoveryEnvelope
    {
        return new EdgeRecoveryEnvelope($this->keys);
    }

    private function verifyFile(string $path, string $expectedChecksum): void
    {
        $payload = $this->decodeAndVerify($path);
        if (! hash_equals($expectedChecksum, (string) ($payload['checksum'] ?? ''))) {
            @unlink($path);
            throw new RuntimeException('BACKUP_VERIFY_FAILED: the written backup did not verify.');
        }
    }

    /**
     * Consistent REPEATABLE-READ snapshot, read table by table (EdgeTolerantTableReader): an unreadable table is skipped
     * and reported instead of aborting the whole backup.
     *
     * @return array{tables: array<string, list<array<string,mixed>>>, counts: array<string,int>, unreadable: array<string,string>, corruption: list<string>, consistent: bool}
     */
    private function snapshot(): array
    {
        $read = $this->tableReader()->read(self::readPlan(self::TABLES));

        return [
            'tables' => $read['tables'],
            'counts' => $read['counts'],
            'unreadable' => $read['unreadable'],
            'corruption' => $read['corruption'],
            'consistent' => $read['consistent'],
        ];
    }

    /**
     * The read plan for the given backup tables: table => row filter (TABLE_FILTERS; a filtered table whose filter column
     * does not exist on this schema is skipped, never read whole).
     *
     * @param  list<string>  $tables
     * @return array<string, null|\Closure>
     */
    public static function readPlan(array $tables): array
    {
        $plan = [];
        foreach ($tables as $table) {
            $filter = self::TABLE_FILTERS[$table] ?? null;
            if ($filter === null) {
                $plan[$table] = null;
                continue;
            }
            [$column, $value] = $filter;
            $plan[$table] = function ($query) use ($table, $column, $value) {
                if (! Schema::connection(self::CONN)->hasColumn($table, $column)) {
                    $query->whereRaw('1 = 0');

                    return;
                }
                $query->where($column, $value);
            };
        }

        return $plan;
    }

    /** Test seam: the reader the snapshot uses. */
    protected function tableReader(): EdgeTolerantTableReader
    {
        return new EdgeTolerantTableReader(self::CONN);
    }

    /** The binding from the snapshot's own edge_local_meta row (no second read of a possibly broken DB). */
    private function binding(array $tables): array
    {
        $meta = isset($tables['edge_local_meta'][0]) ? (object) $tables['edge_local_meta'][0] : null;
        if ($meta === null) {
            return [];
        }

        return [
            'tenant_id' => ($meta->tenant_id ?? null) !== null ? (int) $meta->tenant_id : null,
            'branch_id' => ($meta->branch_id ?? null) !== null ? (int) $meta->branch_id : null,
            'device_uuid' => $meta->device_uuid ?? null,
            'activation_epoch' => ($meta->activation_epoch ?? null) !== null ? (int) $meta->activation_epoch : null,
            'source_revision' => $meta->source_revision ?? null,
            // 0.9.1: who held authority when this copy was taken (decides whether a merge restore brings back operational state).
            'authority_state' => $meta->authority_state ?? null,
        ];
    }

    private function dir(): string
    {
        $dir = (string) config('edge.backup.path');
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException('BACKUP_DIR: could not create the backup directory.');
        }

        return rtrim($dir, DIRECTORY_SEPARATOR);
    }

    /** @return resource */
    private function acquireLock(string $dir)
    {
        $handle = fopen($dir . DIRECTORY_SEPARATOR . '.backup.lock', 'c');
        if ($handle === false) {
            throw new RuntimeException('BACKUP_LOCK: could not open the backup lock.');
        }
        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('BACKUP_IN_PROGRESS: another backup is running; this run deferred.');
        }

        return $handle;
    }

    /** @param resource $handle */
    private function releaseLock($handle): void
    {
        @flock($handle, LOCK_UN);
        @fclose($handle);
    }

    /** Keep the most recent N backups; never delete the last known-good (the newest COMPLETE backup). */
    private function prune(): void
    {
        $keep = max(1, (int) config('edge.backup.retention', 24));
        $lastGood = DB::connection(self::CONN)->table('edge_local_backups')->where('status', self::STATUS_COMPLETED)->max('id');
        $stale = DB::connection(self::CONN)->table('edge_local_backups')->orderByDesc('id')->skip($keep)->take(1000)->get();
        foreach ($stale as $row) {
            if ($lastGood !== null && (int) $row->id === (int) $lastGood) {
                continue;
            }
            if (is_file($row->path)) {
                @unlink($row->path);
            }
            DB::connection(self::CONN)->table('edge_local_backups')->where('id', $row->id)->delete();
        }
    }
}
