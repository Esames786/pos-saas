<?php

namespace App\Services\Edge\SelfHeal;

use App\Models\Edge\EdgeSyncOutbox;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeBackupService;
use App\Services\Edge\EdgeRecoveryEnvelope;
use App\Services\Edge\EdgeRestoreService;
use App\Support\EdgeApplianceLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — K9: the appliance's OWN data across a database rebuild (P5: "no offline sale and no PIN is ever
 * lost, even if MySQL is completely destroyed"). The self-heal (stream S3, K5) calls these three methods:
 *
 *  captureFromLiveDb()      while the OLD database still answers: read the appliance-only data table by table (one corrupt
 *                           table, or a query that kills the server, never aborts the others) into an encrypted file under
 *                           <data_root>/heal/ (dev: storage/app/edge-heal). Always: binding/authority (edge_local_meta),
 *                           UNSYNCED outbox events (pending/leased/failed_permanent), PIN credentials, the till's customers +
 *                           addresses. While the appliance HOLDS authority (local_active / handing_back): also the operational
 *                           census (open shifts, held orders, table sessions, KOT, print history, stock baseline …) — every
 *                           EdgeBackupService::TABLES table.
 *
 *  restoreInto($file)       into a FRESH schema (db-init'ed + bootstrapped): MERGE the captured file (or, without one, the
 *                           newest decryptable backup, gap-filled from older backups for tables a partial backup could not
 *                           read), THEN replay the K6 journal (dedupe by sale_uuid, user_id, customer/address uuid). Never
 *                           deletes; verifies afterwards that every event / credential / customer it was given is present.
 *
 *  unsyncedEventCount()     from the DB when readable (never below what the journal proves), else from the journal; null
 *                           when unknown.
 *
 * ACTIVATION EPOCH (decision): a credential is restored with the activation_epoch it was ENROLLED under — never
 * re-stamped. A heal of the same appliance re-bootstraps the SAME generation (EdgeActivationEpochService reuses the
 * generation for the same device), so PIN logins work at once. A different generation means the Cloud re-activated the
 * branch on another device in between: those PINs belong to a superseded generation and EdgeLocalAuthService must keep
 * refusing them (the epoch fence). They are kept (never deleted), counted in `activation_epoch.stale_credentials`, and
 * `missing[]` says to re-enrol through the setup wizard's user step (plan §4 step 5).
 */
class EdgeOwnDataRecovery implements EdgeOwnDataRecoveryContract
{
    public const CAPTURE_FORMAT = 'edge-heal-capture-v1';

    public const CONN = 'tenant';

    /** Outbox states that are NOT yet on the Cloud. */
    public const UNSYNCED_STATES = [EdgeSyncOutbox::STATE_PENDING, EdgeSyncOutbox::STATE_LEASED, EdgeSyncOutbox::STATE_FAILED_PERMANENT];

    public function __construct(
        private readonly EdgeBackupService $backups,
        private readonly EdgeRestoreService $restore,
        private readonly EdgeJournal $journal,
        private readonly EdgeRecoveryEnvelope $crypto,
    ) {
    }

    public function healDirectory(): string
    {
        $configured = (string) (config('edge.heal.dir') ?? '');
        if ($configured !== '') {
            return rtrim($configured, "/\\");
        }
        $root = EdgeApplianceLayout::dataRoot();

        return $root !== null ? $root . DIRECTORY_SEPARATOR . 'heal' : storage_path('app' . DIRECTORY_SEPARATOR . 'edge-heal');
    }

    // ── capture ─────────────────────────────────────────────────────────────

