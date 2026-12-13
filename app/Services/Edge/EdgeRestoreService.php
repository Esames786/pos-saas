<?php

namespace App\Services\Edge;

use App\Models\Edge\EdgeSyncOutbox;
use App\Support\EdgeRuntime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * OFFLINE EDGE PRODUCTIZATION — the appliance's guarded RESTORE authority (replacement-box recovery).
 *
 * Restores the recoverable local state from an encrypted backup, atomically. It decrypts through the recovery
 * key (EdgeBackupService::decodeAndVerify → EdgeBackupKeyProvider), NOT the dead appliance's APP_KEY.
 *
 * Guards, all BEFORE any mutation (fail closed):
 *   - integrity: the backup must decrypt (recovery key + MAC) and its checksum must match;
 *   - format + schema: an unrecognised format is refused; a schema generation newer than this build is
 *     refused; an equal/older-supported generation proceeds (older upgrades run edge:local:schema-upgrade);
 *   - identity: the backup's branch must equal the branch being recovered;
 *   - REFERENCE INTEGRITY: every config reference the recoverable rows need (products, payment methods,
 *     branch) must already resolve on this box — a fresh appliance must Cloud-bootstrap its config BEFORE
 *     restore. Disabling FK checks is NOT a substitute for missing config; this precheck is the guarantee;
 *   - 0.9.1 NO SILENT LOSS: the all-or-nothing restore REFUSES (RESTORE_WOULD_DROP_UNSYNCED) when the live outbox holds an
 *     unsynced event the backup does not contain — it would have been deleted (10 Dec 2026 finding C4). Use the merge mode.
 *
 * The apply is ONE transaction: reverse-delete then parents-first insert; FK checks are relaxed only for the
 * bulk mechanics of an internally-consistent snapshot, and a final in-transaction integrity pass re-verifies
 * the restored references before commit. Any failure rolls the whole thing back — the live DB is never left
 * half-overwritten. The un-synced outbox, acknowledged history, sale_uuid/content_hash and baseline/cutover
 * evidence all survive because they are in the backup. Partly-backed-up tables (EdgeBackupService::TABLE_FILTERS —
 * the till's own customers/addresses) are deleted and re-inserted only for those rows; Cloud-derived rows stay.
 *
 * 0.9.1 MERGE MODE (merge(), used by K9 EdgeOwnDataRecovery and `edge:local:restore --merge`): NEVER deletes and never
 * overwrites newer data. Own data first, each kind on its own (one bad kind never blocks another):
 *   - outbox by sale_uuid (a leased row comes back pending — its worker is gone; a different content_hash is a CONFLICT,
 *     reported, never overwritten);
 *   - PIN/password credentials by user_id (the higher credential_version wins; activation_epoch is NEVER rewritten);
 *   - the till's customers by customer_uuid and addresses by address_uuid (local ids kept when free);
 *   - edge_local_meta: an empty binding is restored; authority state comes from K3 authority.json when it matches the
 *     binding (never from an hour-old backup on its own).
 * Then, only while the appliance HOLDS authority (local_active / handing_back), the operational census (shifts, held
 * orders, table sessions, KOT, print history, stock baseline, …) in one transaction with insert-if-absent semantics and an
 * identity check (an id or *_uuid already used by a different row aborts that phase, reported).
 */
class EdgeRestoreService
{
    public const CONN = 'tenant';

    /** Tables merge() treats as the appliance's OWN data (row-level merge, each kind independently). */
    public const OWN_TABLES = ['edge_local_meta', 'edge_local_user_credentials', 'customers', 'customer_addresses', 'edge_sync_outbox'];

    /** EDGE 0.9.3 — the Cloud-issued stock position a STANDBY appliance takes back from its own copy (mergeStandbyStockPosition). */
    public const STOCK_POSITION_TABLES = ['edge_operational_stock_baselines', 'edge_operational_stock_balances', 'edge_operational_stock_movements'];

    /** The standby outcome of the operational phase; every standby outcome starts with it (nothing else is merged in standby). */
    public const STANDBY_SKIPPED = 'skipped: standby (the Cloud is the writer; operational state is re-pulled)';

    /** mergeStandbyStockPosition(): the source held no accepted stock position for this binding. */
    public const STANDBY_NO_STOCK_IN_SOURCE = '; no stock position for this binding in the source';

    /** Authority states in which the appliance is the branch's writer. */
    public const HOLDING_AUTHORITY = ['local_active', 'handing_back'];

    /** Mutable customer columns a newer till edit may update on a local-origin row (identity/ids never change). */
    private const IMMUTABLE_CUSTOMER_COLUMNS = ['id', 'customer_uuid', 'created_at', 'edge_origin', 'edge_created_at'];

    /**
     * [childTable, column, refTable] — CONFIG references the recoverable rows must resolve on the target box.
     * Only EXTERNAL (config) references belong here; intra-recoverable-set references (e.g. kot_batches ->
     * sales_orders) are satisfied by the parents-first restore order, not the precheck.
     */
    private const REFS = [
        ['shifts', 'branch_id', 'branches'],
        ['shifts', 'terminal_id', 'terminals'],
        ['restaurant_table_sessions', 'restaurant_table_id', 'restaurant_tables'],
        ['edge_local_table_reservations', 'restaurant_table_id', 'restaurant_tables'],
        ['sales_orders', 'branch_id', 'branches'],
        ['sales_order_lines', 'product_id', 'products'],
        ['sale_payments', 'payment_method_id', 'payment_methods'],
        ['kot_batch_lines', 'product_id', 'products'],
        ['edge_operational_stock_balances', 'product_id', 'products'],
        ['edge_operational_stock_movements', 'product_id', 'products'],
        // 0.9.1 census additions
        ['cash_count_lines', 'currency_denomination_id', 'currency_denominations'],
        ['sales_order_line_cancellations', 'void_reason_id', 'void_reasons'],
    ];

    /** @var array<string, list<string>> */
    private array $columns = [];

    public function __construct(private readonly EdgeBackupService $backups)
    {
    }

    public function restore(string $path, int $expectedBranchId): array
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new RuntimeException('RESTORE_NOT_BRANCH_SERVER: appliance restore runs only on a Branch Server.');
        }

        $payload = $this->backups->decodeAndVerify($path); // integrity + recovery-key decrypt

        $this->assertSchema((string) ($payload['schema_generation'] ?? ''));

        $backupBranch = $payload['binding']['branch_id'] ?? null;
        if ($backupBranch === null || (int) $backupBranch !== $expectedBranchId) {
            throw new RuntimeException('RESTORE_WRONG_IDENTITY: the backup branch does not match the branch being recovered.');
        }

        $tables = $payload['tables'];
        $this->assertReferenceIntegrity($tables); // config must resolve BEFORE we touch anything
        $this->assertNoUnsyncedLoss($tables);     // 0.9.1: never delete an unsynced event the backup does not hold

        $restored = [];
        $conn = DB::connection(self::CONN);
        try {
            $conn->statement('SET FOREIGN_KEY_CHECKS=0');
            $conn->transaction(function () use ($conn, $tables, &$restored) {
                // reverse-delete (children first) then parents-first insert. 0.9.1: only the tables the backup HOLDS — a table a
                // partial backup could not read (or an older backup never had) is left as it is, never emptied.
                foreach (array_reverse(EdgeBackupService::TABLES) as $table) {
                    if ($this->has($table) && array_key_exists($table, $tables)) {
                        $this->scoped($conn, $table)?->delete();
                    }
                }
                foreach (EdgeBackupService::TABLES as $table) {
                    if (! array_key_exists($table, $tables) || ! $this->has($table)) {
                        continue;
                    }
                    foreach (array_chunk($tables[$table], 500) as $chunk) {
                        if ($chunk !== []) {
                            $this->applyInsert($conn, $table, $chunk);
                        }
                    }
                    $restored[$table] = count($tables[$table]);
                }

                // In-transaction integrity pass: the committed snapshot must be referentially valid.
                $this->assertReferenceIntegrity($tables);
            });
        } finally {
            $conn->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // P5B §3 — IDENTITY FOLLOWS THE PAIRED DEVICE, STATE FOLLOWS THE BACKUP: a replacement machine restoring a dead
        // appliance's backup keeps its own (newly paired) device identity in the local binding; the dead device stays
        // revoked at the Cloud. Same device → no change.
        $deviceRebound = false;
        $currentDevice = (string) config('edge.sync.device_id', '');
        if ($currentDevice !== '' && $this->has('edge_local_meta')) {
            $meta = $conn->table('edge_local_meta')->where('singleton_guard', 1)->first(['device_uuid']);
            if ($meta && (string) $meta->device_uuid !== $currentDevice) {
                $conn->table('edge_local_meta')->where('singleton_guard', 1)->update(['device_uuid' => $currentDevice, 'updated_at' => now()]);
                $deviceRebound = true;
            }
        }

        return [
            'restored' => $restored,
            'device_rebound' => $deviceRebound,
            'binding' => $payload['binding'] ?? [],
            'created_at' => $payload['created_at'] ?? null,
            'software_version' => $payload['software_version'] ?? null,
            'schema_generation' => $payload['schema_generation'] ?? null,
        ];
    }

    // ── 0.9.1 merge mode ─────────────────────────────────────────────────────

    /**
     * MERGE the given decoded tables into the CURRENT database (never deletes, never overwrites newer data). See the class
     * doc. $isLiveCapture = the rows were read from the live DB moments ago (its meta authority is current), not a backup.
     *
     * @param  array<string, list<array<string,mixed>>>  $tables
     * @return array{counts: array<string, array<string,int>>, conflicts: list<string>, failed: array<string,string>, authority: array, operational: string}
     */
    public function merge(array $tables, bool $isLiveCapture = false): array
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new RuntimeException('RESTORE_NOT_BRANCH_SERVER: appliance restore runs only on a Branch Server.');
        }
        $counts = [];
        $conflicts = [];
        $failed = [];
        $authority = ['restored_from' => null, 'state' => null];

        // 1. binding + authority (a copy of ANOTHER tenant/branch is refused here, before anything else is merged)
        if ($this->has('edge_local_meta')) {
            try {
                $authority = $this->mergeMeta($tables['edge_local_meta'][0] ?? null, $isLiveCapture);
                $counts['edge_local_meta'] = [$authority['meta'] => 1];
            } catch (Throwable $e) {
                if (str_starts_with($e->getMessage(), 'RESTORE_WRONG_IDENTITY')) {
                    throw $e;
                }
                $failed['edge_local_meta'] = $this->short($e);
            }
        }

        // 2. credentials, 3. customers, 4. addresses, 5. outbox — each kind on its own transaction.
        $customerIdMap = [];
        $kinds = [
            'edge_local_user_credentials' => fn (array $row) => $this->mergeCredentialRow($row),
            'customers' => function (array $row) use (&$customerIdMap) {
                [$result, $id] = $this->mergeCustomerRow($row);
                if ($id !== null && isset($row['id'])) {
                    $customerIdMap[(int) $row['id']] = $id;
                }

                return $result;
            },
            'customer_addresses' => function (array $row) use (&$customerIdMap) {
                $customerId = isset($row['customer_id']) ? ($customerIdMap[(int) $row['customer_id']] ?? (int) $row['customer_id']) : null;

                return $this->mergeAddressRow($row, $customerId);
            },
            'edge_sync_outbox' => fn (array $row) => $this->mergeOutboxRow($row),
        ];
        foreach ($kinds as $table => $merge) {
            if (! array_key_exists($table, $tables) || ! $this->has($table)) {
                continue;
            }
            try {
                $tally = [];
                DB::connection(self::CONN)->transaction(function () use ($tables, $table, $merge, &$tally, &$conflicts) {
                    foreach ($tables[$table] as $row) {
                        $result = $merge((array) $row);
                        $tally[$result] = ($tally[$result] ?? 0) + 1;
                        if ($result === 'conflict') {
                            $conflicts[] = $table . ':' . ($row['sale_uuid'] ?? $row['customer_uuid'] ?? $row['address_uuid'] ?? $row['user_id'] ?? $row['id'] ?? '?');
                        }
                    }
                });
                $counts[$table] = $tally;
            } catch (Throwable $e) {
                $failed[$table] = $this->short($e);
            }
        }

        // 6. operational census — only while this appliance is the branch's writer.
        $holding = in_array((string) ($authority['state'] ?? ''), self::HOLDING_AUTHORITY, true);
        $operational = $holding ? $this->mergeOperational($tables, $counts) : $this->mergeStandbyStockPosition($tables, $counts);

        return ['counts' => $counts, 'conflicts' => $conflicts, 'failed' => $failed, 'authority' => $authority, 'operational' => $operational];
    }

    /**
     * One outbox row (from a backup, a capture or a journal entry). Returns inserted | existing | conflict.
     * A leased row returns pending (its lease owner died with the old database).
     */
    public function mergeOutboxRow(array $row): string
    {
        $conn = DB::connection(self::CONN);
        $uuid = (string) ($row['sale_uuid'] ?? '');
        if ($uuid === '' || ! isset($row['envelope'], $row['content_hash'])) {
            throw new RuntimeException('OUTBOX_ROW_INVALID: an outbox row without sale_uuid/envelope/content_hash cannot be restored.');
        }
        $existing = $conn->table('edge_sync_outbox')->where('sale_uuid', $uuid)->first(['id', 'content_hash']);
        if ($existing) {
            return hash_equals((string) $existing->content_hash, (string) $row['content_hash']) ? 'existing' : 'conflict';
        }
        $insert = $this->onlyColumns('edge_sync_outbox', $row);
        $state = (string) ($insert['state'] ?? EdgeSyncOutbox::STATE_PENDING);
        if (! in_array($state, [EdgeSyncOutbox::STATE_PENDING, EdgeSyncOutbox::STATE_ACKNOWLEDGED, EdgeSyncOutbox::STATE_FAILED_PERMANENT], true)) {
            $state = EdgeSyncOutbox::STATE_PENDING;
        }
        $insert['state'] = $state;
        if ($state === EdgeSyncOutbox::STATE_PENDING) {
            $insert['lease_owner'] = null;
            $insert['lease_expires_at'] = null;
        }
        $insert['attempts'] = (int) ($insert['attempts'] ?? 0);
        $insert['created_at'] = $insert['created_at'] ?? now();
        $insert['updated_at'] = now();
        $this->keepIdIfFree('edge_sync_outbox', $insert);
        $conn->table('edge_sync_outbox')->insert($insert);

        return 'inserted';
    }

    /**
     * Apply a journaled VERIFIED acknowledgement to a restored row (same sale_uuid AND content_hash). Returns
     * acked | already | missing | mismatch. Never touches a row whose bytes differ.
     */
    public function mergeOutboxAck(array $ack): string
    {
        $conn = DB::connection(self::CONN);
        $row = $conn->table('edge_sync_outbox')->where('sale_uuid', (string) ($ack['sale_uuid'] ?? ''))->first(['id', 'state', 'content_hash']);
        if (! $row) {
            return 'missing';
        }
        if (! hash_equals((string) $row->content_hash, (string) ($ack['content_hash'] ?? ''))) {
            return 'mismatch';
        }
        if ($row->state === EdgeSyncOutbox::STATE_ACKNOWLEDGED) {
            return 'already';
        }
        $conn->table('edge_sync_outbox')->where('id', $row->id)->update([
            'state' => EdgeSyncOutbox::STATE_ACKNOWLEDGED,
            'acknowledged_at' => $ack['acknowledged_at'] ?? now(),
            'ack_ingestion_uuid' => $ack['ack_ingestion_uuid'] ?? null,
            'ack_payload' => isset($ack['ack_payload']) ? json_encode($ack['ack_payload']) : null,
            'lease_owner' => null,
            'lease_expires_at' => null,
            'updated_at' => now(),
        ]);

        return 'acked';
    }

    /**
     * One credential row (by user_id). Returns inserted | updated | existing. The higher credential_version wins (a
     * rotation after the source copy); the activation_epoch is restored exactly as enrolled — never re-stamped.
     */
    public function mergeCredentialRow(array $row): string
    {
        $conn = DB::connection(self::CONN);
        $userId = (int) ($row['user_id'] ?? 0);
        if ($userId <= 0 || ! isset($row['credential_hash'])) {
            throw new RuntimeException('CREDENTIAL_ROW_INVALID: a credential without user_id/hash cannot be restored.');
        }
        $existing = $conn->table('edge_local_user_credentials')->where('user_id', $userId)->first(['id', 'credential_version']);
        $fields = $this->onlyColumns('edge_local_user_credentials', $row);
        unset($fields['failed_attempts'], $fields['locked_until'], $fields['last_authenticated_at']);
        if (! $existing) {
            $fields['failed_attempts'] = 0;
            $fields['created_at'] = $fields['created_at'] ?? now();
            $fields['updated_at'] = $fields['updated_at'] ?? now();
            $this->keepIdIfFree('edge_local_user_credentials', $fields);
            $conn->table('edge_local_user_credentials')->insert($fields);

            return 'inserted';
        }
        if ((int) ($row['credential_version'] ?? 0) > (int) $existing->credential_version) {
            unset($fields['id'], $fields['user_id'], $fields['created_at']);
            $conn->table('edge_local_user_credentials')->where('id', $existing->id)->update($fields + ['failed_attempts' => 0, 'locked_until' => null]);

            return 'updated';
        }

        return 'existing';
    }

    /**
     * One till-created customer (by customer_uuid). Returns [inserted|updated|existing, local id]. A local id already used
     * by another row gets the next local-range id instead (identity travels by uuid).
     *
     * @return array{0: string, 1: ?int}
     */
    public function mergeCustomerRow(array $row): array
    {
        $conn = DB::connection(self::CONN);
        $uuid = (string) ($row['customer_uuid'] ?? '');
        if ($uuid === '') {
            throw new RuntimeException('CUSTOMER_ROW_INVALID: a till customer without customer_uuid cannot be matched.');
        }
        $existing = $conn->table('customers')->where('customer_uuid', $uuid)->first();
        if ($existing) {
            $newer = isset($row['updated_at'], $existing->updated_at) && strtotime((string) $row['updated_at']) > strtotime((string) $existing->updated_at);
            if ($newer && (string) ($existing->edge_origin ?? '') === EdgeLocalCustomerService::ORIGIN_LOCAL) {
                $update = array_diff_key($this->onlyColumns('customers', $row), array_flip(self::IMMUTABLE_CUSTOMER_COLUMNS));
                $conn->table('customers')->where('id', $existing->id)->update($update);

                return ['updated', (int) $existing->id];
            }

            return ['existing', (int) $existing->id];
        }
        $insert = $this->onlyColumns('customers', $row);
        $insert['edge_origin'] = EdgeLocalCustomerService::ORIGIN_LOCAL;
        $id = isset($insert['id']) ? (int) $insert['id'] : 0;
        if ($id <= 0 || $conn->table('customers')->where('id', $id)->exists()) {
            $id = max(EdgeLocalCustomerService::LOCAL_ID_FLOOR, (int) $conn->table('customers')->max('id') + 1);
        }
        $insert['id'] = $id;
        $conn->table('customers')->insert($insert);

        return ['inserted', $id];
    }

    /** One till-created address (by address_uuid) under the given local customer id. Returns inserted | existing | orphan. */
    public function mergeAddressRow(array $row, ?int $customerId): string
    {
        $conn = DB::connection(self::CONN);
        $uuid = (string) ($row['address_uuid'] ?? '');
        if ($uuid !== '' && $conn->table('customer_addresses')->where('address_uuid', $uuid)->exists()) {
            return 'existing';
        }
        if ($customerId === null || ! $conn->table('customers')->where('id', $customerId)->exists()) {
            return 'orphan';
        }
        $insert = $this->onlyColumns('customer_addresses', $row);
        $insert['customer_id'] = $customerId;
        $insert['edge_origin'] = EdgeLocalCustomerService::ORIGIN_LOCAL;
        $id = isset($insert['id']) ? (int) $insert['id'] : 0;
        if ($id <= 0 || $conn->table('customer_addresses')->where('id', $id)->exists()) {
            $id = max(EdgeLocalCustomerService::LOCAL_ID_FLOOR, (int) $conn->table('customer_addresses')->max('id') + 1);
        }
        $insert['id'] = $id;
        $conn->table('customer_addresses')->insert($insert);

        return 'inserted';
    }

    /**
     * The binding row: restore it when the fresh schema has none; otherwise keep the fresh binding and only bring back
     * AUTHORITY (who is the writer) — from K3 authority.json when it matches this binding, else from a live capture.
     *
     * @return array{meta: string, restored_from: ?string, state: ?string}
     */
    private function mergeMeta(?array $source, bool $isLiveCapture): array
    {
        $conn = DB::connection(self::CONN);
        $current = $conn->table('edge_local_meta')->where('singleton_guard', 1)->first();
        if ($current === null) {
            if ($source === null) {
                return ['meta' => 'absent', 'restored_from' => null, 'state' => null];
            }
            $insert = $this->onlyColumns('edge_local_meta', $source);
            unset($insert['id']);
            // As the all-or-nothing restore (P5B §3): identity follows THIS machine's paired device, state follows the copy.
            $pairedDevice = (string) config('edge.sync.device_id', '');
            if ($pairedDevice !== '' && array_key_exists('device_uuid', $insert)) {
                $insert['device_uuid'] = $pairedDevice;
            }
            $conn->table('edge_local_meta')->insert($insert);
            $current = $conn->table('edge_local_meta')->where('singleton_guard', 1)->first();
            $metaResult = 'inserted';
        } else {
            $metaResult = 'existing';
            if ($source !== null && ((int) ($source['branch_id'] ?? 0) !== (int) $current->branch_id
                || (int) ($source['tenant_id'] ?? 0) !== (int) $current->tenant_id)) {
                throw new RuntimeException('RESTORE_WRONG_IDENTITY: the copy belongs to another tenant/branch than this Branch Server; nothing was merged.');
            }
        }
        // A replacement machine (new device identity) keeps its own binding; authority is never taken from another device.
        $sameDevice = $source === null || (string) ($source['device_uuid'] ?? '') === (string) $current->device_uuid;

        $file = (new EdgeAuthorityStateFile())->read();
        $fileMatches = $file !== null && $file['edge_state'] !== null
            && (string) $file['device_id'] === (string) $current->device_uuid
            && (int) $file['branch_id'] === (int) $current->branch_id;

        $update = [];
        $from = null;
        if ($fileMatches) {
            $from = 'state_file';
            $update = [
                'authority_state' => (string) $file['edge_state'],
                'authority_heartbeat_seq' => max((int) ($current->authority_heartbeat_seq ?? 0), (int) $file['seq'], (int) ($source['authority_heartbeat_seq'] ?? 0)),
            ];
            if (! empty($file['last_ack_at'])) {
                $update['authority_last_ack_at'] = date('Y-m-d H:i:s', (int) strtotime((string) $file['last_ack_at']));
            }
            if (! empty($file['lease_ttl_seconds'])) {
                $update['authority_lease_ttl_seconds'] = (int) $file['lease_ttl_seconds'];
            }
        } elseif ($isLiveCapture && $source !== null && $metaResult === 'existing' && $sameDevice) {
            $from = 'capture';
            foreach (['authority_state', 'authority_last_ack_at', 'authority_lease_ttl_seconds', 'authority_takeover_at', 'authority_state_reason'] as $col) {
                if (array_key_exists($col, $source)) {
                    $update[$col] = $source[$col];
                }
            }
            $update['authority_heartbeat_seq'] = max((int) ($current->authority_heartbeat_seq ?? 0), (int) ($source['authority_heartbeat_seq'] ?? 0));
        } elseif ($metaResult === 'inserted') {
            $from = $isLiveCapture ? 'capture' : 'backup_binding';
        }
        $update = $this->onlyColumns('edge_local_meta', $update);
        if ($update !== []) {
            $conn->table('edge_local_meta')->where('singleton_guard', 1)->update($update + ['updated_at' => now()]);
        }
        $state = (string) ($conn->table('edge_local_meta')->where('singleton_guard', 1)->value('authority_state') ?? 'standby');
        if ($metaResult === 'inserted' && ! $fileMatches && ! $isLiveCapture && in_array($state, self::HOLDING_AUTHORITY, true)) {
            // A backup alone never re-arms Local Mode: without the state file it may be an hour stale.
            $conn->table('edge_local_meta')->where('singleton_guard', 1)->update(['authority_state' => 'standby', 'updated_at' => now()]);
            $state = 'standby';
        }
        app()->forgetInstance(EdgeBranchContext::class);

        return ['meta' => $metaResult, 'restored_from' => $from, 'state' => $state];
    }

    /**
     * EDGE 0.9.3 (owner rule: offline always works) — in STANDBY the Cloud is the writer and operational state is re-pulled,
     * EXCEPT the stock position: only the Cloud can issue one, so after a rebuild with no internet Switch to Offline waited
     * for the internet ("no stock position yet" — Sandbox R4, 12 Dec). This binding's last ACCEPTED position (with its
     * balances and movements) comes back from the source copy: insert-if-absent, only when the rebuilt database holds no
     * accepted position at all (never a second accepted row), never one of another binding. The standby stock refresh
     * replaces it as soon as the Cloud answers (its watermark differs). Every outcome but a failure keeps the STANDBY_SKIPPED
     * prefix: nothing else is merged in standby.
     */
    public function mergeStandbyStockPosition(array $tables, array &$counts): string
    {
        if (! $this->has('edge_operational_stock_baselines') || ! $this->has('edge_local_meta')) {
            return self::STANDBY_SKIPPED;
        }
        $conn = DB::connection(self::CONN);
        $meta = $conn->table('edge_local_meta')->where('singleton_guard', 1)->first(['branch_id', 'device_uuid', 'activation_epoch']);
        if ($meta === null || (string) ($meta->device_uuid ?? '') === '') {
            return self::STANDBY_SKIPPED . '; no binding yet';
        }
        if ($conn->table('edge_operational_stock_baselines')->where('status', 'accepted')->exists()) {
            return self::STANDBY_SKIPPED . '; the stock position is already here';
        }
        $mine = array_values(array_filter(array_map(fn ($r) => (array) $r, (array) ($tables['edge_operational_stock_baselines'] ?? [])),
            fn (array $r) => (string) ($r['status'] ?? '') === 'accepted'
                && (int) ($r['branch_id'] ?? 0) === (int) $meta->branch_id
                && (string) ($r['device_uuid'] ?? '') === (string) $meta->device_uuid
                && (int) ($r['activation_epoch'] ?? 0) === (int) $meta->activation_epoch));
        if ($mine === []) {
            return self::STANDBY_SKIPPED . self::STANDBY_NO_STOCK_IN_SOURCE;
        }
        if (count($mine) > 1 || ! isset($mine[0]['id'])) {
            return 'stock position not restored: the source holds more than one accepted stock position for this binding (support needed)';
        }
        $baselineId = (int) $mine[0]['id'];
        $subset = ['edge_operational_stock_baselines' => $mine];
        foreach (['edge_operational_stock_balances', 'edge_operational_stock_movements'] as $table) {
            $subset[$table] = array_values(array_filter(array_map(fn ($r) => (array) $r, (array) ($tables[$table] ?? [])),
                fn (array $r) => (int) ($r['baseline_id'] ?? 0) === $baselineId));
        }
        $merged = $this->mergeOperational($subset, $counts);

        return $merged === 'merged'
            ? self::STANDBY_SKIPPED . '; the last stock position was restored from the copy (baseline ' . (string) ($mine[0]['baseline_uuid'] ?? '?') . ')'
            : 'stock position not restored: ' . $merged;
    }

    /** The operational census (non-own tables), insert-if-absent in ONE transaction; returns a one-line outcome. */
    private function mergeOperational(array $tables, array &$counts): string
    {
        $opTables = array_values(array_filter(EdgeBackupService::TABLES, fn ($t) => ! in_array($t, self::OWN_TABLES, true)
            && array_key_exists($t, $tables) && $tables[$t] !== [] && $this->has($t)));
        if ($opTables === []) {
            return 'nothing to merge';
        }
        $subset = array_intersect_key($tables, array_flip($opTables));
        try {
            $this->assertReferenceIntegrity($subset);
        } catch (RuntimeException $e) {
            return 'skipped: ' . $this->short($e);
        }
        $conn = DB::connection(self::CONN);
        $inserted = [];
        try {
            $conn->statement('SET FOREIGN_KEY_CHECKS=0');
            $conn->transaction(function () use ($conn, $opTables, $subset, &$inserted) {
                foreach ($opTables as $table) {
                    $this->assertNoIdentityConflict($table, $subset[$table]);
                    $n = 0;
                    foreach (array_chunk($subset[$table], 500) as $chunk) {
                        $n += (int) $conn->table($table)->insertOrIgnore(array_map(fn ($r) => $this->onlyColumns($table, (array) $r), $chunk));
                    }
                    $inserted[$table] = $n;
                }
            });
        } catch (Throwable $e) {
            return 'failed (rolled back): ' . $this->short($e);
        } finally {
            $conn->statement('SET FOREIGN_KEY_CHECKS=1');
        }
        foreach ($inserted as $table => $n) {
            $counts[$table] = ['inserted' => $n, 'existing' => count($subset[$table]) - $n];
        }

        return 'merged';
    }

    /** An id or *_uuid already used by a DIFFERENT row means the two histories disagree — refuse that phase. */
    private function assertNoIdentityConflict(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $conn = DB::connection(self::CONN);
        $first = (array) $rows[0];
        $uuidCols = array_values(array_filter(array_keys($first), fn ($c) => str_ends_with((string) $c, '_uuid') && in_array($c, $this->columnsOf($table), true)));
        if (array_key_exists('id', $first)) {
            foreach (array_chunk($rows, 500) as $chunk) {
                $byId = [];
                foreach ($chunk as $r) {
                    $byId[(int) $r['id']] = (array) $r;
                }
                $existing = $conn->table($table)->whereIn('id', array_keys($byId))->get(array_merge(['id'], $uuidCols));
                foreach ($existing as $e) {
                    foreach ($uuidCols as $c) {
                        if ((string) ($e->{$c} ?? '') !== (string) ($byId[(int) $e->id][$c] ?? '')) {
                            throw new RuntimeException("RESTORE_IDENTITY_CONFLICT: {$table} id {$e->id} already holds a different {$c}.");
                        }
                    }
                }
            }
        }
        foreach ($uuidCols as $c) {
            $map = [];
            foreach ($rows as $r) {
                $r = (array) $r;
                if (($r[$c] ?? null) !== null && $r[$c] !== '') {
                    $map[(string) $r[$c]] = (int) ($r['id'] ?? 0);
                }
            }
            foreach (array_chunk(array_keys($map), 500, true) as $values) {
                foreach ($conn->table($table)->whereIn($c, $values)->get(['id', $c]) as $e) {
                    if (array_key_exists('id', $first) && (int) $e->id !== $map[(string) $e->{$c}]) {
                        throw new RuntimeException("RESTORE_IDENTITY_CONFLICT: {$table}.{$c} already belongs to another row.");
                    }
                }
            }
        }
    }

    // ── shared helpers ──────────────────────────────────────────────────────

    /** The rows of a table the backup owns: the whole table, or only the TABLE_FILTERS rows of a partly-owned table. */
    private function scoped($conn, string $table)
    {
        $filter = EdgeBackupService::TABLE_FILTERS[$table] ?? null;
        if ($filter === null) {
            return $conn->table($table);
        }
        [$column, $value] = $filter;
        if (! Schema::connection(self::CONN)->hasColumn($table, $column)) {
            return null;
        }

        return $conn->table($table)->where($column, $value);
    }

    /** Refuse an all-or-nothing restore that would delete an unsynced outbox event the backup does not hold. */
    private function assertNoUnsyncedLoss(array $tables): void
    {
        if (! $this->has('edge_sync_outbox')) {
            return;
        }
        $inBackup = [];
        foreach ($tables['edge_sync_outbox'] ?? [] as $row) {
            $inBackup[(string) ($row['sale_uuid'] ?? '')] = true;
        }
        $live = DB::connection(self::CONN)->table('edge_sync_outbox')
            ->whereIn('state', [EdgeSyncOutbox::STATE_PENDING, EdgeSyncOutbox::STATE_LEASED, EdgeSyncOutbox::STATE_FAILED_PERMANENT])
            ->pluck('sale_uuid')->all();
        $lost = array_values(array_filter($live, fn ($u) => ! isset($inBackup[(string) $u])));
        if ($lost !== []) {
            throw new RuntimeException('RESTORE_WOULD_DROP_UNSYNCED: ' . count($lost) . ' unsynced event(s) written after this backup would be deleted '
                . '(e.g. ' . $lost[0] . '). Nothing was changed. Use edge:local:restore --merge, which keeps them.');
        }
    }

    /** Supported schema generations this build can restore (equal or a retained older one). */
    private function supportedSchemas(): array
    {
        return array_filter([(string) config('edge.config_schema')]);
    }

    private function assertSchema(string $backupSchema): void
    {
        $current = (string) config('edge.config_schema');
        if ($backupSchema === '' || $current === '') {
            return;
        }
        if (! in_array($backupSchema, $this->supportedSchemas(), true)) {
            // Not equal and not a retained older generation -> refuse (a future/newer or unknown schema).
            throw new RuntimeException("RESTORE_SCHEMA_INCOMPATIBLE: backup schema [{$backupSchema}] is not restorable by this build [{$current}].");
        }
        // (Older-but-supported generations run edge:local:schema-upgrade after restore; equal needs none.)
    }

    /** Every config id the recoverable rows reference must exist locally, else refuse (fail closed). */
    private function assertReferenceIntegrity(array $tables): void
    {
        foreach (self::REFS as [$child, $column, $refTable]) {
            if (! isset($tables[$child]) || ! $this->has($child) || ! $this->has($refTable)) {
                continue;
            }
            $ids = [];
            foreach ($tables[$child] as $row) {
                $v = $row[$column] ?? null;
                if ($v !== null && $v !== '') {
                    $ids[(int) $v] = true;
                }
            }
            $ids = array_keys($ids);
            if ($ids === []) {
                continue;
            }
            $present = DB::connection(self::CONN)->table($refTable)->whereIn('id', $ids)->pluck('id')->all();
            $missing = array_diff($ids, array_map('intval', $present));
            if ($missing !== []) {
                throw new RuntimeException(
                    "RESTORE_REFERENCE_UNRESOLVED: {$child}.{$column} references {$refTable} id(s) [" . implode(',', array_slice($missing, 0, 10)) . '] '
                    . 'that do not exist locally — Cloud-bootstrap the current config before restoring.'
                );
            }
        }
    }

    /** Keep only the columns this schema has (a source from an older/newer generation never breaks the insert). */
    private function onlyColumns(string $table, array $row): array
    {
        return array_intersect_key($row, array_flip($this->columnsOf($table)));
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= Schema::connection(self::CONN)->getColumnListing($table);
    }

    private function keepIdIfFree(string $table, array &$row): void
    {
        if (isset($row['id']) && DB::connection(self::CONN)->table($table)->where('id', (int) $row['id'])->exists()) {
            unset($row['id']);
        }
    }

    private function has(string $table): bool
    {
        return Schema::connection(self::CONN)->hasTable($table);
    }

    private function short(Throwable $e): string
    {
        return mb_substr(preg_replace('/\s*\(Connection: .*$/s', '', $e->getMessage()) ?? $e->getMessage(), 0, 300);
    }

    /** Insert one chunk of restored rows. Test-only seam so a mid-apply failure can prove atomic rollback. */
    protected function applyInsert($conn, string $table, array $chunk): void
    {
        $conn->table($table)->insert($chunk);
    }
}
