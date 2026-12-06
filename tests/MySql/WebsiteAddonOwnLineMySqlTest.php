<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\HeldSaleController;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Category;
use App\Models\Tenant\Combo;
use App\Models\Tenant\ModifierGroup;
use App\Models\Tenant\Product;
use App\Models\Tenant\ReceiptLayoutSetting;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Terminal;
use App\Models\Tenant\User;
use App\Models\Tenant\WebOrderRoute;
use App\Models\Tenant\WebSetting;
use App\Services\Permissions\PermissionSyncService;
use App\Services\Printing\PrintJobService;
use App\Services\Sales\ShiftService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MySql\Support\TenantFixtures;

/**
 * WEBSITE-ADDON-OWN-LINE-1 (a restaurant's dispatcher, 6 Dec 2026): a website order printed
 * "Singaporean Rice (Regular) 2 × 700 = 1,400 / + Extra Sauce (+100.00)" — the sauce hidden in the rice's rate, no count.
 * The counter sells the same sauce as its own item ("Singaporean Sauce 2 × 100"). Owner: "dono same rakho".
 *
 *  1. A paid website add-on tied to a POS item (option → Linked Product) becomes that item's own line — and the draft is
 *     line-for-line the one the cashier's own "Save as draft" makes for rice + sauce.
 *  2. Free choices, add-ons with no POS item and a tie to an inactive item stay on the item (nothing lost, same money).
 *  3. A deal keeps its components; the sauce follows them.
 *  4. On the bill (thermal + browser) a paid add-on still riding on an item gets its own row: qty · rate · amount; the
 *     item row keeps its own price; free choices stay labels; a line whose prices don't add up prints as before.
 */
class WebsiteAddonOwnLineMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private string $host;

    private int $tenantId;

    private int $branchId;

    private int $terminalId;

    private int $userId;

    private Product $rice;

    private Product $sauce;

    private Product $burger;

    private Combo $deal;

    private int $extraSauce;

    private int $addFries;

    private int $extraCheese;

    private int $pepsi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);
        $this->host = 'ooaddon.'.config('tenancy.tenant_base_domain');
        $this->seedMaster();
        $this->seedPlan();
        app(PermissionSyncService::class)->syncRouteCatalog();

        DB::setDefaultConnection('tenant');
        $this->cleanTenant([
            'print_jobs', 'kot_batch_lines', 'kot_batches', 'category_printer_mappings', 'terminal_printer_settings', 'receipt_layout_settings', 'printers',
            'customer_addresses', 'customers', 'sale_payments', 'sales_order_lines', 'sales_orders', 'shifts', 'web_order_routes', 'web_settings',
            'delivery_fee_bands', 'web_branch_settings', 'delivery_zone_places', 'delivery_zones', 'combo_modifier_group', 'product_modifier_group', 'modifiers', 'modifier_groups', 'combo_components',
            'combos', 'product_branch_prices', 'product_variants', 'products', 'categories', 'delivery_channels', 'payment_methods',
            'terminals', 'users', 'branches',
        ]);
        $this->userId = $this->makeUser(['employee_code' => 'AO'.Str::random(4)]);
        $this->branchId = $this->makeBranch();
        $this->terminalId = $this->makeTerminal($this->branchId);
        $this->catalog();

        WebSetting::tenantDefault()->update([
            'is_enabled' => true, 'default_branch_id' => $this->branchId,
            'hours' => array_map(fn () => ['open' => '00:00', 'close' => '23:59', 'closed' => false], WebSetting::DAYS),
        ]);
        WebOrderRoute::create(['branch_id' => $this->branchId, 'order_type' => 'delivery', 'terminal_id' => $this->terminalId]);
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

    public function test_a_paid_add_on_tied_to_a_pos_item_becomes_that_items_own_line_like_the_counter(): void
    {
        $this->openShift();

        $web = $this->checkout([['option' => 'product:'.$this->rice->id, 'qty' => 2, 'addons' => [$this->extraSauce]]]);
        $sale = SalesOrder::where('sale_no', $web->json('order'))->sole();
        $lines = $sale->lines->sortBy('id')->values();

        $this->assertCount(2, $lines, 'rice + its sauce, each its own line');
        $this->assertSame($this->rice->id, (int) $lines[0]->product_id);
        $this->assertSame('2.000', (string) $lines[0]->quantity);
        $this->assertSame('600.00', (string) $lines[0]->unit_price, 'the rice at its own price — not 700');
        $this->assertSame([], $lines[0]->modifiers ?: [], 'the sauce left the rice');
        $this->assertSame($this->sauce->id, (int) $lines[1]->product_id, 'the POS item the cashier rings');
        $this->assertSame('Singaporean Sauce', $lines[1]->product_name);
        $this->assertSame('2.000', (string) $lines[1]->quantity, 'one sauce per rice — the count the packer needs');
        $this->assertSame('100.00', (string) $lines[1]->unit_price, 'the add-on price the customer saw');
        $this->assertSame('standard', $lines[1]->line_kind);
        $this->assertSame('1400.00', (string) $sale->subtotal, 'the customer pays exactly what the website showed');
        $this->assertSame('1400.00', (string) $sale->grand_total);

        // The cashier's OWN "Save as draft" for rice 2 × 600 + Singaporean Sauce 2 × 100 — line for line the same.
        $this->actingAs(User::on('tenant')->find($this->userId), 'tenant');
        Auth::shouldUse('tenant');
        $req = Request::create('/held-sales', 'POST', [
            'branch_id' => $this->branchId, 'terminal_id' => $this->terminalId, 'order_type' => 'takeaway',
            'discount_type' => 'none', 'save_as_draft' => 1,
            'lines' => [
                ['product_id' => $this->rice->id, 'quantity' => 2, 'unit_price' => 600, 'client_line_key' => 'r', 'modifiers' => '[]'],
                ['product_id' => $this->sauce->id, 'quantity' => 2, 'unit_price' => 100, 'client_line_key' => 's', 'modifiers' => '[]'],
            ],
        ]);
        $req->headers->set('Accept', 'application/json');
        $res = app()->call([app(HeldSaleController::class), 'store'], ['request' => $req]);
        $this->assertContains($res->getStatusCode(), [200, 201], $res->getContent());
        $pos = SalesOrder::latest('id')->firstOrFail();
        $this->assertNotSame($sale->id, $pos->id);
        $this->assertSame($this->shape($pos), $this->shape($sale), 'the website draft must read exactly like the counter\'s');
        $this->assertEquals($pos->grand_total, $sale->grand_total);
    }

    public function test_free_choices_untied_add_ons_and_a_dead_tie_stay_on_the_item(): void
    {
        $this->openShift();
        // A tie to an item that is no longer sold must never lose the add-on: it stays on the burger, money and all.
        Product::whereKey($this->sauce->id)->update(['status' => 'inactive']);
        $cheeseTo = Product::create(array_replace($this->productRow('Cheese Slice', 100, $this->sauce->category_id), ['status' => 'inactive']));
        DB::connection('tenant')->table('modifiers')->where('id', $this->extraCheese)->update(['linked_product_id' => $cheeseTo->id]);

        $web = $this->checkout([
            ['option' => 'product:'.$this->burger->id, 'qty' => 2, 'addons' => [$this->pepsi, $this->addFries, $this->extraCheese]],
            ['option' => 'product:'.$this->rice->id, 'qty' => 1, 'addons' => [$this->extraSauce]],
        ]);
        $sale = SalesOrder::where('sale_no', $web->json('order'))->sole();
        $lines = $sale->lines->sortBy('id')->values();

        $this->assertCount(2, $lines, 'nothing split: free choice, untied add-on, ties to inactive items');
        $this->assertSame('1150.00', (string) $lines[0]->unit_price, 'burger 900 + fries 150 + cheese 100 (Pepsi free)');
        $this->assertSame(['Pepsi', 'Add Fries', 'Extra Cheese'], array_column($lines[0]->modifiers, 'name'));
        $this->assertSame('700.00', (string) $lines[1]->unit_price, 'the sauce\'s item is inactive → it rides on the rice as before');
        $this->assertSame(['Extra Sauce'], array_column($lines[1]->modifiers, 'name'));
        $this->assertSame('3000.00', (string) $sale->subtotal);
    }

    public function test_a_free_option_tied_to_an_item_stays_a_choice(): void
    {
        $this->openShift();
        // Pepsi tied to a stock item (as the counter's steak sides are) is a CHOICE, not a sale: no line of its own.
        $cola = Product::create($this->productRow('Pepsi Can', 0, $this->sauce->category_id));
        DB::connection('tenant')->table('modifiers')->where('id', $this->pepsi)->update(['linked_product_id' => $cola->id]);

        $web = $this->checkout([['option' => 'product:'.$this->burger->id, 'qty' => 1, 'addons' => [$this->pepsi]]]);
        $sale = SalesOrder::where('sale_no', $web->json('order'))->sole();

        $this->assertCount(1, $sale->lines);
        $this->assertSame(['Pepsi'], array_column($sale->lines->first()->modifiers, 'name'));
        $this->assertSame('900.00', (string) $sale->lines->first()->unit_price);
    }

    public function test_a_deal_keeps_its_components_and_the_sauce_follows_them(): void
    {
        $this->openShift();

        $web = $this->checkout([['option' => 'combo:'.$this->deal->id, 'qty' => 1, 'addons' => [$this->extraSauce]]]);
        $sale = SalesOrder::where('sale_no', $web->json('order'))->sole();
        $kinds = $sale->lines->sortBy('id')->map(fn ($l) => $l->line_kind.':'.$l->product_name.':'.(string) $l->unit_price)->values()->all();

        $this->assertSame([
            'combo_header:Singaporean Rice Khass (2-3 Persons):1500.00',
            'component:Singaporean Rice (Regular):0.00',
            'standard:Singaporean Sauce:100.00',
        ], $kinds, 'deal at its own price, its rice, then the sauce as the counter\'s own item');
        $header = $sale->lines->firstWhere('line_kind', 'combo_header');
        $this->assertSame([], $header->modifiers ?: []);
        $this->assertNull($sale->lines->firstWhere('product_name', 'Singaporean Sauce')->parent_sales_order_line_id, 'not a deal component');
        $this->assertSame('1600.00', (string) $sale->subtotal);
    }

    public function test_the_bill_gives_a_paid_add_on_its_own_row_on_paper_and_in_the_browser(): void
    {
        $saleId = $this->paperSale([
            ['name' => 'Zinger Burger', 'qty' => 2, 'unit' => 1150, 'mods' => [['name' => 'Pepsi', 'price_delta' => 0], ['name' => 'Add Fries', 'price_delta' => 150], ['name' => 'Extra Cheese', 'price_delta' => 100]]],
        ]);

        $paper = $this->text($this->receiptPayload($saleId));
        $this->assertMatchesRegularExpression('/Zinger Burger\s+2\s+900\s+1,800/', $paper, 'the burger at its own price');
        $this->assertMatchesRegularExpression('/^  \+ Add Fries\s+2\s+150\s+300$/m', $paper, 'fries: how many, at what, for how much — indented under the burger');
        $this->assertMatchesRegularExpression('/^  \+ Extra Cheese\s+2\s+100\s+200$/m', $paper);
        $this->assertMatchesRegularExpression('/\+ Pepsi\s*\n/', $paper, 'a free choice stays a label');
        $this->assertStringNotContainsString('(+150.00)', $paper);
        $this->assertMatchesRegularExpression('/Subtotal\s+2,300/', $paper, 'same money');

        $html = $this->receiptHtml($saleId);
        $this->assertMatchesRegularExpression('#<tr class="has-addon">\s*<td class="item-name">#', $html, 'the burger row joins its add-on rows in one box');
        $this->assertMatchesRegularExpression('#&nbsp;\+ Add Fries</td>\s*<td class="item-qty">2</td>\s*<td class="item-rate">150</td>\s*<td class="item-total">300</td>#', $html);
        $this->assertMatchesRegularExpression('#<td class="item-rate">900</td>\s*<td class="item-total">1,800</td>#', $html);
        $this->assertStringContainsString('&nbsp;+ Pepsi</small>', $html);
        $this->assertStringNotContainsString('(+150.00)', $html);
        $this->assertSame(1, substr_count($html, 'class="addon-row"'), 'the last add-on row keeps the rule under the box');
    }

    public function test_a_bill_without_paid_add_ons_or_with_prices_that_do_not_add_up_prints_as_before(): void
    {
        $saleId = $this->paperSale([
            ['name' => 'Tarragon Steak', 'qty' => 1, 'unit' => 2050, 'mods' => [['name' => 'French Fries (Steak Side)', 'price_delta' => 0]]],
            ['name' => 'Club Sandwich', 'qty' => 1, 'unit' => 50, 'mods' => [['name' => 'Add Fries', 'price_delta' => 150]]],
        ]);

        $paper = $this->text($this->receiptPayload($saleId));
        $this->assertMatchesRegularExpression('/Tarragon Steak\s+1\s+2,050\s+2,050/', $paper, 'a free side: the bill as today');
        $this->assertMatchesRegularExpression('/\+ French Fries \(Steak Side\)\s*\n/', $paper);
        $this->assertMatchesRegularExpression('/Club Sandwich\s+1\s+50\s+50/', $paper, 'an override below its add-on: never a negative row');
        $this->assertStringContainsString('+ Add Fries (+150.00)', $paper);
        $html = $this->receiptHtml($saleId);
        $this->assertStringNotContainsString('<tr class="has-addon"', $html);
        $this->assertStringNotContainsString('class="addon-row', $html);
        $this->assertStringContainsString('&nbsp;+ Add Fries (+150.00)</small>', $html);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function checkout(array $lines): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('http://'.$this->host.'/order/checkout', [
            'key' => (string) Str::uuid(), 'type' => 'pickup', 'lines' => $lines,
            'customer' => ['name' => 'Test Customer', 'phone' => '0300 1234567', 'address' => 'House 1', 'landmark' => 'Near the mosque'],
        ])->assertCreated();
    }

    /** Line fields POS / KOT / stock / reports read — no ids, no times (same as the checkout equivalence test). */
    private function shape(SalesOrder $sale): array
    {
        return $sale->lines->sortBy('id')->map(fn ($l) => [
            'line_kind' => $l->line_kind, 'combo_id' => $l->combo_id, 'product_id' => $l->product_id,
            'product_name' => $l->product_name, 'unit_code' => $l->unit_code, 'quantity' => (string) $l->quantity,
            'unit_price' => (string) $l->unit_price, 'line_total' => (string) $l->line_total,
            'discount_amount' => (string) $l->discount_amount, 'tax_amount' => (string) $l->tax_amount,
            'modifiers' => $l->modifiers ?: [], 'kot_sent' => (bool) $l->kot_sent,
        ])->values()->all();
    }

    private function openShift(): void
    {
        app(ShiftService::class)->open(Branch::find($this->branchId), Terminal::find($this->terminalId), $this->userId, 0.0);
    }

    private function productRow(string $name, float $price, int $categoryId): array
    {
        return [
            'sku' => strtoupper(Str::slug($name)).'-'.uniqid(), 'name' => $name, 'slug' => Str::slug($name).'-'.uniqid(), 'category_id' => $categoryId,
            'product_type' => 'simple', 'product_kind' => 'sale_item', 'default_selling_price' => $price,
            'is_sellable' => true, 'is_pos_visible' => true, 'status' => 'active',
            'is_stock_tracked' => false, 'inventory_consumption_method' => 'none',
        ];
    }

    private function catalog(): void
    {
        $rice = Category::create(['name' => 'Singaporean Rice', 'slug' => 'sg-rice-'.uniqid(), 'sort_order' => 1, 'is_active' => true, 'show_on_website' => true]);
        $sauceCat = Category::create(['name' => 'Singaporean Sauce', 'slug' => 'sg-sauce-'.uniqid(), 'sort_order' => 2, 'is_active' => true]);
        $fast = Category::create(['name' => 'Burgers', 'slug' => 'burgers-'.uniqid(), 'sort_order' => 3, 'is_active' => true, 'show_on_website' => true]);

        $this->rice = Product::create($this->productRow('Singaporean Rice (Regular)', 600, $rice->id) + ['show_on_website' => true]);
        $this->sauce = Product::create($this->productRow('Singaporean Sauce', 100, $sauceCat->id));
        $this->burger = Product::create($this->productRow('Zinger Burger', 900, $fast->id) + ['show_on_website' => true]);

        // The website's own add-on groups, as the restaurant has them (channel website).
        $sauceGroup = ModifierGroup::create(['name' => 'Add Ons', 'min_select' => 0, 'max_select' => 1, 'is_required' => false, 'sort_order' => 1, 'status' => 'active', 'channel' => 'website']);
        $this->extraSauce = $sauceGroup->modifiers()->create(['name' => 'Extra Sauce', 'price_delta' => 100, 'linked_product_id' => $this->sauce->id, 'sort_order' => 0, 'status' => 'active'])->id;
        $this->rice->modifierGroups()->attach([$sauceGroup->id => ['sort_order' => 0]]);

        $drinks = ModifierGroup::create(['name' => 'Select Your Drink', 'min_select' => 1, 'max_select' => 1, 'is_required' => true, 'sort_order' => 0, 'status' => 'active', 'channel' => 'website']);
        $this->pepsi = $drinks->modifiers()->create(['name' => 'Pepsi', 'price_delta' => 0, 'sort_order' => 0, 'status' => 'active'])->id;
        $burgerAddOns = ModifierGroup::create(['name' => 'Add Ons', 'min_select' => 0, 'max_select' => 2, 'is_required' => false, 'sort_order' => 1, 'status' => 'active', 'channel' => 'website']);
        $this->addFries = $burgerAddOns->modifiers()->create(['name' => 'Add Fries', 'price_delta' => 150, 'sort_order' => 0, 'status' => 'active'])->id;
        $this->extraCheese = $burgerAddOns->modifiers()->create(['name' => 'Extra Cheese', 'price_delta' => 100, 'sort_order' => 1, 'status' => 'active'])->id;
        $this->burger->modifierGroups()->attach([$drinks->id => ['sort_order' => 0], $burgerAddOns->id => ['sort_order' => 1]]);

        $this->deal = Combo::create(['name' => 'Singaporean Rice Khass (2-3 Persons)', 'price' => 1500, 'status' => 'active',
            'category_id' => $rice->id, 'show_on_website' => true]);
        $this->deal->components()->create(['product_id' => $this->rice->id, 'quantity' => 1, 'sort_order' => 10]);
        DB::connection('tenant')->table('combo_modifier_group')->insert(['combo_id' => $this->deal->id, 'modifier_group_id' => $sauceGroup->id,
            'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A paid bill with the given lines, each carrying its add-ons JSON — printed through the real receipt path. */
    private function paperSale(array $lines): int
    {
        $cat = $this->makeCategory(['name' => 'Food', 'slug' => 'food-'.uniqid()]);
        $printer = $this->makePrinter(['code' => 'P'.uniqid(), 'name' => 'Counter', 'print_role' => 'both', 'branch_id' => $this->branchId, 'is_default' => 1]);
        DB::connection('tenant')->table('category_printer_mappings')->insert([
            'branch_id' => $this->branchId, 'category_id' => $cat, 'printer_id' => $printer,
            'print_role' => 'kot', 'order_type' => 'all', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $subtotal = 0;
        foreach ($lines as $l) {
            $subtotal += $l['qty'] * $l['unit'];
        }
        $id = $this->makeSale($this->branchId, ['order_type' => 'takeaway', 'status' => 'paid', 'subtotal' => $subtotal, 'grand_total' => $subtotal]);
        foreach ($lines as $l) {
            $p = $this->makeProduct($cat, ['name' => $l['name']]);
            $this->makeSaleLine($id, $p, ['product_name' => $l['name'], 'quantity' => $l['qty'], 'unit_price' => $l['unit'],
                'line_total' => $l['qty'] * $l['unit'], 'modifiers' => json_encode($l['mods'])]);
        }

        return $id;
    }

    private function receiptPayload(int $saleId): string
    {
        return (string) app(PrintJobService::class)->queueReceipt(SalesOrder::findOrFail($saleId))->raw_payload;
    }

    /** The printed text only — ESC/GS size and style commands (ESC x n / GS x n) taken out. */
    private function text(string $payload): string
    {
        return preg_replace('/[\x1B\x1D][\x21-\x7E][\x00-\xFF]?|[\x00-\x09\x0B-\x1F]/', '', $payload);
    }

    private function receiptHtml(int $saleId): string
    {
        $sale = SalesOrder::with(['lines', 'branch', 'payments.method', 'createdBy'])->findOrFail($saleId);

        return view('tenant.printing.documents.receipt', [
            'job' => null, 'salesOrder' => $sale,
            'layout' => ReceiptLayoutSetting::where('branch_id', $this->branchId)->where('document_type', 'receipt')->first(),
        ])->render();
    }

    private function seedMaster(): void
    {
        DB::setDefaultConnection('master');
        $m = DB::connection('master');
        $m->table('tenant_domains')->where('domain', $this->host)->delete();
        $old = $m->table('tenants')->where('tenant_code', 'ooaddon')->value('id');
        if ($old) {
            $m->table('subscriptions')->where('tenant_id', $old)->delete();
            $m->table('tenant_databases')->where('tenant_id', $old)->delete();
            $m->table('tenants')->where('id', $old)->delete();
        }
        $this->tenantId = $m->table('tenants')->insertGetId([
            'tenant_code' => 'ooaddon', 'business_name' => 'Addon Foods', 'owner_name' => 'Owner',
            'owner_email' => 'owner@ooaddon.test', 'currency_code' => 'PKR', 'status' => 'active', 'is_demo' => 0,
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
        $planId = $m->table('plans')->where('code', 'ooaddon-plan')->value('id')
            ?: $m->table('plans')->insertGetId(['code' => 'ooaddon-plan', 'name' => 'Addon', 'price' => 0,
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