    /**
     * @return array{ok: bool, file: ?string, counts: array<string,int>, unreadable_tables: list<string>, unreadable: array<string,string>, authority_held: bool, consistent: bool, error?: string}
     */
    public function captureFromLiveDb(): array
    {
        $reader = $this->tableReader();

        // Who holds authority decides how much is captured. The meta row first; the K3 state file when it is unreadable.
        $metaRead = $reader->read(['edge_local_meta' => null]);
        $meta = $metaRead['tables']['edge_local_meta'][0] ?? null;
        $authorityState = $meta['authority_state'] ?? null;
        if ($authorityState === null) {
            $authorityState = (new EdgeAuthorityStateFile())->read()['edge_state'] ?? null;
        }
        $holding = in_array((string) $authorityState, EdgeRestoreService::HOLDING_AUTHORITY, true);

        $plan = EdgeBackupService::readPlan(['edge_local_user_credentials', 'customers', 'customer_addresses']);
        $plan['edge_sync_outbox'] = fn ($q) => $q->whereIn('state', self::UNSYNCED_STATES);
        if ($holding) {
            foreach (EdgeBackupService::readPlan(EdgeBackupService::TABLES) as $table => $filter) {
                if (! in_array($table, EdgeRestoreService::OWN_TABLES, true)) {
                    $plan[$table] = $filter;
                }
            }
        }
        $read = $metaRead['db_down'] ? $metaRead : $reader->read($plan);

        $tables = $read['tables'];
        if ($meta !== null) {
            $tables = ['edge_local_meta' => [$meta]] + $tables;
        }
        $counts = array_merge($metaRead['counts'], $read['counts']);
        $unreadable = array_merge($metaRead['unreadable'], $read['unreadable']);

        $payload = [
            'format_version' => self::CAPTURE_FORMAT,
            'software_version' => (string) config('edge.app_version'),
            'schema_generation' => (string) config('edge.config_schema'),
            'created_at' => now()->toIso8601String(),
            'source' => 'live_db',
            'binding' => $meta === null ? [] : [
                'tenant_id' => isset($meta['tenant_id']) ? (int) $meta['tenant_id'] : null,
                'branch_id' => isset($meta['branch_id']) ? (int) $meta['branch_id'] : null,
                'device_uuid' => $meta['device_uuid'] ?? null,
                'activation_epoch' => isset($meta['activation_epoch']) ? (int) $meta['activation_epoch'] : null,
                'authority_state' => $authorityState,
            ],
            'authority_held' => $holding,
            'consistent' => $metaRead['consistent'] && $read['consistent'],
            'unreadable_tables' => $unreadable,
            'table_counts' => $counts,
            'checksum' => hash('sha256', json_encode($tables)),
            'tables' => $tables,
        ];

        try {
            $file = $this->writeSealed($payload);
        } catch (Throwable $e) {
            Log::error('[edge-selfheal] capture could not be written', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return ['ok' => false, 'file' => null, 'counts' => $counts, 'unreadable_tables' => array_keys($unreadable), 'unreadable' => $unreadable,
                'authority_held' => $holding, 'consistent' => false, 'error' => mb_substr($e->getMessage(), 0, 300)];
        }

        return ['ok' => true, 'file' => $file, 'counts' => $counts, 'unreadable_tables' => array_keys($unreadable), 'unreadable' => $unreadable,
            'authority_held' => $holding, 'consistent' => $payload['consistent']];
    }

    // ── restore ─────────────────────────────────────────────────────────────

    /**
     * @return array{ok: bool, source: string, counts: array, missing: list<string>, journal: array, activation_epoch: array, authority: array, operational: string}
     */
    public function restoreInto(?string $capturedFile = null): array
    {
        $missing = [];
        $counts = [];
        $expected = ['outbox' => [], 'credentials' => [], 'customers' => []];
        $authority = ['restored_from' => null, 'state' => null];
        $operational = 'no source';
        $ok = true;

        // 1. the source copy: the capture given, else the newest decryptable backup.
        [$payload, $source, $sourceNotes] = $this->loadSource($capturedFile);
        $missing = array_merge($missing, $sourceNotes);
        if ($payload !== null) {
            $isLive = ($payload['format_version'] ?? null) === self::CAPTURE_FORMAT;
            $this->collectExpected($payload['tables'], $expected);
            $merged = $this->restore->merge($payload['tables'], $isLive);
            $counts['source'] = $merged['counts'];
            $authority = $merged['authority'];
            $operational = $merged['operational'];
            // 0.9.3: a standby LIVE capture holds only the own tables — the stock position comes from the newest backup that has one.
            if ($isLive && str_ends_with($operational, EdgeRestoreService::STANDBY_NO_STOCK_IN_SOURCE)) {
                $operational = $this->standbyStockFromBackups($counts) ?? $operational;
            }
            foreach ($merged['failed'] as $table => $error) {
                $missing[] = "source:{$table}: {$error}";
                if (in_array($table, EdgeRestoreService::OWN_TABLES, true)) {
                    $ok = false;
                }
            }
            foreach ($merged['conflicts'] as $c) {
                $missing[] = "conflict:{$c} (kept the row already present; never overwritten)";
                $ok = false;
            }
            if (! str_starts_with($operational, 'merged') && ! str_starts_with($operational, 'skipped: standby') && $operational !== 'nothing to merge') {
                $missing[] = 'operational: ' . $operational;
            }

            // A partial backup: fill only the tables it could not read from older backups (merge never overwrites).
            if (! $isLive && ! empty($payload['unreadable_tables'])) {
                $missing = array_merge($missing, $this->gapFill(array_keys((array) $payload['unreadable_tables']), $source, $counts, $expected));
            }
        }

        // 2. the journal: everything written after (and before) the source, deduplicated by identity.
        $journal = $this->replayJournal($expected);
        $counts['journal'] = $journal['counts'];
        foreach ($journal['failures'] as $f) {
            $missing[] = 'journal: ' . $f;
        }
        if ($journal['failures'] !== [] || $journal['undecryptable'] > 0) {
            $ok = false;
        }
        if ($journal['undecryptable'] > 0) {
            $missing[] = "journal: {$journal['undecryptable']} line(s) could not be decrypted with the recovery keys configured";
        }
        if ($journal['torn'] > 0) {
            $missing[] = "journal: {$journal['torn']} torn line(s) (an append cut by a power failure; that entry never became durable)";
        }

        // 3. verify: every event / credential / customer we were given is present now.
        $absent = $this->verifyPresent($expected);
        foreach ($absent as $line) {
            $missing[] = 'absent after restore: ' . $line;
            $ok = false;
        }

        // 4. activation epoch: never re-stamped; superseded-generation PINs are reported for re-enrolment.
        $epoch = $this->epochReport();
        if ($epoch['stale_credentials'] > 0) {
            $missing[] = "credentials_stale_epoch: {$epoch['stale_credentials']} PIN/password credential(s) belong to activation generation(s) "
                . implode(',', array_keys($epoch['credentials_by_epoch'])) . ' but this Branch Server is generation ' . ($epoch['meta'] ?? 'unbound')
                . ' — they were kept, not re-stamped; re-enrol those users through the setup wizard user step.';
        }

        Log::info('[edge-selfheal] own data restored', ['source' => $source, 'ok' => $ok, 'missing' => count($missing)]);

        return [
            'ok' => $ok,
            'source' => $source,
            'counts' => $counts,
            'missing' => array_values($missing),
            'journal' => ['entries' => $journal['entries'], 'torn' => $journal['torn'], 'undecryptable' => $journal['undecryptable']],
            'activation_epoch' => $epoch,
            'authority' => $authority,
            'operational' => $operational,
            'expected' => ['outbox' => count($expected['outbox']), 'credentials' => count($expected['credentials']), 'customers' => count($expected['customers'])],
        ];
    }

    // ── unsynced count ──────────────────────────────────────────────────────

    /**
     * Unsynced events (pending / leased / failed_permanent). From the DB when it answers — never reported below what the
     * journal proves (an empty, freshly rebuilt DB is not "zero unsynced"); from the journal when the DB does not answer;
     * null when neither can vouch.
     */
    public function unsyncedEventCount(): ?int
    {
        $journalCount = $this->journal->unsyncedEventCount();
        try {
            $db = (int) DB::connection(self::CONN)->table('edge_sync_outbox')->whereIn('state', self::UNSYNCED_STATES)->count();

            return $journalCount !== null ? max($db, $this->journalOnlyUnsynced($journalCount)) : $db;
        } catch (Throwable) {
            return $journalCount;
        }
    }

    // ── internals ───────────────────────────────────────────────────────────

    /**
     * The journal's unsynced events that the DB does not already count as acknowledged (a DB that acknowledged an event
     * whose ack line is still in flight must not be pushed up by it).
     */
    private function journalOnlyUnsynced(int $journalCount): int
    {
        try {
            $read = $this->journal->entries();
            $inserted = [];
            $acked = [];
            foreach ($read['entries'] as $e) {
                $u = (string) ($e['data']['sale_uuid'] ?? '');
                if ($e['type'] === EdgeJournal::T_OUTBOX_INSERT) {
                    $inserted[$u] = true;
                } elseif ($e['type'] === EdgeJournal::T_OUTBOX_ACK) {
                    $acked[$u] = true;
                }
            }
            $open = array_keys(array_diff_key($inserted, $acked));
            $ackedInDb = 0;
            foreach (array_chunk($open, 500) as $chunk) {
                $ackedInDb += (int) DB::connection(self::CONN)->table('edge_sync_outbox')->whereIn('sale_uuid', $chunk)->where('state', EdgeSyncOutbox::STATE_ACKNOWLEDGED)->count();
            }

            return max(0, count($open) - $ackedInDb);
        } catch (Throwable) {
            return $journalCount;
        }
    }

    /**
     * 0.9.3: the binding's last accepted stock position from the newest decryptable backup that holds one (standby rebuild
     * from a live capture). Returns the operational outcome, or null when no backup could give it back.
     */
    private function standbyStockFromBackups(array &$counts): ?string
    {
        foreach ($this->backups->backupFiles() as $file) {
            try {
                $tables = (array) ($this->backups->decodeAndVerify($file)['tables'] ?? []);
            } catch (Throwable) {
                continue;
            }
            $stockCounts = [];
            $r = $this->restore->mergeStandbyStockPosition($tables, $stockCounts);
            if (str_ends_with($r, EdgeRestoreService::STANDBY_NO_STOCK_IN_SOURCE)) {
                continue;
            }
            $counts['stock_position_from_backup'] = ['file' => basename($file)] + $stockCounts;

            return $r;
        }

        return null;
    }

    /** @return array{0: ?array, 1: string, 2: list<string>} */
    private function loadSource(?string $capturedFile): array
    {
        $notes = [];
        if ($capturedFile !== null && $capturedFile !== '') {
            return [$this->decodeAny($capturedFile), (str_contains(basename($capturedFile), 'edge-backup-') ? 'backup:' : 'capture:') . basename($capturedFile), $notes];
        }
        foreach ($this->backups->backupFiles() as $file) {
            try {
                return [$this->backups->decodeAndVerify($file), 'backup:' . basename($file), $notes];
            } catch (Throwable $e) {
                $notes[] = 'backup ' . basename($file) . ' skipped: ' . mb_substr($e->getMessage(), 0, 120);
            }
        }

        return [null, 'journal_only', $notes];
    }

    /** Decode a heal capture or a backup file (integrity-verified), by its format. */
    public function decodeAny(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('HEAL_SOURCE_NOT_FOUND: ' . $path);
        }
        $envelope = json_decode((string) file_get_contents($path), true);
        $format = is_array($envelope) ? ($envelope['format_version'] ?? null) : null;
        if ($format === EdgeBackupService::FORMAT) {
            return $this->backups->decodeAndVerify($path);
        }
        if ($format !== self::CAPTURE_FORMAT) {
            throw new RuntimeException('HEAL_SOURCE_UNSUPPORTED: unrecognised file format.');
        }
        try {
            $plain = $this->crypto->open((string) ($envelope['key_id'] ?? ''), (string) ($envelope['wrapped_dek'] ?? ''), (string) ($envelope['payload'] ?? ''));
        } catch (RuntimeException $e) {
            throw new RuntimeException('HEAL_CAPTURE_CORRUPT: ' . $e->getMessage());
        }
        $payload = json_decode($plain, true);
        if (! is_array($payload) || ! is_array($payload['tables'] ?? null)
            || ! hash_equals((string) ($payload['checksum'] ?? ''), hash('sha256', json_encode($payload['tables'])))) {
            throw new RuntimeException('HEAL_CAPTURE_INTEGRITY: the capture checksum does not match its contents.');
        }

        return $payload;
    }

