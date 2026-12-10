<?php

namespace Tests\MySql;

use App\Models\Edge\EdgeLocalMeta;
use App\Models\Master\Tenant;
use App\Models\Tenant\Branch;
use App\Services\Edge\EdgeApplianceHealthService;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeBootstrapService;
use App\Services\Edge\EdgeLocalBootstrapImporter;
use App\Services\Edge\EdgePairingService;
use App\Services\Edge\OfflineEdgeEntitlementService;
use App\Services\Edge\SelfHeal\EdgeKeptSnapshotStore;
use App\Services\Edge\SelfHeal\EdgeMySqlErrorLogScanner;
use App\Services\Edge\SelfHeal\EdgeNoMySqlControl;
use App\Services\Edge\SelfHeal\EdgeOwnDataRecoveryContract;
use App\Services\Edge\SelfHeal\EdgeSelfHealContext;
use App\Services\Edge\SelfHeal\EdgeSelfHealDb;
use App\Services\Edge\SelfHeal\EdgeSelfHealIntegrityProbe;
use App\Services\Edge\SelfHeal\EdgeSelfHealService;
use App\Services\Edge\SelfHeal\EdgeSelfHealState;
use App\Services\Edge\SelfHeal\EdgeSelfHealStepRunner;
use App\Services\Edge\SelfHeal\EdgeWriterTaskControl;
use App\Services\Tenancy\TenancyManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use Tests\MySql\Support\EdgeTestDatabases;

/**
 * EDGE 0.9.1 SELF-HEAL — the parts that need a real MySQL:
 *  - a VERIFIED Cloud bootstrap is kept encrypted (no plaintext on disk) and imports again into a fresh schema (the offline heal);
 *  - the LIGHTER repair (MySQL healthy, only the Edge schema damaged): every table moves into <db>_broken_<ts> in one atomic
 *    RENAME (FKs kept), the schema is rebuilt, the kept snapshot binds it again with no internet, the own data comes back, the
 *    K3 state file is seeded, an old proven broken schema is dropped;
 *  - the health report's integrity section.
 * Runs on its OWN Edge-local test DB (EdgeTestDatabases::local('selfheal')) and drops only the *_broken_* schemas it created.
 * No MySQL control and no data-folder instance are given: the data-folder path cannot run here (the shared server is never touched).
 */
class EdgeSelfHealMySqlTest extends MySqlTenantTestCase
{
    private string $edgeDb;

    private int $branchId;

