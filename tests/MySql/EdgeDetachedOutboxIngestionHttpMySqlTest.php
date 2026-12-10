<?php

namespace Tests\MySql;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Services\Edge\EdgeAuthorityLeaseService;
use App\Services\Edge\EdgeAuthorityService;
use App\Services\Edge\EdgeAuthorityTick;
use App\Services\Edge\EdgeLocalPosService;
use App\Services\Edge\EdgeLocalReturnService;
use App\Services\Edge\EdgeReturnEnvelopeBuilder;
use App\Services\Sales\ShiftService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MySql\Support\EdgeCloudBridgeFixture;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\TenantFixtures;

/**
 * EDGE 0.9.1 (contract K2) — DETACH while the Branch Server SELLS OFFLINE never costs a sale: real code on both ends, TWO
 * databases (EdgeCloudBridgeFixture).
 *
 *   The appliance takes over (WAN down), sells and returns offline (two immutable outbox events), its local_active beat
 *   reaches the Cloud (holder = edge, Online POS fenced). The Owner detaches with the typed confirmation: the Online POS
 *   sells again, the appliance's local_active is refused 409 EDGE_DETACHED — and the Cloud STILL ingests that device's
 *   sale and return events exactly once (ingestion never consults the lease).
 */
class EdgeDetachedOutboxIngestionHttpMySqlTest extends MySqlTenantTestCase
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
        $this->branchId = $this->makeBranch(['name' => 'Detach Branch', 'allow_negative_stock' => 0]);
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => 'DT' . Str::random(4)]);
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

    public function test_detaching_a_branch_server_that_sells_offline_keeps_ingesting_its_outbox(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->assertTrue($this->tick()['heartbeat']['ok']);

        // WAN dies → supervised takeover; the cashier sells 2 Burgers and returns 1, offline.
        $this->bridgeFailures = ['authority/heartbeat' => 'down', 'sync/returns' => 'down', 'sync/sales' => 'down', 'sync/reconcile' => 'down', 'returnable/refresh' => 'down', 'sync/baseline' => 'down'];
        for ($i = 0; $i < 4; $i++) {
            $this->tick();
        }
        Carbon::setTestNow(now()->addSeconds(71));
        $this->assertSame('preparing_local', $this->tick()['state']['state']);
        $this->asEdge(fn () => app(EdgeAuthorityService::class)->takeOver(true, 'supervisor'));
        $user = $this->asEdge(fn () => User::on('tenant')->find($this->userId));
        $this->asEdge(fn () => app(ShiftService::class)->open(Branch::on('tenant')->find($this->branchId), Terminal::on('tenant')->find($this->terminalId), $this->userId, 500.0));
        $sale = $this->asEdge(function () use ($user) {
            Auth::guard('tenant')->setUser($user);
            Auth::shouldUse('tenant');

            return app(EdgeLocalPosService::class)->completePaidSale(['order_type' => 'takeaway', 'client_uuid' => (string) Str::uuid(), 'lines' => [['product_id' => $this->burgerId, 'quantity' => 2]], 'payments' => [['payment_method_id' => $this->cashMethodId, 'amount' => 200]]], $user, $this->terminalId);
        });
        $lineId = (int) $this->asEdge(fn () => DB::connection('tenant')->table('sales_order_lines')->where('sales_order_id', $sale->id)->value('id'));
        $this->asEdge(fn () => app(EdgeLocalReturnService::class)->processReturn((int) $sale->id, [['sales_order_line_id' => $lineId, 'quantity' => 1]], null, 'cash', 100.0, $user, $this->terminalId));
        $events = $this->asEdge(fn () => DB::connection('tenant')->table('edge_sync_outbox')->orderBy('id')->get(['envelope_schema_version', 'envelope', 'state']));
        $this->assertSame(2, $events->count());

        // Its local_active beat reaches the Cloud (only the heartbeat wire is back): holder = edge, the Online POS is paused.
        $this->bridgeFailures = ['sync/returns' => 'down', 'sync/sales' => 'down', 'sync/reconcile' => 'down', 'returnable/refresh' => 'down', 'sync/baseline' => 'down'];
        $this->tick();
        $this->assertSame('edge', $this->cloudLease()->holder);
        $this->assertTrue($this->cloudFenced());

        // The Owner detaches it: refused without the typed word, done with it. The Online POS sells again at once.
        $owner = $this->userId;
        try {
            $this->asCloud(fn () => app(EdgeAuthorityLeaseService::class)->detach($this->branchId, $this->cloudDeviceUuid, $owner, null, false));
            $this->fail('expected the typed-confirmation refusal');
        } catch (\RuntimeException $e) {
            $this->assertSame(EdgeAuthorityLeaseService::DETACH_NEEDS_TYPED_CONFIRMATION, $e->getMessage());
        }
        $result = $this->asCloud(fn () => app(EdgeAuthorityLeaseService::class)->detach($this->branchId, $this->cloudDeviceUuid, $owner, 'PC failing', true));
        $this->assertTrue($result['was_edge_holder']);
        $this->assertFalse($this->cloudFenced());

        // The appliance (still local_active) beats again: refused EDGE_DETACHED; the Cloud lease does not move.
        $this->bridgeFailures = [];
        Carbon::setTestNow(now()->addSeconds(5));
        $before = (array) $this->cloudLease();
        $this->tick();
        $this->assertSame($before, (array) $this->cloudLease(), 'a detached device never takes authority back');
        $this->assertFalse($this->cloudFenced());

        // The Cloud STILL accepts that device's offline sale and its return — once each.
        $headers = ['X-Edge-Device-ID' => $this->cloudDeviceUuid, 'Authorization' => 'Bearer ' . $this->cloudDeviceSecret];
        $base = 'http://' . config('tenancy.central_domain') . '/api/edge/sync/';
        $saleEnvelope = json_decode((string) $events->first()->envelope, true);
        $returnEnvelope = json_decode((string) $events->last()->envelope, true);
        $this->assertSame(EdgeReturnEnvelopeBuilder::SCHEMA, $events->last()->envelope_schema_version);
        $s = $this->asCloud(fn () => $this->postJson($base . 'sales', ['envelope' => $saleEnvelope], $headers));
        $this->assertContains($s->json('status'), ['applied', 'already_applied'], $s->getContent());
        $r = $this->asCloud(fn () => $this->postJson($base . 'returns', ['envelope' => $returnEnvelope], $headers));
        $this->assertContains($r->json('status'), ['applied', 'already_applied'], $r->getContent());
        $this->asCloud(function () {
            $c = DB::connection('tenant');
            $this->assertSame(1, $c->table('edge_inbound_sale_ingestions')->where('status', 'applied')->count());
            $this->assertSame(1, $c->table('edge_inbound_return_ingestions')->where('status', 'applied')->count());
            $this->assertSame(1, $c->table('sales_returns')->count());
            $this->assertNotNull($c->table('edge_branch_authority_leases')->where('branch_id', $this->branchId)->value('detached_at'), 'still detached');
        });
        $this->assertSame('already_applied', $this->asCloud(fn () => $this->postJson($base . 'sales', ['envelope' => $saleEnvelope], $headers))->json('status'), 'exactly once');
    }
}