    /** Older backups fill ONLY the tables a partial backup could not read. */
    private function gapFill(array $tablesWanted, string $source, array &$counts, array &$expected): array
    {
        $notes = [];
        $wanted = array_flip($tablesWanted);
        foreach ($this->backups->backupFiles() as $file) {
            if ($wanted === [] || 'backup:' . basename($file) === $source) {
                continue;
            }
            try {
                $older = $this->backups->decodeAndVerify($file);
            } catch (Throwable) {
                continue;
            }
            $subset = array_intersect_key($older['tables'], $wanted);
            if ($subset === []) {
                continue;
            }
            $this->collectExpected($subset, $expected);
            $merged = $this->restore->merge($subset, false);
            $counts['gap_fill:' . basename($file)] = $merged['counts'];
            foreach (array_keys($subset) as $t) {
                unset($wanted[$t]);
            }
        }
        foreach (array_keys($wanted) as $t) {
            $notes[] = "source:{$t}: unreadable in the newest backup and in no older backup (the journal is the only copy)";
        }

        return $notes;
    }

    /**
     * Replay every journal entry through the same row-level merge primitives (identity dedupe; never overwrite newer data).
     *
     * @return array{counts: array<string, array<string,int>>, failures: list<string>, entries: int, torn: int, undecryptable: int}
     */
    private function replayJournal(array &$expected): array
    {
        $read = ['entries' => [], 'torn' => 0, 'invalid' => 0, 'undecryptable' => 0];
        $failures = [];
        try {
            $read = $this->journal->entries();
        } catch (Throwable $e) {
            $failures[] = 'unreadable: ' . mb_substr($e->getMessage(), 0, 200);
        }
        $counts = [];
        $tally = function (string $type, string $result) use (&$counts) {
            $counts[$type][$result] = ($counts[$type][$result] ?? 0) + 1;
        };
        $acks = [];
        foreach ($read['entries'] as $entry) {
            $d = $entry['data'];
            try {
                switch ($entry['type']) {
                    case EdgeJournal::T_OUTBOX_INSERT:
                        $expected['outbox'][(string) $d['sale_uuid']] = true;
                        $tally($entry['type'], $this->restore->mergeOutboxRow($d + ['state' => EdgeSyncOutbox::STATE_PENDING]));
                        break;
                    case EdgeJournal::T_OUTBOX_ACK:
                        $acks[] = $d;
                        break;
                    case EdgeJournal::T_CREDENTIAL:
                        $expected['credentials'][(int) $d['user_id']] = true;
                        $tally($entry['type'], $this->restore->mergeCredentialRow($d));
                        break;
                    case EdgeJournal::T_CUSTOMER:
                        $expected['customers'][(string) $d['customer_uuid']] = true;
                        $tally($entry['type'], $this->restore->mergeCustomerRow($d)[0]);
                        break;
                    case EdgeJournal::T_ADDRESS:
                        $customerId = ! empty($d['customer_uuid'])
                            ? DB::connection(self::CONN)->table('customers')->where('customer_uuid', $d['customer_uuid'])->value('id')
                            : ($d['customer_id'] ?? null);
                        $tally($entry['type'], $this->restore->mergeAddressRow($d, $customerId !== null ? (int) $customerId : null));
                        break;
                    default:
                        break;
                }
            } catch (Throwable $e) {
                $failures[] = $entry['type'] . ' ' . ($d['sale_uuid'] ?? $d['customer_uuid'] ?? $d['user_id'] ?? $entry['id']) . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }
        foreach ($acks as $ack) {
            try {
                $tally(EdgeJournal::T_OUTBOX_ACK, $this->restore->mergeOutboxAck($ack));
            } catch (Throwable $e) {
                $failures[] = 'outbox.ack ' . ($ack['sale_uuid'] ?? '?') . ': ' . mb_substr($e->getMessage(), 0, 200);
            }
        }
        if ($read['invalid'] > 0) {
            $counts['invalid_lines'] = ['skipped' => $read['invalid']];
        }

        return ['counts' => $counts, 'failures' => $failures, 'entries' => count($read['entries']), 'torn' => $read['torn'], 'undecryptable' => $read['undecryptable']];
    }

    private function collectExpected(array $tables, array &$expected): void
    {
        foreach ($tables['edge_sync_outbox'] ?? [] as $row) {
            if (in_array((string) ($row['state'] ?? EdgeSyncOutbox::STATE_PENDING), self::UNSYNCED_STATES, true)) {
                $expected['outbox'][(string) $row['sale_uuid']] = true;
            }
        }
        foreach ($tables['edge_local_user_credentials'] ?? [] as $row) {
            $expected['credentials'][(int) $row['user_id']] = true;
        }
        foreach ($tables['customers'] ?? [] as $row) {
            if (! empty($row['customer_uuid'])) {
                $expected['customers'][(string) $row['customer_uuid']] = true;
            }
        }
    }

    /** @return list<string> */
    private function verifyPresent(array $expected): array
    {
        $absent = [];
        $conn = DB::connection(self::CONN);
        $checks = [
            'outbox' => ['edge_sync_outbox', 'sale_uuid'],
            'credentials' => ['edge_local_user_credentials', 'user_id'],
            'customers' => ['customers', 'customer_uuid'],
        ];
        foreach ($checks as $kind => [$table, $column]) {
            $keys = array_keys($expected[$kind]);
            foreach (array_chunk($keys, 500) as $chunk) {
                try {
                    $present = array_map('strval', $conn->table($table)->whereIn($column, $chunk)->pluck($column)->all());
                } catch (Throwable $e) {
                    $absent[] = "{$kind}: cannot verify ({$table} unreadable)";
                    break;
                }
                foreach (array_diff(array_map('strval', $chunk), $present) as $key) {
                    $absent[] = "{$kind}:{$key}";
                }
            }
        }

        return $absent;
    }

    /** @return array{meta: ?int, credentials_by_epoch: array<int,int>, stale_credentials: int} */
    private function epochReport(): array
    {
        try {
            $conn = DB::connection(self::CONN);
            $meta = $conn->table('edge_local_meta')->where('singleton_guard', 1)->value('activation_epoch');
            $byEpoch = [];
            foreach ($conn->table('edge_local_user_credentials')->selectRaw('activation_epoch, count(*) as n')->groupBy('activation_epoch')->get() as $r) {
                $byEpoch[(int) $r->activation_epoch] = (int) $r->n;
            }
            $stale = 0;
            foreach ($byEpoch as $epoch => $n) {
                if ($meta === null || $epoch !== (int) $meta) {
                    $stale += $n;
                }
            }

            return ['meta' => $meta !== null ? (int) $meta : null, 'credentials_by_epoch' => $byEpoch, 'stale_credentials' => $stale];
        } catch (Throwable) {
            return ['meta' => null, 'credentials_by_epoch' => [], 'stale_credentials' => 0];
        }
    }

    /** Seal with the recovery key (EdgeRecoveryEnvelope), write temp + fsync, verify it reads back, then rename. */
    private function writeSealed(array $payload): string
    {
        $dir = $this->healDirectory();
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new RuntimeException('HEAL_DIR: cannot create ' . $dir);
        }
        $sealed = $this->crypto->seal(json_encode($payload));
        $doc = json_encode(['format_version' => self::CAPTURE_FORMAT] + $sealed, JSON_UNESCAPED_SLASHES);
        $final = $dir . DIRECTORY_SEPARATOR . 'edge-heal-capture-' . now()->format('Ymd_His') . '-' . Str::lower(Str::random(6)) . '.enc';
        $tmp = $final . '.tmp';
        $h = @fopen($tmp, 'wb');
        if ($h === false) {
            throw new RuntimeException('HEAL_WRITE: cannot create ' . $tmp);
        }
        try {
            if (fwrite($h, $doc) !== strlen($doc)) {
                throw new RuntimeException('HEAL_WRITE: short write');
            }
            fflush($h);
            if (function_exists('fsync')) {
                @fsync($h);
            }
        } finally {
            fclose($h);
        }
        try {
            $this->decodeAny($tmp);
        } catch (Throwable $e) {
            @unlink($tmp);
            throw new RuntimeException('HEAL_VERIFY_FAILED: the written capture did not read back: ' . $e->getMessage());
        }
        if (! @rename($tmp, $final)) {
            @unlink($tmp);
            throw new RuntimeException('HEAL_WRITE: cannot promote the capture file.');
        }

        return $final;
    }

    /** Test seam: the reader the capture uses (a subclass can kill the connection on one table). */
    protected function tableReader(): EdgeTolerantTableReader
    {
        return new EdgeTolerantTableReader(self::CONN);
    }
}
