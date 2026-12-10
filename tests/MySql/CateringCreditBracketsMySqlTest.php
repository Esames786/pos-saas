<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\Catering\CateringDocumentController;
use App\Models\Tenant\Account;
use App\Models\Tenant\CateringEvent;
use App\Services\Catering\CateringAdvanceService;
use App\Services\Catering\CateringEstimateService;
use Database\Seeders\Tenant\DefaultChartOfAccountsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\MySql\Support\TenantFixtures;

/**
 * CATERING-CREDIT-BRACKETS-1 (8 Dec) — graahak ka zyada diya hua paisa brackets me.
 *
 * Malik: Net Total 784,625, advance 786,500 → kaghaz par "Refundable to
 * Customer 1,875.00" chhapa aur staff ne usay 1,875 BAQAYA samjha. Kaghaz
 * black and white chhapta hai, rang kaam nahi aata. Ab (1,875.00).
 *
 * Quotation / booking confirmation asal document controller se render hota
 * hai. Credit asal raaste se banta hai: paisa aane ke baad quotation chhoti.
 */
class CateringCreditBracketsMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private CateringEstimateService $estimates;

    private int $branchId;

    private int $productId;

    private int $paymentMethodId;

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        Mail::fake();

        $this->cleanTenant([
            'catering_production_release_lines', 'catering_production_releases',
            'catering_final_invoices', 'catering_advances', 'catering_refunds',
            'catering_material_rates', 'catering_estimate_lines', 'catering_estimates', 'catering_events',
            'catering_product_cost_blocks', 'catering_product_profiles', 'catering_settings',
            'journal_lines', 'journal_entries', 'cash_bank_account_transactions', 'cash_bank_accounts',
            'accounts', 'payment_methods', 'customers', 'product_translations',
            'units', 'products', 'categories', 'branches',
        ]);

        (new DefaultChartOfAccountsSeeder())->run();

        $this->estimates = app(CateringEstimateService::class);
        $this->branchId = $this->makeBranch();

        $unitId = $this->tenant()->table('units')->insertGetId([
            'code' => 'PKG', 'name' => 'Package', 'unit_type' => 'quantity',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->productId = $this->makeProduct($this->makeCategory(['name' => 'PACKAGES']), [
            'name' => 'Catering Package', 'sku' => 'BR1', 'unit_id' => $unitId, 'default_purchase_price' => 400,
        ]);
        $this->tenant()->table('catering_material_rates')->insert([
            'product_id' => $this->productId, 'rate' => 400,
            'effective_from' => now()->subDay()->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $cashBankId = $this->tenant()->table('cash_bank_accounts')->insertGetId([
            'code' => 'CB-'.uniqid(), 'name' => 'Catering Cash', 'account_type' => 'cash',
            'account_id' => Account::on('tenant')->where('code', '1110')->value('id'),
            'opening_balance' => 0, 'current_balance' => 0, 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->paymentMethodId = $this->makePaymentMethod(['cash_bank_account_id' => $cashBankId]);
    }

    /** Confirmed booking at $total, $paid received, then (optionally) re-quoted at $requote and confirmed again. */
    private function booking(float $total, float $paid, ?float $requote = null): CateringEvent
    {
        $event = $this->estimates->createEvent([
            'branch_id' => $this->branchId,
            'customer_name' => 'MR. BRACKETS',
            'customer_phone' => '03001238888',
            'booking_date' => now()->toDateString(),
            'event_date' => now()->addDays(10)->toDateString(),
            'pax' => 50,
        ]);
        $this->estimates->saveDraftLines($event->currentEstimate, [
            ['product_id' => $this->productId, 'item_name' => 'Catering Package', 'quantity' => 1, 'rate' => $total],
        ]);
        $this->estimates->markSent($event->currentEstimate->refresh());
        $this->estimates->confirmEvent($event->refresh());

        app(CateringAdvanceService::class)->record($event->refresh(), [
            'amount' => $paid, 'received_date' => now()->toDateString(),
            'payment_method_id' => $this->paymentMethodId, 'reference' => 'ADV',
        ]);

        if ($requote !== null) {
            $revised = $this->estimates->revise($event->refresh()->currentEstimate()->first());
            $this->estimates->saveDraftLines($revised, [
                ['product_id' => $this->productId, 'item_name' => 'Catering Package', 'quantity' => 1, 'rate' => $requote],
            ]);
            $this->estimates->markSent($revised->refresh());
            $this->estimates->confirmEvent($event->refresh());
        }

        return $event->refresh();
    }

    /** @return array<string, string> label => printed amount */
    private function totals(CateringEvent $event, string $lang = 'en'): array
    {
        $html = app(CateringDocumentController::class)
            ->estimate(Request::create('/', 'GET', ['lang' => $lang]), $event->currentEstimate()->first())->render();
        $this->assertSame(1, preg_match('#<table class="totals">(.*?)</table>#s', $html, $table), 'totals table');
        preg_match_all('#<tr(?: class="([^"]*)")?>\s*<td[^>]*>(.*?)</td>\s*<td[^>]*>(.*?)</td>\s*</tr>#s', $table[1], $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $r) {
            $out[trim(html_entity_decode(strip_tags($r[2])))] = trim(html_entity_decode(strip_tags($r[3])));
        }
        $out['__html'] = $table[1];

        return $out;
    }

    public function test_money_owed_back_to_the_customer_prints_in_brackets(): void
    {
        // 786,500 received; quotation revised down to 784,625 → 1,875 belongs to the customer.
        $event = $this->booking(786500, 786500, 784625);

        $rows = $this->totals($event);

        $this->assertSame('784,625.00', $rows['Net Total']);
        $this->assertSame('786,500.00', $rows['Advance Received']);
        $this->assertSame('(1,875.00)', $rows['Refundable to Customer'] ?? null, 'over-paid figure in brackets');
        $this->assertArrayNotHasKey('Balance', $rows, 'no Balance line when the customer is owed');
    }

    /** Urdu kaghaz par brackets ulte na hon — adad ltr dabbe me. */
    public function test_the_urdu_paper_keeps_the_brackets_the_right_way_round(): void
    {
        $event = $this->booking(786500, 786500, 784625);

        $rows = $this->totals($event, 'ur');

        $this->assertSame('(1,875.00)', $rows['گاہک کو واپس کرنا ہے'] ?? null);
        $this->assertStringContainsString('<span dir="ltr">(1,875.00)</span>', $rows['__html']);
    }

    /** Baqaya (graahak ne dena hai) pehle jaisa — brackets sirf ulti taraf ke paise par. */
    public function test_a_balance_still_owed_prints_plain(): void
    {
        $event = $this->booking(100000, 40000);

        $rows = $this->totals($event);

        $this->assertSame('60,000.00', $rows['Balance'] ?? null, 'money still due prints as before');
        $this->assertArrayNotHasKey('Refundable to Customer', $rows);
    }
}
