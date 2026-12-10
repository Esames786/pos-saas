<?php

namespace App\Services\Edge\SelfHeal;

use App\Models\Edge\EdgeLocalUserCredential;
use App\Models\Edge\EdgeSyncOutbox;
use App\Services\Edge\EdgeRecoveryEnvelope;
use App\Support\EdgeApplianceLayout;
use App\Support\EdgeRuntime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — K6: the appliance's append-only JOURNAL, outside MySQL (docs/plans/edge-branch-server-self-heal-
 * 2026-12-10.md W4 / §8 K6). The owner's rule: "never lose an offline sale" — even if MySQL is completely destroyed, no
 * unsynced offline sale (outbox event), no cashier PIN credential and no customer created at the till may be lost.
 *
 *   <data_root>/journal/edge-journal.ndjson     (dev/tests: config edge.journal.dir, else storage/app/edge-journal)
 *
 * FORMAT — one JSON object per line (NDJSON), each line SELF-CONTAINED and encrypted with the branch RECOVERY key through
 * the same envelope crypto as the backup (EdgeRecoveryEnvelope: random DEK, AES-256-GCM, DEK wrapped by the recovery key):
 *   {"f":"edge-journal-v1","id":"<ulid>","at":"<ISO-8601 µs>","k":"<key_id>","w":"<wrapped DEK>","p":"<ciphertext>"}
 * The ciphertext decrypts to {"type": …, "data": {…}}. Only the entry id and time are readable without the key.
 *
 * ENTRY TYPES
 *   outbox.insert            the FULL canonical envelope of every outbox row (sale, return, supplier finance, purchase return)
 *   outbox.ack               an outbox row became acknowledged (verified Cloud ACK) — lets compaction drop its insert
 *   credential.upsert        a PIN/password credential was enrolled / rotated / re-bound (hash = Argon2id, never a PIN)
 *   customer.upsert          a customer created or topped up at the till (edge_origin = local)
 *   customer_address.upsert  an address added at the till (edge_origin = local), with its customer_uuid
 *   checkpoint               a full copy of the above taken from the DB (seeding / re-seeding after a failure)
 *
 * WRITE RULES
 *  - appended AFTER the DB commit (DB::afterCommit): a rolled-back write never appears;
 *  - under an exclusive lock (journal.lock), opened for append, flushed and fsync'd before the lock is released;
 *  - an append failure NEVER fails the sale: it is logged and a per-failure marker is written under degraded/ — the
 *    journal reports DEGRADED (edge:local:health) until a checkpoint taken after the failure covers it again;
 *  - only on a Branch Server; without a recovery key the journal is OFF (reported, never written in plaintext).
 *
 * COMPACTION (once a day via the hourly backup, or inline past 5 MB): atomic rewrite (temp + fsync + rename) keeping the
 * outbox.insert of every event NOT acknowledged, the NEWEST credential per user (highest credential_version), the newest
 * customer / address per uuid (updated_at), acknowledgements of the last 7 days (so a restore from an older backup re-marks
 * them instead of re-sending) and the latest checkpoint marker. Lines that cannot be decrypted with the keys at hand are
 * KEPT (never drop what cannot be read); a torn last line (power cut mid-append) is dropped.
 */
class EdgeJournal
{
    public const FORMAT = 'edge-journal-v1';

    public const FILE = 'edge-journal.ndjson';

    public const LOCK = 'journal.lock';

    public const STATE = 'journal.state.json';

    public const DEGRADED_DIR = 'degraded';

    public const T_OUTBOX_INSERT = 'outbox.insert';
    public const T_OUTBOX_ACK = 'outbox.ack';
    public const T_CREDENTIAL = 'credential.upsert';
    public const T_CUSTOMER = 'customer.upsert';
    public const T_ADDRESS = 'customer_address.upsert';
    public const T_CHECKPOINT = 'checkpoint';

    public const DEFAULT_COMPACT_BYTES = 5 * 1024 * 1024;

    public const COMPACT_INTERVAL_SECONDS = 86400;

    /** Compaction keeps an acknowledgement this long after its insert is dropped (> the hourly backup retention window). */
    public const ACK_KEEP_SECONDS = 7 * 86400;

    private const LOCK_WAIT_MS = 5000;

