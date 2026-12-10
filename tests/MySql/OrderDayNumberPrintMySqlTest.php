<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\PrintDocumentController;
use App\Http\Controllers\Tenant\ReceiptLayoutController;
use App\Models\Tenant\PrintJob;
use App\Models\Tenant\ReceiptLayoutSetting;
use App\Models\Tenant\SalesOrder;
use App\Services\Printing\EscPosPayloadService;
use App\Services\Printing\PrintJobService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\MySql\Support\TenantFixtures;

/**
 * ORDER-DAY-NO-1 (10 Dec 2026) — the order number of the day (DI-60) on paper.
 *   - one Edit Layout switch, offered on EVERY document (Bill, KOT, Reminder), OFF by default;
 *   - OFF, or an order made before this change: today's ticket, byte for byte;
 *   - ON: the number big (at least double) under the order type on the KOT and the reminder, and "Order No: DI-60"
 *     above the long receipt number on the bill — thermal and browser alike;
 *   - the Branch Server is not sent the switch yet (an installed appliance lacks the column).
 */
class OrderDayNumberPrintMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private int $branchId;

    private int $kitchen;

    private int $lineId;

    private int $saleId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-10 13:15:00', 'Asia/Karachi')->utc());
        DB::setDefaultConnection('tenant');
        $this->cleanTenant([
            'print_jobs', 'kot_batch_lines', 'kot_batches', 'sales_order_line_cancellations', 'sales_order_lines', 'sales_orders',
            'category_printer_mappings', 'terminal_printer_settings', 'receipt_layout_settings', 'printers',
            'restaurant_tables', 'restaurant_floors', 'restaurant_waiters', 'products', 'categories', 'terminals', 'branches', 'users',
        ]);

        $this->branchId = $this->makeBranch();
        $category = $this->makeCategory(['name' => 'Biryani', 'slug' => 'biryani']);
        $this->kitchen = $this->makePrinter(['code' => 'DINE', 'name' => 'Dine In KOT', 'print_role' => 'both', 'branch_id' => $this->branchId,
            'is_default' => 1, 'supports_reminder' => 1]);
        foreach (['kot', 'reminder'] as $role) {
            DB::connection('tenant')->table('category_printer_mappings')->insert([
                'branch_id' => $this->branchId, 'category_id' => $category, 'printer_id' => $this->kitchen,
                'print_role' => $role, 'order_type' => 'all', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->saleId = $this->makeSale($this->branchId, [
            'sale_no' => 'HS-20261210131500-482', 'day_no' => 'DI-60', 'day_no_date' => '2026-12-10',
            'status' => 'held', 'order_type' => 'dine_in', 'subtotal' => 1100, 'grand_total' => 1100,
            'restaurant_table_id' => $this->makeTable($this->branchId, ['table_no' => '2']),
            'restaurant_waiter_id' => $this->makeWaiter($this->branchId, ['name' => 'Ilyas']),
        ]);
        $product = $this->makeProduct($category, ['name' => 'Beef Biryani (1/2 kg)']);
        $this->lineId = $this->makeSaleLine($this->saleId, $product, ['product_name' => 'Beef Biryani (1/2 kg)', 'unit_price' => 1100, 'line_total' => 1100]);

        // A restaurant's layouts as they are today (KOT 17 tall, no stars).
        $this->setLayout('kot', ['kot_font_size' => 17, 'item_font_size' => 17, 'show_heading_stars' => 0, 'show_category_header' => 0]);
        $this->setLayout('receipt', ['font_size' => 12]);
        $this->setLayout('reminder', ['font_size' => 17]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_switch_off_or_an_older_order_prints_todays_tickets_byte_for_byte(): void
    {
        $today = $this->paper(); // switch OFF, the order has a number

        // The browser copies, switch OFF and the order HAS a number: nothing of it shows.
        foreach (['kot', 'receipt', 'reminder'] as $doc) {
            $this->assertStringNotContainsString('DI-60', $this->html($doc), "browser {$doc}: no number while off");
        }
        $this->assertStringNotContainsString('nbig', $this->html('kot'), 'browser KOT: today\'s HTML, no new class');
        $this->assertStringNotContainsString('Order No:', $this->html('receipt'));

        $this->setNumber(null);
        $this->assertSame($today, $this->paper(), 'OFF: the number never reaches paper — the same bytes as an order without one');

        $this->switchOn();
        $this->assertSame($today, $this->paper(), 'ON, but an order made before this change: today\'s ticket');

        foreach ($today as $doc => $raw) {
            $this->assertStringNotContainsString('DI-60', $raw, "{$doc}: no number while off");
        }
        $this->assertStringNotContainsString('DI-60', $this->html('kot'));
        $this->assertStringNotContainsString('nbig', $this->html('kot'), 'browser KOT: today\'s HTML, no new class');
        $this->assertStringNotContainsString('Order No:', $this->html('receipt'));
    }

    public function test_switch_on_prints_the_number_big_on_the_kot_the_bill_and_the_reminder(): void
    {
        $this->switchOn();
        $paper = $this->paper();

        // KOT: the number right under the order type, double size, bold.
        $rows = $this->rows($paper['kot']);
        $type = array_search('DINE IN', array_map(fn ($r) => trim($r[0]), $rows), true);
        $this->assertNotFalse($type, $this->text($paper['kot']));
        $this->assertSame(['DI-60', 2, 2, true], [trim($rows[$type + 1][0]), $rows[$type + 1][1], $rows[$type + 1][2], $rows[$type + 1][3]],
            'KOT: DI-60 directly under DINE IN, double width and height');
        $this->assertStringContainsString('HS-20261210131500-482', $this->text($paper['kot']), 'the long number still prints');

        // Bill: "Order No: DI-60" double size, then the long receipt number as before.
        $bill = $this->rows($paper['receipt']);
        $at = array_search('Order No: DI-60', array_map(fn ($r) => trim($r[0]), $bill), true);
        $this->assertNotFalse($at, $this->text($paper['receipt']));
        $this->assertSame([2, 2], [$bill[$at][1], $bill[$at][2]], 'bill: double size');
        $this->assertSame('Receipt: HS-20261210131500-482', trim($bill[$at + 1][0]), 'above the long receipt number');

        // Reminder: under the order type, at least double size.
        $rem = $this->rows($paper['reminder']);
        $line = array_search('DI-60', array_map(fn ($r) => trim($r[0]), $rem), true);
        $this->assertNotFalse($line, $this->text($paper['reminder']));
        $this->assertSame('** DINE IN **', trim($rem[$line - 1][0]));
        $this->assertGreaterThanOrEqual(2, $rem[$line][1]);

        // The browser copies say the same.
        $this->assertMatchesRegularExpression('/\*\* DINE IN \*\*<\/div>\s*<div class="center nbig">DI-60<\/div>|DINE IN<\/div>\s*<div class="center nbig">DI-60<\/div>/', $this->html('kot'));
        $this->assertStringContainsString('Order No: DI-60</div>', $this->html('receipt'));
        $this->assertMatchesRegularExpression('/<div class="center" style="font-size:2em;font-weight:800;line-height:1.15">DI-60<\/div>/', $this->html('reminder'));
    }

    public function test_edit_layout_offers_the_switch_on_every_document_and_saves_it(): void
    {
        $index = file_get_contents(resource_path('views/tenant/printing/layouts/index.blade.php'));
        preg_match('/const supported = \{(.*?)\};/s', $index, $m);
        foreach (['receipt', 'kot', 'reminder'] as $doc) {
            $this->assertMatchesRegularExpression('/'.$doc.':\s*\[[^\]]*\'show_day_no\'[^\]]*\]/s', $m[1], "offered on the {$doc} layout");
        }
        $form = view('tenant.printing.layouts._form', ['layout' => null])->render();
        $this->assertMatchesRegularExpression('/name="show_day_no" value="1"\s*>/', $form, 'a new layout starts with it OFF');
        $this->assertStringContainsString('Order number of the day (DI-129)', $form);

        foreach (['receipt', 'kot', 'reminder'] as $doc) {
            $this->save($doc, ['show_day_no' => '1']);
            $this->assertSame(1, $this->saved($doc), "{$doc}: saved on");
            $this->save($doc, []);
            $this->assertSame(0, $this->saved($doc), "{$doc}: unticked = off");
        }
        $this->assertSame('0', (string) DB::connection('tenant')->selectOne(
            "SELECT COLUMN_DEFAULT AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'receipt_layout_settings' AND COLUMN_NAME = 'show_day_no'"
        )->d, 'a new layout row starts OFF');

        // The live preview (it shows the latest paid order): an order from before the change has no number, so a sample
        // in its own type shows while the box is ticked.
        $this->setNumber(null);
        DB::connection('tenant')->table('sales_orders')->where('id', $this->saleId)->update(['status' => 'paid']);
        foreach (['kot' => 'DI-129', 'reminder' => 'DI-129'] as $doc => $sample) {
            $row = ReceiptLayoutSetting::where('branch_id', $this->branchId)->where('document_type', $doc)->sole();
            $this->assertStringContainsString($sample, $this->preview($row, ['show_day_no' => '1']), "{$doc} preview shows a sample");
            $this->assertStringNotContainsString($sample, $this->preview($row, ['show_day_no' => '0']));
        }
        $receipt = ReceiptLayoutSetting::where('branch_id', $this->branchId)->where('document_type', 'receipt')->sole();
        $this->assertStringContainsString('Order No: DI-129', $this->preview($receipt, ['show_day_no' => '1']));
        $this->assertStringNotContainsString('Order No:', $this->preview($receipt, ['show_day_no' => '0']));
    }

    /** The deploy second (new code, old table): tickets print as today and a layout save still works. */
    public function test_before_the_column_exists_tickets_print_and_a_save_still_works(): void
    {
        $today = $this->paper();
        Schema::connection('tenant')->table('receipt_layout_settings', fn (Blueprint $t) => $t->dropColumn('show_day_no'));
        try {
            $this->assertSame($today, $this->paper());
            $this->save('kot', ['header_text' => 'Saved in the deploy second']);
            $this->assertSame('Saved in the deploy second', ReceiptLayoutSetting::where('branch_id', $this->branchId)->where('document_type', 'kot')->value('header_text'));
        } finally {
            Schema::connection('tenant')->table('receipt_layout_settings', fn (Blueprint $t) => $t->boolean('show_day_no')->default(false)->after('show_cancel_cross'));
        }
    }

    /** An installed Branch Server has no such column and updates a layout row with every key it is sent. */
    public function test_the_branch_server_is_not_sent_the_switch_yet(): void
    {
        $this->assertStringNotContainsString("'show_day_no'", file_get_contents(app_path('Services/Edge/EdgeBootstrapService.php')));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** The KOT, the bill and the reminder for the order, as raw ESC/POS, each from a clean slate. */
    private function paper(): array
    {
        $c = DB::connection('tenant');
        foreach (['print_jobs', 'sales_order_line_cancellations', 'kot_batch_lines', 'kot_batches'] as $table) {
            $c->table($table)->delete();
        }
        $c->table('sales_order_lines')->where('id', $this->lineId)->update(['kot_sent_quantity' => 0, 'quantity' => 1]);
        $c->table('sales_orders')->where('id', $this->saleId)->update(['status' => 'held']);

        $service = app(PrintJobService::class);
        $kot = collect($service->queueKot(sale: SalesOrder::with('lines')->findOrFail($this->saleId)))->firstWhere('printer_id', $this->kitchen);
        $this->assertNotNull($kot, 'the order\'s KOT');

        // The kitchen has the ticket; then one portion is cancelled — the correction reminder goes to the same printer.
        $c->table('sales_order_lines')->where('id', $this->lineId)->update(['kot_sent_quantity' => 1]);
        $cancel = $service->queueCancellationKot(SalesOrder::with('lines')->findOrFail($this->saleId), [$this->lineId => 1]);
        $reminder = collect($service->queueCancellationReminders(SalesOrder::with('lines')->findOrFail($this->saleId), $cancel['batch'], false))
            ->firstWhere('printer_id', $this->kitchen);
        $this->assertNotNull($reminder, 'the reminder');

        $c->table('sales_orders')->where('id', $this->saleId)->update(['status' => 'paid']);
        $receipt = $service->queueReceipt(SalesOrder::findOrFail($this->saleId));

        return [
            'kot' => (string) $kot->raw_payload,
            'receipt' => (string) $receipt->raw_payload,
            'reminder' => app(EscPosPayloadService::class)->buildReminder(PrintJob::findOrFail($reminder->id)),
        ];
    }

    private function html(string $doc): string
    {
        $this->paper();
        $type = $doc === 'kot' ? 'kot' : $doc;
        $job = PrintJob::where('document_type', $type)->latest('id')->firstOrFail();

        return app()->call([app(PrintDocumentController::class), 'preview'], ['printJob' => $job])->render();
    }

    private function preview(ReceiptLayoutSetting $row, array $query): string
    {
        $request = Request::create('/printing/layouts/'.$row->id.'/preview', 'GET', $query);

        return app()->call([app(ReceiptLayoutController::class), 'preview'], ['request' => $request, 'receiptLayoutSetting' => $row])->render();
    }

    private function setNumber(?string $dayNo): void
    {
        DB::connection('tenant')->table('sales_orders')->where('id', $this->saleId)->update(['day_no' => $dayNo]);
    }

    private function switchOn(): void
    {
        DB::connection('tenant')->table('receipt_layout_settings')->where('branch_id', $this->branchId)->update(['show_day_no' => 1]);
    }

    private function setLayout(string $type, array $attrs): void
    {
        DB::connection('tenant')->table('receipt_layout_settings')->updateOrInsert(
            ['branch_id' => $this->branchId, 'document_type' => $type],
            array_merge(['paper_size' => '80mm', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()], $attrs),
        );
    }

    private function save(string $type, array $extra): void
    {
        app()->call([app(ReceiptLayoutController::class), 'store'], ['request' => Request::create('/printing/layouts', 'POST', array_merge([
            'branch_id' => $this->branchId, 'document_type' => $type, 'paper_size' => '80mm', 'font_size' => 12, 'kot_font_size' => 17,
        ], $extra))]);
    }

    private function saved(string $type): int
    {
        return (int) DB::connection('tenant')->table('receipt_layout_settings')->where('branch_id', $this->branchId)->where('document_type', $type)->value('show_day_no');
    }

    /** ESC/POS → [text, width, height, bold] per printed line. */
    private function rows(string $raw): array
    {
        $rows = [];
        $line = '';
        $w = $h = 1;
        $bold = false;
        $lw = $lh = 1;
        $lb = false;
        for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
            $c = $raw[$i];
            $next = $raw[$i + 1] ?? '';
            if ($c === "\x1D" && $next === '!') { $v = ord($raw[$i + 2]); $w = ($v >> 4) + 1; $h = ($v & 0x0F) + 1; $i += 2; continue; }
            if ($c === "\x1D" && $next === 'V') { $i += 3; continue; }
            if ($c === "\x1B" && in_array($next, ['E', '-', 'a', 'd', 'J'], true)) { if ($next === 'E') { $bold = (bool) (ord($raw[$i + 2]) & 1); } $i += 2; continue; }
            if ($c === "\x1B" && $next === '@') { $i += 1; continue; }
            if ($c === "\n") { $rows[] = [$line, $lw, $lh, $lb]; $line = ''; continue; }
            if ($line === '') { [$lw, $lh, $lb] = [$w, $h, $bold]; }
            $line .= $c;
        }

        return $rows;
    }

    private function text(string $raw): string
    {
        return implode("\n", array_column($this->rows($raw), 0));
    }
}
