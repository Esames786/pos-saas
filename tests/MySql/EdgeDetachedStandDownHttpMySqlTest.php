<?php

namespace Tests\MySql;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Services\Edge\EdgeAuthorityLeaseService;
use App\Services\Edge\EdgeAuthorityService;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeAuthorityTick;
use App\Services\Edge\EdgeLocalPosService;
use App\Services\Edge\EdgeLocalReturnService;
use App\Services\Edge\EdgePosRuntimeFactory;
use App\Services\Sales\ShiftService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\MySql\Support\EdgeCloudBridgeFixture;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\TenantFixtures;

/**
 * EDGE 0.9.1 (K2, appliance side) — the Owner DETACHES a Branch Server that is SELLING OFFLINE: it STANDS DOWN and its offline
 * sales still reach the Cloud exactly once. Real code on both ends, TWO databases (EdgeCloudBridgeFixture), the real 0.9.1 Cloud.
 *
 *   local_active + Owner Detach  → the next beat (local_active) is refused 409 EDGE_DETACHED
 *                                → the appliance stands down: standby, the state file FIRST then edge_local_meta, audited
 *                                  "detached by Owner on the Cloud"; the till refuses new sales with the plain message;
 *   normal standby beats         → the Cloud acknowledges (detached = true) and the outbox drains: sale + return ingested ONCE;
 *   never                        → a 409 loop, the handback endpoint, the Cloud lease moving back to the box.
 */
class EdgeDetachedStandDownHttpMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;
    use EdgeCloudBridgeFixture;

    private const CONFIG_TABLES = ['branches', 'users', 'categories', 'units', 'products', 'terminals', 'payment_methods'];

    private int $branchId;
    private int $userId;
    private int $terminalId;
    private int $burgerId;
    private int $cashMethodId;
    /** @var list<string> every bridged Cloud path, in order */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/edge', '--force' => true]);
        $this->provisionTwoDatabases();

        // ── the Cloud ──
        $this->cleanTenant([
            'edge_branch_authority_leases', 'edge_inbound_return_ingestions', 'edge_inbound_sale_ingestions', 'sales_return_lines', 'sales_returns', 'sales_ledgers',
            'cash_bank_account_transactions', 'journal_lines', 'journal_entries', 'accounts', 'cash_bank_accounts', 'stock_ledgers', 'stock_balances', 'inventory_batches',
            'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'payment_methods', 'products', 'categories', 'units', 'terminals', 'branches', 'users',
        ]);
        (new \Database\Seeders\Tenant\DefaultChartOfAccountsSeeder())->run();
        $this->branchId = $this->makeBranch(['name' => 'Stand-down Branch', 'allow_negative_stock' => 0]);
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => 'SD' . Str::random(4)]);
        $this->terminalId = $this->makeTerminal($this->branchId);
        $conn = DB::connection('tenant');
        $pc = $conn->table('units')->insertGetId(['code' => 'pc', 'name' => 'Piece', 'unit_type' => 'quantity', 'base_factor' => 1, 'is_base' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $cat = $this->makeCategory();
        $this->burgerId = $this->makeProduct($cat, ['name' => 'Burger', 'unit_id' => $pc, 'inventory_consumption_method' => 'stock_item', 'is_stock_tracked' => 1, 'is_sellable' => 1, 'is_pos_visible' => 1, 'status' => 'active', 'default_selling_price' => 100]);
        $this->cashMethodId = $this->makePaymentMethod(['method_type' => 'cash']);
        $accountId = $conn->table('accounts')->where('code', '1000')->value('id') ?? $conn->table('accounts')->value('id');
        $cbId = $conn->table('cash_bank_accounts')->insertGetId(['code' => 'TILL', 'name' => 'Till', 'account_type' => 'cash', 'account_id' => $accountId, 'current_balance' => 0, 'is_active' => 1, 'is_default' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('payment_methods')->where('id', $this->cashMethodId)->update(['cash_bank_account_id' => $cbId]);
        $batchId = $conn->table('inventory_batches')->insertGetId(['batch_key' => "b-{$this->branchId}-{$this->burgerId}", 'branch_id' => $this->branchId, 'product_id' => $this->burgerId, 'batch_no' => 'B1', 'received_date' => now()->toDateString(), 'unit_cost' => 40, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('stock_balances')->insert(['balance_key' => "{$this->branchId}-{$this->burgerId}-0-{$batchId}", 'branch_id' => $this->branchId, 'product_id' => $this->burgerId, 'inventory_batch_id' => $batchId, 'quantity_on_hand' => 100, 'average_cost' => 40, 'created_at' => now(), 'updated_at' => now()]);
        $this->registerCloudTenantAndDevice($this->branchId, 1);

        // ── the appliance ──
        $this->mirrorConfigToAppliance(self::CONFIG_TABLES);
        $this->asEdge(function () {
            $this->cleanTenant([
                'edge_returnable_sale_lines', 'edge_returnable_sales', 'edge_local_connection_transitions', 'edge_baseline_cutovers', 'edge_sync_outbox',
                'edge_operational_stock_movements', 'edge_operational_stock_balances', 'edge_operational_stock_baselines', 'edge_local_user_credentials', 'edge_local_meta',
                'sales_return_lines', 'sales_returns', 'sales_ledgers', 'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'manager_approvals',
            ]);
            $this->bindEdgeLocalMeta($this->branchId, 1, $this->cloudTenantId, $this->cloudDeviceUuid, 1);
            DB::connection('tenant')->table('edge_local_meta')->update(['bootstrap_schema' => config('edge.bootstrap_schema'), 'config_schema_version' => config('edge.config_schema'), 'tenant_code' => $this->bridgeTenantCode]);
            $this->seedEdgeCredential($this->userId, $this->branchId, 1);
            $this->grantEdgePermission($this->userId, 'tenant.sales-returns.store');
        });
        $this->configureApplianceCloudUrls();
        config(['edge.authority.ttl_seconds' => 60, 'edge.authority.skew_margin_seconds' => 10, 'edge.authority.unstable_after_failures' => 2, 'edge.authority.lost_after_failures' => 4, 'edge.authority.handback_min_consecutive_acks' => 2]);
        $this->bridgeBeforeCall = function (string $path): void {
            $this->paths[] = $path;
        };
        $this->bridgeCloud();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanupCloudRegistration();
        $this->useDb($this->cloudDb);
        $this->resetRuntimeRole();
        parent::tearDown();
    }

    private function tick(): array
    {
        return $this->asEdge(fn () => app()->make(EdgeAuthorityTick::class)->run('test-worker'));
    }

    private function cloudLease(): object
    {
        return $this->asCloud(fn () => DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchId)->first());
    }

    private function cloudFenced(): bool
    {
        return $this->asCloud(fn () => app(EdgeAuthorityLeaseService::class)->blocksCloud(Branch::on('tenant')->findOrFail($this->branchId)));
    }

    private function edgeMeta(): object
    {
        return $this->asEdge(fn () => DB::connection('tenant')->table('edge_local_meta')->first());
    }

    private function outbox(): array
    {
        return $this->asEdge(fn () => DB::connection('tenant')->table('edge_sync_outbox')->orderBy('id')->pluck('state')->all());
    }

    /** @return array{0:int,1:int,2:int} applied sale ingestions, applied return ingestions, sales_returns rows — on the Cloud */
    private function cloudIngested(): array
    {
        return $this->asCloud(function () {
            $c = DB::connection('tenant');

            return [
                $c->table('edge_inbound_sale_ingestions')->where('status', 'applied')->count(),
                $c->table('edge_inbound_return_ingestions')->where('status', 'applied')->count(),
                $c->table('sales_returns')->count(),
            ];
        });
    }

    private function sellOne(User $user): mixed
    {
        return $this->asEdge(function () use ($user) {
            Auth::guard('tenant')->setUser($user);
            Auth::shouldUse('tenant');

            return app(EdgeLocalPosService::class)->completePaidSale(['order_type' => 'takeaway', 'client_uuid' => (string) Str::uuid(),
                'lines' => [['product_id' => $this->burgerId, 'quantity' => 2]], 'payments' => [['payment_method_id' => $this->cashMethodId, 'amount' => 200]]], $user, $this->terminalId);
        });
    }

    public function test_a_branch_server_detached_while_selling_offline_stands_down_and_its_outbox_still_reaches_the_cloud_once(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->assertTrue($this->tick()['heartbeat']['ok']);

        // WAN dies → supervised takeover; the cashier sells 2 Burgers and returns 1, offline (two outbox events).
        $this->bridgeFailures = ['authority/heartbeat' => 'down', 'sync/returns' => 'down', 'sync/sales' => 'down', 'sync/reconcile' => 'down', 'returnable/refresh' => 'down', 'sync/baseline' => 'down'];
        for ($i = 0; $i < 4; $i++) {
            $this->tick();
        }
        Carbon::setTestNow(now()->addSeconds(71));
        $this->assertSame('preparing_local', $this->tick()['state']['state']);
        $this->asEdge(fn () => app(EdgeAuthorityService::class)->takeOver(true, 'supervisor'));
        $user = $this->asEdge(fn () => User::on('tenant')->find($this->userId));
        $this->asEdge(fn () => app(ShiftService::class)->open(Branch::on('tenant')->find($this->branchId), Terminal::on('tenant')->find($this->terminalId), $this->userId, 500.0));
        $sale = $this->sellOne($user);
        $lineId = (int) $this->asEdge(fn () => DB::connection('tenant')->table('sales_order_lines')->where('sales_order_id', $sale->id)->value('id'));
        $this->asEdge(fn () => app(EdgeLocalReturnService::class)->processReturn((int) $sale->id, [['sales_order_line_id' => $lineId, 'quantity' => 1]], null, 'cash', 100.0, $user, $this->terminalId));
        $this->assertSame(['pending', 'pending'], $this->outbox());

        // Its local_active beat reaches the Cloud (only the heartbeat wire is back): holder = edge, the Online POS is paused.
        $this->bridgeFailures = ['sync/returns' => 'down', 'sync/sales' => 'down', 'sync/reconcile' => 'down', 'returnable/refresh' => 'down', 'sync/baseline' => 'down'];
        $this->tick();
        $this->assertSame('edge', $this->cloudLease()->holder);
        $this->assertTrue($this->cloudFenced());

        // The Owner detaches it (typed confirmation): the Online POS sells again at once.
        $this->asCloud(fn () => app(EdgeAuthorityLeaseService::class)->detach($this->branchId, $this->cloudDeviceUuid, $this->userId, 'PC failing', true));
        $this->assertFalse($this->cloudFenced());
        $leaseAfterDetach = (array) $this->cloudLease();

        // ── The next beat (local_active) is refused 409 EDGE_DETACHED → the appliance STANDS DOWN. ──
        $this->bridgeFailures = [];
        $this->paths = [];
        Carbon::setTestNow(now()->addSeconds(5));
        $t = $this->tick();
        $this->assertFalse($t['heartbeat']['ok']);
        $this->assertSame('EDGE_DETACHED', $t['heartbeat']['failure_code'] ?? null, json_encode($t['heartbeat']));
        $this->assertTrue($t['heartbeat']['stood_down'] ?? false);
        $meta = $this->edgeMeta();
        $this->assertSame('standby', $meta->authority_state);
        $this->assertStringStartsWith('detached by Owner on the Cloud: PC failing', (string) $meta->authority_state_reason);
        $this->assertSame('cloud', $meta->authority_cloud_holder_seen);
        $this->assertSame(0, (int) $meta->heartbeat_consecutive_failures, 'the Cloud answered — not a lost connection');
        $transition = $this->asEdge(fn () => DB::connection('tenant')->table('edge_local_connection_transitions')->orderByDesc('id')->first());
        $this->assertSame('standby', $transition->authority_state);
        $this->assertStringContainsString('detached by Owner on the Cloud: PC failing', (string) $transition->reason, 'the stand-down is audited with its reason');
        $file = $this->asEdge(fn () => (new EdgeAuthorityStateFile())->read());
        $this->assertSame('standby', $file['edge_state']);
        $this->assertTrue($file['detached']);
        $this->assertSame('PC failing', $file['detach_reason']);
        $this->assertSame(['detached by Owner on the Cloud', 'local_active'], [$file['stand_down']['reason'], $file['stand_down']['from_state']]);
        $this->assertSame($leaseAfterDetach, (array) $this->cloudLease(), 'the refused beat changed nothing on the Cloud');
        $this->assertSame(['pending', 'pending'], $this->outbox(), 'nothing is lost or sent on the refused tick');

        // The till refuses new sales with the plain message, and says where to sell.
        try {
            $this->sellOne($user);
            $this->fail('a detached Branch Server never sells');
        } catch (ValidationException $e) {
            $this->assertStringStartsWith(EdgeAuthorityService::DETACHED_MESSAGE, (string) ($e->errors()['authority'][0] ?? ''));
        }
        $block = $this->asEdge(fn () => app(EdgePosRuntimeFactory::class)->authorityBlock());
        $this->assertSame(['standby', 'USE THE ONLINE POS', false], [$block['state'], $block['label'], $block['can_mutate']]);

        // ── Normal standby beats: acknowledged (detached), and the outbox drains — each event ingested once. ──
        Carbon::setTestNow(now()->addSeconds(20));
        $t = $this->tick();
        $this->assertTrue($t['heartbeat']['ok'], json_encode($t['heartbeat']));
        $this->assertTrue($t['heartbeat']['detached']);
        $this->assertSame('standby_drain', $t['work']['kind'], json_encode($t['work']));
        $this->assertSame(['acknowledged', 'acknowledged'], $this->outbox(), json_encode($t['work']));
        $this->assertSame([1, 1, 1], $this->cloudIngested(), 'the Cloud has the sale and the return — once each');

        for ($i = 0; $i < 2; $i++) {
            Carbon::setTestNow(now()->addSeconds(20));
            $t = $this->tick();
            $this->assertTrue($t['heartbeat']['ok']);
            $this->assertSame('standby_freshness', $t['work']['kind'], 'nothing left to send: back to the normal standby work');
        }
        $this->assertSame([1, 1, 1], $this->cloudIngested(), 'exactly once — never re-sent');

        // Never: the handback endpoint, a local_active beat after the stand-down, the branch moving back to the box.
        $this->assertNotContains('/api/edge/authority/handback', $this->paths);
        $lease = $this->cloudLease();
        $this->assertSame(['cloud', 'standby'], [$lease->holder, $lease->edge_state]);
        $this->assertNotNull($lease->detached_at, 'still detached');
        $this->assertFalse($this->cloudFenced(), 'the Online POS keeps selling');
        $this->assertSame('standby', $this->edgeMeta()->authority_state);
    }
}