    /** The outbox columns an insert entry carries — everything needed to rebuild the row (the envelope is immutable). */
    public const OUTBOX_FIELDS = ['sale_uuid', 'envelope_schema_version', 'config_revision', 'activation_epoch', 'envelope', 'content_hash', 'created_at'];

    /** Credential columns journaled; the volatile login counters (failed_attempts, locked_until, last_authenticated_at) are not. */
    public const CREDENTIAL_FIELDS = ['id', 'user_id', 'branch_id', 'activation_epoch', 'credential_hash', 'credential_type', 'credential_version', 'status', 'enrolled_at', 'created_at', 'updated_at'];

    /** A credential UPDATE is journaled only when one of these changed (a login never writes the journal). */
    public const CREDENTIAL_SIGNIFICANT = ['credential_hash', 'credential_type', 'credential_version', 'status', 'activation_epoch', 'branch_id', 'user_id'];

    private static bool $warnedUnavailable = false;

    /** Milliseconds the last append of this process spent (encrypt + lock + write + fsync) — for the performance proof. */
    public static ?float $lastAppendMs = null;

    public function __construct(private readonly EdgeRecoveryEnvelope $crypto, private readonly ?string $dir = null)
    {
    }

    // ── location ─────────────────────────────────────────────────────────────

    public function directory(): string
    {
        if ($this->dir !== null && $this->dir !== '') {
            return rtrim($this->dir, "/\\");
        }
        $configured = (string) (config('edge.journal.dir') ?? '');
        if ($configured !== '') {
            return rtrim($configured, "/\\");
        }
        $root = EdgeApplianceLayout::dataRoot();

        return $root !== null ? $root . DIRECTORY_SEPARATOR . 'journal' : storage_path('app' . DIRECTORY_SEPARATOR . 'edge-journal');
    }

    public function path(): string
    {
        return $this->directory() . DIRECTORY_SEPARATOR . self::FILE;
    }

    /** The journal runs only on a Branch Server (the Cloud never journals) and can be switched off by config. */
    public function enabled(): bool
    {
        return EdgeRuntime::isBranchServer() && config('edge.journal.enabled', true) !== false;
    }

    /** Enabled AND able to encrypt (a recovery key is configured). */
    public function available(): bool
    {
        return $this->enabled() && $this->crypto->available();
    }

    // ── hooks (called by the writers; never throw) ──────────────────────────

    /** EdgeSyncOutbox `created`: journal the full immutable envelope after the sale's transaction commits. */
    public function recordOutboxInsert(EdgeSyncOutbox $row): void
    {
        if (! $this->enabled()) {
            return;
        }
        try {
            $attributes = $row->getAttributes();
            $data = [];
            foreach (self::OUTBOX_FIELDS as $field) {
                $data[$field] = $attributes[$field] ?? null;
            }
            $this->afterCommit((string) ($row->getConnectionName() ?: 'tenant'), self::T_OUTBOX_INSERT, $data);
        } catch (Throwable $e) {
            $this->noteFailure($e, self::T_OUTBOX_INSERT);
        }
    }

    /** EdgeSyncOutboxService::markAcknowledged: the Cloud verified this envelope — compaction may now drop it. */
    public function recordOutboxAck(string $saleUuid, string $contentHash, ?string $ackIngestionUuid, array $ackPayload, string $connection = 'tenant'): void
    {
        if (! $this->enabled()) {
            return;
        }
        try {
            $this->afterCommit($connection, self::T_OUTBOX_ACK, [
                'sale_uuid' => $saleUuid,
                'content_hash' => $contentHash,
                'ack_ingestion_uuid' => $ackIngestionUuid,
                'ack_payload' => $ackPayload,
                'acknowledged_at' => now()->toDateTimeString(),
            ]);
        } catch (Throwable $e) {
            $this->noteFailure($e, self::T_OUTBOX_ACK);
        }
    }

