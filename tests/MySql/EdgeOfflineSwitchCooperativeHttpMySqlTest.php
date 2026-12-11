<?php

namespace Tests\MySql;

use App\Models\Tenant\Branch;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Services\Edge\BranchOperatingModeService;
use App\Services\Edge\Continuity\ContinuityAdoptionService;
use App\Services\Edge\EdgeAuthorityTick;
use App\Services\Edge\EdgeOfflineSwitchService;
use App\Services\Sales\ShiftService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\MySql\Support\EdgeCloudBridgeFixture;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\TenantFixtures;

/**
 * 0.9.1 SELF-HEAL — K8 cooperative Switch to Offline against a REAL test Cloud (two databases, the Cloud's real HTTP kernel:
 * device auth, lease, live-state endpoint; EdgeCloudBridgeFixture), driven by the REAL authority worker tick:
 *
 *   the supervisor presses ONCE (the request is recorded) → the next worker tick sends ONE beat with edge_state=local_active →
 *   the Cloud answers holder=edge and fences ITSELF for the branch at that instant → the appliance pulls the live-state mirror once
 *   more (the Cloud serves it while it holds nothing) → local_active is committed → the online shift is continued (adopted) on the
 *   Branch Server, even after the heartbeats kept being acknowledged for minutes after the switch.
 */
