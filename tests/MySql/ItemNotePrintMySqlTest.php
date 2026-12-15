<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\PrintDocumentController;
use App\Http\Controllers\Tenant\ReceiptLayoutController;
use App\Models\Tenant\PrintJob;
use App\Models\Tenant\ReceiptLayoutSetting;
use App\Models\Tenant\SalesOrder;
use App\Services\Printing\EscPosPayloadService;
use App\Services\Printing\PrintJobService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\MySql\Support\TenantFixtures;

/**
 * ITEM-NOTE-1 (15 Dec 2026) — the instruction a cashier types on one item ("less spicy, no onion") on paper.
 *   - one Edit Layout switch "Item instruction", offered on the Bill, the KOT and the Reminder, OFF by default;
 *   - OFF: the instruction never reaches paper (today's tickets, byte for byte);
 *   - ON: it prints under the item, after its options, on the KOT, the bill and the reminder — thermal and browser;
 *   - a long instruction wraps inside the paper;
 *   - the Branch Server is not sent the switch yet (an installed appliance lacks the column).
 */
class ItemNotePrintMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private const NOTE = 'Less spicy, no onion';

    private int $branchId;

    private int $kitchen;

    private int $lineId;

    private int $saleId;

    protected function setUp(): void
    {
        parent::setUp();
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
            'sale_no' => 'HS-20261215131500-482', 'status' => 'held', 'order_type' => 'dine_in', 'subtotal' => 1100, 'grand_total' => 1100,
            'restaurant_table_id' => $this->makeTable($this->branchId, ['table_no' => '2']),
            'restaurant_waiter_id' => $this->makeWaiter($this->branchId, ['name' => 'Ilyas']),
        ]);
        $product = $this->makeProduct($category, ['name' => 'Chicken Biryani (Full)']);
        $this->lineId = $this->makeSaleLine($this->saleId, $product, [
            'product_name' => 'Chicken Biryani (Full)', 'unit_price' => 1100, 'line_total' => 1100,
            'modifiers' => json_encode([['modifier_id' => 1, 'name' => 'Extra Raita', 'price_delta' => 0]]),
            'kitchen_note' => self::NOTE,
        ]);

        $this->setLayout('kot', ['kot_font_size' => 17, 'item_font_size' => 17, 'show_heading_stars' => 0, 'show_category_header' => 0]);
        $this->setLayout('receipt', ['font_size' => 12]);
        $this->setLayout('reminder', ['font_size' => 17]);
    }

    public function test_switch_off_keeps_the_instruction_off_paper_byte_for_byte(): void
    {
        $off = $this->paper();
        foreach ($off as $doc => $raw) {
            $this->assertStringNotContainsString(self::NOTE, $raw, "{$doc}: no instruction while off");
        }
        foreach (['kot', 'receipt', 'reminder'] as $doc) {
            $this->assertStringNotContainsString(self::NOTE, $this->html($doc), "browser {$doc}: no instruction while off");
        }

        $this->setNote(null);
        $this->assertSame($off, $this->paper(), 'OFF: the same bytes as a line with no instruction');

        $this->switchOn();
        $this->assertSame($off, $this->paper(), 'ON, a line with no instruction: today\'s ticket');
    }

    public function test_switch_on_prints_the_instruction_under_the_item_on_every_document(): void
    {
        $this->switchOn();
        $paper = $this->paper();

        $kot = $this->text($paper['kot']);
        $this->assertStringContainsString('NOTE: '.self::NOTE, $kot);
        $this->assertLessThan(strpos($kot, 'NOTE: '.self::NOTE), strpos($kot, '+ Extra Raita'), 'KOT: the instruction comes after the options');

        $bill = $this->text($paper['receipt']);
        $this->assertStringContainsString('* '.self::NOTE, $bill);
        $this->assertLessThan(strpos($bill, '* '.self::NOTE), strpos($bill, 'Chicken Biryani (Full)'), 'bill: under the item');

        $this->assertStringContainsString('NOTE: '.self::NOTE, $this->text($paper['reminder']));
        $this->assertStringContainsString('NOTE: '.self::NOTE, $this->text($paper['cancel']), 'the cancel KOT names the instruction too');

        foreach (['kot', 'receipt', 'reminder'] as $doc) {
            $this->assertStringContainsString(self::NOTE, $this->html($doc), "browser {$doc}: shows the instruction");
        }

        // Each document follows its OWN layout switch.
        DB::connection('tenant')->table('receipt_layout_settings')->where('document_type', 'receipt')->update(['show_item_note' => 0]);
        $mixed = $this->paper();
        $this->assertStringNotContainsString(self::NOTE, $mixed['receipt'], 'bill switch off: not on the bill');
        $this->assertStringContainsString(self::NOTE, $mixed['kot'], 'the KOT keeps its own switch');
    }

    public function test_a_long_instruction_wraps_inside_the_paper(): void
    {
        $this->switchOn();
        $long = 'Please make it very less spicy, no onion at all, extra raita packed separately and send it with the first round';
        $this->setNote($long);
        $paper = $this->paper();
        foreach (['kot', 'receipt'] as $doc) {
            $text = $this->text($paper[$doc]);
            foreach (explode("\n", $text) as $row) {
                $this->assertLessThanOrEqual(48, mb_strlen($row), "{$doc}: '{$row}' runs past the paper");
            }
            $this->assertStringContainsString('send it with the first round', (string) preg_replace('/\s+/', ' ', $text), "{$doc}: the whole instruction is printed, over several rows");
        }
    }

    public function test_edit_layout_offers_the_switch_on_every_document_and_saves_it(): void
    {
        $index = file_get_contents(resource_path('views/tenant/printing/layouts/index.blade.php'));
        preg_match('/const supported = \{(.*?)\};/s', $index, $m);
        foreach (['receipt', 'kot', 'reminder'] as $doc) {
            $this->assertMatchesRegularExpression('/'.$doc.':\s*\[[^\]]*\'show_item_note\'[^\]]*\]/s', $m[1], "offered on the {$doc} layout");
        }
        $form = view('tenant.printing.layouts._form', ['layout' => null])->render();
        $this->assertMatchesRegularExpression('/name="show_item_note" value="1"\s*>/', $form, 'a new layout starts with it OFF');
        $this->assertStringContainsString('Item instruction under the item', $form);

        foreach (['receipt', 'kot', 'reminder'] as $doc) {
            $this->save($doc, ['show_item_note' => '1']);
            $this->assertSame(1, $this->saved($doc), "{$doc}: saved on");
            $this->save($doc, []);
            $this->assertSame(0, $this->saved($doc), "{$doc}: unticked = off");
        }
        $this->assertSame('0', (string) DB::connection('tenant')->selectOne(
            "SELECT COLUMN_DEFAULT AS d FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'receipt_layout_settings' AND COLUMN_NAME = 'show_item_note'"
        )->d, 'a new layout row starts OFF');

        // The live preview (latest paid order): no line has an instruction, so a sample shows while the box is ticked.
        $this->setNote(null);
        DB::connection('tenant')->table('sales_orders')->where('id', $this->saleId)->update(['status' => 'paid']);
        foreach (['kot', 'receipt'] as $doc) {
            $row = ReceiptLayoutSetting::where('branch_id', $this->branchId)->where('document_type', $doc)->sole();
            $this->assertStringContainsString('Less spicy, no onion (sample)', $this->preview($row, ['show_item_note' => '1']), "{$doc} preview shows a sample");
            $this->assertStringNotContainsString('(sample)', $this->preview($row, ['show_item_note' => '0']));
        }
    }

    /** The deploy second (new code, old table): tickets print as today and a layout save still works. */
    public function test_before_the_column_exists_tickets_print_and_a_save_still_works(): void
    {
        $today = $this->paper();
        Schema::connection('tenant')->table('receipt_layout_settings', fn (Blueprint $t) => $t->dropColumn('show_item_note'));
        try {
            $this->assertSame($today, $this->paper());
            $this->assertFalse(ReceiptLayoutSetting::itemNoteOn($this->branchId), 'no column: no POS button');
            $this->save('kot', ['header_text' => 'Saved in the deploy second']);
            $this->assertSame('Saved in the deploy second', ReceiptLayoutSetting::where('branch_id', $this->branchId)->where('document_type', 'kot')->value('header_text'));
        } finally {
            Schema::connection('tenant')->table('receipt_layout_settings', fn (Blueprint $t) => $t->boolean('show_item_note')->default(false)->after('show_day_no'));
        }
    }

    /** The POS button follows the branch's KOT layout switch — not the bill's. */
    public function test_the_pos_button_follows_the_kot_switch(): void
    {
        $this->assertFalse(ReceiptLayoutSetting::itemNoteOn($this->branchId));
        DB::connection('tenant')->table('receipt_layout_settings')->where('document_type', 'receipt')->update(['show_item_note' => 1]);
        $this->assertFalse(ReceiptLayoutSetting::itemNoteOn($this->branchId), 'the bill switch alone does not show the button');
        DB::connection('tenant')->table('receipt_layout_settings')->where('document_type', 'kot')->update(['show_item_note' => 1]);
        $this->assertTrue(ReceiptLayoutSetting::itemNoteOn($this->branchId));
        $this->assertFalse(ReceiptLayoutSetting::itemNoteOn($this->makeBranch(['name' => 'Other'])), 'a branch without its own KOT row and no shared row: off');
    }

    /** An installed Branch Server has no such column and updates a layout row with every key it is sent. */
    public function test_the_branch_server_is_not_sent_the_switch_yet(): void
    {
        $this->assertStringNotContainsString("'show_item_note'", file_get_contents(app_path('Services/Edge/EdgeBootstrapService.php')));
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
            'cancel' => (string) collect($cancel['jobs'])->firstWhere('printer_id', $this->kitchen)?->raw_payload,
        ];
    }

    private function html(string $doc): string
    {
        $this->paper();
        $job = PrintJob::where('document_type', $doc)->latest('id')->firstOrFail();

        return app()->call([app(PrintDocumentController::class), 'preview'], ['printJob' => $job])->render();
    }

    private function preview(ReceiptLayoutSetting $row, array $query): string
    {
        $request = Request::create('/printing/layouts/'.$row->id.'/preview', 'GET', $query);

        return app()->call([app(ReceiptLayoutController::class), 'preview'], ['request' => $request, 'receiptLayoutSetting' => $row])->render();
    }

    private function setNote(?string $note): void
    {
        DB::connection('tenant')->table('sales_order_lines')->where('id', $this->lineId)->update(['kitchen_note' => $note]);
    }

    private function switchOn(): void
    {
        DB::connection('tenant')->table('receipt_layout_settings')->where('branch_id', $this->branchId)->update(['show_item_note' => 1]);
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
        return (int) DB::connection('tenant')->table('receipt_layout_settings')->where('branch_id', $this->branchId)->where('document_type', $type)->value('show_item_note');
    }

    /** ESC/POS → the printed text, one row per line (control bytes dropped). */
    private function text(string $raw): string
    {
        $rows = [];
        $line = '';
        for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
            $c = $raw[$i];
            $next = $raw[$i + 1] ?? '';
            if ($c === "\x1D" && $next === '!') { $i += 2; continue; }
            if ($c === "\x1D" && $next === 'V') { $i += 3; continue; }
            if ($c === "\x1B" && in_array($next, ['E', '-', 'a', 'd', 'J', '!', 'M'], true)) { $i += 2; continue; }
            if ($c === "\x1B" && $next === '@') { $i += 1; continue; }
            if ($c === "\n") { $rows[] = rtrim($line); $line = ''; continue; }
            $line .= $c;
        }

        return implode("\n", $rows);
    }
}