    /**
     * EdgeLocalUserCredential `created` / significant `updated`: journal the committed credential row (read back inside the
     * writer's transaction so the entry is exactly what commits).
     */
    public function recordCredential(EdgeLocalUserCredential $credential): void
    {
        if (! $this->enabled()) {
            return;
        }
        try {
            $connection = (string) ($credential->getConnectionName() ?: 'tenant');
            $row = DB::connection($connection)->table('edge_local_user_credentials')->where('id', $credential->getKey())->first();
            if ($row === null) {
                return;
            }
            $data = [];
            foreach (self::CREDENTIAL_FIELDS as $field) {
                $data[$field] = $row->{$field} ?? null;
            }
            $this->afterCommit($connection, self::T_CREDENTIAL, $data);
        } catch (Throwable $e) {
            $this->noteFailure($e, self::T_CREDENTIAL);
        }
    }

    /**
     * EdgeLocalCustomerService: journal a customer created/topped up at the till (when local-origin) and every local-origin
     * address it has, after the till's transaction commits.
     */
    public function recordCustomer(int $customerId, string $connection = 'tenant'): void
    {
        if (! $this->enabled()) {
            return;
        }
        try {
            $conn = DB::connection($connection);
            $customer = $conn->table('customers')->where('id', $customerId)->first();
            if ($customer === null || ! property_exists($customer, 'edge_origin')) {
                return;
            }
            if ((string) $customer->edge_origin === 'local') {
                $this->afterCommit($connection, self::T_CUSTOMER, (array) $customer);
            }
            foreach ($conn->table('customer_addresses')->where('customer_id', $customerId)->where('edge_origin', 'local')->orderBy('id')->get() as $address) {
                $this->afterCommit($connection, self::T_ADDRESS, ['customer_uuid' => $customer->customer_uuid ?? null] + (array) $address);
            }
        } catch (Throwable $e) {
            $this->noteFailure($e, self::T_CUSTOMER);
        }
    }

    // ── append ───────────────────────────────────────────────────────────────

    /**
     * Append ONE entry now (encrypt, lock, write, flush, fsync). Throws when it cannot be made durable — the hooks never
     * call this directly (they go through appendSafely after commit).
     */
    public function append(string $type, array $data): void
    {
        $this->appendMany([[$type, $data]]);
    }