class EdgeOfflineSwitchCooperativeHttpMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;
    use EdgeCloudBridgeFixture;

    private const CONFIG_TABLES = ['branches', 'users', 'categories', 'units', 'products', 'combos', 'combo_components', 'terminals', 'payment_methods', 'restaurant_floors', 'restaurant_tables', 'restaurant_waiters'];

    private int $branchId;
    private int $userId;
    private int $t1;
    private int $cloudShiftId;
    /** @var list<string> "METHOD /path" of every bridged appliance → Cloud call */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/edge', '--force' => true]);
        $this->provisionTwoDatabases();

        // ── the Cloud ──
        $this->cleanTenant([
            'edge_branch_authority_leases', 'kot_batch_lines', 'kot_batches', 'print_jobs', 'sales_ledgers', 'cash_bank_account_transactions', 'journal_lines', 'journal_entries',
            'accounts', 'cash_bank_accounts', 'stock_ledgers', 'stock_balances', 'inventory_batches', 'sale_payments', 'sales_order_lines', 'sales_orders',
            'restaurant_table_sessions', 'restaurant_tables', 'restaurant_floors', 'restaurant_waiters', 'shifts', 'payment_methods', 'combo_components', 'combos',
            'products', 'categories', 'units', 'terminals', 'branches', 'users',
        ]);
        (new \Database\Seeders\Tenant\DefaultChartOfAccountsSeeder())->run();
        $this->branchId = $this->makeBranch(['name' => 'Cooperative Branch', 'allow_negative_stock' => 0]);
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => 'CO' . Str::random(4), 'name' => 'Branch Supervisor']);
        $this->t1 = $this->makeTerminal($this->branchId, ['code' => 'T1', 'name' => '1-Counter']);
        $conn = DB::connection('tenant');
        $pc = $conn->table('units')->insertGetId(['code' => 'pc', 'name' => 'Piece', 'unit_type' => 'quantity', 'base_factor' => 1, 'is_base' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $product = $this->makeProduct($this->makeCategory(), ['unit_id' => $pc, 'name' => 'Biryani', 'default_selling_price' => 150, 'inventory_consumption_method' => 'stock_item',
            'is_stock_tracked' => 1, 'is_sellable' => 1, 'is_pos_visible' => 1, 'status' => 'active']);
        $cash = $this->makePaymentMethod(['method_type' => 'cash']);
        $accountId = $conn->table('accounts')->where('code', '1000')->value('id') ?? $conn->table('accounts')->value('id');
        $cbId = $conn->table('cash_bank_accounts')->insertGetId(['code' => 'TILL', 'name' => 'Till', 'account_type' => 'cash', 'account_id' => $accountId, 'current_balance' => 0, 'is_active' => 1, 'is_default' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('payment_methods')->where('id', $cash)->update(['cash_bank_account_id' => $cbId]);
        $batchId = $conn->table('inventory_batches')->insertGetId(['batch_key' => "b-{$this->branchId}-{$product}", 'branch_id' => $this->branchId, 'product_id' => $product, 'batch_no' => 'B1', 'received_date' => now()->toDateString(), 'unit_cost' => 40, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('stock_balances')->insert(['balance_key' => "{$this->branchId}-{$product}-0-{$batchId}", 'branch_id' => $this->branchId, 'product_id' => $product, 'inventory_batch_id' => $batchId, 'quantity_on_hand' => 100, 'average_cost' => 40, 'created_at' => now(), 'updated_at' => now()]);
        // The ONLINE morning: counter T1's shift is open on the Cloud (1 000 opening + 300 cash sold online).
        $shift = app(ShiftService::class)->open(Branch::on('tenant')->find($this->branchId), Terminal::on('tenant')->find($this->t1), $this->userId, 1000.0);
        $conn->table('shifts')->where('id', $shift->id)->update(['total_sales' => 300, 'total_cash' => 300, 'expected_cash' => 1300]);
        $this->cloudShiftId = (int) $shift->id;
        $this->registerCloudTenantAndDevice($this->branchId, 1);

        // ── the Branch Server ──
        $this->mirrorConfigToAppliance(self::CONFIG_TABLES);
        $this->asEdge(function () {
            $this->cleanTenant([
                'edge_mirror_adoptions', 'edge_mirror_order_lines', 'edge_mirror_held_sales', 'edge_mirror_table_orders', 'edge_mirror_table_sessions', 'edge_mirror_shifts', 'edge_mirror_meta',
                'edge_local_health_probe', 'edge_local_connection_transitions', 'edge_baseline_cutovers', 'edge_sync_outbox', 'edge_operational_stock_movements', 'edge_operational_stock_balances',
                'edge_operational_stock_baselines', 'edge_local_user_credentials', 'edge_local_meta', 'sale_payments', 'sales_order_lines', 'sales_orders', 'restaurant_table_sessions', 'shifts',
            ]);
            $this->bindEdgeLocalMeta($this->branchId, 1, $this->cloudTenantId, $this->cloudDeviceUuid, 1);
            DB::connection('tenant')->table('edge_local_meta')->update(['bootstrap_schema' => config('edge.bootstrap_schema'), 'config_schema_version' => config('edge.config_schema'), 'tenant_code' => $this->bridgeTenantCode]);
            $this->seedEdgeCredential($this->userId, $this->branchId, 1);
        });
        $this->configureApplianceCloudUrls();
        config(['edge.authority.ttl_seconds' => 60, 'edge.authority.skew_margin_seconds' => 10, 'edge.authority.handback_min_consecutive_acks' => 1,
            'edge.continuity.max_mirror_age_seconds' => 120, 'edge.continuity.poll_seconds' => 30]);
        // The appliance's own MySQL (the probes' connection) = the appliance database.
        $tenant = config('database.connections.tenant');
        config(['database.connections.edge_local' => array_merge(config('database.connections.edge_local', []), [
            'host' => $tenant['host'], 'port' => $tenant['port'], 'database' => $this->edgeDb, 'username' => $tenant['username'], 'password' => $tenant['password'] ?? '',
        ])]);
        DB::purge('edge_local');
        $this->bridgeCloudWithMethods();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanupCloudRegistration();
        $this->useDb($this->cloudDb);
        $this->resetRuntimeRole();
        parent::tearDown();
    }

    /** EdgeCloudBridgeFixture::bridgeCloud, keeping the HTTP METHOD and query (the live-state endpoint is a GET). */
    private function bridgeCloudWithMethods(): void
    {
        Http::fake(function (ClientRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $query = (string) parse_url($request->url(), PHP_URL_QUERY);
            $this->calls[] = $request->method() . ' ' . $path;
            foreach ($this->bridgeFailures as $fragment => $mode) {
                if (str_contains($path, $fragment)) {
                    if ($mode === 'down') {
                        throw new ConnectionException('simulated WAN failure to ' . $fragment);
                    }

                    return Http::response(['status' => 'error', 'message' => 'simulated Cloud failure'], 500);
                }
            }
            $previousRole = config('app.role');
            $previousDb = (string) config('database.connections.tenant.database');
            config(['app.role' => null]);
            $this->useDb($this->cloudDb);
            try {
                $headers = [];
                foreach ($request->headers() as $name => $values) {
                    $headers[$name] = is_array($values) ? implode(', ', $values) : (string) $values;
                }
                $headers['Accept'] = 'application/json';
                $headers['Content-Type'] = 'application/json';
                $uri = 'http://' . config('tenancy.central_domain') . $path . ($query !== '' ? '?' . $query : '');
                $response = $request->method() === 'GET'
                    ? $this->call('GET', $uri, [], [], [], $this->transformHeadersToServerVars($headers))
                    : $this->call($request->method(), $uri, [], [], [], $this->transformHeadersToServerVars($headers), $request->body());
            } finally {
                config(['app.role' => $previousRole]);
                $this->useDb($previousDb);
            }

            return Http::response($response->getContent(), $response->getStatusCode(), ['Content-Type' => 'application/json']);
        });
    }

    private function tick(): array
    {
        return $this->asEdge(fn () => app()->make(EdgeAuthorityTick::class)->run('test-worker'));
    }

    private function cloudLease(): ?object
    {
        return $this->asCloud(fn () => DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchId)->first());
    }

    private function cloudFenced(): bool
    {
        return $this->asCloud(function () {
            try {
                app(BranchOperatingModeService::class)->assertSaleMutationAllowed(Branch::on('tenant')->findOrFail($this->branchId));

                return false;
            } catch (\App\Exceptions\BranchLocalEdgeException) {
                return true;
            }
        });
    }

    private function edgeMeta(): object
    {
        return $this->asEdge(fn () => DB::connection('tenant')->table('edge_local_meta')->first());
    }

    private function liveStateCalls(): int
    {
        return count(array_filter($this->calls, fn ($c) => $c === 'GET /api/edge/live-state'));
    }

    public function test_one_press_hands_the_branch_over_at_once_and_the_online_shift_continues_on_the_branch_server(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        // Warm standby: acknowledged beat, initial stock baseline, live-state mirrored (GET through the real Cloud kernel).
        $t = $this->tick();
        $this->assertTrue($t['heartbeat']['ok'], json_encode($t['heartbeat']));
        $this->assertSame('refreshed:initial', $t['work']['stock']);
        $this->assertStringStartsWith('applied:', (string) $t['work']['live_state'], json_encode($t['work']));
        $this->assertSame('cloud', $this->cloudLease()->holder);
        $this->assertFalse($this->cloudFenced(), 'the Cloud sells while the Branch Server stands by');

        // The supervisor presses Switch to Offline ONCE.
        $this->at(5);
        $r = $this->asEdge(fn () => app(EdgeOfflineSwitchService::class)->request('Branch Supervisor (CO1)', $this->userId));
        $this->assertSame('recorded', $r['outcome'], $r['message']);
        $this->assertSame('standby', $this->edgeMeta()->authority_state);
        $liveBefore = $this->liveStateCalls();

        // The next worker tick completes it.
        $this->at(15);
        $t = $this->tick();
        $this->assertSame('done', $t['work']['switch']['status'] ?? null, json_encode($t['work']));
        $this->assertSame('cooperative', $t['work']['switch']['safe_moment']);
        $this->assertSame('local_active', $this->edgeMeta()->authority_state);
        $this->assertSame('edge', $this->cloudLease()->holder);
        $this->assertSame('local_active', $this->cloudLease()->edge_state);
        $this->assertTrue($this->cloudFenced(), 'the Cloud refuses the branch from the cooperative ack on — never two writers');
        $this->assertSame($liveBefore + 1, $this->liveStateCalls(), 'the live-state mirror was pulled once more AFTER holder=edge');
        $this->assertStringStartsWith('unchanged:', (string) $t['work']['switch']['live_state']);
        $freshness = json_decode((string) $this->edgeMeta()->authority_takeover_freshness, true);
        $this->assertSame(['switch', 'cooperative'], [$freshness['source'], $freshness['safe_moment']]);
        $this->assertSame('local_sync', $t['work']['kind'], 'the same tick already runs as the writer');

        // The heartbeats keep being acknowledged while the Branch Server sells (holder stays edge) …
        for ($i = 0; $i < 8; $i++) {
            $this->at(20);
            $this->assertTrue($this->tick()['heartbeat']['ok']);
        }
        $this->assertSame('edge', $this->cloudLease()->holder);
        // … and the first cashier 160 s after the switch still continues the ONLINE shift (the mirror is judged against the
        // switch moment, not against the acks that followed it).
        $adopted = $this->asEdge(function () {
            $user = User::on('tenant')->find($this->userId);
            Auth::guard('tenant')->setUser($user);
            Auth::shouldUse('tenant');

            return app(ContinuityAdoptionService::class)->ensureAdopted($user, $this->t1);
        });
        $this->assertSame(['adopted', 1], [$adopted['status'], $adopted['shifts'] ?? null], json_encode($adopted));
        $cloudShiftUuid = $this->asCloud(fn () => DB::connection('tenant')->table('shifts')->where('id', $this->cloudShiftId)->value('shift_uuid'));
        $edgeShift = $this->asEdge(fn () => DB::connection('tenant')->table('shifts')->where('terminal_id', $this->t1)->where('status', 'open')->first());
        $this->assertSame($cloudShiftUuid, $edgeShift->continues_cloud_shift_uuid);
        $this->assertSame('1300.00', (string) $edgeShift->opening_cash, 'the drawer continues with the online running cash');
    }

    private function at(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }
}
