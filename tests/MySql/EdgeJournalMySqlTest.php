<?php

namespace Tests\MySql;

use App\Models\Edge\EdgeLocalUserCredential;
use App\Models\Edge\EdgeSyncOutbox;
use App\Models\Tenant\Branch;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Services\Edge\EdgeApplianceHealthService;
use App\Services\Edge\EdgeBackupService;
use App\Services\Edge\EdgeEnrollmentConsumer;
use App\Services\Edge\EdgeEnrollmentCrypto;
use App\Services\Edge\EdgeLocalAuthService;
use App\Services\Edge\EdgeLocalCustomerService;
use App\Services\Edge\EdgeLocalPosService;
use App\Services\Edge\EdgeRecoveryEnvelope;
use App\Services\Edge\EdgeRestoreService;
use App\Services\Edge\EdgeSaleEnvelopeBuilder;
use App\Services\Edge\EdgeSyncOutboxService;
use App\Services\Edge\SelfHeal\EdgeJournal;
use App\Services\Edge\SelfHeal\EdgeOwnDataRecovery;
use App\Services\Edge\SelfHeal\EdgeTolerantTableReader;
use App\Services\Sales\ShiftService;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\TenantFixtures;

/**
 * EDGE 0.9.1 SELF-HEAL — K6 journal + K9 capture on the REAL appliance write paths (one Edge-local database).
 *
 * Proves: a real offline sale (EdgeLocalPosService::completePaidSale) journals exactly ONE outbox entry, only AFTER its
 * transaction commits (none on rollback — neither an outer rollback nor a failure inside the sale's own transaction after
 * the outbox insert); a verified acknowledgement is journaled and compaction then drops the event; a failed append never
 * fails the sale, shows DEGRADED in edge:local:health, and the next backup re-seeds the journal; a backup with ONE
 * unreadable table (a really discarded InnoDB tablespace) completes as `partial` and writes the K5 heal.request; a heal
 * capture with one unreadable table still captures the rest and the journal fills the gap; a query that KILLS the
 * connection is reported and the capture carries on.
 */
class EdgeJournalMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;

    private const PIN = '482916';

    private int $branchId;
    private int $terminalId;
    private int $userId;
    private int $productId;
    private int $cashMethodId;
    private string $employeeCode;
    private string $root;
    private array $enrollmentKeys;
    /** @var array<string,string> table => CREATE TABLE statement, for tables whose tablespace a test discarded */
    private array $discarded = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        $this->ensureEdgeSchema();
        $this->cleanTenant(['edge_local_backups', 'edge_sync_outbox', 'edge_consumed_assertions', 'edge_auth_audit', 'edge_local_user_credentials',
            'edge_operational_stock_movements', 'edge_operational_stock_balances', 'edge_operational_stock_baselines', 'edge_local_meta',
            'kot_batch_lines', 'kot_batches', 'sales_ledgers', 'cash_bank_account_transactions', 'journal_lines', 'journal_entries',
            'stock_ledgers', 'stock_balances', 'sale_payments', 'sales_order_lines', 'sales_orders', 'customer_addresses', 'customers',
            'payment_methods', 'products', 'categories', 'shifts', 'terminals', 'branches', 'users']);

        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'edge-s4-journal-' . Str::lower(Str::random(8));
        $this->enrollmentKeys = EdgeEnrollmentCrypto::generateKeypair();
        config([
            'edge.journal.dir' => $this->root . DIRECTORY_SEPARATOR . 'journal',
            'edge.heal.dir' => $this->root . DIRECTORY_SEPARATOR . 'heal',
            'edge.backup.path' => $this->root . DIRECTORY_SEPARATOR . 'backups',
            'edge.state.dir' => $this->root . DIRECTORY_SEPARATOR . 'state',
            'edge.backup.recovery_key' => base64_encode(random_bytes(32)),
            'edge.backup.recovery_key_id' => 'k1',
            'edge.backup.retired_keys' => [],
            'edge.enrollment.signing_key' => $this->enrollmentKeys['secret'],
            'edge.enrollment.public_key' => $this->enrollmentKeys['public'],
            'edge.enrollment.assertion_ttl' => 900,
        ]);

        $this->branchId = $this->makeBranch(['allow_negative_stock' => 0]);
        $this->employeeCode = 'J' . Str::upper(Str::random(5));
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => $this->employeeCode]);
        $this->terminalId = $this->makeTerminal($this->branchId);
        $this->productId = $this->makeProduct($this->makeCategory(), ['inventory_consumption_method' => 'stock_item', 'is_stock_tracked' => 1, 'is_sellable' => 1, 'is_pos_visible' => 1, 'status' => 'active', 'default_selling_price' => 100]);
        $this->cashMethodId = $this->makePaymentMethod(['method_type' => 'cash']);
        $this->bindEdgeLocalMeta($this->branchId, 1);
        $this->asBranchServerRuntime();
        foreach ($this->onlinePosParityPermissions() as $permission) {
            $this->grantEdgePermission($this->userId, $permission);
        }
        $this->acceptTestBaseline([['product_id' => $this->productId, 'product_variant_id' => null, 'quantity' => 500]]);
        $this->actingAs(User::on('tenant')->find($this->userId), 'tenant');
        Auth::shouldUse('tenant');
    }

    protected function tearDown(): void
    {
        $this->rebuildDiscarded();
        $this->removeTree($this->root);
        $this->resetRuntimeRole();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function journal(): EdgeJournal
    {
        return app(EdgeJournal::class);
    }

    /** @return list<array> journal entry data of one type, in file order */
    private function journaled(string $type): array
    {
        return array_values(array_map(fn ($e) => $e['data'], array_filter($this->journal()->entries()['entries'], fn ($e) => $e['type'] === $type)));
    }

    private function openShift(): void
    {
        app(ShiftService::class)->open(Branch::on('tenant')->find($this->branchId), Terminal::on('tenant')->find($this->terminalId), $this->userId, 0.0);
    }

    private function sale(): SalesOrder
    {
        return app(EdgeLocalPosService::class)->completePaidSale([
            'order_type' => 'takeaway', 'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->productId, 'quantity' => 1]],
            'payments' => [['payment_method_id' => $this->cashMethodId, 'amount' => 100]],
        ], User::on('tenant')->find($this->userId), $this->terminalId);
    }

    private function enrolPin(string $pin): void
    {
        $now = time();
        $assertion = EdgeEnrollmentCrypto::sign([
            'version' => EdgeEnrollmentCrypto::ASSERTION_VERSION, 'purpose' => EdgeEnrollmentCrypto::PURPOSE,
            'tenant_id' => 42, 'tenant_code' => 'edgepos', 'branch_id' => $this->branchId, 'device_public_uuid' => 'test-device-uuid',
            'activation_epoch' => 1, 'user_id' => $this->userId, 'jti' => (string) Str::ulid(), 'issuer_user_id' => 1,
            'issued_at' => $now, 'expires_at' => $now + 300,
        ], $this->enrollmentKeys['secret']);
        app(EdgeEnrollmentConsumer::class)->consume($assertion, $pin, EdgeLocalUserCredential::TYPE_PIN);
    }

    /** Make a table really unreadable: discard its InnoDB tablespace (SELECT then fails with MySQL error 1814). */
    private function discardTablespace(string $table): void
    {
        $conn = DB::connection('tenant');
        $this->discarded[$table] = (string) ((array) $conn->selectOne("SHOW CREATE TABLE `{$table}`"))['Create Table'];
        $conn->statement('SET FOREIGN_KEY_CHECKS=0');
        $conn->statement("ALTER TABLE `{$table}` DISCARD TABLESPACE");
        $conn->statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Rebuild discarded tables empty with their exact definition (what the self-heal's fresh schema provides). */
    private function rebuildDiscarded(): void
    {
        if ($this->discarded === []) {
            return;
        }
        DB::purge('tenant');
        $conn = DB::connection('tenant');
        $conn->statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($this->discarded as $table => $create) {
            $conn->statement("DROP TABLE IF EXISTS `{$table}`");
            $conn->statement($create);
        }
        $conn->statement('SET FOREIGN_KEY_CHECKS=1');
        $this->discarded = [];
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    // ── K6: one sale → one entry, after commit ──────────────────────────────

    public function test_a_real_offline_sale_journals_exactly_one_outbox_entry_only_after_commit(): void
    {
        $this->openShift();
        $conn = DB::connection('tenant');

        $conn->beginTransaction(); // an outer unit of work: the sale's own transaction becomes a savepoint inside it
        try {
            $sale = $this->sale();
            $this->assertSame(1, EdgeSyncOutbox::where('sale_uuid', $sale->sale_uuid)->count(), 'the outbox row is written inside the transaction');
            $this->assertSame([], $this->journaled(EdgeJournal::T_OUTBOX_INSERT), 'nothing is journaled before the commit');
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }

        $inserts = $this->journaled(EdgeJournal::T_OUTBOX_INSERT);
        $this->assertCount(1, $inserts, 'exactly one journal entry for one sale');
        $row = DB::connection('tenant')->table('edge_sync_outbox')->where('sale_uuid', $sale->sale_uuid)->first();
        $this->assertSame($sale->sale_uuid, $inserts[0]['sale_uuid']);
        $this->assertSame($row->content_hash, $inserts[0]['content_hash']);
        $this->assertSame($row->envelope, $inserts[0]['envelope'], 'the FULL canonical envelope, byte for byte');

        // Encrypted at rest: neither the sale identity nor its envelope is readable in the file.
        $raw = (string) file_get_contents($this->journal()->path());
        $this->assertStringNotContainsString($sale->sale_uuid, $raw);
        $this->assertStringNotContainsString('takeaway', $raw);

        // A second sale outside any outer transaction: one more entry, and the append cost stays small.
        $second = $this->sale();
        $this->assertSame([$sale->sale_uuid, $second->sale_uuid], array_column($this->journaled(EdgeJournal::T_OUTBOX_INSERT), 'sale_uuid'));
        $this->assertNotNull(EdgeJournal::$lastAppendMs);
        fwrite(STDERR, sprintf("\n[s4-evidence] journal append for one sale (encrypt + lock + write + fsync): %.2f ms\n", EdgeJournal::$lastAppendMs));
        $this->assertLessThan(250, EdgeJournal::$lastAppendMs, 'a journal append must stay in the few-ms range (generous bound for a loaded CI disk)');
    }

    public function test_a_rolled_back_sale_never_appears_in_the_journal(): void
    {
        $this->openShift();
        $conn = DB::connection('tenant');

        // (a) the whole unit of work is rolled back after the sale completed inside it.
        $conn->beginTransaction();
        $sale = $this->sale();
        $conn->rollBack();
        $this->assertSame(0, EdgeSyncOutbox::where('sale_uuid', $sale->sale_uuid)->count());
        $this->assertSame([], $this->journaled(EdgeJournal::T_OUTBOX_INSERT), 'a rolled-back sale is never journaled');

        // (b) the sale's OWN transaction fails right AFTER its outbox row was created (the journal hook already fired).
        $this->app->bind(EdgeSyncOutboxService::class, fn ($app) => new class($app->make(EdgeSaleEnvelopeBuilder::class)) extends EdgeSyncOutboxService {
            public function createForPaidSale(SalesOrder $sale): EdgeSyncOutbox
            {
                parent::createForPaidSale($sale);
                throw new RuntimeException('forced failure after the outbox insert');
            }
        });
        try {
            $this->sale();
            $this->fail('the forced failure must abort the sale');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('forced failure after the outbox insert', $e->getMessage());
        }
        $this->assertSame(0, EdgeSyncOutbox::count(), 'the sale rolled back');
        $this->assertSame([], $this->journaled(EdgeJournal::T_OUTBOX_INSERT), 'its outbox row never reached the journal');
        $this->assertFalse($this->journal()->status()['degraded']);
    }

    // ── K6: acknowledgement + compaction ───────────────────────────────────

    public function test_an_acknowledgement_is_journaled_and_compaction_drops_the_event(): void
    {
        $this->journal()->maintain(); // install-time seeding (checkpoint) — the journal now vouches for the count
        $this->openShift();
        $a = $this->sale();
        $b = $this->sale();
        $this->assertSame(2, $this->journal()->unsyncedEventCount());

        // The verified Cloud ACK for $a through the real outbox state machine (lease → acknowledge).
        $svc = app(EdgeSyncOutboxService::class);
        $row = $svc->leaseSpecific($a->sale_uuid, 'test-worker');
        $svc->markAcknowledged($row, (string) Str::ulid(), ['status' => 'applied', 'sale_uuid' => $a->sale_uuid, 'content_hash' => $row->content_hash]);

        $acks = $this->journaled(EdgeJournal::T_OUTBOX_ACK);
        $this->assertCount(1, $acks);
        $this->assertSame($a->sale_uuid, $acks[0]['sale_uuid']);
        $this->assertSame(1, $this->journal()->unsyncedEventCount());
        $this->assertSame(1, app(EdgeOwnDataRecovery::class)->unsyncedEventCount());

        $before = filesize($this->journal()->path());
        $result = $this->journal()->compact();
        clearstatcache();
        $this->assertLessThan($before, filesize($this->journal()->path()));
        $this->assertSame([$b->sale_uuid], array_column($this->journaled(EdgeJournal::T_OUTBOX_INSERT), 'sale_uuid'), 'compaction dropped the acknowledged event and kept the unsynced one');
        $this->assertCount(1, $this->journaled(EdgeJournal::T_CHECKPOINT), 'the latest checkpoint marker is kept');
        $this->assertSame(1, $this->journal()->unsyncedEventCount());
        $this->assertSame(0, $this->journal()->entries()['torn']);
        $this->assertGreaterThan($result['lines_kept'], $result['lines_before']);
    }

    // ── K6: a failed append never fails the sale; visible; re-seeded ───────

    public function test_a_failed_append_never_fails_the_sale_is_visible_in_health_and_the_next_backup_reseeds(): void
    {
        $this->journal()->maintain();
        $this->openShift();
        $this->app->bind(EdgeJournal::class, fn ($app) => new class($app->make(EdgeRecoveryEnvelope::class)) extends EdgeJournal {
            public function append(string $type, array $data): void
            {
                throw new RuntimeException('JOURNAL_WRITE: simulated disk failure');
            }
        });

        $sale = $this->sale();
        $this->assertSame('paid', $sale->status, 'the sale completed although its journal append failed');
        $status = app(EdgeJournal::class)->status();
        $this->assertTrue($status['degraded']);
        $this->assertStringContainsString('simulated disk failure', (string) $status['degraded_reason']);
        $problems = implode("\n", app(EdgeApplianceHealthService::class)->report()['problems']);
        $this->assertStringContainsString('Sales journal is DEGRADED', $problems);
        $this->assertNull(app(EdgeJournal::class)->unsyncedEventCount(), 'a degraded journal never vouches for a count');
        $this->assertSame(1, app(EdgeOwnDataRecovery::class)->unsyncedEventCount(), 'the DB still answers');

        // The disk recovers; the hourly backup's journal maintenance re-seeds from the database.
        unset($this->app[EdgeJournal::class]);
        app(EdgeBackupService::class)->backup();
        $this->assertFalse($this->journal()->status()['degraded']);
        $this->assertContains($sale->sale_uuid, array_column($this->journaled(EdgeJournal::T_OUTBOX_INSERT), 'sale_uuid'), 'the checkpoint brought the sale into the journal');
        $this->assertStringNotContainsString('Sales journal', implode("\n", app(EdgeApplianceHealthService::class)->report()['problems']));
        $this->assertSame(1, $this->journal()->unsyncedEventCount());
    }

    // ── K6 hooks: PIN credential + till customer ───────────────────────────

    public function test_pin_enrolment_rotation_and_till_customers_are_journaled(): void
    {
        $this->enrolPin(self::PIN);
        $this->enrolPin('739104'); // rotation → credential_version 2
        // A login only touches counters — never journaled.
        app(EdgeLocalAuthService::class)->verifyForLogin($this->employeeCode, '739104');

        $creds = $this->journaled(EdgeJournal::T_CREDENTIAL);
        $this->assertSame([1, 2], array_map('intval', array_column($creds, 'credential_version')));
        $this->assertSame('pin', $creds[1]['credential_type']);
        $this->assertArrayNotHasKey('failed_attempts', $creds[1]);
        $this->assertStringStartsWith('$argon2id$', (string) $creds[1]['credential_hash'], 'only the Argon2id hash is journaled');

        [$customer] = app(EdgeLocalCustomerService::class)->quickStore(['name' => 'Till Customer', 'phone' => '0300' . random_int(1000000, 9999999), 'address' => 'House 1, Street 2']);
        app(EdgeLocalCustomerService::class)->storeAddress($customer, 'Shop 9, Main Road', 'Work');
        $customers = $this->journaled(EdgeJournal::T_CUSTOMER);
        $this->assertNotEmpty($customers);
        $this->assertSame($customer->customer_uuid, end($customers)['customer_uuid']);
        $this->assertSame(2, count(array_unique(array_column($this->journaled(EdgeJournal::T_ADDRESS), 'address_uuid'))));

        // Compaction keeps the NEWEST credential and one copy of each customer / address.
        $this->journal()->compact();
        $creds = $this->journaled(EdgeJournal::T_CREDENTIAL);
        $this->assertCount(1, $creds);
        $this->assertSame(2, (int) $creds[0]['credential_version']);
        $this->assertCount(1, $this->journaled(EdgeJournal::T_CUSTOMER));
        $this->assertCount(2, $this->journaled(EdgeJournal::T_ADDRESS));
    }

    // ── backup survives one unreadable table ───────────────────────────────

    public function test_a_backup_with_one_unreadable_table_completes_partial_and_requests_a_heal(): void
    {
        $this->openShift();
        $sale = $this->sale();
        DB::connection('tenant')->table('kot_batches')->insert(['id' => 777, 'event_uuid' => (string) Str::uuid(), 'sales_order_id' => $sale->id, 'sequence_no' => 1, 'event_type' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        $this->discardTablespace('kot_batch_lines');

        $row = app(EdgeBackupService::class)->backup();

        $this->assertSame(EdgeBackupService::STATUS_PARTIAL, $row->status);
        $this->assertSame(['kot_batch_lines'], array_keys($row->unreadable_tables));
        $this->assertStringContainsString('1814', $row->unreadable_tables['kot_batch_lines'], 'the real InnoDB error is recorded');
        $manifest = app(EdgeBackupService::class)->inspect($row->path);
        $this->assertSame(1, $manifest['table_counts']['edge_sync_outbox'], 'every other table was still backed up');
        $this->assertArrayHasKey('sales_orders', $manifest['table_counts']);
        $this->assertArrayHasKey('kot_batch_lines', $manifest['unreadable_tables']);
        $this->assertSame('partial', DB::connection('tenant')->table('edge_local_backups')->where('backup_uuid', $row->backup_uuid)->value('status'));
        $tables = app(EdgeBackupService::class)->decodeAndVerify($row->path)['tables'];
        $this->assertSame($sale->sale_uuid, $tables['edge_sync_outbox'][0]['sale_uuid']);
        $this->assertArrayNotHasKey('kot_batch_lines', $tables);

        $request = EdgeBackupService::healRequestPath();
        $this->assertStringStartsWith($this->root, $request, 'heal.request lives in the K3 state dir');
        $this->assertFileExists($request);
        $doc = json_decode((string) file_get_contents($request), true);
        $this->assertSame('backup', $doc['requested_by']);
        $this->assertStringContainsString('BACKUP_TABLE_UNREADABLE', $doc['reason']);
        $this->assertStringContainsString('kot_batch_lines', $doc['reason']);
        $this->assertStringContainsString('PARTIAL', implode("\n", app(EdgeApplianceHealthService::class)->report()['problems']));

        // The operator restore never empties a table the partial backup could not read.
        $this->rebuildDiscarded();
        DB::connection('tenant')->table('kot_batch_lines')->insert(['kot_batch_id' => 777, 'product_id' => $this->productId, 'product_name' => 'Widget', 'quantity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        app(EdgeRestoreService::class)->restore($row->path, $this->branchId);
        $this->assertSame(1, DB::connection('tenant')->table('kot_batch_lines')->count(), 'a table missing from the backup is left as it is');
    }

    // ── K9 capture: one unreadable table; a killed connection ──────────────

    public function test_capture_with_one_unreadable_table_still_captures_the_rest_and_the_journal_fills_the_gap(): void
    {
        $this->journal()->maintain();
        $this->openShift();
        $this->enrolPin(self::PIN);
        [$customer] = app(EdgeLocalCustomerService::class)->quickStore(['name' => 'Capture Customer', 'phone' => '0301' . random_int(1000000, 9999999), 'address' => 'Lane 4']);
        $a = $this->sale();
        $b = $this->sale();
        $this->discardTablespace('edge_local_user_credentials');

        $capture = app(EdgeOwnDataRecovery::class)->captureFromLiveDb();
        $this->assertTrue($capture['ok']);
        $this->assertSame(['edge_local_user_credentials'], $capture['unreadable_tables']);
        $this->assertSame(2, $capture['counts']['edge_sync_outbox']);
        $this->assertSame(1, $capture['counts']['customers']);
        $this->assertSame(1, $capture['counts']['customer_addresses']);
        $this->assertFalse($capture['authority_held']);
        $this->assertStringStartsWith($this->root . DIRECTORY_SEPARATOR . 'heal', $capture['file']);
        $raw = (string) file_get_contents($capture['file']);
        $this->assertStringNotContainsString($a->sale_uuid, $raw, 'the capture is encrypted');
        $payload = app(EdgeOwnDataRecovery::class)->decodeAny($capture['file']);
        $this->assertEqualsCanonicalizing([$a->sale_uuid, $b->sale_uuid], array_column($payload['tables']['edge_sync_outbox'], 'sale_uuid'));
        $this->assertArrayNotHasKey('edge_local_user_credentials', $payload['tables']);

        // The heal rebuilds the broken table (fresh schema); the capture merges back and the JOURNAL restores the PIN.
        $this->rebuildDiscarded();
        $this->assertSame(0, DB::connection('tenant')->table('edge_local_user_credentials')->count());
        $result = app(EdgeOwnDataRecovery::class)->restoreInto($capture['file']);
        $this->assertTrue($result['ok'], json_encode($result['missing']));
        $this->assertSame(['existing' => 2], $result['counts']['source']['edge_sync_outbox']);
        $this->assertSame(['inserted' => 1], $result['counts']['journal'][EdgeJournal::T_CREDENTIAL]);
        $this->assertSame($this->userId, (int) app(EdgeLocalAuthService::class)->verifyForLogin($this->employeeCode, self::PIN)->id, 'PIN login works after the heal');
        $this->assertSame(1, DB::connection('tenant')->table('customers')->where('customer_uuid', $customer->customer_uuid)->count());
    }

    public function test_a_query_that_kills_the_connection_is_reported_and_the_capture_carries_on(): void
    {
        $this->openShift();
        app(EdgeLocalCustomerService::class)->quickStore(['name' => 'Kill Customer', 'phone' => '0302' . random_int(1000000, 9999999)]);
        $sale = $this->sale();

        $recovery = new class(app(EdgeBackupService::class), app(EdgeRestoreService::class), app(EdgeJournal::class), app(EdgeRecoveryEnvelope::class)) extends EdgeOwnDataRecovery {
            protected function tableReader(): EdgeTolerantTableReader
            {
                return new class('tenant', 5, 200) extends EdgeTolerantTableReader {
                    protected function readRows(Connection $conn, string $table, ?Closure $filter): array
                    {
                        if ($table === 'customers') {
                            // The server kills this reader's connection mid-read (what a crashing mysqld does to it).
                            $id = (int) $conn->selectOne('SELECT CONNECTION_ID() AS id')->id;
                            $c = config('database.connections.tenant');
                            (new PDO("mysql:host={$c['host']};port={$c['port']}", $c['username'], $c['password'] ?? ''))->exec('KILL ' . $id);
                        }

                        return parent::readRows($conn, $table, $filter);
                    }
                };
            }
        };

        $capture = $recovery->captureFromLiveDb();
        $this->assertTrue($capture['ok']);
        $this->assertSame(['customers'], $capture['unreadable_tables'], 'only the table whose read lost the connection is unreadable');
        $this->assertFalse($capture['consistent'], 'the rest was read on a NEW connection (a second snapshot)');
        $this->assertSame(1, $capture['counts']['edge_sync_outbox'], 'tables after the killed read were still captured');
        $this->assertSame($sale->sale_uuid, $recovery->decodeAny($capture['file'])['tables']['edge_sync_outbox'][0]['sale_uuid']);
        $this->assertSame(1, (int) DB::connection('tenant')->table('edge_sync_outbox')->count(), 'the application connection works again');
    }

}