    private array $package;

    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->edgeDb = EdgeTestDatabases::local('selfheal');
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-heal-mysql-' . bin2hex(random_bytes(4));
        foreach (['state', 'snapshots', 'heal'] as $d) {
            mkdir($this->tmp . DIRECTORY_SEPARATOR . $d, 0777, true);
        }
        config([
            'app.role' => 'branch_server',
            'edge.backup.recovery_key' => base64_encode(str_repeat('r', 32)),
            'edge.backup.recovery_key_id' => 'k-test',
            'edge.self_heal.snapshot_dir' => $this->tmp . DIRECTORY_SEPARATOR . 'snapshots',
            'edge.self_heal.keep_snapshot_enabled' => true,
            'edge.state.dir' => $this->tmp . DIRECTORY_SEPARATOR . 'state',
            'edge.sync.device_id' => 'device-A',
            'edge.sync.device_secret' => 'device-secret-test',
        ]);
        $this->seedCloudSource();
        $this->package = $this->buildRealPackage();
        $this->provisionEdgeDb(true);
    }

    protected function tearDown(): void
    {
        try {
            $pdo = $this->serverPdo();
            foreach ($pdo->query("SHOW DATABASES LIKE '" . str_replace('_', '\\_', $this->edgeDb) . "\\_broken\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $own) {
                $pdo->exec('DROP DATABASE IF EXISTS `' . $own . '`');   // only the broken schemas THIS test made from its own DB
            }
        } catch (\Throwable) {
        }
        EdgeSelfHealService::removeTree($this->tmp);
        config(['database.connections.tenant.database' => $this->tenantDb]);
        DB::purge('tenant');
        parent::tearDown();
    }

    // ── fixtures ────────────────────────────────────────────────────────────

    private function serverPdo(): PDO
    {
        $c = config('database.connections.tenant');

        return new PDO("mysql:host={$c['host']};port={$c['port']};charset=utf8mb4", $c['username'], $c['password'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function seedCloudSource(): void
    {
        $this->cleanTenant(['recipe_ingredients', 'recipes', 'unit_conversions', 'product_branch_prices', 'product_variants', 'products', 'categories', 'units',
            'branch_user', 'model_has_roles', 'roles', 'users', 'terminals', 'branches']);
        $conn = DB::connection('tenant');
        $this->branchId = $conn->table('branches')->insertGetId(['name' => 'A', 'code' => 'A', 'status' => 'active', 'timezone' => 'Asia/Karachi', 'created_at' => now(), 'updated_at' => now()]);
        $ea = $conn->table('units')->insertGetId(['code' => 'EA', 'name' => 'Each', 'unit_type' => 'quantity', 'base_factor' => 1, 'is_base' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $cat = $conn->table('categories')->insertGetId(['name' => 'Food', 'code' => 'FOOD', 'slug' => 'food', 'is_active' => 1, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('products')->insert(['category_id' => $cat, 'unit_id' => $ea, 'sku' => 'KEPTDISH', 'name' => 'Kept Dish', 'slug' => 'kept-dish', 'product_type' => 'simple', 'is_sellable' => 1, 'is_pos_visible' => 1, 'is_stock_tracked' => 0, 'default_selling_price' => 500, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function buildRealPackage(): array
    {
        $svc = new class(app(OfflineEdgeEntitlementService::class), app(TenancyManager::class), app(EdgePairingService::class)) extends EdgeBootstrapService {
            public function sectionsFor(Tenant $t, Branch $b): array
            {
                return $this->buildSections($t, $b);
            }
        };
        $tenant = new Tenant(['tenant_code' => 'restaurantdemo', 'business_name' => 'Demo', 'currency_code' => 'PKR']);
        $tenant->id = 42;
        $sections = $svc->sectionsFor($tenant, Branch::on('tenant')->find($this->branchId));
        $summary = [];
        foreach ($sections as $name => $rows) {
            $summary[$name] = ['hash' => hash('sha256', $svc->canonicalJson($rows)), 'count' => count($rows)];
        }
        $manifest = ['schema_version' => EdgeBootstrapService::SCHEMA_VERSION, 'snapshot_uuid' => 'snap-heal-1', 'tenant_code' => 'restaurantdemo', 'tenant_id' => 42,
            'branch_id' => $this->branchId, 'device_public_uuid' => 'device-A', 'activation_epoch' => 1, 'config_revision' => 1,
            'config_schema_version' => EdgeBootstrapService::CONFIG_SCHEMA_VERSION, 'source_revision' => 'rev-1', 'sections' => $summary];
        $manifest['manifest_hash'] = $svc->computeManifestHash(EdgeBootstrapService::SCHEMA_VERSION, 'snap-heal-1', 42, $this->branchId, 'device-A', 1, 1, EdgeBootstrapService::CONFIG_SCHEMA_VERSION, $summary);

        return ['manifest' => $manifest, 'sections' => $sections];
    }

    /** A fresh Edge schema on this test's own database ($drop: recreate the database first). Same steps as db-init. */
    public function provisionEdgeDb(bool $drop): void
    {
        if ($drop) {
            $pdo = $this->serverPdo();
            $pdo->exec("DROP DATABASE IF EXISTS `{$this->edgeDb}`");
            $pdo->exec("CREATE DATABASE `{$this->edgeDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
        config(['database.connections.tenant.database' => $this->edgeDb, 'database.connections.edge_local.database' => $this->edgeDb]);
        DB::purge('tenant');
        DB::purge('edge_local');
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/tenant', '--force' => true]);
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/edge', '--force' => true]);
    }

    private function healDb(): EdgeSelfHealDb
    {
        $c = config('database.connections.tenant');

        return new EdgeSelfHealDb(['host' => $c['host'], 'port' => $c['port'], 'database' => $this->edgeDb, 'username' => $c['username'], 'password' => $c['password'] ?? '']);
    }

    private function snapshotFiles(): array
    {
        return glob($this->tmp . DIRECTORY_SEPARATOR . 'snapshots' . DIRECTORY_SEPARATOR . 'edge-snapshot-*.enc') ?: [];
    }

    // ── tests ───────────────────────────────────────────────────────────────

    public function test_a_verified_bootstrap_is_kept_encrypted_and_binds_a_fresh_schema_again(): void
    {
        app(EdgeLocalBootstrapImporter::class)->import($this->package);
        $files = $this->snapshotFiles();
        $this->assertCount(1, $files, 'the verified bootstrap was sealed');
        $raw = (string) file_get_contents($files[0]);
        $this->assertStringNotContainsString('KEPTDISH', $raw, 'no plaintext menu on disk');
        $this->assertStringNotContainsString('device-secret-test', $raw);

        $kept = app(EdgeKeptSnapshotStore::class)->latest();
        $this->assertSame($this->package['manifest']['manifest_hash'], $kept['package']['manifest']['manifest_hash']);
        $this->assertSame('bootstrap', $kept['source']);

        // a second import of the same package keeps no second copy
        $this->provisionEdgeDb(true);
        $meta = app(EdgeLocalBootstrapImporter::class)->import($kept['package']);
        $this->assertSame(EdgeLocalMeta::STATE_BOOTSTRAPPED, $meta->runtime_state);
        $this->assertTrue(DB::connection('tenant')->table('products')->where('sku', 'KEPTDISH')->exists(), 'the kept snapshot rebuilt the menu');
        $this->assertCount(1, $this->snapshotFiles());

        // without a recovery key nothing is sealed (quietly) and the import stands
        config(['edge.backup.recovery_key' => '']);
        $this->provisionEdgeDb(true);
        $this->assertNull(app(EdgeKeptSnapshotStore::class)->keep(['manifest' => ['manifest_hash' => 'other'], 'sections' => []], 'bootstrap'));
    }

    public function test_the_lighter_repair_moves_the_damaged_schema_aside_and_rebuilds_it_offline_from_the_kept_snapshot(): void
    {
        // the bound appliance as it was before the damage: imported (snapshot kept) + one unsynced sale + one PIN
        app(EdgeLocalBootstrapImporter::class)->import($this->package);
        $edge = DB::connection('tenant');
        $edge->table('edge_sync_outbox')->insert(['sale_uuid' => 'SALE-HEAL-0001', 'envelope_schema_version' => 'v1', 'config_revision' => 1, 'activation_epoch' => 1,
            'envelope' => '{}', 'content_hash' => hash('sha256', 'x'), 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $tablesBefore = (int) $edge->selectOne('SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$this->edgeDb])->c;

        $db = $this->healDb();
        $own = new class($db) implements EdgeOwnDataRecoveryContract {
            public array $rows = [];

            public function __construct(private readonly EdgeSelfHealDb $db)
            {
            }

            public function captureFromLiveDb(): array
            {
                $this->rows = $this->db->connect(true)->query("SELECT * FROM edge_sync_outbox WHERE state <> 'acknowledged'")->fetchAll(PDO::FETCH_ASSOC);

                return ['ok' => true, 'file' => 'memory', 'counts' => ['outbox_unsynced' => count($this->rows), 'credentials' => 0, 'local_customers' => 0], 'unreadable_tables' => []];
            }

            public function restoreInto(?string $capturedFile): array
            {
                $pdo = $this->db->connect(true);
                foreach ($this->rows as $r) {
                    $pdo->prepare('INSERT INTO edge_sync_outbox (`' . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')')->execute(array_values($r));
                }

                return ['ok' => true, 'source' => 'capture', 'counts' => ['outbox_unsynced' => (int) $pdo->query("SELECT COUNT(*) FROM edge_sync_outbox WHERE state <> 'acknowledged'")->fetchColumn(), 'credentials' => 0, 'local_customers' => 0], 'missing' => []];
            }

            public function unsyncedEventCount(): ?int
            {
                return null;
            }
        };
        $test = $this;
        $runner = new class($test) extends EdgeSelfHealStepRunner {
            public array $calls = [];

            public function __construct(private readonly EdgeSelfHealMySqlTest $test)
            {
                parent::__construct();
            }

            public function artisan(array $args, int $timeoutSeconds = 600): array
            {
                $this->calls[] = $args[0];

                return match ($args[0]) {
                    'edge:local:db-init' => (function () {
                        $this->test->provisionEdgeDb(false);   // the same migrations db-init runs, on the database the heal emptied

                        return [0, 'Edge-local database initialised.', ''];
                    })(),
                    'edge:local:bootstrap-pull' => [1, '', 'EDGE_BOOTSTRAP_PULL_FAILED: cURL error 6: Could not resolve host'],
                    'edge:local:health' => [0, json_encode(['status' => 'ok', 'database' => ['reachable' => true, 'schema_present' => true], 'binding' => ['bound' => EdgeLocalMeta::query()->where('runtime_state', 'bootstrapped')->exists()]]), ''],
                    default => [0, '{}', ''],
                };
            }
        };
        $probe = new class extends EdgeSelfHealIntegrityProbe {
            public array $verdicts = [self::CORRUPT];

            public function __construct()
            {
                parent::__construct(new EdgeSelfHealStepRunner());
            }

            public function check(int $timeoutSeconds): array
            {
                $v = array_shift($this->verdicts) ?? self::OK;

                return ['verdict' => $v, 'results' => [['table' => 'sales_orders', 'status' => $v, 'msg' => $v === self::OK ? 'OK' : 'Corrupt']], 'seconds' => 0.01, 'detail' => null];
            }
        };
        $state = new EdgeSelfHealState(new EdgeAuthorityStateFile($this->tmp . DIRECTORY_SEPARATOR . 'state'));
        // an older proven broken schema of an earlier heal (must be dropped: newest 2 are kept) + one more proven
        $pdo = $this->serverPdo();
        foreach (['20261101000000', '20261102000000'] as $old) {
            $pdo->exec('CREATE DATABASE `' . $this->edgeDb . '_broken_' . $old . '`');
        }
        $state->put(['kept' => [
            ['kind' => 'schema', 'schema' => $this->edgeDb . '_broken_20261101000000', 'created_at' => '2026-11-01T00:00:00+00:00', 'heal_id' => 'old1', 'own_data_proven' => true],
            ['kind' => 'schema', 'schema' => $this->edgeDb . '_broken_20261102000000', 'created_at' => '2026-11-02T00:00:00+00:00', 'heal_id' => 'old2', 'own_data_proven' => true],
        ]]);
        $this->assertNull($state->stateFile()->read()['device_id'], 'a pre-0.9.1 box: no binding in the K3 state file yet');

        $ctx = new EdgeSelfHealContext($state, $db, null, new EdgeNoMySqlControl((int) config('database.connections.tenant.port'), 'test: no control of the shared server'),
            new EdgeWriterTaskControl('none'), $runner, $probe, $own, app(EdgeKeptSnapshotStore::class), new EdgeMySqlErrorLogScanner(),
            $this->tmp . DIRECTORY_SEPARATOR . 'selfheal.env', $this->tmp . DIRECTORY_SEPARATOR . 'heal');
        $now = CarbonImmutable::parse('2026-12-10T10:00:00+00:00');
        $r = (new EdgeSelfHealService($ctx))->run(['mode' => EdgeSelfHealService::MODE_IF_NEEDED, 'now' => $now, 'lock_wait_seconds' => 0]);

        $this->assertSame('healed', $r['result'], json_encode($r));
        $this->assertSame('schema', $r['kind']);
        $broken = $this->edgeDb . '_broken_20261210100000';
        $moved = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$broken}'")->fetchColumn();
        $this->assertSame($tablesBefore, $moved, 'every table moved aside in one RENAME (nothing dropped)');
        $this->assertSame('SALE-HEAL-0001', $pdo->query("SELECT sale_uuid FROM `{$broken}`.edge_sync_outbox")->fetchColumn(), 'the old rows are kept in the broken schema');
        $fks = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = '{$broken}'")->fetchColumn();
        $this->assertGreaterThan(0, $fks, 'foreign keys moved with their tables');

        // rebuilt + bound again from the kept snapshot, with no internet; own data back; K3 seeded
        DB::purge('tenant');
        // ... and the journal is checkpointed from the rebuilt DB before the writers come back (S4 K6)
        $this->assertSame(['edge:local:db-init', 'edge:local:bootstrap-pull', 'edge:local:health', 'edge:local:journal'], $runner->calls);
        $h = $state->heal();
        $this->assertSame('2026-12-10T10:00:00+00:00', $h['rebuilt_at'], 'the rebuild time is recorded (assertions issued before it can be refused)');
        $this->assertSame('ok', $h['journal_checkpoint']);
        $this->assertSame('snapshot', $h['bookmarks']['summary']['bootstrap']['source']);
        $this->assertTrue(DB::connection('tenant')->table('products')->where('sku', 'KEPTDISH')->exists());
        $this->assertSame('pending', DB::connection('tenant')->table('edge_sync_outbox')->where('sale_uuid', 'SALE-HEAL-0001')->value('state'));
        $this->assertSame('device-A', $state->stateFile()->read()['device_id'], 'the K3 state file was seeded from the rebuilt edge_local_meta');

        // kept artefacts: the new one + the newest old one; the oldest proven one is dropped
        $this->assertSame([$this->edgeDb . '_broken_20261101000000'], $h['bookmarks']['summary']['pruned']);
        $left = $pdo->query("SHOW DATABASES LIKE '" . str_replace('_', '\\_', $this->edgeDb) . "\\_broken\\_%'")->fetchAll(PDO::FETCH_COLUMN);
        sort($left);
        $this->assertSame([$this->edgeDb . '_broken_20261102000000', $broken], $left);

        // the health report's integrity section (non-secret)
        $report = app(EdgeApplianceHealthService::class)->report();
        $this->assertSame('healed', $report['integrity']['self_heal']['last_result'] ?? null, json_encode($report['integrity'] ?? null));
        $this->assertStringNotContainsString((string) (config('database.connections.tenant.password') ?: 'no-password-configured'), json_encode($report['integrity']));
    }
}