    /**
     * Append several entries under ONE lock and ONE fsync (a checkpoint).
     *
     * @param  list<array{0: string, 1: array}>  $entries
     */
    public function appendMany(array $entries): void
    {
        if ($entries === []) {
            return;
        }
        if (! $this->crypto->available()) {
            throw new RuntimeException('JOURNAL_UNAVAILABLE: the backup recovery key is not configured — the journal cannot encrypt.');
        }
        $started = microtime(true);
        $buffer = '';
        foreach ($entries as [$type, $data]) {
            $buffer .= $this->encodeLine($type, $data);
        }

        $size = $this->locked(LOCK_EX, function () use ($buffer) {
            $h = @fopen($this->path(), 'c+b');
            if ($h === false) {
                throw new RuntimeException('JOURNAL_OPEN: cannot open the journal for append in ' . $this->directory());
            }
            try {
                // A power cut mid-append can leave an unterminated last line: start on a fresh line so the torn fragment
                // never swallows this entry.
                $existing = (int) (fstat($h)['size'] ?? 0);
                if ($existing > 0 && fseek($h, $existing - 1) === 0 && fread($h, 1) !== "\n") {
                    $buffer = "\n" . $buffer;
                }
                fseek($h, 0, SEEK_END);
                $this->writeAll($h, $buffer);
                if (! fflush($h)) {
                    throw new RuntimeException('JOURNAL_FLUSH: flush failed');
                }
                if (function_exists('fsync') && ! @fsync($h)) {
                    throw new RuntimeException('JOURNAL_FSYNC: fsync failed');
                }
                $stat = fstat($h);

                return (int) ($stat['size'] ?? 0);
            } finally {
                fclose($h);
            }
        });
        self::$lastAppendMs = (microtime(true) - $started) * 1000;

        // Safety valve: past the size limit, compact now (the hourly backup normally does it). Never fails the append.
        if ($size > $this->compactBytes()) {
            try {
                $this->compactIfDue();
            } catch (Throwable $e) {
                Log::warning('[edge-journal] inline compaction failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
    }

    // ── read ─────────────────────────────────────────────────────────────────

    /**
     * Every readable entry, in file order, plus counters for what could not be read.
     *
     * @return array{entries: list<array{id: string, at: string, type: string, data: array}>, lines: int, torn: int, invalid: int, undecryptable: int}
     */
    public function entries(): array
    {
        if (! is_file($this->path())) {
            return ['entries' => [], 'lines' => 0, 'torn' => 0, 'invalid' => 0, 'undecryptable' => 0];
        }
        $raw = $this->locked(LOCK_SH, fn () => (string) @file_get_contents($this->path()));
        $parsed = $this->parse($raw);
        $out = ['entries' => [], 'lines' => count($parsed['lines']), 'torn' => $parsed['torn'], 'invalid' => $parsed['invalid'], 'undecryptable' => $parsed['undecryptable']];
        foreach ($parsed['lines'] as $line) {
            if ($line['entry'] !== null) {
                $out['entries'][] = $line['entry'];
            }
        }

        return $out;
    }

    /**
     * Unsynced events according to the journal: outbox inserts without an acknowledgement. NULL when the journal cannot
     * vouch for it — never seeded (no checkpoint entry), degraded since its last checkpoint, or lines it cannot decrypt.
     */
    public function unsyncedEventCount(): ?int
    {
        try {
            if (! $this->crypto->available() || $this->degradedMarkers() !== []) {
                return null;
            }
            $read = $this->entries();
            if ($read['undecryptable'] > 0 || $read['invalid'] > 0 || $read['torn'] > 0) {
                return null; // a torn append means one entry may be missing until the next checkpoint
            }
            $seeded = false;
            $inserted = [];
            $acked = [];
            foreach ($read['entries'] as $entry) {
                $uuid = (string) ($entry['data']['sale_uuid'] ?? '');
                match ($entry['type']) {
                    self::T_CHECKPOINT => $seeded = true,
                    self::T_OUTBOX_INSERT => $inserted[$uuid] = true,
                    self::T_OUTBOX_ACK => $acked[$uuid] = true,
                    default => null,
                };
            }
            if (! $seeded) {
                return null;
            }

            return count(array_diff_key($inserted, $acked));
        } catch (Throwable) {
            return null;
        }
    }

    // ── maintenance ─────────────────────────────────────────────────────────

    /**
     * Hourly upkeep (called after every backup and by `edge:local:journal --maintain`): seed from the DB when the journal has
     * never been seeded or is degraded, then compact when due. Returns a non-secret summary.
     */
    public function maintain(string $connection = 'tenant'): array
    {
        if (! $this->enabled()) {
            return ['skipped' => 'not a branch server'];
        }
        if (! $this->crypto->available()) {
            return ['skipped' => 'no recovery key'];
        }
        $out = [];
        $state = $this->readState();
        $damaged = $this->damagedLines();
        if (empty($state['seeded_at']) || $this->degradedMarkers() !== [] || ! is_file($this->path()) || $damaged > 0) {
            $out['checkpoint'] = $this->checkpointFromDb($connection);
        }
        // A torn/foreign line is dropped by a compaction right after the re-seeding checkpoint.
        $out['compaction'] = $damaged > 0 ? $this->compact() : $this->compactIfDue();

        return $out;
    }

    /** Lines that are not well-formed journal envelopes (torn by a power cut, or foreign) — no decryption needed. */
    public function damagedLines(): int
    {
        if (! is_file($this->path())) {
            return 0;
        }
        $raw = $this->locked(LOCK_SH, fn () => (string) @file_get_contents($this->path()));
        $damaged = 0;
        foreach (explode("\n", $raw) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $doc = json_decode($line, true);
            if (! is_array($doc) || ($doc['f'] ?? null) !== self::FORMAT || ! isset($doc['k'], $doc['w'], $doc['p'])) {
                $damaged++;
            }
        }

        return $damaged;
    }

    /**
     * Journal a full copy of the appliance's own data from the DB (unsynced outbox rows, every credential, local customers
     * and addresses) followed by a checkpoint marker. Clears the degraded markers this checkpoint covers (failures recorded
     * before it started reading).
     */
    public function checkpointFromDb(string $connection = 'tenant'): array
    {
        $startedAt = now();
        $conn = DB::connection($connection);
        $schema = Schema::connection($connection);
        $entries = [];
        $counts = ['outbox' => 0, 'credentials' => 0, 'customers' => 0, 'addresses' => 0];

        if ($schema->hasTable('edge_sync_outbox')) {
            $rows = $conn->table('edge_sync_outbox')->where('state', '!=', EdgeSyncOutbox::STATE_ACKNOWLEDGED)->orderBy('id')->get();
            foreach ($rows as $row) {
                $data = [];
                foreach (self::OUTBOX_FIELDS as $field) {
                    $data[$field] = $row->{$field} ?? null;
                }
                $entries[] = [self::T_OUTBOX_INSERT, $data];
                $counts['outbox']++;
            }
        }
        if ($schema->hasTable('edge_local_user_credentials')) {
            foreach ($conn->table('edge_local_user_credentials')->orderBy('id')->get() as $row) {
                $data = [];
                foreach (self::CREDENTIAL_FIELDS as $field) {
                    $data[$field] = $row->{$field} ?? null;
                }
                $entries[] = [self::T_CREDENTIAL, $data];
                $counts['credentials']++;
            }
        }
        if ($schema->hasTable('customers') && $schema->hasColumn('customers', 'edge_origin')) {
            $uuids = [];
            foreach ($conn->table('customers')->where('edge_origin', 'local')->orderBy('id')->get() as $row) {
                $entries[] = [self::T_CUSTOMER, (array) $row];
                $uuids[(int) $row->id] = $row->customer_uuid ?? null;
                $counts['customers']++;
            }
            if ($schema->hasTable('customer_addresses') && $schema->hasColumn('customer_addresses', 'edge_origin')) {
                foreach ($conn->table('customer_addresses')->where('edge_origin', 'local')->orderBy('id')->get() as $row) {
                    $customerUuid = $uuids[(int) $row->customer_id] ?? $conn->table('customers')->where('id', $row->customer_id)->value('customer_uuid');
                    $entries[] = [self::T_ADDRESS, ['customer_uuid' => $customerUuid] + (array) $row];
                    $counts['addresses']++;
                }
            }
        }
        $entries[] = [self::T_CHECKPOINT, ['at' => $startedAt->toIso8601String(), 'counts' => $counts]];

        $this->appendMany($entries);

        $cleared = $this->clearDegradedUpTo($startedAt->getTimestamp());
        $this->writeState(fn (array $s) => array_merge($s, [
            'seeded_at' => $s['seeded_at'] ?? now()->toIso8601String(),
            'last_checkpoint_at' => now()->toIso8601String(),
            'last_checkpoint_counts' => $counts,
        ]));

        return ['counts' => $counts, 'degraded_markers_cleared' => $cleared];
    }

    /** Compact when due: once a day, or past the size limit (and at least twice the size the last compaction left). */
    public function compactIfDue(): ?array
    {
        if (! is_file($this->path())) {
            return null;
        }
        $size = (int) @filesize($this->path());
        $state = $this->readState();
        $last = isset($state['last_compacted_at']) ? strtotime((string) $state['last_compacted_at']) : false;
        $dueByAge = $last === false || (time() - $last) >= self::COMPACT_INTERVAL_SECONDS;
        $dueBySize = $size > $this->compactBytes() && $size > 2 * (int) ($state['size_after_compaction'] ?? 0);

        return ($dueByAge || $dueBySize) ? $this->compact() : null;
    }

    /**
     * Atomic rewrite (temp in the same folder + flush + fsync + rename) keeping only what a restore still needs. Works from
     * the journal alone (no DB) so it runs even when MySQL is down.
     */
    public function compact(): array
    {
        $result = $this->locked(LOCK_EX, function () {
            $path = $this->path();
            if (! is_file($path)) {
                return ['before_bytes' => 0, 'after_bytes' => 0, 'lines_before' => 0, 'lines_kept' => 0];
            }
            $raw = (string) file_get_contents($path);
            $parsed = $this->parse($raw);

            $acked = [];
            foreach ($parsed['lines'] as $line) {
                if (($line['entry']['type'] ?? null) === self::T_OUTBOX_ACK) {
                    $acked[(string) ($line['entry']['data']['sale_uuid'] ?? '')] = true;
                }
            }
            $keep = [];
            $seenInsert = [];
            $latest = []; // "<type>|<key>" => line index
            $rank = [];   // "<type>|<key>" => version rank of the kept line
            $keptAck = [];
            // The NEWEST state wins, not the last line: a checkpoint can write a row it read before a concurrent rotation's
            // own (later-committed, earlier-appended) line — so credentials rank by credential_version, customers and
            // addresses by updated_at; equal ranks fall back to file order.
            $pick = function (string $key, int $i, int $r) use (&$latest, &$rank) {
                if (! isset($rank[$key]) || $r >= $rank[$key]) {
                    $latest[$key] = $i;
                    $rank[$key] = $r;
                }
            };
            $ts = fn ($v) => $v ? (int) (strtotime((string) $v) ?: 0) : 0;
            foreach ($parsed['lines'] as $i => $line) {
                $entry = $line['entry'];
                if ($entry === null) {
                    if ($line['kind'] === 'undecryptable') {
                        $keep[$i] = $line['raw'];  // never drop what cannot be read with the keys at hand
                    }
                    continue;                      // torn / invalid lines carry nothing recoverable
                }
                $d = $entry['data'];
                switch ($entry['type']) {
                    case self::T_OUTBOX_INSERT:
                        $u = (string) ($d['sale_uuid'] ?? '');
                        if ($u !== '' && ! isset($acked[$u]) && ! isset($seenInsert[$u])) {
                            $seenInsert[$u] = true;
                            $keep[$i] = $line['raw'];
                        }
                        break;
                    case self::T_CREDENTIAL:
                        $pick(self::T_CREDENTIAL . '|' . ($d['user_id'] ?? ''), $i, (int) ($d['credential_version'] ?? 0));
                        break;
                    case self::T_CUSTOMER:
                        $pick(self::T_CUSTOMER . '|' . ($d['customer_uuid'] ?? ('id:' . ($d['id'] ?? ''))), $i, $ts($d['updated_at'] ?? null));
                        break;
                    case self::T_ADDRESS:
                        $pick(self::T_ADDRESS . '|' . ($d['address_uuid'] ?? ('id:' . ($d['id'] ?? ''))), $i, $ts($d['updated_at'] ?? null));
                        break;
                    case self::T_CHECKPOINT:
                        $pick(self::T_CHECKPOINT, $i, 0);
                        break;
                    case self::T_OUTBOX_ACK:
                        // A recent ack outlives its insert for ACK_KEEP_SECONDS: a restore from a backup that still holds the
                        // event as pending then re-marks it acknowledged instead of re-sending it (harmless — the Cloud
                        // answers already_applied — but noisy). Older backups have been pruned by then.
                        $u = (string) ($d['sale_uuid'] ?? '');
                        if ($u !== '' && ! isset($keptAck[$u]) && $ts($d['acknowledged_at'] ?? null) >= time() - self::ACK_KEEP_SECONDS) {
                            $keptAck[$u] = true;
                            $keep[$i] = $line['raw'];
                        }
                        break;
                    default:
                        break; // unknown types
                }
            }
            foreach ($latest as $i) {
                $keep[$i] = $parsed['lines'][$i]['raw'];
            }
            ksort($keep);
            $content = $keep === [] ? '' : implode("\n", $keep) . "\n";

            $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $h = @fopen($tmp, 'wb');
            if ($h === false) {
                throw new RuntimeException('JOURNAL_COMPACT: cannot create a temp file in ' . $this->directory());
            }
            try {
                $this->writeAll($h, $content);
                fflush($h);
                if (function_exists('fsync')) {
                    @fsync($h);
                }
            } finally {
                fclose($h);
            }
            if (! @rename($tmp, $path)) {
                @unlink($tmp);
                throw new RuntimeException('JOURNAL_COMPACT: cannot replace the journal file.');
            }

            return ['before_bytes' => strlen($raw), 'after_bytes' => strlen($content), 'lines_before' => count($parsed['lines']), 'lines_kept' => count($keep)];
        });

        $this->writeState(fn (array $s) => array_merge($s, [
            'last_compacted_at' => now()->toIso8601String(),
            'size_after_compaction' => $result['after_bytes'],
            'last_compaction' => $result,
        ]));

        return $result;
    }

    // ── status / degraded ───────────────────────────────────────────────────

    /** Non-secret status for edge:local:health. */
    public function status(): array
    {
        $markers = $this->degradedMarkers();
        $state = $this->readState();
        $path = $this->path();
        $dir = $this->directory();

        return [
            'enabled' => $this->enabled(),
            'available' => $this->enabled() && $this->crypto->available(),
            'dir' => $dir,
            'dir_writable' => is_dir($dir) ? is_writable($dir) : null,
            'file_present' => is_file($path),
            'size_bytes' => is_file($path) ? (int) @filesize($path) : 0,
            'seeded_at' => $state['seeded_at'] ?? null,
            'last_checkpoint_at' => $state['last_checkpoint_at'] ?? null,
            'last_compacted_at' => $state['last_compacted_at'] ?? null,
            'degraded' => $markers !== [],
            'degraded_since' => $markers !== [] ? $markers[0]['at_iso'] : null,
            'degraded_failures' => count($markers),
            'degraded_reason' => $markers !== [] ? $markers[count($markers) - 1]['reason'] : null,
        ];
    }

    /**
     * Per-failure markers under degraded/, oldest first. One file per failure (never a shared counter) so a checkpoint
     * can remove exactly the failures it covers without racing a new one.
     *
     * @return list<array{file: string, at: int, at_iso: string, reason: string}>
     */
    public function degradedMarkers(): array
    {
        $dir = $this->directory() . DIRECTORY_SEPARATOR . self::DEGRADED_DIR;
        if (! is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
            $doc = json_decode((string) @file_get_contents($file), true);
            $at = is_array($doc) ? (int) ($doc['at'] ?? 0) : (int) @filemtime($file);
            $out[] = ['file' => $file, 'at' => $at, 'at_iso' => date(DATE_ATOM, $at ?: time()), 'reason' => is_array($doc) ? (string) ($doc['reason'] ?? '') : 'unreadable marker'];
        }
        usort($out, fn ($a, $b) => $a['at'] <=> $b['at']);

        return $out;
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function afterCommit(string $connection, string $type, array $data): void
    {
        DB::connection($connection)->afterCommit(fn () => $this->appendSafely($type, $data));
    }

    /** Append after commit; any failure is recorded (log + degraded marker), never thrown into the sale. */
    public function appendSafely(string $type, array $data): bool
    {
        try {
            $this->append($type, $data);

            return true;
        } catch (Throwable $e) {
            $this->noteFailure($e, $type);

            return false;
        }
    }

    private function noteFailure(Throwable $e, string $type): void
    {
        try {
            $reason = mb_substr($e->getMessage(), 0, 300);
            if (str_starts_with($reason, 'JOURNAL_UNAVAILABLE')) {
                // No recovery key: the journal is OFF (edge:local:health says so); not a per-sale degradation.
                if (! self::$warnedUnavailable) {
                    self::$warnedUnavailable = true;
                    Log::warning('[edge-journal] journal is off: the backup recovery key is not configured');
                }

                return;
            }
            Log::error('[edge-journal] append failed — the sale is safe in the database; the journal is degraded until the next checkpoint', ['type' => $type, 'error' => $reason]);
            $dir = $this->directory() . DIRECTORY_SEPARATOR . self::DEGRADED_DIR;
            if (! is_dir($dir)) {
                @mkdir($dir, 0770, true);
            }
            $file = $dir . DIRECTORY_SEPARATOR . date('Ymd_His') . '-' . strtolower((string) Str::ulid()) . '.json';
            @file_put_contents($file, json_encode(['at' => time(), 'type' => $type, 'reason' => $reason], JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            // Nothing more can be done without failing the caller.
        }
    }

    private function clearDegradedUpTo(int $timestamp): int
    {
        $cleared = 0;
        foreach ($this->degradedMarkers() as $marker) {
            if ($marker['at'] <= $timestamp && @unlink($marker['file'])) {
                $cleared++;
            }
        }

        return $cleared;
    }

    private function encodeLine(string $type, array $data): string
    {
        $plain = json_encode(['type' => $type, 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $sealed = $this->crypto->seal($plain);

        return json_encode([
            'f' => self::FORMAT,
            'id' => (string) Str::ulid(),
            'at' => now()->format('Y-m-d\TH:i:s.uP'),
            'k' => $sealed['key_id'],
            'w' => $sealed['wrapped_dek'],
            'p' => $sealed['payload'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @return array{lines: list<array{raw: string, kind: string, entry: ?array}>, torn: int, invalid: int, undecryptable: int}
     */
    private function parse(string $raw): array
    {
        $rawLines = explode("\n", $raw);
        $lines = [];
        $torn = $invalid = $undecryptable = 0;
        foreach ($rawLines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $doc = json_decode($line, true);
            if (! is_array($doc)) {
                // Not even JSON: an append torn by a power cut (its entry never became durable).
                $torn++;
                $lines[] = ['raw' => $line, 'kind' => 'torn', 'entry' => null];
                continue;
            }
            if (($doc['f'] ?? null) !== self::FORMAT || ! isset($doc['k'], $doc['w'], $doc['p'])) {
                $invalid++;
                $lines[] = ['raw' => $line, 'kind' => 'invalid', 'entry' => null];
                continue;
            }
            try {
                $plain = json_decode($this->crypto->open((string) $doc['k'], (string) $doc['w'], (string) $doc['p']), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($plain) || ! isset($plain['type'])) {
                    throw new RuntimeException('bad payload');
                }
                $lines[] = ['raw' => $line, 'kind' => 'entry', 'entry' => [
                    'id' => (string) ($doc['id'] ?? ''), 'at' => (string) ($doc['at'] ?? ''), 'type' => (string) $plain['type'], 'data' => (array) ($plain['data'] ?? []),
                ]];
            } catch (Throwable) {
                $undecryptable++;
                $lines[] = ['raw' => $line, 'kind' => 'undecryptable', 'entry' => null];
            }
        }

        return ['lines' => $lines, 'torn' => $torn, 'invalid' => $invalid, 'undecryptable' => $undecryptable];
    }

    /** @param resource $h */
    private function writeAll($h, string $buffer): void
    {
        $offset = 0;
        $length = strlen($buffer);
        while ($offset < $length) {
            $n = fwrite($h, substr($buffer, $offset));
            if ($n === false || $n === 0) {
                throw new RuntimeException('JOURNAL_WRITE: write failed');
            }
            $offset += $n;
        }
    }

    private function compactBytes(): int
    {
        return max(64 * 1024, (int) config('edge.journal.compact_bytes', self::DEFAULT_COMPACT_BYTES));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private function locked(int $mode, callable $fn): mixed
    {
        $dir = $this->ensureDirectory();
        $lock = @fopen($dir . DIRECTORY_SEPARATOR . self::LOCK, 'c');
        if ($lock === false) {
            throw new RuntimeException('JOURNAL_LOCK: cannot open the lock file in ' . $dir);
        }
        try {
            $waited = 0;
            while (! flock($lock, $mode | LOCK_NB)) {
                if ($waited >= self::LOCK_WAIT_MS) {
                    throw new RuntimeException('JOURNAL_LOCK: the journal lock is busy.');
                }
                usleep(5_000);
                $waited += 5;
            }

            return $fn();
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function readState(): array
    {
        $file = $this->directory() . DIRECTORY_SEPARATOR . self::STATE;
        if (! is_file($file)) {
            return [];
        }
        $doc = json_decode((string) @file_get_contents($file), true);

        return is_array($doc) ? $doc : [];
    }

    /** Read-modify-write of the non-secret state file under the journal lock (atomic temp + fsync + rename). */
    private function writeState(callable $mutator): void
    {
        $this->locked(LOCK_EX, function () use ($mutator) {
            $file = $this->directory() . DIRECTORY_SEPARATOR . self::STATE;
            $next = $mutator($this->readState());
            $next['v'] = 1;
            $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $h = @fopen($tmp, 'wb');
            if ($h === false) {
                throw new RuntimeException('JOURNAL_STATE: cannot write ' . $tmp);
            }
            try {
                $this->writeAll($h, json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
                fflush($h);
                if (function_exists('fsync')) {
                    @fsync($h);
                }
            } finally {
                fclose($h);
            }
            if (! @rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException('JOURNAL_STATE: cannot replace ' . $file);
            }
        });
    }

    private function ensureDirectory(): string
    {
        $dir = $this->directory();
        if (! is_dir($dir) && ! @mkdir($dir, 0770, true) && ! is_dir($dir)) {
            throw new RuntimeException('JOURNAL_DIR: cannot create ' . $dir);
        }

        return $dir;
    }
}
