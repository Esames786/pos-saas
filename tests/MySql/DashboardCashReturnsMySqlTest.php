<?php

namespace Tests\MySql;

use App\Models\Master\Module;
use App\Models\Tenant\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\MySql\Support\TenantFixtures;

/**
 * DASHBOARD-CASH-RETURNS-1 — the Cash, Card/Bank and Top 5 cards keep a partly returned bill.
 *
 * They counted `paid` bills only. Any return turns a bill into `partially_returned` / `returned`,
 * so ONE returned item took the WHOLE bill out of the tile instead of just the refund. Live, on a
 * restaurant's 3 Dec: Cash 5,84,784 where 5,87,174 was kept — 2,390 short, exactly what customers
 * kept on three partly returned bills.
 *
 * The partial cases are the ones that matter: with a FULL return the old code dropped the bill and
 * there was no refund to subtract either, so it landed on the right number by accident.
 *
 * Every figure here is read from the real /dashboard response (the controller's view data).
 */
class DashboardCashReturnsMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private string $host;
    private int $tenantId;
    private int $ownerId;
    private int $branchId;
    private int $cashId;
    private int $cardId;
    private int $riceId;
    private int $teaId;
    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([ValidateCsrfToken::class, VerifyCsrfToken::class]);

        $this->host = 'cashreturns.' . config('tenancy.tenant_base_domain');
        $this->seedMaster();
        $this->seedSubscription();
        $this->seedTenant();
    }

    protected function tearDown(): void
    {
        try {
            $m = DB::connection('master');
            $m->table('tenant_domains')->where('domain', $this->host)->delete();
            $m->table('tenant_databases')->where('db_database', $this->tenantDb)->where('tenant_id', $this->tenantId)->delete();
            $m->table('subscriptions')->where('tenant_id', $this->tenantId)->delete();
            $m->table('tenants')->where('tenant_code', 'cashreturns')->delete();
        } catch (\Throwable) {
            // best effort; never mask the real outcome
        }
        parent::tearDown();
    }

    /* ── helpers ─────────────────────────────────────────────────────────── */

    private function dashboard()
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $res = $this->actingAs(User::on('tenant')->find($this->ownerId), 'tenant')
            ->get('http://' . $this->host . '/dashboard');
        $res->assertOk();

        return $res;
    }

    /** A bill paid in full by one method, with one line of `$qty` × the given product. */
    private function bill(float $total, int $methodId, string $status = 'paid', ?int $productId = null, float $qty = 1, float $returnedQty = 0): int
    {
        $id = $this->makeSale($this->branchId, [
            'sale_no' => 'SO-' . Str::upper(Str::random(10)), 'status' => $status, 'order_type' => 'takeaway',
            'subtotal' => $total, 'grand_total' => $total, 'paid_amount' => $total, 'payment_status' => 'paid',
            'business_date' => $this->today,
        ]);
        $this->makeSaleLine($id, $productId ?? $this->riceId, [
            'product_name' => $productId === $this->teaId ? 'Tea' : 'Rice',
            'quantity' => $qty, 'unit_price' => $total / $qty, 'line_total' => $total, 'returned_quantity' => $returnedQty,
        ]);
        DB::connection('tenant')->table('sale_payments')->insert([
            'sales_order_id' => $id, 'payment_method_id' => $methodId, 'amount' => $total,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** A posted return of `$amount` against `$saleId`, on today's business day, paid back by `$method`. */
    private function refund(int $saleId, float $amount, string $method = 'cash', string $status = 'posted'): void
    {
        DB::connection('tenant')->table('sales_returns')->insert([
            'return_no' => 'RT-' . Str::upper(Str::random(8)), 'sales_order_id' => $saleId,
            'branch_id' => $this->branchId, 'return_date' => now(), 'business_date' => $this->today,
            'subtotal' => $amount, 'grand_total' => $amount, 'refund_amount' => $amount,
            'refund_method' => $method, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /* ── Cash tile ───────────────────────────────────────────────────────── */

    /** THE test: a partly returned cash bill keeps what the customer kept. */
    public function test_a_partial_return_on_a_cash_bill_leaves_payments_minus_refund(): void
    {
        $this->bill(1000, $this->cashId);
        $partial = $this->bill(500, $this->cashId, 'partially_returned');
        $this->refund($partial, 120, 'cash');                                    // 380 stays

        $this->assertEqualsWithDelta(1380.00, (float) $this->dashboard()->viewData('cashToday'), 0.01,
            '1000 + 500 − 120. The old tile dropped the whole 500 bill and read 1000');
    }

    /** A fully returned cash bill nets to nothing — its payment comes in, its refund goes out. */
    public function test_a_full_return_on_a_cash_bill_contributes_nothing(): void
    {
        $this->bill(1000, $this->cashId);
        $full = $this->bill(740, $this->cashId, 'returned');
        $this->refund($full, 740, 'cash');

        $this->assertEqualsWithDelta(1000.00, (float) $this->dashboard()->viewData('cashToday'), 0.01);
    }

    /** The cash tile and the Today's Sales tile tell the same story on an all-cash day. */
    public function test_on_an_all_cash_day_the_cash_tile_equals_net_sales(): void
    {
        $this->bill(1000, $this->cashId);
        $p1 = $this->bill(600, $this->cashId, 'partially_returned');
        $this->refund($p1, 200, 'cash');
        $p2 = $this->bill(300, $this->cashId, 'returned');
        $this->refund($p2, 300, 'cash');

        $res = $this->dashboard();
        $this->assertEqualsWithDelta(1400.00, (float) $res->viewData('cashToday'), 0.01);
        $this->assertEqualsWithDelta((float) $res->viewData('today')['net_sales'], (float) $res->viewData('cashToday'), 0.01,
            'one day, one answer: cash taken minus cash handed back = net sales when every bill was cash');
    }

    /* ── Card / Bank tile ────────────────────────────────────────────────── */

    public function test_a_partial_return_on_a_card_bill_leaves_payments_minus_refund_on_the_card_tile(): void
    {
        $this->bill(2000, $this->cardId);
        $partial = $this->bill(900, $this->cardId, 'partially_returned');
        $this->refund($partial, 150, 'card');

        $res = $this->dashboard();
        $this->assertEqualsWithDelta(2750.00, (float) $res->viewData('cardToday'), 0.01,
            '2000 + 900 − 150. The old tile dropped the 900 bill and read 2000');
        $this->assertEqualsWithDelta(0.00, (float) $res->viewData('cashToday'), 0.01, 'a card refund never touches cash');
    }

    /** A refund comes off the tile of the method it was paid back by — a bank transfer is Card/Bank. */
    public function test_a_refund_comes_off_the_tile_of_its_own_method(): void
    {
        $paidCash = $this->bill(1000, $this->cashId, 'partially_returned');
        $this->refund($paidCash, 100, 'bank_transfer');                         // cash bill, refunded by bank

        $res = $this->dashboard();
        $this->assertEqualsWithDelta(1000.00, (float) $res->viewData('cashToday'), 0.01, 'no cash left the drawer');
        $this->assertEqualsWithDelta(-100.00, (float) $res->viewData('cardToday'), 0.01, 'the 100 left the bank');
    }

    /** Only POSTED returns move money (a cancelled one never did); an `other` refund belongs to neither tile. */
    public function test_unposted_and_other_refunds_touch_neither_tile(): void
    {
        $a = $this->bill(1000, $this->cashId, 'partially_returned');
        $this->refund($a, 100, 'cash', 'cancelled');
        $this->refund($a, 50, 'other');

        $res = $this->dashboard();
        $this->assertEqualsWithDelta(1000.00, (float) $res->viewData('cashToday'), 0.01);
        $this->assertEqualsWithDelta(0.00, (float) $res->viewData('cardToday'), 0.01);
    }

    /* ── Top 5 ───────────────────────────────────────────────────────────── */

    /** A partly returned line counts only what was kept; a fully returned product drops off. */
    public function test_top_five_counts_only_what_was_kept(): void
    {
        $this->bill(1000, $this->cashId, 'paid', $this->riceId, 4);                          // 4 rice
        $this->bill(500, $this->cashId, 'partially_returned', $this->riceId, 2, 1);          // 2 rice, 1 back
        $this->bill(300, $this->cashId, 'returned', $this->teaId, 3, 3);                     // 3 tea, all back

        $top = collect($this->dashboard()->viewData('topProducts'))->keyBy('product_name');

        $this->assertTrue($top->has('Rice'));
        $this->assertEqualsWithDelta(5.0, (float) $top['Rice']->qty_sold, 0.001,
            '4 + (2 − 1). The old card counted 4 — it threw the partly returned bill away');
        $this->assertEqualsWithDelta(1250.00, (float) $top['Rice']->revenue, 0.01, '1000 + 500 × ½ kept');
        $this->assertFalse($top->has('Tea'), 'everything was handed back — nothing sold to show');
    }

    /* ── seeding ─────────────────────────────────────────────────────────── */

    private function seedMaster(): void
    {
        DB::setDefaultConnection(config('tenancy.master_connection', 'master'));
        $m = DB::connection('master');

        $m->table('tenant_domains')->where('domain', $this->host)->delete();
        $m->table('tenants')->where('tenant_code', 'cashreturns')->delete();

        $this->tenantId = $m->table('tenants')->insertGetId([
            'tenant_code' => 'cashreturns', 'business_name' => 'Cash Returns',
            'owner_name' => 'Owner', 'owner_email' => 'owner@cashreturns.test',
            'currency_code' => 'PKR', 'status' => 'active', 'is_demo' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $m->table('tenant_databases')->insert([
            'tenant_id' => $this->tenantId, 'db_connection' => 'tenant',
            'db_host' => config('database.connections.tenant.host'),
            'db_port' => (int) config('database.connections.tenant.port'),
            'db_database' => $this->tenantDb,
            'db_username' => config('database.connections.tenant.username'),
            'db_password' => null,
            'migration_status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $m->table('tenant_domains')->insert([
            'tenant_id' => $this->tenantId, 'domain' => $this->host, 'is_primary' => 1,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedSubscription(): void
    {
        DB::setDefaultConnection(config('tenancy.master_connection', 'master'));
        $m = DB::connection('master');

        $planId = $m->table('plans')->where('code', 'cashreturns-plan')->value('id')
            ?: $m->table('plans')->insertGetId([
                'code' => 'cashreturns-plan', 'name' => 'Cash Returns', 'price' => 0,
                'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        $m->table('plan_modules')->where('plan_id', $planId)->delete();

        $key = $m->table('route_catalogs')->where('route_name', 'tenant.dashboard')->value('module_key');
        $module = $key ? Module::forRouteModuleKey($key)->first() : null;
        if ($module) {
            $m->table('plan_modules')->insert(['plan_id' => $planId, 'module_id' => $module->id, 'is_enabled' => 1]);
        }

        $m->table('subscriptions')->where('tenant_id', $this->tenantId)->delete();
        $m->table('subscriptions')->insert([
            'tenant_id' => $this->tenantId, 'plan_id' => $planId, 'status' => 'active',
            'current_period_ends_at' => now()->addYear(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seedTenant(): void
    {
        // permissions/roles come from a tenant MIGRATION — never truncate them.
        $this->cleanTenant([
            'sales_return_lines', 'sales_returns', 'sale_payments', 'sales_order_lines', 'sales_orders',
            'payment_methods', 'model_has_roles', 'users', 'products', 'categories', 'branches',
        ]);

        DB::setDefaultConnection('tenant');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $c = DB::connection('tenant');

        $ownerRole = $c->table('roles')->where('name', 'Owner')->where('guard_name', 'tenant')->value('id')
            ?: $c->table('roles')->insertGetId([
                'name' => 'Owner', 'guard_name' => 'tenant', 'created_at' => now(), 'updated_at' => now(),
            ]);
        foreach (['tenant.dashboard', 'tenant.dashboard.details'] as $name) {
            $c->table('permissions')->updateOrInsert(
                ['name' => $name, 'guard_name' => 'tenant'], ['created_at' => now(), 'updated_at' => now()]
            );
        }
        foreach ($c->table('permissions')->where('guard_name', 'tenant')->pluck('id') as $pid) {
            $c->table('role_has_permissions')->updateOrInsert(['permission_id' => $pid, 'role_id' => $ownerRole], []);
        }

        $this->ownerId = $c->table('users')->insertGetId([
            'name' => 'CashOwner', 'email' => 'cashowner@cashreturns.test', 'password' => bcrypt('x'),
            'employee_code' => 'CSHOWN', 'status' => 'active', 'locale' => 'en',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $c->table('model_has_roles')->insert([
            'role_id' => $ownerRole, 'model_type' => User::class, 'model_id' => $this->ownerId,
        ]);

        $this->branchId = $this->makeBranch();
        $category = $this->makeCategory(['name' => 'Food', 'slug' => 'food-' . Str::random(5)]);
        $this->riceId = $this->makeProduct($category, ['name' => 'Rice ' . Str::random(4)]);
        $this->teaId = $this->makeProduct($category, ['name' => 'Tea ' . Str::random(4)]);
        $this->cashId = $this->makePaymentMethod(['method_type' => 'cash']);
        $this->cardId = $this->makePaymentMethod(['method_type' => 'card', 'name' => 'Card ' . uniqid()]);

        $this->today = app(\App\Support\TenantClock::class)
            ->currentBusinessDate(\App\Models\Tenant\Branch::on('tenant')->find($this->branchId));
    }
}
