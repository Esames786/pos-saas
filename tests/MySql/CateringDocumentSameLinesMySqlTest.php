<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\Catering\CateringDocumentController;
use App\Models\Tenant\CateringEstimate;
use App\Models\Tenant\CateringEstimateLineCostBlock;
use App\Models\Tenant\CateringFinalInvoice;
use App\Models\Tenant\CateringInstruction;
use App\Models\Tenant\CateringProductCostBlock;
use App\Models\Tenant\CateringProductProfile;
use App\Services\Catering\CateringEstimateService;
use App\Services\Catering\CateringFinalInvoiceService;
use Database\Seeders\Tenant\DefaultChartOfAccountsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Tests\MySql\Support\TenantFixtures;

/**
 * CATERING-DOC-SAME-LINES-1 (12 Dec 2026) — a catering client sent the booking confirmation ("Golden — leg thai" under
 * Instructions) and, after full payment, the proforma: the instructions were gone. "Customer keh sakta hai booking ke
 * baad aap ne badal diya." Owner: "make sure sab pe same data ho, kahin missing na ho."
 *
 * The proforma and the final invoice now print, for every line, what the booking confirmation prints for it: the
 * instructions (managed + free note), the material line under the item, the Complimentary tag — in the same order.
 * Rendered through the real document controller, as the screen does.
 */
class CateringDocumentSameLinesMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private CateringEstimateService $estimates;

    private int $branchId;

    private int $biryaniId;

    private int $raitaId;

    private int $unitId;

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        Mail::fake();
        View::share('errors', new \Illuminate\Support\ViewErrorBag);

        $this->cleanTenant([
            'catering_estimate_line_instruction', 'catering_instructions',
            'catering_refunds', 'catering_final_invoices', 'catering_advances',
            'catering_estimate_line_cost_blocks', 'catering_estimate_lines', 'catering_estimates',
            'catering_events', 'catering_settings', 'catering_product_profiles', 'catering_material_rates',
            'journal_lines', 'journal_entries', 'accounts',
            'units', 'products', 'categories', 'customers', 'branches',
        ]);
        (new DefaultChartOfAccountsSeeder)->run();

        $this->estimates = app(CateringEstimateService::class);
        $this->branchId = $this->makeBranch();
        $this->unitId = DB::connection('tenant')->table('units')->insertGetId([
            'code' => 'KG', 'name' => 'Kilogram', 'unit_type' => 'weight', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $category = $this->makeCategory();
        $this->biryaniId = $this->makeProduct($category, ['name' => 'Biryani Masala Chicken Aaloo', 'unit_id' => $this->unitId]);
        $this->raitaId = $this->makeProduct($category, ['name' => 'Raita', 'unit_id' => $this->unitId]);
        foreach ([$this->biryaniId, $this->raitaId] as $id) {
            CateringProductProfile::updateOrCreate(['product_id' => $id],
                ['catering_enabled' => true, 'pricing_mode' => 'fixed', 'costing_mode' => 'recipe']);
            \App\Models\Tenant\CateringMaterialRate::create(['product_id' => $id, 'rate' => 800, 'unit_id' => $this->unitId,
                'effective_from' => now()->subMonth()->toDateString()]);
        }
    }

    public function test_the_proforma_prints_every_line_as_the_booking_confirmation_does(): void
    {
        $estimate = $this->booking();
        $quotation = $this->lines($this->quotationHtml($estimate));
        $proforma = $this->lines($this->proformaHtml($estimate));

        $this->assertSame('Golden — Leg Thai', $quotation['Biryani Masala Chicken Aaloo']['instructions'], 'the booking confirmation, as today');
        $this->assertSame($quotation, $proforma, 'the proforma: same lines, same instructions, same material line, same tag');
        $this->assertSame(array_keys($quotation), array_keys($proforma), 'in the same order');
        $this->assertStringContainsString('Chicken 9 KG (CAT)', $proforma['Biryani Masala Chicken Aaloo']['item']);
        $this->assertStringContainsString('Complimentary', $proforma['Raita']['item']);
    }

    public function test_the_final_invoice_keeps_them_from_the_day_it_was_issued(): void
    {
        $estimate = $this->booking();
        $this->estimates->markSent($estimate);
        $this->estimates->markAccepted($estimate->refresh());
        $invoice = app(CateringFinalInvoiceService::class)->issue($estimate->event->refresh());
        $quotation = $this->lines($this->quotationHtml($estimate->refresh()));

        $this->assertSame($quotation, $this->lines($this->invoiceHtml($invoice->fresh())));

        // Its snapshot is the record: a later change to the booking's instructions does not reach the issued invoice.
        DB::connection('tenant')->table('catering_estimate_lines')->where('catering_estimate_id', $estimate->id)
            ->where('item_name', 'Biryani Masala Chicken Aaloo')->update(['instructions' => 'Changed later']);
        $this->assertSame('Golden — Leg Thai', $this->lines($this->invoiceHtml($invoice->fresh()))['Biryani Masala Chicken Aaloo']['instructions']);
    }

    public function test_an_invoice_issued_before_this_shows_the_note_its_snapshot_has(): void
    {
        $estimate = $this->booking();
        $this->estimates->markSent($estimate);
        $this->estimates->markAccepted($estimate->refresh());
        $invoice = app(CateringFinalInvoiceService::class)->issue($estimate->event->refresh());

        // The shape of a snapshot written before 13 Dec 2026: the free note only.
        $snapshot = $invoice->fresh()->snapshot;
        $snapshot['lines'] = array_map(fn ($l) => array_diff_key($l, array_flip(['instruction_summary', 'materials', 'complimentary'])), $snapshot['lines']);
        DB::connection('tenant')->table('catering_final_invoices')->where('id', $invoice->id)->update(['snapshot' => json_encode($snapshot)]);

        $lines = $this->lines($this->invoiceHtml(CateringFinalInvoice::findOrFail($invoice->id)));
        $this->assertSame('Leg Thai', $lines['Biryani Masala Chicken Aaloo']['instructions']);
        $this->assertSame('Raita', $lines['Raita']['item'], 'nothing invented for an old invoice');
    }

    // ── helpers ────────────────────────────────────────────────────────────

    /** The client's booking: biryani with "Golden" + a free note and its chicken; a complimentary raita. Event 3 days ago. */
    private function booking(): CateringEstimate
    {
        $golden = CateringInstruction::create(['label' => 'Golden', 'label_ur' => 'گولڈن', 'sort_order' => 1]);
        $event = $this->estimates->createEvent([
            'branch_id' => $this->branchId, 'customer_name' => 'SAME LINES', 'customer_phone' => '03001234567',
            'booking_date' => now()->toDateString(), 'event_date' => now()->subDays(3)->toDateString(), 'service_time' => '13:30', 'pax' => 0,
        ]);
        $estimate = $this->estimates->saveDraftLines($event->currentEstimate, [
            ['product_id' => $this->raitaId, 'item_name' => 'Raita', 'quantity' => 2, 'unit_id' => $this->unitId, 'unit_code' => 'KG', 'rate' => 500],
            ['product_id' => $this->biryaniId, 'item_name' => 'Biryani Masala Chicken Aaloo', 'quantity' => 6, 'unit_id' => $this->unitId,
                'unit_code' => 'KG', 'rate' => 2500, 'instructions' => 'Leg Thai', 'instruction_ids' => [$golden->id]],
        ])->fresh(['lines', 'event']);

        $biryani = $estimate->lines->firstWhere('item_name', 'Biryani Masala Chicken Aaloo');
        CateringEstimateLineCostBlock::create([
            'catering_estimate_line_id' => $biryani->id, 'label' => 'Chicken', 'material_name' => 'Chicken', 'unit_code' => 'KG',
            'block_type' => CateringProductCostBlock::TYPE_MATERIAL, 'charge_basis' => CateringProductCostBlock::BASIS_PER_UNIT,
            'rate_basis' => CateringProductCostBlock::RATE_PER_MATERIAL_UNIT, 'rate' => 700, 'quantity_per_unit' => 1.5,
            'default_material_qty' => 9, 'event_material_qty' => 9, 'is_customer_supplied' => false, 'amount' => 6300, 'sort_order' => 1,
        ]);
        $raita = $estimate->lines->firstWhere('item_name', 'Raita');
        $raita->forceFill(['calculated_rate' => 500, 'rate' => 0, 'amount' => 0, 'rate_override_reason' => 'Complimentary item'])->save();

        return $estimate->fresh(['lines', 'event']);
    }

    private function quotationHtml(CateringEstimate $estimate): string
    {
        return app(CateringDocumentController::class)->estimate(Request::create('/', 'GET', ['lang' => 'en']), $estimate)->render();
    }

    private function proformaHtml(CateringEstimate $estimate): string
    {
        return app(CateringDocumentController::class)->proformaInvoice(Request::create('/', 'GET', ['lang' => 'en']), $estimate->event)->render();
    }

    private function invoiceHtml(CateringFinalInvoice $invoice): string
    {
        return app(CateringDocumentController::class)->finalInvoice(Request::create('/', 'GET', ['lang' => 'en']), $invoice)->render();
    }

    /**
     * Each row of the items table, by item name: the Item cell (name, tag, material line) and the Instructions cell, as
     * plain text. Columns are found by their header, so the two layouts (Item first / Qty first) compare as equals.
     *
     * @return array<string, array{item: string, instructions: string}>
     */
    private function lines(string $html): array
    {
        $this->assertSame(1, preg_match('#<table class="items">(.*?)</table>#s', $html, $table), 'no items table');
        preg_match_all('#<th[^>]*>(.*?)</th>#s', $table[1], $heads);
        $heads = array_map(fn ($h) => trim(html_entity_decode(strip_tags($h))), $heads[1]);
        $itemAt = array_search('Item', $heads, true);
        $instructionsAt = array_search('Instructions', $heads, true);
        $this->assertNotFalse($itemAt);
        $this->assertNotFalse($instructionsAt, 'an Instructions column');

        preg_match('#<tbody>(.*?)</tbody>#s', $table[1], $body);
        preg_match_all('#<tr>(.*?)</tr>#s', $body[1], $rows);
        $out = [];
        foreach ($rows[1] as $row) {
            preg_match_all('#<td[^>]*>(.*?)</td>#s', $row, $cells);
            $text = fn ($c) => trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x{2066}-\x{2069}\x{200E}\x{200F}]/u', '',
                html_entity_decode(strip_tags(str_replace('<div', ' <div', $c))))));
            $item = $text($cells[1][$itemAt]);
            $name = str_starts_with($item, 'Biryani Masala Chicken Aaloo') ? 'Biryani Masala Chicken Aaloo' : strtok($item, ' ');
            $out[$name] = ['item' => $item, 'instructions' => $text($cells[1][$instructionsAt])];
        }

        return $out;
    }
}
