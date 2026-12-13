<?php

namespace Tests\MySql;

use App\Models\Tenant\Branch;
use App\Services\Edge\EdgeAuthorityTick;
use App\Services\Edge\EdgeBranchContext;
use App\Services\Edge\EdgeReturnableCacheClient;
use App\Services\Edge\EdgeReturnableSaleCacheService;
use App\Services\Edge\EdgeReturnableSaleProjectionService;
use App\Services\Edge\EdgeReturnableSkipList;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\MySql\Support\EdgeCloudBridgeFixture;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\TenantFixtures;

/**
 * EDGE 0.9.1 (W2, contract K4) — `returnable/refresh?since`, REAL code on both ends, TWO databases (EdgeCloudBridgeFixture):
 * the appliance's own client + cache service talk to the Cloud's own controller + projection through the in-process bridge.
 *
 *   - a request WITHOUT `since` (a 0.9.0 appliance) gets today's package, unchanged; an unusable / stale cursor gets FULL;
 *   - first pull FULL with a cursor; then DELTA: a new sale, a new Cloud return on an old sale, an edited / voided sale;
 *   - NO REWRITE: a full package of an unchanged population (and an empty delta) writes no mirrored row;
 *   - PRUNE: sales that left the 14-day window / newest-N set go, with their children — but NEVER a sale a local return or
 *     a pending local return event still points at;
 *   - the freshness gate still holds (the cache equals the advertised watermark → `current`).
 */
class EdgeReturnableDeltaHttpMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;
    use EdgeCloudBridgeFixture;

    private const CONFIG_TABLES = ['branches', 'users', 'categories', 'units', 'products', 'terminals', 'payment_methods'];
    /** The newest-N mirror set, kept at its floor (RecentOrders::LIMIT) so "leaving the set" costs 50 inserts, not 200. */
    private const RECENT_LIMIT = 50;

    private int $branchId;
    private int $userId;
    private int $terminalId;
    private int $burgerId;
    private int $cashMethodId;
    private int $s1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['edge.returns.recent_orders_mirror_limit' => self::RECENT_LIMIT, 'edge.returns.cache_window_days' => 14]);
        DB::setDefaultConnection('tenant');
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/edge', '--force' => true]);
        $this->provisionTwoDatabases();

        // ── the Cloud's truth ──
        $this->cleanTenant([
            'edge_branch_authority_leases', 'edge_inbound_return_ingestions', 'edge_inbound_sale_ingestions', 'sales_return_lines', 'sales_returns', 'sales_ledgers',
            'cash_bank_account_transactions', 'journal_lines', 'journal_entries', 'accounts', 'cash_bank_accounts', 'stock_ledgers', 'stock_balances', 'inventory_batches',
            'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'payment_methods', 'combo_components', 'combos', 'products', 'categories', 'units', 'terminals', 'branches', 'users',
        ]);
        (new \Database\Seeders\Tenant\DefaultChartOfAccountsSeeder())->run();
        $this->branchId = $this->makeBranch(['name' => 'Delta Branch', 'allow_negative_stock' => 0]);
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => 'RD' . Str::random(4)]);
        $this->terminalId = $this->makeTerminal($this->branchId);
        $conn = DB::connection('tenant');
        $pc = $conn->table('units')->insertGetId(['code' => 'pc', 'name' => 'Piece', 'unit_type' => 'quantity', 'base_factor' => 1, 'is_base' => 1, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $cat = $this->makeCategory();
        $this->burgerId = $this->makeProduct($cat, ['name' => 'Burger', 'unit_id' => $pc, 'inventory_consumption_method' => 'stock_item', 'is_stock_tracked' => 1, 'is_sellable' => 1, 'is_pos_visible' => 1, 'status' => 'active', 'default_selling_price' => 100]);
        $this->cashMethodId = $this->makePaymentMethod(['method_type' => 'cash']);
        $batchId = $conn->table('inventory_batches')->insertGetId(['batch_key' => "b-{$this->branchId}-{$this->burgerId}", 'branch_id' => $this->branchId, 'product_id' => $this->burgerId, 'batch_no' => 'B1', 'received_date' => now()->toDateString(), 'unit_cost' => 40, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $conn->table('stock_balances')->insert(['balance_key' => "{$this->branchId}-{$this->burgerId}-0-{$batchId}", 'branch_id' => $this->branchId, 'product_id' => $this->burgerId, 'inventory_batch_id' => $batchId, 'quantity_on_hand' => 100, 'average_cost' => 40, 'created_at' => now(), 'updated_at' => now()]);
        $this->s1 = $this->insertCloudSale('SO-D1');
        $this->registerCloudTenantAndDevice($this->branchId, 1);

        // ── the appliance ──
        $this->mirrorConfigToAppliance(self::CONFIG_TABLES);
        $this->asEdge(function () {
            $this->cleanTenant([
                'edge_returnable_sale_lines', 'edge_returnable_sales', 'edge_local_connection_transitions', 'edge_baseline_cutovers', 'edge_sync_outbox',
                'edge_operational_stock_movements', 'edge_operational_stock_balances', 'edge_operational_stock_baselines', 'edge_local_user_credentials', 'edge_local_meta',
                'sales_return_lines', 'sales_returns', 'sales_ledgers', 'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'manager_approvals',
                'combo_components', 'combos',
            ]);
            $this->bindEdgeLocalMeta($this->branchId, 1, $this->cloudTenantId, $this->cloudDeviceUuid, 1);
            DB::connection('tenant')->table('edge_local_meta')->update(['bootstrap_schema' => config('edge.bootstrap_schema'), 'config_schema_version' => config('edge.config_schema'), 'tenant_code' => $this->bridgeTenantCode]);
        });
        $this->configureApplianceCloudUrls();
        config(['edge.authority.ttl_seconds' => 60, 'edge.authority.skew_margin_seconds' => 10]);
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

    /* ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────── */

    /** A paid Cloud sale: 3 Burger @100, cash 300 (Cloud DB). */
    private function insertCloudSale(string $saleNo, array $overrides = []): int
    {
        return $this->asCloud(function () use ($saleNo, $overrides) {
            $conn = DB::connection('tenant');
            $at = now()->subHours(2);
            $saleId = $conn->table('sales_orders')->insertGetId($overrides + [
                'sale_no' => $saleNo, 'branch_id' => $this->branchId, 'terminal_id' => $this->terminalId, 'order_source' => 'pos', 'order_type' => 'takeaway',
                'sale_date' => $at, 'business_date' => now()->toDateString(), 'subtotal' => 300, 'discount_type' => 'none', 'discount_value' => 0, 'discount_amount' => 0,
                'tax_amount' => 0, 'service_charge_amount' => 0, 'delivery_charge_amount' => 0, 'tip_amount' => 0, 'grand_total' => 300, 'paid_amount' => 300, 'change_amount' => 0,
                'status' => 'paid', 'inventory_posted' => 1, 'completed_at' => $at, 'created_by_user_id' => $this->userId, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $conn->table('sales_order_lines')->insert([
                'sales_order_id' => $saleId, 'line_kind' => 'standard', 'product_id' => $this->burgerId, 'product_name' => 'Burger', 'unit_code' => 'pc', 'quantity' => 3, 'returned_quantity' => 0,
                'unit_price' => 100, 'unit_cost' => 40, 'cost_total' => 120, 'discount_amount' => 0, 'tax_amount' => 0, 'line_total' => 300, 'created_at' => $at, 'updated_at' => $at,
            ]);
            $payment = new \App\Models\Tenant\SalePayment(['sales_order_id' => $saleId, 'payment_method_id' => $this->cashMethodId, 'amount' => 300, 'tendered_amount' => 300, 'change_amount' => 0]);
            $payment->payment_uuid = (string) Str::ulid();
            $payment->save();

            return (int) $saleId;
        });
    }

    private function tick(): array
    {
        return $this->asEdge(fn () => app()->make(EdgeAuthorityTick::class)->run('test-worker'));
    }

    /** The appliance's real pull: its client (with its stored cursor) → the bridge → the Cloud controller → the cache. */
    private function pull(): array
    {
        return $this->asEdge(function () {
            app()->forgetInstance(EdgeBranchContext::class);

            return app(EdgeReturnableSaleCacheService::class)->apply(app(EdgeReturnableCacheClient::class)->fetchPackage());
        });
    }

    /** The body of the appliance's last returnable/refresh request. */
    private function lastRefreshBody(): array
    {
        $calls = Http::recorded(fn ($request) => str_contains($request->url(), 'returnable/refresh'));
        $this->assertNotEmpty($calls, 'the appliance asked the Cloud');

        return $calls->last()[0]->data();
    }

    private function storedCursor(): ?string
    {
        return $this->asEdge(fn () => DB::connection('tenant')->table('edge_local_meta')->value('returnable_cache_cursor'));
    }

    private function shadowIdFor(int $cloudSaleId): ?int
    {
        $id = $this->asEdge(fn () => DB::connection('tenant')->table('edge_returnable_sales')->where('cloud_sales_order_id', $cloudSaleId)->value('local_sales_order_id'));

        return $id !== null ? (int) $id : null;
    }

    /** Every mirrored row with its write stamps — equal snapshots = nothing was rewritten. */
    private function mirroredRows(): array
    {
        return $this->asEdge(function () {
            $c = DB::connection('tenant');
            $rows = fn (string $table, array $cols, ?\Closure $where = null) => $c->table($table)->when($where, $where)->orderBy('id')->get($cols)->map(fn ($r) => (array) $r)->all();

            return [
                'sales' => $rows('sales_orders', ['id', 'updated_at', 'grand_total', 'customer_name', 'sale_date', 'completed_at', 'business_date'], fn ($q) => $q->where('status', 'cloud_mirror')),
                'lines' => $rows('sales_order_lines', ['id', 'sales_order_id', 'updated_at', 'returned_quantity']),
                'payments' => $rows('sale_payments', ['id', 'sales_order_id', 'updated_at']),
                'returns' => $rows('sales_returns', ['id', 'sales_order_id', 'updated_at', 'edge_origin']),
                'maps' => $rows('edge_returnable_sales', ['id', 'cloud_sales_order_id', 'cloud_status', 'cloud_updated_at', 'refreshed_at', 'updated_at']),
                'map_lines' => $rows('edge_returnable_sale_lines', ['id', 'returnable_sale_id', 'cloud_returned_quantity', 'updated_at']),
            ];
        });
    }

    /** Only the rows that belong to one mirrored sale (by its local id) — for "the other sale was not touched". */
    private function rowsOf(array $snapshot, int $localSaleId): array
    {
        $mine = (int) $this->asEdge(fn () => DB::connection('tenant')->table('edge_returnable_sales')->where('local_sales_order_id', $localSaleId)->value('id'));
        $this->assertGreaterThan(0, $mine, 'the sale is mirrored');

        return [
            'sales' => array_values(array_filter($snapshot['sales'], fn ($r) => (int) $r['id'] === $localSaleId)),
            'lines' => array_values(array_filter($snapshot['lines'], fn ($r) => (int) $r['sales_order_id'] === $localSaleId)),
            'payments' => array_values(array_filter($snapshot['payments'], fn ($r) => (int) $r['sales_order_id'] === $localSaleId)),
            'returns' => array_values(array_filter($snapshot['returns'], fn ($r) => (int) $r['sales_order_id'] === $localSaleId)),
            'maps' => array_values(array_filter($snapshot['maps'], fn ($r) => (int) $r['id'] === $mine)),
            'map_lines' => array_values(array_filter($snapshot['map_lines'], fn ($r) => (int) $r['returnable_sale_id'] === $mine)),
        ];
    }

    private function advance(int $seconds = 60): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    private function postRefresh(?array $body): array
    {
        return $this->asCloud(function () use ($body) {
            $headers = ['X-Edge-Device-ID' => $this->cloudDeviceUuid, 'Authorization' => 'Bearer ' . $this->cloudDeviceSecret];
            $uri = 'http://' . config('tenancy.central_domain') . '/api/edge/returnable/refresh';
            $res = $body === null ? $this->postJson($uri, [], $headers) : $this->postJson($uri, $body, $headers);
            $res->assertOk();

            return $res->json('package');
        });
    }

    /* ── the Cloud contract ──────────────────────────────────────────────────────────────────────────────────────── */

    public function test_without_since_the_answer_is_the_090_package_and_an_unusable_or_stale_cursor_gets_a_full_package(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());

        // A 0.9.0 appliance (no `since` key): today's package — same keys, same content as the unchanged package().
        $legacy = $this->postRefresh(null);
        $this->assertSame(['branch_id', 'watermark', 'as_of', 'generation', 'window_days', 'recent_limit', 'sales'], array_keys($legacy), 'no new key for a 0.9.0 appliance');
        $expected = $this->asCloud(fn () => json_decode(json_encode(app(EdgeReturnableSaleProjectionService::class)->package(Branch::on('tenant')->findOrFail($this->branchId))), true));
        $this->assertSame($expected, $legacy, 'byte-compatible with the 0.9.0 package');
        $this->assertSame($this->s1, $legacy['sales'][0]['cloud_sales_order_id']);

        // `since` = null (first pull of a 0.9.1 appliance): FULL with a cursor; same sales, same watermark.
        $full = $this->postRefresh(['since' => null]);
        $this->assertSame('full', $full['mode']);
        $this->assertStringStartsWith('rc1.', (string) $full['cursor']);
        $this->assertSame([], $full['removed']);
        $this->assertSame(1, $full['population_count']);
        $this->assertSame($legacy['sales'], $full['sales']);
        $this->assertSame($legacy['watermark'], $full['watermark'], 'one watermark for both protocols (the heartbeat advertises it)');

        // The cursor back, nothing changed: an EMPTY delta.
        $delta = $this->postRefresh(['since' => $full['cursor']]);
        $this->assertSame('delta', $delta['mode']);
        $this->assertSame([], $delta['sales']);
        $this->assertSame([], $delta['removed']);

        // Unusable cursors → FULL: garbage, a tampered body, a cursor of another shape (window changed).
        $this->assertSame('full', $this->postRefresh(['since' => 'rc1.not-a-cursor.x'])['mode']);
        [$prefix, $body, $mac] = explode('.', $full['cursor']);
        $tampered = $prefix . '.' . strrev($body) . '.' . $mac;
        $this->assertSame('full', $this->postRefresh(['since' => $tampered])['mode'], 'a cursor that fails its signature is ignored');
        config(['edge.returns.cache_window_days' => 7]);
        $this->assertSame('full', $this->postRefresh(['since' => $full['cursor']])['mode'], 'a population rule change invalidates every cursor');
        config(['edge.returns.cache_window_days' => 14]);

        // The periodic safety net: a cursor whose last FULL is older than delta_full_refresh_hours → FULL again.
        $this->advance(6 * 3600 + 1);
        $again = $this->postRefresh(['since' => $delta['cursor']]);
        $this->assertSame('full', $again['mode']);
        $this->assertCount(1, $again['sales']);
        $this->assertSame('delta', $this->postRefresh(['since' => $again['cursor']])['mode'], 'the new full restarts the clock');

        // Above the population cap the Cloud issues no cursor (the appliance keeps pulling full packages).
        config(['edge.returns.delta_max_population' => 0]);
        $capped = $this->postRefresh(['since' => null]);
        $this->assertSame('full', $capped['mode']);
        $this->assertNull($capped['cursor']);
    }

    /* ── full → delta → no rewrite → return / edit / void → prune, through the appliance's real pull ──────────────── */

    public function test_full_then_delta_with_no_rewrite_of_unchanged_rows_and_prune_of_sales_that_left_the_population(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());

        // FIRST PULL (via the worker tick, as production): FULL, with a cursor stored next to the watermark.
        $t = $this->tick();
        $this->assertTrue($t['heartbeat']['ok'], json_encode($t['heartbeat']));
        $this->assertSame('refreshed:1-sales', $t['work']['returnable'], json_encode($t['work']));
        $this->assertArrayHasKey('since', $this->lastRefreshBody());
        $this->assertNull($this->lastRefreshBody()['since'], 'no cursor yet → since = null → full');
        $cursor1 = $this->storedCursor();
        $this->assertStringStartsWith('rc1.', (string) $cursor1);
        $shadow1 = $this->shadowIdFor($this->s1);
        $this->assertNotNull($shadow1);
        $this->assertSame('current', $this->tick()['work']['returnable'], 'the freshness gate: cache == advertised watermark');

        // A NEW SALE → a delta of exactly that sale; the old sale's rows are not touched.
        $this->advance();
        $before = $this->mirroredRows();
        $s2 = $this->insertCloudSale('SO-D2');
        $stats = $this->pull();
        $this->assertSame($cursor1, $this->lastRefreshBody()['since'], 'the stored cursor is sent');
        $this->assertSame(['delta', 1, 1, 0, 0, 0], [$stats['mode'], $stats['sales'], $stats['inserted'], $stats['updated'], $stats['unchanged'], $stats['pruned']], json_encode($stats));
        $shadow2 = $this->shadowIdFor($s2);
        $this->assertNotNull($shadow2);
        $this->assertSame($this->rowsOf($before, $shadow1), $this->rowsOf($this->mirroredRows(), $shadow1), 'the unchanged sale was not rewritten');
        $this->assertNotSame($cursor1, $this->storedCursor());

        // NOTHING CHANGED → an empty delta: not one mirrored row written.
        $this->advance();
        $before = $this->mirroredRows();
        $stats = $this->pull();
        $this->assertSame(['delta', 0, 0], [$stats['mode'], $stats['sales'], $stats['pruned']]);
        $this->assertSame($before, $this->mirroredRows());

        // A FULL package of the same population (no cursor) → every sale compared, NONE rewritten.
        $this->advance();
        $this->asEdge(fn () => DB::connection('tenant')->table('edge_local_meta')->update(['returnable_cache_cursor' => null]));
        $stats = $this->pull();
        $this->assertNull($this->lastRefreshBody()['since']);
        $this->assertSame(['full', 2, 0, 0, 2, 0], [$stats['mode'], $stats['sales'], $stats['inserted'], $stats['updated'], $stats['unchanged'], $stats['pruned']], json_encode($stats));
        $this->assertSame($before, $this->mirroredRows(), 'NO REWRITE: a full package of an unchanged population writes no mirrored row');

        // A NEW CLOUD RETURN ON AN OLD SALE (the writer bumps the line + the status) → only that sale; its balance follows.
        $this->advance();
        $before = $this->mirroredRows();
        $this->asCloud(function () {
            $c = DB::connection('tenant');
            $line = $c->table('sales_order_lines')->where('sales_order_id', $this->s1)->first();
            $rid = $c->table('sales_returns')->insertGetId(['return_no' => 'SR-D1', 'sales_order_id' => $this->s1, 'branch_id' => $this->branchId, 'return_date' => now(),
                'business_date' => now()->toDateString(), 'subtotal' => 100, 'grand_total' => 100, 'refund_method' => 'cash', 'refund_amount' => 100, 'status' => 'posted', 'created_at' => now(), 'updated_at' => now()]);
            $c->table('sales_return_lines')->insert(['sales_return_id' => $rid, 'sales_order_line_id' => $line->id, 'product_id' => $this->burgerId, 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100, 'created_at' => now(), 'updated_at' => now()]);
            $c->table('sales_order_lines')->where('id', $line->id)->update(['returned_quantity' => 1]);
            $c->table('sales_orders')->where('id', $this->s1)->update(['status' => 'partially_returned', 'updated_at' => now()]);
        });
        $stats = $this->pull();
        $this->assertSame(['delta', 1, 0, 1, 1], [$stats['mode'], $stats['sales'], $stats['inserted'], $stats['updated'], $stats['mirrored_returns']], json_encode($stats));
        $this->asEdge(function () use ($shadow1) {
            $c = DB::connection('tenant');
            $this->assertSame(1.0, (float) $c->table('sales_order_lines')->where('sales_order_id', $shadow1)->value('returned_quantity'), 'the returnable balance follows the Cloud return');
            $this->assertSame(1, $c->table('sales_returns')->where('sales_order_id', $shadow1)->where('edge_origin', 'cloud_mirror')->count());
            $this->assertSame('partially_returned', $c->table('edge_returnable_sales')->where('local_sales_order_id', $shadow1)->value('cloud_status'));
        });
        $this->assertSame($this->rowsOf($before, $shadow2), $this->rowsOf($this->mirroredRows(), $shadow2), 'the other sale was not touched');

        // AN EDITED SALE: a writer that does NOT touch updated_at still moves the fingerprint (the watermark hashes the total).
        $this->advance();
        $this->asCloud(fn () => DB::connection('tenant')->table('sales_orders')->where('id', $s2)->update(['grand_total' => 290, 'customer_name' => 'Walk-in Edited']));
        $stats = $this->pull();
        $this->assertSame(['delta', 1, 1], [$stats['mode'], $stats['sales'], $stats['updated']]);
        $this->assertSame(['290.00', 'Walk-in Edited'], $this->asEdge(fn () => array_values((array) DB::connection('tenant')->table('sales_orders')->where('id', $shadow2)->first(['grand_total', 'customer_name']))));

        // A VOIDED SALE stays in the Recent Orders population (cancelled included) but stops being returnable.
        $this->advance();
        $this->asCloud(fn () => DB::connection('tenant')->table('sales_orders')->where('id', $s2)->update(['status' => 'cancelled', 'updated_at' => now()]));
        $stats = $this->pull();
        $this->assertSame(['delta', 1, 1, 0], [$stats['mode'], $stats['sales'], $stats['updated'], $stats['pruned']]);
        $this->assertSame('cancelled', $this->asEdge(fn () => DB::connection('tenant')->table('edge_returnable_sales')->where('local_sales_order_id', $shadow2)->value('cloud_status')));
        $returnable = $this->asEdge(fn () => EdgeReturnableSaleCacheService::scopeReturnable(DB::connection('tenant')->table('sales_orders'))->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([$shadow1], $returnable, 'the voided sale cannot be returned offline');

        // LEAVING THE POPULATION: s1 falls out of the 14-day window and both fall out of the newest-N set (N newer sales).
        $this->advance();
        $this->asCloud(function () {
            $c = DB::connection('tenant');
            $old = now()->subDays(20);
            $c->table('sales_orders')->where('id', $this->s1)->update(['business_date' => $old->toDateString(), 'sale_date' => $old, 'updated_at' => now()]);
            $rows = [];
            for ($i = 1; $i <= self::RECENT_LIMIT; $i++) {
                $rows[] = ['sale_no' => 'SO-N' . $i, 'branch_id' => $this->branchId, 'terminal_id' => $this->terminalId, 'order_source' => 'pos', 'order_type' => 'takeaway',
                    'sale_date' => now(), 'business_date' => now()->toDateString(), 'subtotal' => 0, 'discount_type' => 'none', 'discount_value' => 0, 'discount_amount' => 0,
                    'tax_amount' => 0, 'service_charge_amount' => 0, 'delivery_charge_amount' => 0, 'tip_amount' => 0, 'grand_total' => 0, 'paid_amount' => 0, 'change_amount' => 0,
                    'status' => 'cancelled', 'inventory_posted' => 0, 'created_at' => now(), 'updated_at' => now()];
            }
            $c->table('sales_orders')->insert($rows);
        });
        $stats = $this->pull();
        $this->assertSame(['delta', self::RECENT_LIMIT, self::RECENT_LIMIT, 2, 0], [$stats['mode'], $stats['sales'], $stats['inserted'], $stats['pruned'], $stats['prune_kept']], json_encode($stats));
        $this->asEdge(function () use ($shadow1, $shadow2) {
            $c = DB::connection('tenant');
            $gone = [$shadow1, $shadow2];
            $this->assertSame(0, $c->table('sales_orders')->whereIn('id', $gone)->count(), 'pruned');
            $this->assertSame(0, $c->table('sales_order_lines')->whereIn('sales_order_id', $gone)->count(), '… with their lines');
            $this->assertSame(0, $c->table('sale_payments')->whereIn('sales_order_id', $gone)->count(), '… tenders');
            $this->assertSame(0, $c->table('sales_returns')->whereIn('sales_order_id', $gone)->count(), '… mirrored returns');
            $this->assertSame(0, $c->table('edge_returnable_sales')->whereIn('local_sales_order_id', $gone)->count(), '… and mappings');
            $this->assertSame(self::RECENT_LIMIT, $c->table('sales_orders')->where('status', 'cloud_mirror')->count());
            $this->assertSame(self::RECENT_LIMIT, $c->table('edge_returnable_sales')->count());
        });

        // THE FRESHNESS GATE still holds: the next tick finds the cache equal to the advertised watermark.
        $this->assertSame('current', $this->tick()['work']['returnable']);
        $this->assertTrue($this->asEdge(fn () => app(EdgeReturnableSaleCacheService::class)->freshness())['ok']);
    }

    public function test_a_sale_a_local_return_or_a_pending_local_return_event_points_at_is_never_pruned(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $s2 = $this->insertCloudSale('SO-D2');
        $s3 = $this->insertCloudSale('SO-D3');
        $this->assertSame('refreshed:3-sales', $this->tick()['work']['returnable']);
        [$shadow1, $shadow2, $shadow3] = [$this->shadowIdFor($this->s1), $this->shadowIdFor($s2), $this->shadowIdFor($s3)];

        // s1: a LOCAL return taken offline on the mirrored sale. s2: a return event still waiting in the outbox names it.
        $this->asEdge(function () use ($shadow1, $s2) {
            $c = DB::connection('tenant');
            $line = $c->table('sales_order_lines')->where('sales_order_id', $shadow1)->first();
            $rid = $c->table('sales_returns')->insertGetId(['return_no' => 'ER-L1', 'sales_order_id' => $shadow1, 'branch_id' => $this->branchId, 'return_date' => now(),
                'subtotal' => 100, 'grand_total' => 100, 'refund_method' => 'cash', 'refund_amount' => 100, 'status' => 'posted', 'edge_origin' => 'local',
                'edge_return_uuid' => (string) Str::ulid(), 'created_at' => now(), 'updated_at' => now()]);
            $c->table('sales_return_lines')->insert(['sales_return_id' => $rid, 'sales_order_line_id' => $line->id, 'product_id' => $this->burgerId, 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100, 'created_at' => now(), 'updated_at' => now()]);
            $envelope = json_encode(['original' => ['kind' => 'cloud', 'cloud_sales_order_id' => $s2]]);
            $c->table('edge_sync_outbox')->insert(['sale_uuid' => (string) Str::ulid(), 'envelope_schema_version' => 'edge-return-envelope-v2', 'config_revision' => 1, 'activation_epoch' => 1,
                'envelope' => $envelope, 'content_hash' => hash('sha256', $envelope), 'state' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        });

        // The Cloud permanently removes all three (a purge of voided entries does exactly that).
        $this->advance();
        $this->asCloud(function () use ($s2, $s3) {
            $c = DB::connection('tenant');
            $ids = [$this->s1, $s2, $s3];
            $c->table('sale_payments')->whereIn('sales_order_id', $ids)->delete();
            $c->table('sales_order_lines')->whereIn('sales_order_id', $ids)->delete();
            $c->table('sales_orders')->whereIn('id', $ids)->delete();
        });
        $stats = $this->pull();
        $this->assertSame(['delta', 0, 1, 2], [$stats['mode'], $stats['sales'], $stats['pruned'], $stats['prune_kept']], json_encode($stats));
        $this->asEdge(function () use ($shadow1, $shadow2, $shadow3) {
            $c = DB::connection('tenant');
            $this->assertSame([$shadow1, $shadow2], $c->table('sales_orders')->where('status', 'cloud_mirror')->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all(), 'only the unreferenced sale went');
            $this->assertSame(0, $c->table('sales_order_lines')->where('sales_order_id', $shadow3)->count());
            $this->assertSame(1, $c->table('sales_returns')->where('sales_order_id', $shadow1)->where('edge_origin', 'local')->count(), 'the local return is intact');
            $this->assertSame(1, $c->table('sales_return_lines')->count());
            $this->assertSame(2, $c->table('edge_returnable_sales')->count(), 'their mappings stay (the return flow still resolves the Cloud ids)');
        });

        // A later FULL package (no cursor) tries again — and keeps them again.
        $this->advance();
        $this->asEdge(fn () => DB::connection('tenant')->table('edge_local_meta')->update(['returnable_cache_cursor' => null]));
        $stats = $this->pull();
        $this->assertSame(['full', 0, 0, 2], [$stats['mode'], $stats['sales'], $stats['pruned'], $stats['prune_kept']], json_encode($stats));
    }

    public function test_a_package_from_an_older_cloud_is_applied_as_full_and_leaves_no_cursor(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->assertSame('refreshed:1-sales', $this->tick()['work']['returnable']);
        $this->assertNotNull($this->storedCursor());

        // A 0.9.0 Cloud answers the old package (no mode / cursor): applied as FULL, unchanged rows untouched, cursor cleared.
        $legacy = $this->postRefresh(null);
        $before = $this->mirroredRows();
        $this->advance();
        $stats = $this->asEdge(fn () => app(EdgeReturnableSaleCacheService::class)->apply($legacy));
        $this->assertSame(['full', 1, 1, 0], [$stats['mode'], $stats['sales'], $stats['unchanged'], $stats['pruned']], json_encode($stats));
        $this->assertSame($before, $this->mirroredRows());
        $this->assertNull($this->storedCursor(), 'no cursor from an older Cloud → the next pull asks for a full package');
    }

    /**
     * EDGE-DEALS-MENU-COPY-1 (11 Dec 2026, a live branch): the appliance applies a package in ONE transaction with foreign keys
     * ON, so one bill naming a product its menu copy does not hold (there: a rice side of an all-branch deal, hidden from the
     * grid) failed the WHOLE package every 20 s and nothing ever saved. The Cloud now leaves such a bill out of the
     * population — watermark, cursor and package alike — and it enters by itself, as a NEW id in a delta, once the menu
     * copy holds what it names.
     */
    public function test_a_bill_naming_what_the_appliance_does_not_hold_is_left_out_and_enters_once_it_is_held(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        // A side hidden from the grid, created after the appliance's menu copy: the appliance does not hold it.
        $side = $this->asCloud(fn () => $this->makeProduct((int) DB::connection('tenant')->table('categories')->value('id'), [
            'name' => 'Deal Rice', 'is_stock_tracked' => 0, 'is_sellable' => 1, 'is_pos_visible' => 0, 'status' => 'active', 'default_selling_price' => 0,
        ]));
        $s2 = $this->insertCloudSale('SO-D2');
        $this->asCloud(fn () => DB::connection('tenant')->table('sales_order_lines')->insert([
            'sales_order_id' => $s2, 'line_kind' => 'standard', 'product_id' => $side, 'product_name' => 'Deal Rice', 'unit_code' => 'pc', 'quantity' => 1, 'returned_quantity' => 0,
            'unit_price' => 0, 'unit_cost' => 0, 'cost_total' => 0, 'discount_amount' => 0, 'tax_amount' => 0, 'line_total' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]));

        // The Cloud leaves SO-D2 out (package AND watermark); the appliance's real pull saves the rest instead of failing.
        $full = $this->postRefresh(['since' => null]);
        $this->assertSame([$this->s1], array_map(fn ($s) => (int) $s['cloud_sales_order_id'], $full['sales']));
        $this->assertSame(1, $full['population_count']);
        $this->assertSame($full['watermark'], $this->asCloud(fn () => app(EdgeReturnableSaleProjectionService::class)->watermark($this->branchId)['watermark']));
        $stats = $this->pull();
        $this->assertSame(['full', 1], [$stats['mode'], $stats['sales']], json_encode($stats));
        $this->assertNotNull($this->shadowIdFor($this->s1));
        $this->assertNull($this->shadowIdFor($s2));
        $this->assertNotNull($this->storedCursor(), 'the package saved, so the next pull is a delta');

        // The side becomes part of an all-branch deal: the menu copy ships it (here: the refresh, by mirroring the rows),
        // and SO-D2 arrives on the next delta as a new sale — nothing else is rewritten.
        $this->asCloud(function () use ($side) {
            $c = DB::connection('tenant');
            $deal = $c->table('combos')->insertGetId(['branch_id' => null, 'code' => 'FAM', 'name' => 'Family Deal', 'price' => 400, 'sort_order' => 1, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            $c->table('combo_components')->insert([
                ['combo_id' => $deal, 'product_id' => $this->burgerId, 'quantity' => 1, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()],
                ['combo_id' => $deal, 'product_id' => $side, 'quantity' => 1, 'sort_order' => 2, 'created_at' => now(), 'updated_at' => now()],
            ]);
        });
        $this->mirrorConfigToAppliance(['products', 'combos', 'combo_components']);
        $before = $this->rowsOf($this->mirroredRows(), $this->shadowIdFor($this->s1));
        $this->advance();
        $stats = $this->pull();
        $this->assertSame(['delta', 1, 1], [$stats['mode'], $stats['sales'], $stats['inserted']], json_encode($stats));
        $this->assertNotNull($this->shadowIdFor($s2), 'the bill entered once the appliance holds what it names');
        $this->assertSame($before, $this->rowsOf($this->mirroredRows(), $this->shadowIdFor($this->s1)), 'the bill already mirrored was not rewritten');
    }

    /**
     * EDGE 0.9.3 — the appliance side of the same lesson: whatever the Cloud sends, ONE sale the appliance cannot store is rolled
     * back alone (its own savepoint), listed, and retried by a full package an hour later; the other sales, the watermark and
     * the cursor are stored. Before: one bad bill failed the whole package every 20 s and the copy never saved.
     */
    public function test_one_sale_the_appliance_cannot_store_is_skipped_alone_and_a_later_full_package_retries_it(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $stateDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e093-skip-' . bin2hex(random_bytes(4));
        config(['edge.state.dir' => $stateDir]);
        try {
            $s2 = $this->insertCloudSale('SO-D2');
            $s3 = $this->insertCloudSale('SO-D3');
            $full = $this->postRefresh(['since' => null]);
            $this->assertCount(3, $full['sales']);
            // the bad bill: a line names a product this appliance does not hold (foreign key)
            foreach ($full['sales'] as $i => $sale) {
                if ((int) $sale['cloud_sales_order_id'] === $s2) {
                    $full['sales'][$i]['lines'][0]['product_id'] = 987654321;
                }
            }

            $stats = $this->asEdge(function () use ($full) {
                app()->forgetInstance(EdgeBranchContext::class);

                return app(EdgeReturnableSaleCacheService::class)->apply($full);
            });
            $this->assertSame(['full', 2, 2, 1], [$stats['mode'], $stats['sales'], $stats['inserted'], $stats['skipped_bad']], json_encode($stats));
            $this->assertNotNull($this->shadowIdFor($this->s1));
            $this->assertNotNull($this->shadowIdFor($s3));
            $this->assertNull($this->shadowIdFor($s2), 'the bad sale left nothing behind (its savepoint rolled back)');
            $this->assertSame(0, (int) $this->asEdge(fn () => DB::connection('tenant')->table('sales_orders')->where('sale_no', 'SO-D2')->count()));
            $this->assertNotNull($this->storedCursor(), 'the package was stored: watermark and cursor');

            $list = $this->asEdge(fn () => app(EdgeReturnableSkipList::class)->read());
            $this->assertSame([$s2], array_keys($list['ids']));
            $this->assertStringContainsStringIgnoringCase('foreign key', $list['ids'][$s2]['error']);
            $this->assertStringNotContainsString('insert into', $list['ids'][$s2]['error'], 'never the SQL with its values');
            $fresh = $this->asEdge(fn () => app(EdgeReturnableSaleCacheService::class)->freshness());
            $this->assertSame(1, $fresh['skipped']);
            $this->assertStringContainsString('1 Online bill could not be stored', (string) $fresh['note']);

            // within the hour the client keeps the cursor (small deltas); an hour later it asks for one full package
            $cursor = fn () => $this->asEdge(function () {
                app()->forgetInstance(EdgeBranchContext::class);

                return app(EdgeReturnableCacheClient::class)->cursor();
            });
            $this->assertNotNull($cursor());
            $this->advance(61 * 60);
            $this->assertNull($cursor(), 'the retry is due: a full package');

            // the real pull (the Cloud's honest package) stores it and clears the list
            $stats = $this->pull();
            $this->assertSame(['full', 0, 1], [$stats['mode'], $stats['skipped_bad'], $stats['inserted']], json_encode($stats));
            $this->assertNotNull($this->shadowIdFor($s2));
            $this->assertSame([], $this->asEdge(fn () => app(EdgeReturnableSkipList::class)->read())['ids']);
            $this->assertFileDoesNotExist($stateDir . DIRECTORY_SEPARATOR . EdgeReturnableSkipList::FILE);
            $this->assertNull($this->asEdge(fn () => app(EdgeReturnableSaleCacheService::class)->freshness())['note']);
            $this->assertNotNull($cursor(), 'back to small deltas');
        } finally {
            @unlink($stateDir . DIRECTORY_SEPARATOR . EdgeReturnableSkipList::FILE);
            @rmdir($stateDir);
        }
    }
}
