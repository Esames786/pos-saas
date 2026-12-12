<?php

namespace Tests\MySql;

use App\Models\Edge\EdgeLocalUserCredential;
use App\Models\Tenant\Branch;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Services\Edge\EdgeBackupService;
use App\Services\Edge\EdgeEnrollmentConsumer;
use App\Services\Edge\EdgeEnrollmentCrypto;
use App\Services\Edge\EdgeLocalAuthService;
use App\Services\Edge\EdgeLocalCustomerService;
use App\Services\Edge\EdgeLocalPosService;
use App\Services\Edge\EdgeOperationalBaselineService;
use App\Services\Edge\EdgeSyncSender;
use App\Services\Edge\SelfHeal\EdgeJournal;
use App\Services\Edge\SelfHeal\EdgeOwnDataRecovery;
use App\Services\Sales\ShiftService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Tests\MySql\Support\EdgeCloudBridgeFixture;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\EdgeTestDatabases;
use Tests\MySql\Support\TenantFixtures;

/**
 * EDGE 0.9.1 SELF-HEAL — the P5 DRILL (docs/plans/edge-branch-server-self-heal-2026-12-10.md): "never lose an offline sale,
 * even if MySQL is completely destroyed". Two real databases, real code on both ends (EdgeCloudBridgeFixture).
 *
 *   1. The appliance (its own schema, built by edge:local:db-init + the bootstrap) takes N real offline sales
 *      (EdgeLocalPosService::completePaidSale), a real PIN enrolment (signed assertion → EdgeEnrollmentConsumer) and a till
 *      customer (EdgeLocalCustomerService::quickStore).
 *   2. The hourly encrypted backup runs.
 *   3. M more sales, a PIN ROTATION and a second customer — none of them in any backup.
 *   4. The WHOLE local schema is dropped (MySQL destroyed). The journal alone still says how many events are unsynced.
 *   5. The schema is rebuilt (db-init + bootstrap) and K9 restoreInto(null) runs: newest backup + journal replay.
 *   6. All N+M events are back exactly once, pending, byte-identical; the ROTATED PIN logs in; both customers are back.
 *   7. The real sender (EdgeSyncSender) delivers them to the test Cloud: each sale lands on the Cloud EXACTLY once.
 *   8. MySQL is destroyed AGAIN after the sync: the heal brings every event back ACKNOWLEDGED (journaled acks) — nothing is
 *      re-sent and the Cloud still holds each sale once.
 */
class EdgeOwnDataRecoveryDrillMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;
    use EdgeCloudBridgeFixture;

    private const CONFIG_TABLES = ['branches', 'users', 'categories', 'units', 'products', 'terminals', 'payment_methods'];
    private const N = 3;
    private const M = 2;
    private const PIN_FIRST = '582047';
    private const PIN_ROTATED = '916384';

    private int $branchId;
    private int $userId;
    private int $terminalId;
    private int $productId;
    private int $cashMethodId;
    private string $employeeCode;
    private array $tenantConnection;
    private array $enrollmentKeys;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/edge', '--force' => true]);
        $this->cloudDb = (string) config('database.connections.tenant.database');
        $this->edgeDb = EdgeTestDatabases::local('p5'); // this drill DROPS it: its own per-worktree name, never a shared one
        $this->tenantConnection = (array) config('database.connections.tenant');

        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'edge-s4-p5-' . Str::lower(Str::random(8));
        $this->enrollmentKeys = EdgeEnrollmentCrypto::generateKeypair();
        config([
            // Outside MySQL, on the appliance's data root: what survives the database.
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

        // ── the Cloud's truth ──
        $this->cleanTenant([
            'edge_branch_authority_leases', 'edge_inbound_return_ingestions', 'edge_inbound_sale_ingestions', 'kot_batches', 'print_jobs',
            'sales_ledgers', 'cash_bank_account_transactions', 'journal_lines', 'journal_entries', 'accounts', 'cash_bank_accounts', 'stock_ledgers', 'stock_balances', 'inventory_batches',
            'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'customer_addresses', 'customers', 'payment_methods', 'products', 'categories', 'units', 'terminals', 'branches', 'users',
        ]);
        (new \Database\Seeders\Tenant\DefaultChartOfAccountsSeeder())->run();
        $this->branchId = $this->makeBranch(['name' => 'Drill Branch', 'allow_negative_stock' => 0]);
        $this->employeeCode = 'P5' . Str::upper(Str::random(4));
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => $this->employeeCode]);
        $this->terminalId = $this->makeTerminal($this->branchId);
        $conn = DB::connection('tenant');
        $pc = $conn->table('units')->insertGetId(['code' => 'pc', 'name' => 'Piece', 'unit_type' => 'quantity', 'base_factor' => 1, 'is_base' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->productId = $this->makeProduct($this->makeCategory(), ['name' => 'Drill Burger', 'unit_id' => $pc, 'inventory_consumption_method' => 'stock_item', 'is_stock_tracked' => 1, 'is_sellable' => 1, 'is_pos_visible' => 1, 'status' => 'active', 'default_selling_price' => 100]);
        $this->cashMethodId = $this->makePaymentMethod(['method_type' => 'cash']);
        $accountId = $conn->table('accounts')->where('code', '1000')->value('id') ?? $conn->table('accounts')->value('id');
        $cbId = $conn->table('cash_bank_accounts')->insertGetId(['code' => 'TILL', 'name' => 'Till', 'account_type' => 'cash', 'account_id' => $accountId, 'current_balance' => 0, 'is_active' => 1, 'is_default' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('payment_methods')->where('id', $this->cashMethodId)->update(['cash_bank_account_id' => $cbId]);
        $batchId = $conn->table('inventory_batches')->insertGetId(['batch_key' => "b-{$this->branchId}-{$this->productId}", 'branch_id' => $this->branchId, 'product_id' => $this->productId, 'batch_no' => 'B1', 'received_date' => now()->toDateString(), 'unit_cost' => 40, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('stock_balances')->insert(['balance_key' => "{$this->branchId}-{$this->productId}-0-{$batchId}", 'branch_id' => $this->branchId, 'product_id' => $this->productId, 'inventory_batch_id' => $batchId, 'quantity_on_hand' => 100, 'average_cost' => 40, 'created_at' => now(), 'updated_at' => now()]);
        $this->registerCloudTenantAndDevice($this->branchId, 1);

        // ── the appliance: a genuinely fresh schema (db-init) + the bootstrap ──
        $this->provisionAppliance();
    }

    protected function tearDown(): void
    {
        $this->cleanupCloudRegistration();
        config(['database.connections.tenant' => $this->tenantConnection]);
        $this->useDb($this->cloudDb);
        Auth::guard('tenant')->logout();
        $this->resetRuntimeRole();
        if (is_dir($this->root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->root);
        }
        parent::tearDown();
    }

    // ── appliance lifecycle ────────────────────────────────────────────────

    private function serverPdo(): PDO
    {
        $c = $this->tenantConnection;

        return new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['username'], $c['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** MySQL destroyed: the whole appliance schema is gone. */
    private function destroyApplianceDatabase(): void
    {
        DB::purge('tenant');
        DB::purge('edge_local');
        $this->serverPdo()->exec('DROP DATABASE IF EXISTS `' . $this->edgeDb . '`');
    }

    /** edge:local:db-init (the real command, Migrator path) on an absent schema, then the bootstrap. */
    private function provisionAppliance(bool $withStockPosition = true): void
    {
        $c = $this->tenantConnection;
        config(['database.connections.edge_local' => array_merge((array) config('database.connections.edge_local', []), [
            'host' => $c['host'], 'port' => $c['port'], 'database' => $this->edgeDb, 'username' => $c['username'], 'password' => $c['password'] ?? '',
        ])]);
        $this->destroyApplianceDatabase();

        config(['app.role' => 'branch_server']);
        try {
            $code = Artisan::call('edge:local:db-init');
            $this->assertSame(0, $code, 'edge:local:db-init: ' . Artisan::output());
        } finally {
            // db-init maps the tenant connection onto edge_local (the appliance path); the harness switches by database name.
            config(['database.connections.tenant' => $this->tenantConnection, 'app.role' => null]);
            $this->useDb($this->cloudDb);
        }

        // The bootstrap: config rows at their stable Cloud ids (only the columns the appliance schema has — db-init builds the
        // appliance's own schema plan, without Cloud-only columns), the binding, the synced permissions, the baseline.
        $rows = [];
        $this->asCloud(function () use (&$rows) {
            foreach (self::CONFIG_TABLES as $t) {
                $rows[$t] = array_map(fn ($r) => (array) $r, DB::connection('tenant')->table($t)->get()->all());
            }
        });
        $this->asEdge(function () use ($rows) {
            $conn = DB::connection('tenant');
            $conn->statement('SET FOREIGN_KEY_CHECKS=0');
            foreach ($rows as $t => $tableRows) {
                $columns = array_flip(\Illuminate\Support\Facades\Schema::connection('tenant')->getColumnListing($t));
                $conn->table($t)->delete();
                foreach (array_chunk($tableRows, 200) as $chunk) {
                    $conn->table($t)->insert(array_map(fn ($r) => array_intersect_key($r, $columns), $chunk));
                }
            }
            $conn->statement('SET FOREIGN_KEY_CHECKS=1');
        });
        $this->asEdge(function () use ($withStockPosition) {
            $this->bindEdgeLocalMeta($this->branchId, 1, $this->cloudTenantId, $this->cloudDeviceUuid, 1);
            DB::connection('tenant')->table('edge_local_meta')->update(['bootstrap_schema' => config('edge.bootstrap_schema'), 'config_schema_version' => config('edge.config_schema'), 'tenant_code' => $this->bridgeTenantCode]);
            foreach ($this->onlinePosParityPermissions() as $permission) {
                $this->grantEdgePermission($this->userId, $permission);
            }
            if ($withStockPosition) {
                $this->acceptTestBaseline([['product_id' => $this->productId, 'product_variant_id' => null, 'quantity' => 100]]);
            }
        });
    }

    private function cashier(): User
    {
        $user = User::on('tenant')->find($this->userId);
        Auth::guard('tenant')->setUser($user);
        Auth::shouldUse('tenant');

        return $user;
    }

    private function sale(): SalesOrder
    {
        return app(EdgeLocalPosService::class)->completePaidSale([
            'order_type' => 'takeaway', 'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->productId, 'quantity' => 1]],
            'payments' => [['payment_method_id' => $this->cashMethodId, 'amount' => 100]],
        ], $this->cashier(), $this->terminalId);
    }

    private function enrolPin(string $pin): void
    {
        $now = time();
        $assertion = EdgeEnrollmentCrypto::sign([
            'version' => EdgeEnrollmentCrypto::ASSERTION_VERSION, 'purpose' => EdgeEnrollmentCrypto::PURPOSE,
            'tenant_id' => $this->cloudTenantId, 'tenant_code' => $this->bridgeTenantCode, 'branch_id' => $this->branchId,
            'device_public_uuid' => $this->cloudDeviceUuid, 'activation_epoch' => 1, 'user_id' => $this->userId,
            'jti' => (string) Str::ulid(), 'issuer_user_id' => 1, 'issued_at' => $now, 'expires_at' => $now + 300,
        ], $this->enrollmentKeys['secret']);
        app(EdgeEnrollmentConsumer::class)->consume($assertion, $pin, EdgeLocalUserCredential::TYPE_PIN);
    }

    /** @return array<string, array{state: string, content_hash: string, envelope: string}> */
    private function applianceOutbox(): array
    {
        return $this->asEdge(fn () => DB::connection('tenant')->table('edge_sync_outbox')->orderBy('id')->get(['sale_uuid', 'state', 'content_hash', 'envelope'])
            ->mapWithKeys(fn ($r) => [$r->sale_uuid => ['state' => $r->state, 'content_hash' => $r->content_hash, 'envelope' => $r->envelope]])->all());
    }

    private function evidence(string $line): void
    {
        fwrite(STDERR, "\n[s4-p5] " . $line);
    }

    // ── the drill ──────────────────────────────────────────────────────────

    public function test_p5_drill_mysql_destroyed_every_offline_sale_pin_and_customer_comes_back_and_lands_on_the_cloud_exactly_once(): void
    {
        // 1. Local Mode: N offline sales, a PIN enrolment, a till customer (the install wizard seeded the journal).
        $customerA = $this->asEdge(function () {
            app(EdgeJournal::class)->maintain();
            $this->cashier();
            app(ShiftService::class)->open(Branch::on('tenant')->find($this->branchId), Terminal::on('tenant')->find($this->terminalId), $this->userId, 500.0);
            $this->enrolPin(self::PIN_FIRST);
            [$customer] = app(EdgeLocalCustomerService::class)->quickStore(['name' => 'Drill Customer A', 'phone' => '0321' . random_int(1000000, 9999999), 'address' => 'House 7, Block C']);
            for ($i = 0; $i < self::N; $i++) {
                $this->sale();
            }

            return $customer->customer_uuid;
        });

        // 2. The hourly encrypted backup.
        $backup = $this->asEdge(fn () => app(EdgeBackupService::class)->backup());
        $this->assertSame(EdgeBackupService::STATUS_COMPLETED, $backup->status);
        $this->assertSame(self::N, $backup->table_counts['edge_sync_outbox']);

        // 3. After the backup: M more sales, a PIN ROTATION, a second customer — in no backup at all.
        $customerB = $this->asEdge(function () {
            for ($i = 0; $i < self::M; $i++) {
                $this->sale();
            }
            $this->enrolPin(self::PIN_ROTATED);
            [$customer] = app(EdgeLocalCustomerService::class)->quickStore(['name' => 'Drill Customer B', 'phone' => '0333' . random_int(1000000, 9999999)]);

            return $customer->customer_uuid;
        });
        $before = $this->applianceOutbox();
        $this->assertCount(self::N + self::M, $before);
        $this->assertSame(array_fill_keys(array_keys($before), 'pending'), array_map(fn ($r) => $r['state'], $before));

        // 4. MySQL destroyed. With no database at all, the journal still knows what is unsynced.
        $this->destroyApplianceDatabase();
        $this->assertSame(self::N + self::M, $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->unsyncedEventCount()), 'unsynced count from the journal alone');
        $this->evidence('schema dropped; unsyncedEventCount() from the journal = ' . (self::N + self::M));

        // 5. The heal: a fresh schema (db-init + bootstrap), then K9 restoreInto(null) = newest backup + journal replay.
        $this->provisionAppliance();
        $this->assertSame([], $this->applianceOutbox(), 'the rebuilt schema starts empty');
        $this->assertSame(0, $this->asEdge(fn () => DB::connection('tenant')->table('edge_local_user_credentials')->count()));
        $result = $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->restoreInto(null));
        $this->assertTrue($result['ok'], json_encode($result['missing']));
        $this->assertSame('backup:' . basename($backup->path), $result['source']);
        $this->assertSame(['inserted' => self::N], $result['counts']['source']['edge_sync_outbox']);
        $this->assertSame(self::M, $result['counts']['journal'][EdgeJournal::T_OUTBOX_INSERT]['inserted'], 'the M sales after the backup came from the journal');
        $this->assertSame(0, $result['activation_epoch']['stale_credentials']);
        $this->evidence('restoreInto(null): ' . json_encode(['source' => $result['source'], 'counts' => $result['counts'], 'missing' => $result['missing']]));

        // 6. Every event exactly once, pending, byte-identical.
        $after = $this->applianceOutbox();
        $this->assertSame(array_keys($before), array_keys($after), 'all N+M events, each exactly once');
        foreach ($before as $uuid => $row) {
            $this->assertSame('pending', $after[$uuid]['state']);
            $this->assertSame($row['content_hash'], $after[$uuid]['content_hash']);
            $this->assertSame($row['envelope'], $after[$uuid]['envelope'], 'byte-identical envelope');
        }
        $this->asEdge(function () use ($customerA, $customerB) {
            // The ROTATED PIN logs in; the superseded one does not.
            $this->assertSame($this->userId, (int) app(EdgeLocalAuthService::class)->verifyForLogin($this->employeeCode, self::PIN_ROTATED)->id);
            try {
                app(EdgeLocalAuthService::class)->verifyForLogin($this->employeeCode, self::PIN_FIRST);
                $this->fail('the superseded PIN must not log in');
            } catch (\RuntimeException $e) {
                $this->assertSame('Invalid credentials.', $e->getMessage());
            }
            $this->assertSame(2, (int) DB::connection('tenant')->table('edge_local_user_credentials')->where('user_id', $this->userId)->value('credential_version'));
            $this->assertSame(2, DB::connection('tenant')->table('customers')->whereIn('customer_uuid', [$customerA, $customerB])->where('edge_origin', 'local')->count());
            $idA = DB::connection('tenant')->table('customers')->where('customer_uuid', $customerA)->value('id');
            $this->assertSame(1, DB::connection('tenant')->table('customer_addresses')->where('customer_id', $idA)->count(), 'the till address came back with its customer');
        });

        // A second heal pass merges nothing new (idempotent).
        $again = $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->restoreInto(null));
        $this->assertTrue($again['ok']);
        $this->assertSame(['existing' => self::N], $again['counts']['source']['edge_sync_outbox']);
        $this->assertCount(self::N + self::M, $this->applianceOutbox());

        // 7. The WAN is back: the REAL sender delivers every event to the test Cloud.
        $this->configureApplianceCloudUrls();
        $this->bridgeCloud();
        $results = $this->asEdge(function () {
            $out = [];
            for ($i = 0; $i < 20; $i++) {
                $r = app(EdgeSyncSender::class)->sendNext('p5-worker');
                if ($r === 'idle') {
                    break;
                }
                $out[] = $r;
            }

            return $out;
        });
        $this->assertSame(array_fill(0, self::N + self::M, 'acknowledged'), $results);
        $this->assertCloudHoldsEachSaleOnce(array_keys($before));
        $this->assertSame(array_fill_keys(array_keys($before), 'acknowledged'), array_map(fn ($r) => $r['state'], $this->applianceOutbox()));
        $this->evidence('sender: ' . count($results) . ' x acknowledged; Cloud sales_orders per sale_uuid = 1');

        // 8. MySQL destroyed AGAIN after the sync: the heal brings every event back ACKNOWLEDGED — nothing is re-sent.
        $this->destroyApplianceDatabase();
        $this->assertSame(0, $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->unsyncedEventCount()));
        $this->provisionAppliance();
        $second = $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->restoreInto(null));
        $this->assertTrue($second['ok'], json_encode($second['missing']));
        $this->assertSame(array_fill_keys(array_keys($before), 'acknowledged'), array_map(fn ($r) => $r['state'], $this->applianceOutbox()));
        $this->assertSame('idle', $this->asEdge(fn () => app(EdgeSyncSender::class)->sendNext('p5-worker')));
        $this->assertCloudHoldsEachSaleOnce(array_keys($before));
        $this->evidence('second destruction after sync: ' . count($before) . ' events restored acknowledged; sender idle; Cloud unchanged' . "\n");
    }

    /** @param list<string> $saleUuids */
    private function assertCloudHoldsEachSaleOnce(array $saleUuids): void
    {
        $this->asCloud(function () use ($saleUuids) {
            foreach ($saleUuids as $uuid) {
                $this->assertSame(1, DB::connection('tenant')->table('sales_orders')->where('sale_uuid', $uuid)->count(), "Cloud holds sale {$uuid} exactly once");
                $this->assertSame(1, DB::connection('tenant')->table('edge_inbound_sale_ingestions')->where('sale_uuid', $uuid)->where('status', 'applied')->count());
            }
            $this->assertSame(count($saleUuids), DB::connection('tenant')->table('sales_orders')->whereIn('sale_uuid', $saleUuids)->count());
        });
    }

    /** The accepted stock position of the appliance binding (null = none), its on-hand for the drill product, and how many are accepted. */
    private function stockPosition(): array
    {
        return $this->asEdge(function () {
            $accepted = app(EdgeOperationalBaselineService::class)->currentAccepted();

            return [
                'uuid' => $accepted?->baseline_uuid,
                'on_hand' => $accepted ? $this->edgeOnHand((int) $accepted->id, $this->productId) : null,
                'accepted_rows' => DB::connection('tenant')->table('edge_operational_stock_baselines')->where('status', 'accepted')->count(),
            ];
        });
    }

    public function test_a_standby_rebuild_with_no_internet_gets_the_last_stock_position_back_from_the_backup(): void
    {
        // 0.9.3 (Sandbox R4, 12 Dec): the data folder deleted, no internet. The rebuild loaded the kept menu snapshot and the
        // own data, but no stock position ("no stock position yet") - so Switch to Offline waited for the internet.
        $this->assertSame('standby', $this->asEdge(fn () => (string) DB::connection('tenant')->table('edge_local_meta')->value('authority_state')));
        $this->asEdge(fn () => DB::connection('tenant')->table('edge_operational_stock_balances')->where('product_id', $this->productId)->update(['quantity_on_hand' => 73]));
        $before = $this->stockPosition();
        $this->assertNotNull($before['uuid']);
        $this->assertSame(73.0, $before['on_hand']);
        $this->assertSame(EdgeBackupService::STATUS_COMPLETED, $this->asEdge(fn () => app(EdgeBackupService::class)->backup())->status);

        $this->provisionAppliance(withStockPosition: false);   // MySQL gone: a fresh schema + the snapshot; the Cloud cannot issue a position
        $this->assertNull($this->stockPosition()['uuid'], 'the rebuilt database has no stock position of its own');

        $result = $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->restoreInto(null));
        $this->assertStringContainsString('the last stock position was restored', $result['operational'], json_encode($result));
        $after = $this->stockPosition();
        $this->assertSame($before['uuid'], $after['uuid'], 'the same accepted position (same identity): the standby refresh replaces it when the Cloud answers');
        $this->assertSame(73.0, $after['on_hand'], 'its balances came back exactly');
        $this->assertSame(1, $after['accepted_rows']);

        // Again: the position is already here - never a second accepted row (that would be authority corruption).
        $again = $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->restoreInto(null));
        $this->assertStringContainsString('the stock position is already here', $again['operational']);
        $this->assertSame(1, $this->stockPosition()['accepted_rows']);
    }

    public function test_a_standby_rebuild_from_a_live_capture_takes_the_stock_position_from_the_newest_backup(): void
    {
        // A broken but readable database: the standby capture holds only the own tables, so the stock position comes from a backup.
        $before = $this->stockPosition();
        $this->assertSame(EdgeBackupService::STATUS_COMPLETED, $this->asEdge(fn () => app(EdgeBackupService::class)->backup())->status);
        $capture = $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->captureFromLiveDb());
        $this->assertTrue($capture['ok'], json_encode($capture));
        $this->assertArrayNotHasKey('edge_operational_stock_baselines', $capture['counts'], 'a standby capture holds the own tables only');

        $this->provisionAppliance(withStockPosition: false);
        $result = $this->asEdge(fn () => app(EdgeOwnDataRecovery::class)->restoreInto($capture['file']));
        $this->assertStringContainsString('the last stock position was restored', $result['operational'], json_encode($result));
        $this->assertArrayHasKey('stock_position_from_backup', $result['counts']);
        $this->assertSame($before['uuid'], $this->stockPosition()['uuid']);
        $this->assertSame(100.0, $this->stockPosition()['on_hand']);
    }
}
