<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\Catering\CateringAdvanceController;
use App\Http\Controllers\Tenant\Catering\CateringCustomerBalanceController;
use App\Http\Controllers\Tenant\Catering\CateringEventController;
use App\Models\Tenant\Account;
use App\Models\Tenant\CateringEvent;
use App\Models\Tenant\Customer;
use App\Services\Catering\CateringAdvanceService;
use App\Services\Catering\CateringEstimateService;
use Database\Seeders\Tenant\DefaultChartOfAccountsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\MySql\Support\TenantFixtures;

/**
 * CATERING-ADVANCE-CONFIRMED-ONLY-1 (8 Dec) — advance sirf pakki booking par.
 *
 * Malik: "quotation, draft me advance receive ka option khatam karein, sirf
 * confirmation/booking par." Teen jagah ek hi qaida (`canTakeAdvance()`):
 * booking ki screen ka button, Customer Balances ka Receive, aur store action
 * — jo asal pehra hai, kyunke chhupa button bhi form se post ho sakta hai.
 *
 * Refund (minus rakam) is se nahi rukta: pehle liya hua paisa wapas dena har
 * haal me mumkin rahe.
 */
class CateringAdvanceConfirmedOnlyMySqlTest extends MySqlTenantTestCase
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
            'catering_product_cost_blocks', 'catering_product_profiles',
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
            'name' => 'Catering Package', 'sku' => 'CO1', 'unit_id' => $unitId, 'default_purchase_price' => 400,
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

    /** draft → quoted → confirmed, asal raaste se. */
    private function booking(string $upTo, string $phone = '03001239999'): CateringEvent
    {
        $event = $this->estimates->createEvent([
            'branch_id' => $this->branchId,
            'customer_name' => 'MR. CONFIRM FIRST',
            'customer_phone' => $phone,
            'booking_date' => now()->toDateString(),
            'event_date' => now()->addDays(10)->toDateString(),
            'pax' => 50,
        ]);
        $this->estimates->saveDraftLines($event->currentEstimate, [
            ['product_id' => $this->productId, 'item_name' => 'Catering Package', 'quantity' => 1, 'rate' => 100000],
        ]);
        if ($upTo !== CateringEvent::STATUS_DRAFT) {
            $this->estimates->markSent($event->currentEstimate->refresh());
        }
        if ($upTo === CateringEvent::STATUS_CONFIRMED) {
            $this->estimates->confirmEvent($event->refresh());
        }

        $event->refresh();
        $this->assertSame($upTo, $event->status, 'fixture reached the status it claims');

        return $event;
    }

    private function storeAdvance(CateringEvent $event, float $amount, array $extra = [])
    {
        return app(CateringAdvanceController::class)->store(
            Request::create('/x', 'POST', $extra + [
                'amount' => $amount,
                'received_date' => now()->toDateString(),
                'payment_method_id' => $this->paymentMethodId,
                'reference' => 'SLIP-'.$amount,
            ]),
            $event->refresh()
        );
    }

    private function actAsOperator(): void
    {
        view()->share('errors', new \Illuminate\Support\ViewErrorBag);
        \Illuminate\Support\Facades\Gate::before(fn (?\App\Models\Tenant\User $u = null) => true);
        $user = \App\Models\Tenant\User::on('tenant')
            ->find($this->makeUser(['employee_code' => 'CO'.\Illuminate\Support\Str::random(4)]));
        $this->actingAs($user, 'tenant');
        \Illuminate\Support\Facades\Auth::shouldUse('tenant');
    }

    public function test_the_rule_is_the_confirmed_group(): void
    {
        $event = new CateringEvent;
        foreach (CateringEvent::STATUSES as $status) {
            $event->status = $status;
            $this->assertSame(in_array($status, CateringEvent::CONFIRMED_STATUSES, true), $event->canTakeAdvance(), $status);
        }
        foreach (['inquiry', 'draft', 'quoted', 'cancelled'] as $no) {
            $event->status = $no;
            $this->assertFalse($event->canTakeAdvance(), "no advance on {$no}");
        }
    }

    /** Draft aur quoted par server mana kare — na receipt, na journal, na cash. */
    public function test_the_server_refuses_money_on_a_draft_or_quoted_booking(): void
    {
        foreach ([CateringEvent::STATUS_DRAFT => '03001230001', CateringEvent::STATUS_QUOTED => '03001230002'] as $status => $phone) {
            $event = $this->booking($status, $phone);
            $journals = DB::table('journal_entries')->count();
            $cashRows = DB::table('cash_bank_account_transactions')->count();

            $response = $this->storeAdvance($event, 20000);

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame(CateringEvent::ADVANCE_NEEDS_CONFIRMATION,
                $response->getSession()->get('errors')?->first('advance'), "{$status}: the operator is told why");
            $this->assertSame(0, DB::table('catering_advances')->where('catering_event_id', $event->id)->count(), "{$status}: no receipt");
            $this->assertSame($journals, DB::table('journal_entries')->count(), "{$status}: no journal");
            $this->assertSame($cashRows, DB::table('cash_bank_account_transactions')->count(), "{$status}: cash untouched");
        }
    }

    /** Confirm ke baad wahi post kaam kare — pehra zinda hai, raasta band nahi. */
    public function test_the_same_post_works_once_the_booking_is_confirmed(): void
    {
        $event = $this->booking(CateringEvent::STATUS_CONFIRMED);

        $response = $this->storeAdvance($event, 20000);

        $this->assertNull($response->getSession()->get('errors'), 'no error on a confirmed booking');
        $this->assertSame(1, DB::table('catering_advances')->where('catering_event_id', $event->id)->count());
        $this->assertSame(20000.0, round((float) DB::table('catering_advances')->where('catering_event_id', $event->id)->sum('amount'), 2));
    }

    /**
     * Paisa wapas dena har haal me mumkin rahe. Asal soorat: confirmed booking
     * par 30,000 aaye, phir quotation 20,000 par revise ho kar dobara finalise
     * hui — booking wapas `quoted` me, aur 10,000 graahak ka. Minus rakam isi
     * khaane se refund banti hai; confirmation ka qaida usay nahi rokta.
     */
    public function test_a_refund_on_a_quoted_booking_still_goes_through(): void
    {
        $event = $this->booking(CateringEvent::STATUS_CONFIRMED);
        app(CateringAdvanceService::class)->record($event->refresh(), [
            'amount' => 30000, 'received_date' => now()->toDateString(),
            'payment_method_id' => $this->paymentMethodId, 'reference' => 'BEFORE-REVISION',
        ]);
        $revised = $this->estimates->revise($event->refresh()->currentEstimate()->first());
        $this->estimates->saveDraftLines($revised, [
            ['product_id' => $this->productId, 'item_name' => 'Catering Package', 'quantity' => 1, 'rate' => 20000],
        ]);
        $this->estimates->markSent($revised->refresh());
        $this->assertSame(CateringEvent::STATUS_QUOTED, $event->refresh()->status, 'revision sent the booking back to quoted');
        $this->actAsOperator();

        $response = $this->storeAdvance($event, -5000, ['overpayment_reason' => 'quotation revised down, returning part']);

        $this->assertNull($response->getSession()->get('errors'), 'a refund is not blocked by the confirmation rule');
        $this->assertSame(5000.0, round((float) DB::table('catering_refunds')->where('catering_event_id', $event->id)->sum('amount'), 2));
        $this->assertSame(1, DB::table('catering_advances')->where('catering_event_id', $event->id)->count(), 'the old advance stays');
    }

    /** Booking ki screen: draft/quoted par button nahi, wajah likhi; confirmed par button. */
    public function test_the_booking_screen_shows_the_button_only_when_confirmed(): void
    {
        $quoted = $this->booking(CateringEvent::STATUS_QUOTED, '03001230003');
        $confirmed = $this->booking(CateringEvent::STATUS_CONFIRMED, '03001230004');
        $this->actAsOperator();
        $show = fn (CateringEvent $e) => app(CateringEventController::class)->show($e->fresh())->render();

        $before = $show($quoted);
        $this->assertStringNotContainsString('data-bs-target="#advanceModal"', $before, 'no Record Advance on a quoted booking');
        $this->assertStringContainsString('id="advance-needs-confirmation"', $before, 'the screen says what to do first');
        $this->assertStringContainsString('Pehle booking confirm karein', $before);

        $after = $show($confirmed);
        $this->assertStringContainsString('data-bs-target="#advanceModal"', $after, 'Record Advance on a confirmed booking');
        $this->assertStringNotContainsString('id="advance-needs-confirmation"', $after);
    }

    /** Customer Balances ka Receive bhi wahi qaida maane. */
    public function test_customer_balances_follows_the_same_rule(): void
    {
        $quoted = $this->booking(CateringEvent::STATUS_QUOTED, '03001230005');
        $confirmed = $this->booking(CateringEvent::STATUS_CONFIRMED, '03001230005');
        $this->actAsOperator();

        $customer = Customer::on('tenant')->where('phone', '03001230005')->firstOrFail();
        $html = app(CateringCustomerBalanceController::class)
            ->show(Request::create('/x', 'GET'), $customer)->render();

        $this->assertMatchesRegularExpression('#js-advance"\s+data-event="'.$confirmed->id.'"#', $html, 'Receive on the confirmed booking');
        $this->assertDoesNotMatchRegularExpression('#js-advance"\s+data-event="'.$quoted->id.'"#', $html, 'no Receive on the quoted one');
        $this->assertStringContainsString('js-advance-needs-confirmation', $html, 'it says confirm first instead');
    }
}
