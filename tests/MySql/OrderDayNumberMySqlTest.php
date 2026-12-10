<?php

namespace Tests\MySql;

use App\Models\Tenant\Branch;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Models\Tenant\WebOrderRoute;
use App\Models\Tenant\WebSetting;
use App\Services\Permissions\PermissionSyncService;
use App\Services\Sales\ShiftService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\MySql\Support\TenantFixtures;

/**
 * ORDER-DAY-NO-1 (10 Dec 2026) — the short "order number of the day" a client's old software printed: DI-129 = the
 * 129th Dine In order of the day. Owner's rules:
 *   - one count per branch and order type: DI Dine In, TA Takeaway, DL Delivery, QS Quick Sale; website orders count
 *     in their own type;
 *   - the count restarts at 06:00 by the clock — a night's service past midnight keeps one count, a shift left open
 *     still gets DI-1 next morning;
 *   - the number is given once, when the order is made, and stays with it (recall, payment, split);
 *   - it is an extra: the long HS- / SO- number is untouched, and the return search finds either.
 * Every order here is made through the real routes the counter and the website use.
 */
class OrderDayNumberMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private string $host;

    private int $tenantId;

    private int $ownerId;

    private int $branchId;

    private int $terminalId;

    private int $productId;

    private int $cashId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
        $this->host = 'daynotest.'.config('tenancy.tenant_base_domain');
        $this->seedMaster();
        $this->seedPlan();
        app(PermissionSyncService::class)->syncRouteCatalog();

        DB::setDefaultConnection('tenant');
        $this->cleanTenant([
            'order_day_counters', 'restaurant_table_sessions', 'restaurant_tables', 'restaurant_floors', 'print_jobs', 'kot_batch_lines', 'kot_batches', 'customer_addresses', 'customers',
            'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'web_order_routes', 'web_settings',
            'product_branch_prices', 'product_variants', 'products', 'categories', 'payment_methods', 'restaurant_waiters',
            'terminals', 'model_has_roles', 'users', 'branches',
        ]);
        $this->seedOwner();
        $this->branchId = $this->makeBranch(['name' => 'Main']);
        $this->terminalId = $this->makeTerminal($this->branchId, ['code' => 'C1']);
        $this->cashId = $this->makePaymentMethod(['code' => 'CASH', 'name' => 'Cash', 'is_cash_drawer' => 1]);
        $category = $this->makeCategory(['name' => 'Rice', 'slug' => 'rice-'.uniqid(), 'show_on_website' => 1, 'is_active' => 1]);
        $this->productId = $this->makeProduct($category, ['name' => 'Chicken Biryani', 'default_selling_price' => 500,
            'is_stock_tracked' => 0, 'inventory_consumption_method' => 'none', 'is_sellable' => 1, 'is_pos_visible' => 1,
            'status' => 'active', 'product_kind' => 'sale_item', 'product_type' => 'simple', 'show_on_website' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        try {
            $m = DB::connection('master');
            $m->table('tenant_domains')->where('domain', $this->host)->delete();
            $m->table('tenant_databases')->where('tenant_id', $this->tenantId)->delete();
            $m->table('subscriptions')->where('tenant_id', $this->tenantId)->delete();
            $m->table('tenants')->where('id', $this->tenantId)->delete();
        } catch (\Throwable) {
        }
        parent::tearDown();
    }

    /** Each type counts from 1, a branch counts on its own, and the number stays through recall, addition and payment. */
    public function test_each_type_counts_from_one_per_branch_and_the_number_stays_with_the_order(): void
    {
        $this->openShift($this->terminalId);
        $day = $this->countingDay();

        $di1 = $this->hold('dine_in');
        $di2 = $this->hold('dine_in');
        $ta1 = $this->hold('takeaway');
        $dl1 = $this->hold('delivery');
        $qs1 = $this->hold('quick_sale');

        $this->assertSame(['DI-1', 'DI-2', 'TA-1', 'DL-1', 'QS-1'], [$di1->day_no, $di2->day_no, $ta1->day_no, $dl1->day_no, $qs1->day_no]);
        $this->assertSame($day, $di1->day_no_date?->toDateString(), 'the counting day is stored with the number');
        $this->assertStringStartsWith('HS-', $di1->sale_no, 'the long number is untouched');

        // An addition (recall + hold again) keeps DI-1 and hands out nothing.
        $again = $this->hold('dine_in', ['held_sale_id' => $di1->id, 'restaurant_table_session_id' => $di1->restaurant_table_session_id, 'lines' => [
            $this->line(['sales_order_line_id' => $di1->lines->first()->id]),
            $this->line(['client_line_key' => 'extra']),
        ]]);
        $this->assertSame($di1->id, $again->id);
        $this->assertSame('DI-1', $again->day_no, 'an addition keeps the order\'s number');
        $this->assertSame(2, $this->lastNo($this->branchId, 'dine_in'), 'no number spent on the addition');

        // Paying the held order keeps its number.
        $this->pay('takeaway', ['held_sale_id' => $ta1->id, 'lines' => [$this->line(['sales_order_line_id' => $ta1->lines->first()->id])]]);
        $this->assertSame('paid', $ta1->fresh()->status);
        $this->assertSame('TA-1', $ta1->fresh()->day_no, 'payment keeps the number');

        // A new order paid straight away takes the next Takeaway number.
        $paid = $this->pay('takeaway');
        $this->assertStringStartsWith('SO-', $paid->sale_no);
        $this->assertSame('TA-2', $paid->day_no);

        // A second branch has its own count.
        $other = $this->makeBranch(['name' => 'Second']);
        $otherTerminal = $this->makeTerminal($other, ['code' => 'S1']);
        $this->openShift($otherTerminal, $other);
        $first = $this->hold('dine_in', ['branch_id' => $other, 'terminal_id' => $otherTerminal]);
        $this->assertSame('DI-1', $first->day_no, 'each branch counts on its own');
        $this->assertSame('DI-3', $this->hold('dine_in')->day_no, 'and the first branch carries on');
    }

    /** The count restarts at 06:00, not at midnight: a night's service keeps one count, an open shift does not hold it back. */
    public function test_the_count_restarts_at_six_in_the_morning_not_at_midnight(): void
    {
        $this->at('2026-12-09 23:50:00');
        $this->openShift($this->terminalId);
        $first = $this->hold('dine_in');
        $this->assertSame(['DI-1', '2026-12-09'], [$first->day_no, $first->day_no_date?->toDateString()]);

        $this->at('2026-12-10 00:30:00');
        $afterMidnight = $this->hold('dine_in');
        $this->assertSame(['DI-2', '2026-12-09'], [$afterMidnight->day_no, $afterMidnight->day_no_date?->toDateString()],
            'past midnight the night\'s count carries on — no second DI-1 in one service');

        $this->at('2026-12-10 05:59:59');
        $this->assertSame('DI-3', $this->hold('dine_in')->day_no, 'still the same night at 05:59');

        // The shift opened last night is still open: the new day starts anyway.
        $this->at('2026-12-10 06:00:00');
        $morning = $this->hold('dine_in');
        $this->assertSame(['DI-1', '2026-12-10'], [$morning->day_no, $morning->day_no_date?->toDateString()],
            'a new day at 06:00, whether or not the shift was closed');
        $this->assertSame('TA-1', $this->hold('takeaway')->day_no);
        $this->assertSame(1, DB::connection('tenant')->table('shifts')->where('terminal_id', $this->terminalId)->where('status', 'open')->count(),
            'precondition: the night\'s shift was never closed');
    }

    /** A split bill is the same check and keeps the parent's number; a website pick-up counts in Takeaway. */
    public function test_a_split_child_keeps_the_parents_number_and_a_website_pickup_counts_in_takeaway(): void
    {
        $this->openShift($this->terminalId);
        $parent = $this->hold('dine_in', ['lines' => [$this->line(['quantity' => 2])]]);
        $this->assertSame('DI-1', $parent->day_no);

        $this->owner()->post($this->url('/sales-orders/'.$parent->id.'/split-bill'), [
            'lines' => [['sales_order_line_id' => $parent->lines->first()->id, 'quantity' => 1]],
        ])->assertOk()->assertSee('Split complete');
        $child = SalesOrder::where('id', '!=', $parent->id)->latest('id')->firstOrFail();
        $this->assertStringContainsString('Split from', (string) $child->notes);
        $this->assertSame('DI-1', $child->day_no, 'the split child is the same check');
        $this->assertSame($parent->day_no_date?->toDateString(), $child->day_no_date?->toDateString());
        $this->assertSame(1, $this->lastNo($this->branchId, 'dine_in'), 'a split takes no new number');

        $this->assertSame('TA-1', $this->hold('takeaway')->day_no);
        WebSetting::tenantDefault()->update([
            'is_enabled' => true, 'default_branch_id' => $this->branchId,
            'hours' => array_map(fn () => ['open' => '00:00', 'close' => '23:59', 'closed' => false], WebSetting::DAYS),
        ]);
        WebOrderRoute::create(['branch_id' => $this->branchId, 'order_type' => 'takeaway', 'terminal_id' => $this->terminalId]);
        $web = $this->postJson('http://'.$this->host.'/order/checkout', [
            'key' => (string) Str::uuid(), 'type' => 'pickup', 'lines' => [['option' => 'product:'.$this->productId, 'qty' => 1]],
            'customer' => ['name' => 'Web Customer', 'phone' => '0300 1234567'],
        ])->assertCreated();
        $webSale = SalesOrder::where('sale_no', $web->json('order'))->sole();
        $this->assertSame('website', $webSale->order_source);
        $this->assertSame('TA-2', $webSale->day_no, 'a website pick-up takes the next Takeaway number');
    }

    /** The deploy second (code before schema) or any counter fault: the order is still made, without a number. */
    public function test_an_order_is_still_made_when_the_counter_cannot_be_read(): void
    {
        $this->openShift($this->terminalId);
        $conn = DB::connection('tenant');
        $conn->statement('RENAME TABLE order_day_counters TO order_day_counters_away');
        try {
            $sale = $this->hold('dine_in');
            $paid = $this->pay('takeaway');
        } finally {
            $conn->statement('RENAME TABLE order_day_counters_away TO order_day_counters');
        }
        $this->assertSame('held', $sale->status, 'the hold went through');
        $this->assertNull($sale->day_no, 'without a number, exactly as before this change');
        $this->assertSame('paid', $paid->status);
        $this->assertNull($paid->day_no);
        $this->assertSame('DI-1', $this->hold('dine_in')->day_no, 'numbers resume once the counter is back');
    }

    /** Return search: "DI-…" or the last digits of the long number both find the bill; a bill without one reads as before. */
    public function test_the_return_search_finds_either_number_and_an_old_bill_reads_as_before(): void
    {
        $this->openShift($this->terminalId);
        $this->pay('takeaway');
        $sale = $this->pay('takeaway');
        $this->assertSame('TA-2', $sale->day_no);
        $legacy = SalesOrder::findOrFail($this->makeSale($this->branchId, ['sale_no' => 'SO-20261201101010-777', 'order_type' => 'takeaway', 'grand_total' => 900]));

        $found = $this->search('TA-2');
        $this->assertSame([$sale->id], array_column($found, 'id'), 'the number of the day finds the bill');
        $this->assertStringStartsWith('TA-2 — '.$sale->sale_no.' — Main — ', $found[0]['text'], 'both numbers in the line, the short one first');

        $tail = substr($sale->sale_no, -3);
        $this->assertContains($sale->id, array_column($this->search($tail), 'id'), 'the last-3-digit search still works');

        $old = collect($this->search('777'))->firstWhere('id', $legacy->id);
        $this->assertSame('SO-20261201101010-777 — Main — 900.00 ('.$legacy->sale_date->format('Y-m-d').')', $old['text'],
            'a bill without a number of the day reads exactly as before');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function at(string $pkt): void
    {
        Carbon::setTestNow(Carbon::parse($pkt, 'Asia/Karachi')->utc());
    }

    private function countingDay(): string
    {
        return now()->setTimezone('Asia/Karachi')->subHours(6)->toDateString();
    }

    private function line(array $extra = []): array
    {
        return array_merge(['product_id' => $this->productId, 'quantity' => 1, 'unit_price' => 500,
            'client_line_key' => 'k'.Str::random(6), 'modifiers' => '[]'], $extra);
    }

    private function orderFields(string $type, array $extra): array
    {
        $fields = ['branch_id' => $this->branchId, 'terminal_id' => $this->terminalId, 'order_type' => $type,
            'discount_type' => 'none', 'lines' => [$this->line()]];
        if ($type === 'dine_in' && ! isset($extra['held_sale_id'])) {
            // A dine-in order needs a table (the POS rule); a fresh table per order, so each hold is a new check.
            $fields['restaurant_table_id'] = $this->makeTable((int) ($extra['branch_id'] ?? $this->branchId));
        }
        if ($type === 'delivery') {
            $fields += ['customer_id' => DB::connection('tenant')->table('customers')->insertGetId(['name' => 'Delivery Customer', 'created_at' => now(), 'updated_at' => now()]),
                'delivery_address' => 'House 1, Street 2',
                'delivery_channel_id' => DB::connection('tenant')->table('delivery_channels')->insertGetId(['name' => 'Aggregator '.Str::random(4), 'type' => 'aggregator',
                    'commission_percent' => 0, 'is_active' => 1, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()])];
        }
        if ($type === 'quick_sale') {
            $fields += ['vehicle_number' => 'LEA-1234', 'restaurant_waiter_id' => $this->makeWaiter($this->branchId, ['name' => 'Sameer'])];
        }

        return array_merge($fields, $extra);
    }

    private function hold(string $type, array $extra = []): SalesOrder
    {
        $res = $this->owner()->postJson($this->url('/held-sales'), $this->orderFields($type, $extra + ['save_as_draft' => '0']));
        $this->assertContains($res->getStatusCode(), [200, 201], Str::limit((string) $res->getContent(), 600));
        $id = (int) ($res->json('sale_id') ?? $res->json('id') ?? $res->json('sale.id') ?? $res->json('held_sale_id'));

        return SalesOrder::with('lines')->findOrFail($id ?: SalesOrder::latest('id')->value('id'));
    }

    private function pay(string $type, array $extra = []): SalesOrder
    {
        $fields = $this->orderFields($type, $extra) + [
            'client_uuid' => (string) Str::uuid(), 'kot_print_intent' => 'skip', 'receipt_print_intent' => 'skip',
            'payments' => [['payment_method_id' => $this->cashId, 'amount' => 500, 'tendered_amount' => 500]],
        ];
        $res = $this->owner()->postJson($this->url('/pos'), $fields);
        $this->assertTrue($res->isSuccessful(), Str::limit((string) $res->getContent(), 600));
        $id = (int) ($extra['held_sale_id'] ?? $res->json('sale_id') ?? $res->json('sale.id') ?? $res->json('id') ?? 0);

        return SalesOrder::with('lines')->findOrFail($id ?: SalesOrder::latest('id')->value('id'));
    }

    private function search(string $q): array
    {
        return $this->owner()->getJson($this->url('/ajax/sales?q='.urlencode($q)))->assertOk()->json('results');
    }

    private function lastNo(int $branchId, string $type): int
    {
        return (int) DB::connection('tenant')->table('order_day_counters')->where('branch_id', $branchId)->where('order_type', $type)->value('last_no');
    }

    private function openShift(int $terminalId, ?int $branchId = null): void
    {
        app(ShiftService::class)->open(Branch::find($branchId ?? $this->branchId), Terminal::find($terminalId), $this->ownerId, 0.0);
    }

    private function url(string $path): string
    {
        return 'http://'.$this->host.$path;
    }

    private function owner()
    {
        DB::setDefaultConnection('tenant');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->actingAs(User::on('tenant')->findOrFail($this->ownerId), 'tenant');
    }

    private function seedOwner(): void
    {
        $c = DB::connection('tenant');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $ownerRole = $c->table('roles')->where('name', 'Owner')->where('guard_name', 'tenant')->value('id')
            ?: $c->table('roles')->insertGetId(['name' => 'Owner', 'guard_name' => 'tenant', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['tenant.held-sales.store', 'tenant.pos.store', 'tenant.sales-orders.split-bill.store', 'tenant.ajax.sales', 'tenant.pos.index'] as $route) {
            $c->table('permissions')->updateOrInsert(['name' => $route, 'guard_name' => 'tenant'], ['created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($c->table('permissions')->where('guard_name', 'tenant')->pluck('id') as $permId) {
            $c->table('role_has_permissions')->updateOrInsert(['permission_id' => $permId, 'role_id' => $ownerRole], []);
        }
        $this->ownerId = $c->table('users')->insertGetId([
            'name' => 'DayNoOwner', 'email' => 'owner@daynotest.test', 'password' => bcrypt('x'),
            'employee_code' => 'DNOWN', 'status' => 'active', 'locale' => 'en', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $c->table('model_has_roles')->insert(['role_id' => $ownerRole, 'model_type' => User::class, 'model_id' => $this->ownerId]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function seedMaster(): void
    {
        DB::setDefaultConnection('master');
        $m = DB::connection('master');
        $m->table('tenant_domains')->where('domain', $this->host)->delete();
        $old = $m->table('tenants')->where('tenant_code', 'daynotest')->value('id');
        if ($old) {
            $m->table('subscriptions')->where('tenant_id', $old)->delete();
            $m->table('tenant_databases')->where('tenant_id', $old)->delete();
            $m->table('tenants')->where('id', $old)->delete();
        }
        $this->tenantId = $m->table('tenants')->insertGetId([
            'tenant_code' => 'daynotest', 'business_name' => 'Day No Foods', 'owner_name' => 'Owner',
            'owner_email' => 'owner@daynotest.test', 'currency_code' => 'PKR', 'status' => 'active', 'is_demo' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $m->table('tenant_databases')->where('db_database', $this->tenantDb)->delete();
        $m->table('tenant_databases')->insert([
            'tenant_id' => $this->tenantId, 'db_connection' => 'tenant',
            'db_host' => config('database.connections.tenant.host'), 'db_port' => (int) config('database.connections.tenant.port'),
            'db_database' => $this->tenantDb, 'db_username' => config('database.connections.tenant.username'), 'db_password' => null,
            'migration_status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $m->table('tenant_domains')->insert([
            'tenant_id' => $this->tenantId, 'domain' => $this->host, 'is_primary' => 1, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedPlan(): void
    {
        $m = DB::connection('master');
        $planId = $m->table('plans')->where('code', 'daynotest-plan')->value('id')
            ?: $m->table('plans')->insertGetId(['code' => 'daynotest-plan', 'name' => 'Day No', 'price' => 0,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $m->table('plan_modules')->where('plan_id', $planId)->delete();
        foreach ($m->table('modules')->pluck('id') as $moduleId) {
            $m->table('plan_modules')->insert(['plan_id' => $planId, 'module_id' => $moduleId, 'is_enabled' => 1]);
        }
        $m->table('subscriptions')->where('tenant_id', $this->tenantId)->delete();
        $m->table('subscriptions')->insert(['tenant_id' => $this->tenantId, 'plan_id' => $planId, 'status' => 'active',
            'current_period_ends_at' => now()->addYear(), 'created_at' => now(), 'updated_at' => now()]);
    }
}
