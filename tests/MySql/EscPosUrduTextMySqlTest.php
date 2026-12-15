<?php

namespace Tests\MySql;

use App\Models\Tenant\SalesOrder;
use App\Services\Printing\PrintJobService;
use Illuminate\Support\Facades\DB;
use Tests\MySql\Support\TenantFixtures;

/**
 * ESCPOS-URDU-WRAP-1 — an Urdu customer name, address, item name or item instruction must reach the
 * printer queue. On 15 Dec a delivery bill whose customer typed an Urdu name on the website failed 16
 * times: the customer line (set to a bigger size) was split by /\R/ without the u flag, which takes the
 * byte 0x85 of the letter م as a line break, the slip stopped being valid UTF-8 and MySQL refused to
 * store it (1366 on print_jobs.raw_payload). Byte-based wordwrap() could do the same to a long Urdu word.
 *
 * These run the real queue paths against MySQL in strict mode, the way the live server saves them.
 */
class EscPosUrduTextMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private const NAME = '~نمرہ اصغر';

    private const ADDRESS = 'مکان نمبر بارہ، گلستان جوہر بلاک تیرہ، مسجد کے قریب';

    private const NOTE = 'مممممممممممممممممممممم کم مرچ، پیاز کے بغیر';

    private const ITEM = 'Chicken Biryani مصالحہدارخصوصیپلیٹ';

    private int $branchId;

    private int $categoryId;

    private int $kitchen;

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        $this->cleanTenant([
            'print_jobs', 'kot_batch_lines', 'kot_batches', 'sales_order_lines', 'sales_orders', 'delivery_riders',
            'category_printer_mappings', 'terminal_printer_settings', 'receipt_layout_settings',
            'printers', 'products', 'categories', 'terminals', 'branches', 'users',
        ]);
        $this->branchId = $this->makeBranch();
        $this->categoryId = $this->makeCategory(['name' => 'Biryani', 'slug' => 'biryani']);
        $this->kitchen = $this->makePrinter(['code' => 'P1', 'name' => 'Delivery', 'print_role' => 'both', 'branch_id' => $this->branchId, 'is_default' => 1]);
        DB::connection('tenant')->table('category_printer_mappings')->insert([
            'branch_id' => $this->branchId, 'category_id' => $this->categoryId, 'printer_id' => $this->kitchen,
            'print_role' => 'kot', 'order_type' => 'all', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_an_urdu_customer_name_and_address_on_a_bigger_bill_line_reach_the_queue_whole(): void
    {
        foreach ([null, 17, 19] as $size) {   // blank box, tall, tall + wide (the live bill had a size set)
            $this->setLayout('receipt', ['font_size' => 15, 'item_font_size' => 14, 'customer_font_size' => $size,
                'show_customer_name' => 1, 'show_delivery_details' => 1]);
            $job = app(PrintJobService::class)->queueReceipt(SalesOrder::findOrFail($this->deliverySale()));

            $raw = (string) $job->fresh()->raw_payload;
            $this->assertNotSame('', $raw, "size $size: the bill's bytes are stored");
            $this->assertTrue(mb_check_encoding($raw, 'UTF-8'), "size $size: valid UTF-8");
            $flat = $this->flat($raw);
            $this->assertStringContainsString($this->squash(self::NAME), $flat, "size $size: whole name");
            $this->assertStringContainsString($this->squash(self::ADDRESS), $flat, "size $size: whole address");
        }
    }

    public function test_an_urdu_item_name_and_instruction_on_a_double_width_kot_reach_the_queue_whole(): void
    {
        $this->setLayout('kot', ['kot_font_size' => 19, 'item_font_size' => 19, 'show_item_note' => 1,
            'show_heading_stars' => 0, 'show_category_header' => 0]);
        $saleId = $this->makeSale($this->branchId, ['status' => 'held', 'order_type' => 'dine_in', 'subtotal' => 1100, 'grand_total' => 1100]);
        $p = $this->makeProduct($this->categoryId, ['name' => self::ITEM]);
        $this->makeSaleLine($saleId, $p, ['product_name' => self::ITEM, 'unit_price' => 1100, 'line_total' => 1100, 'kitchen_note' => self::NOTE]);

        $kot = collect(app(PrintJobService::class)->queueKot(sale: SalesOrder::with('lines')->findOrFail($saleId)))->firstWhere('printer_id', $this->kitchen);
        $this->assertNotNull($kot, 'the KOT');

        $raw = (string) $kot->fresh()->raw_payload;
        $this->assertNotSame('', $raw);
        $this->assertTrue(mb_check_encoding($raw, 'UTF-8'));
        $flat = $this->flat($raw);
        $this->assertStringContainsString($this->squash(strtoupper(self::ITEM)), $flat, 'whole item name');
        $this->assertStringContainsString($this->squash('NOTE: ' . self::NOTE), $flat, 'whole instruction');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function deliverySale(): int
    {
        $c = DB::connection('tenant');
        $c->table('print_jobs')->delete();
        $riderId = $c->table('delivery_riders')->insertGetId([
            'branch_id' => $this->branchId, 'name' => 'Rider One', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = $this->makeSale($this->branchId, [
            'order_type' => 'delivery', 'status' => 'paid',
            'customer_name' => self::NAME, 'customer_phone' => '03001234567',
            'delivery_address' => self::ADDRESS, 'delivery_rider_id' => $riderId,
        ]);
        $p = $this->makeProduct($this->categoryId, ['name' => 'Beef Changezi Pulao (1/2 kg)']);
        $this->makeSaleLine($id, $p, ['product_name' => 'Beef Changezi Pulao (1/2 kg)', 'quantity' => 1, 'unit_price' => 1450, 'line_total' => 1450]);

        return $id;
    }

    private function setLayout(string $type, array $attrs): void
    {
        DB::connection('tenant')->table('receipt_layout_settings')->updateOrInsert(
            ['branch_id' => $this->branchId, 'document_type' => $type],
            array_merge(['paper_size' => '80mm', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()], $attrs),
        );
    }

    /** The printed text with size/bold/align bytes, line breaks and spaces taken out. */
    private function flat(string $raw): string
    {
        return $this->squash(preg_replace('/\x1D!.|\x1B[E\-a!M]./s', '', $raw));
    }

    private function squash(string $s): string
    {
        return preg_replace('/\s+/u', '', $s);
    }
}
