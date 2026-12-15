<?php

namespace Tests\MySql;

use App\Models\Tenant\Branch;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Services\Permissions\PermissionSyncService;
use App\Services\Printing\PrintJobService;
use App\Services\Sales\ShiftService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\MySql\Support\TenantFixtures;

/**
 * ITEM-NOTE-1 (15 Dec 2026) — a client asked for "with / without" on every item, typed by the cashier. The POS cart line
 * gets an "Instruction" button where the branch's KOT layout switch is on; the typed words ride with the line through
 * every path the counter uses — Hold, recall, Pay, Bill Preview — and reach the kitchen. Every order here is made
 * through the real routes the counter uses.
 */
class ItemNoteMySqlTest extends MySqlTenantTestCase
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
        $this->host = 'itemnotetest.'.config('tenancy.tenant_base_domain');
        $this->seedMaster();
        $this->seedPlan();
        app(PermissionSyncService::class)->syncRouteCatalog();

        DB::setDefaultConnection('tenant');
        $this->cleanTenant([
            'order_day_counters', 'restaurant_table_sessions', 'restaurant_tables', 'restaurant_floors', 'print_jobs', 'kot_batch_lines', 'kot_batches',
            'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'category_printer_mappings', 'terminal_printer_settings',
            'receipt_layout_settings', 'printers', 'product_branch_prices', 'product_variants', 'products', 'categories', 'payment_methods',
            'restaurant_waiters', 'terminals', 'model_has_roles', 'users', 'branches',
        ]);
        $this->seedOwner();
        $this->branchId = $this->makeBranch(['name' => 'Main']);
        $this->terminalId = $this->makeTerminal($this->branchId, ['code' => 'C1']);
        $this->cashId = $this->makePaymentMethod(['code' => 'CASH', 'name' => 'Cash', 'is_cash_drawer' => 1]);
        $category = $this->makeCategory(['name' => 'Rice', 'slug' => 'rice-'.uniqid(), 'is_active' => 1]);
        $this->productId = $this->makeProduct($category, ['name' => 'Chicken Biryani', 'default_selling_price' => 500,
            'is_stock_tracked' => 0, 'inventory_consumption_method' => 'none', 'is_sellable' => 1, 'is_pos_visible' => 1,
            'status' => 'active', 'product_kind' => 'sale_item', 'product_type' => 'simple']);
        $printer = $this->makePrinter(['code' => 'K1', 'name' => 'Kitchen', 'print_role' => 'both', 'branch_id' => $this->branchId, 'is_default' => 1]);
        DB::connection('tenant')->table('category_printer_mappings')->insert([
            'branch_id' => $this->branchId, 'category_id' => $category, 'printer_id' => $printer,
            'print_role' => 'kot', 'order_type' => 'all', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(ShiftService::class)->open(Branch::find($this->branchId), Terminal::find($this->terminalId), $this->ownerId, 0.0);
        foreach (['kot', 'receipt'] as $doc) {
            DB::connection('tenant')->table('receipt_layout_settings')->insert(['branch_id' => $this->branchId, 'document_type' => $doc,
                'paper_size' => '80mm', 'is_active' => 1, 'show_item_note' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function tearDown(): void
    {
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

    public function test_hold_recall_and_pay_carry_the_instruction_and_the_kitchen_gets_it(): void
    {
        // Hold: one plain line, one with an instruction (typed with stray spaces and a line break).
        $held = $this->hold([$this->line(['client_line_key' => 'plain']), $this->line(['client_line_key' => 'noted', 'kitchen_note' => "  Less   spicy,\n no onion  "])]);
        $this->assertSame([null, 'Less spicy, no onion'], $held->lines->sortBy('id')->pluck('kitchen_note')->values()->all(), 'stored cleaned, on its own line only');

        // The kitchen ticket for the hold carries it, under the item.
        $kot = collect(app(PrintJobService::class)->queueKot(SalesOrder::with('lines')->findOrFail($held->id)))->pluck('raw_payload')->implode("\n");
        $this->assertSame(1, substr_count($kot, 'NOTE: Less spicy, no onion'));

        // Recall: the POS gets it back with the line.
        $recalled = collect($this->owner()->getJson($this->url('/api/pos/held-sales?branch_id='.$this->branchId))->assertOk()->json('sales'))->firstWhere('id', $held->id);
        $this->assertNotNull($recalled, 'the held order is in the recall list');
        $this->assertSame([null, 'Less spicy, no onion'], collect($recalled['lines'])->sortBy('id')->pluck('kitchen_note')->values()->all());

        // Hold again after recall (the counter re-posts every line; the hold re-creates them): kept.
        $lines = collect($recalled['lines'])->sortBy('id')->values()->map(fn ($l) => $this->line(array_filter([
            'sales_order_line_id' => $l['id'], 'client_line_key' => 'k'.$l['id'], 'kitchen_note' => $l['kitchen_note'],
        ])))->all();
        $again = $this->hold($lines, ['held_sale_id' => $held->id]);
        $this->assertSame([null, 'Less spicy, no onion'], $again->lines->sortBy('id')->pluck('kitchen_note')->values()->all(), 'a re-hold keeps it');

        // Pay: the bill keeps it (Pay re-creates the lines from what the counter posts).
        $paid = $this->pay($again->lines->sortBy('id')->values()->map(fn ($l) => $this->line(array_filter([
            'sales_order_line_id' => $l->id, 'client_line_key' => 'p'.$l->id, 'kitchen_note' => $l->kitchen_note,
        ])))->all(), ['held_sale_id' => $again->id]);
        $this->assertSame('paid', $paid->status);
        $this->assertSame([null, 'Less spicy, no onion'], $paid->lines->sortBy('id')->pluck('kitchen_note')->values()->all(), 'paid bill keeps it');
        $bill = (string) app(PrintJobService::class)->queueReceipt(SalesOrder::findOrFail($paid->id))->raw_payload;
        $this->assertStringContainsString('* Less spicy, no onion', $bill);
    }

    public function test_a_direct_pay_and_the_bill_preview_carry_it_and_an_empty_one_stores_nothing(): void
    {
        $paid = $this->pay([$this->line(['kitchen_note' => 'No salad']), $this->line(['kitchen_note' => '   '])]);
        $this->assertSame(['No salad', null], $paid->lines->sortBy('id')->pluck('kitchen_note')->values()->all(), 'blank = nothing stored');

        $res = $this->owner()->postJson($this->url('/api/pos/bill-preview'), [
            'branch_id' => $this->branchId, 'terminal_id' => $this->terminalId, 'order_type' => 'takeaway',
            'lines' => [['product_id' => $this->productId, 'product_name' => 'Chicken Biryani', 'quantity' => 1, 'unit_price' => 500,
                'line_kind' => 'standard', 'modifiers' => [], 'kitchen_note' => 'Extra raita please']],
        ])->assertOk();
        $this->assertStringContainsString('Extra raita please', (string) $res->json('html'), 'the bill preview shows what the bill will');

        DB::connection('tenant')->table('receipt_layout_settings')->where('document_type', 'receipt')->update(['show_item_note' => 0]);
        $res = $this->owner()->postJson($this->url('/api/pos/bill-preview'), [
            'branch_id' => $this->branchId, 'terminal_id' => $this->terminalId, 'order_type' => 'takeaway',
            'lines' => [['product_id' => $this->productId, 'product_name' => 'Chicken Biryani', 'quantity' => 1, 'unit_price' => 500,
                'line_kind' => 'standard', 'modifiers' => [], 'kitchen_note' => 'Extra raita please']],
        ])->assertOk();
        $this->assertStringNotContainsString('Extra raita please', (string) $res->json('html'), 'bill switch off: not in the preview either');
    }

    public function test_a_too_long_instruction_is_refused_not_cut_silently(): void
    {
        $res = $this->owner()->postJson($this->url('/held-sales'), $this->orderFields([$this->line(['kitchen_note' => str_repeat('a', 191)])], ['save_as_draft' => '0']));
        $res->assertStatus(422);
        $this->assertArrayHasKey('lines.0.kitchen_note', (array) $res->json('errors'));
        $this->assertSame(0, SalesOrder::count(), 'no order made');
    }

    public function test_the_pos_screen_shows_the_button_only_where_the_kot_switch_is_on(): void
    {
        $page = (string) $this->owner()->get($this->url('/pos?branch_id='.$this->branchId))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/const itemNoteBranches = \{"'.$this->branchId.'":true\}/', $page);
        $this->assertStringContainsString('data-item-note=', $page, 'the button is drawn by the cart');

        DB::connection('tenant')->table('receipt_layout_settings')->where('document_type', 'kot')->update(['show_item_note' => 0]);
        $page = (string) $this->owner()->get($this->url('/pos?branch_id='.$this->branchId))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/const itemNoteBranches = \{"'.$this->branchId.'":false\}/', $page);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function line(array $extra = []): array
    {
        return array_merge(['product_id' => $this->productId, 'quantity' => 1, 'unit_price' => 500,
            'client_line_key' => 'k'.Str::random(6), 'modifiers' => '[]'], $extra);
    }

    private function orderFields(array $lines, array $extra): array
    {
        return array_merge(['branch_id' => $this->branchId, 'terminal_id' => $this->terminalId, 'order_type' => 'takeaway',
            'discount_type' => 'none', 'lines' => $lines], $extra);
    }

    private function hold(array $lines, array $extra = []): SalesOrder
    {
        $res = $this->owner()->postJson($this->url('/held-sales'), $this->orderFields($lines, $extra + ['save_as_draft' => '0']));
        $this->assertContains($res->getStatusCode(), [200, 201], Str::limit((string) $res->getContent(), 600));
        $id = (int) ($extra['held_sale_id'] ?? $res->json('sale_id') ?? $res->json('id') ?? $res->json('sale.id') ?? $res->json('held_sale_id'));

        return SalesOrder::with('lines')->findOrFail($id ?: SalesOrder::latest('id')->value('id'));
    }

    private function pay(array $lines, array $extra = []): SalesOrder
    {
        $total = 500 * count($lines);
        $fields = $this->orderFields($lines, $extra) + [
            'client_uuid' => (string) Str::uuid(), 'kot_print_intent' => 'skip', 'receipt_print_intent' => 'skip',
            'payments' => [['payment_method_id' => $this->cashId, 'amount' => $total, 'tendered_amount' => $total]],
        ];
        $res = $this->owner()->postJson($this->url('/pos'), $fields);
        $this->assertTrue($res->isSuccessful(), Str::limit((string) $res->getContent(), 600));
        $id = (int) ($extra['held_sale_id'] ?? $res->json('sale_id') ?? $res->json('sale.id') ?? $res->json('id') ?? 0);

        return SalesOrder::with('lines')->findOrFail($id ?: SalesOrder::latest('id')->value('id'));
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
        foreach (['tenant.held-sales.store', 'tenant.pos.store', 'tenant.pos.index', 'tenant.api.pos.held-sales', 'tenant.api.pos.bill-preview'] as $route) {
            $c->table('permissions')->updateOrInsert(['name' => $route, 'guard_name' => 'tenant'], ['created_at' => now(), 'updated_at' => now()]);
        }
        foreach ($c->table('permissions')->where('guard_name', 'tenant')->pluck('id') as $permId) {
            $c->table('role_has_permissions')->updateOrInsert(['permission_id' => $permId, 'role_id' => $ownerRole], []);
        }
        $this->ownerId = $c->table('users')->insertGetId([
            'name' => 'NoteOwner', 'email' => 'owner@itemnotetest.test', 'password' => bcrypt('x'),
            'employee_code' => 'INOWN', 'status' => 'active', 'locale' => 'en', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $c->table('model_has_roles')->insert(['role_id' => $ownerRole, 'model_type' => User::class, 'model_id' => $this->ownerId]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function seedMaster(): void
    {
        DB::setDefaultConnection('master');
        $m = DB::connection('master');
        $m->table('tenant_domains')->where('domain', $this->host)->delete();
        $old = $m->table('tenants')->where('tenant_code', 'itemnotetest')->value('id');
        if ($old) {
            $m->table('subscriptions')->where('tenant_id', $old)->delete();
            $m->table('tenant_databases')->where('tenant_id', $old)->delete();
            $m->table('tenants')->where('id', $old)->delete();
        }
        $this->tenantId = $m->table('tenants')->insertGetId([
            'tenant_code' => 'itemnotetest', 'business_name' => 'Item Note Foods', 'owner_name' => 'Owner',
            'owner_email' => 'owner@itemnotetest.test', 'currency_code' => 'PKR', 'status' => 'active', 'is_demo' => 0,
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
        $planId = $m->table('plans')->where('code', 'itemnotetest-plan')->value('id')
            ?: $m->table('plans')->insertGetId(['code' => 'itemnotetest-plan', 'name' => 'Item Note', 'price' => 0,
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
