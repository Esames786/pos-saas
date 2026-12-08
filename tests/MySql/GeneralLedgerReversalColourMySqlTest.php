<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\Finance\GeneralLedgerController;
use App\Models\Tenant\JournalEntry;
use App\Services\Finance\JournalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Tests\MySql\Support\TenantFixtures;

/**
 * GL-REVERSAL-COLOUR-1 (8 Dec) — General Ledger me reversal ki satrein rang me.
 *
 * Malik: ek advance ghalat quotation par chala gaya tha aur hum ne usay ulta
 * kiya; ledger me "Reversal: …" satrein baqi satron jaisi lagti thin. Ab:
 *  - laal satar  = ulti entry (`is_reversal`),
 *  - peeli satar = asal entry jo ulti ho chuki (kisi ka `reversed_entry_id`),
 *  - aam satar   = jaisi thi,
 * aur upar rangon ka matlab + is page ki ginti.
 *
 * Reversal ASAL raaste se banta hai (`JournalService::reverse()`), aur screen
 * asal controller se render hoti hai.
 */
class GeneralLedgerReversalColourMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private array $acc = [];

    private int $wrongId;

    private int $plainId;

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        $this->cleanTenant(['journal_lines', 'journal_entries', 'accounts', 'branches']);
        foreach ([['1110', 'Main Cash Drawer', 'asset', 'debit'], ['2300', 'Customer Advances', 'liability', 'credit']] as [$c, $n, $t, $nb]) {
            $this->acc[$c] = DB::table('accounts')->insertGetId(['code' => $c, 'name' => $n, 'type' => $t, 'normal_balance' => $nb, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        // Ghalat quotation par liya gaya advance, aur ek aam advance.
        $this->wrongId = $this->entry('JE-WRONG-1', '2026-10-12', 25000, 'Advance on the wrong quotation');
        $this->plainId = $this->entry('JE-PLAIN-1', '2026-10-13', 7000, 'Advance received');

        app(JournalService::class)->reverse(JournalEntry::findOrFail($this->wrongId), 'wrong quotation', null, '2026-10-12');

        view()->share('errors', new ViewErrorBag);
    }

    private function entry(string $no, string $date, float $amount, string $text): int
    {
        $id = DB::table('journal_entries')->insertGetId(['entry_no' => $no, 'entry_date' => $date, 'status' => 'posted', 'description' => $text, 'total_debit' => $amount, 'total_credit' => $amount, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('journal_lines')->insert([
            ['journal_entry_id' => $id, 'account_id' => $this->acc['1110'], 'debit' => $amount, 'credit' => 0, 'description' => $text, 'created_at' => now(), 'updated_at' => now()],
            ['journal_entry_id' => $id, 'account_id' => $this->acc['2300'], 'debit' => 0, 'credit' => $amount, 'description' => $text, 'created_at' => now(), 'updated_at' => now()],
        ]);

        return $id;
    }

    private function page(array $params = []): string
    {
        return app(GeneralLedgerController::class)
            ->index(Request::create('/finance/general-ledger', 'GET', $params + ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']))
            ->render();
    }

    /** @return array<string, list<string>> entry_no => the class of each of its rows */
    private function rowClasses(string $html): array
    {
        preg_match('#<tbody>(.*?)</tbody>#s', $html, $body);
        preg_match_all('#<tr\s*(?:class="([^"]*)")?\s*>\s*<td>[^<]*</td>\s*<td class="text-nowrap">\s*<a [^>]*>([^<]*)</a>#s', $body[1] ?? '', $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $r) {
            $out[trim($r[2])][] = trim($r[1]);
        }

        return $out;
    }

    public function test_the_reversal_is_red_its_original_amber_and_the_rest_plain(): void
    {
        $html = $this->page();
        $reversalNo = JournalEntry::where('reversed_entry_id', $this->wrongId)->value('entry_no');
        $rows = $this->rowClasses($html);

        $this->assertSame(['gl-reversal', 'gl-reversal'], $rows[$reversalNo] ?? null, 'both lines of the reversal are red (cash side and customer-advances side)');
        $this->assertSame(['gl-reversed', 'gl-reversed'], $rows['JE-WRONG-1'] ?? null, 'both lines of the cancelled original are amber');
        $this->assertSame(['', ''], $rows['JE-PLAIN-1'] ?? null, 'an ordinary entry stays plain');

        $this->assertSame(4, substr_count($html, '>Reversal</span>') + substr_count($html, '>Reversed</span>'),
            'a badge on each coloured row: 2 Reversal + 2 Reversed');
        $this->assertSame(2, substr_count($html, 'badge bg-danger ms-1'));
        $this->assertSame(2, substr_count($html, 'badge gl-badge-amber ms-1'));
    }

    public function test_the_legend_explains_the_colours_and_counts_them(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('id="gl-legend"', $html);
        $this->assertStringContainsString('Red row = Reversal', $html);
        $this->assertStringContainsString('Amber row = Reversed', $html);
        $this->assertStringContainsString('Laal satar', $html, 'Roman Urdu help under the English');
        $this->assertStringContainsString('Peeli satar', $html);
        $this->assertMatchesRegularExpression('#id="gl-legend-counts">.*?>2 red<.*?>2 amber<#s', $html);
        $this->assertStringContainsString('print-color-adjust: exact', $html, 'the colours also print');
    }

    /** Sirf nishan lagta hai — jor, running balance aur CSV wahi rehte hain. */
    public function test_the_totals_do_not_change(): void
    {
        $html = $this->page();
        $this->assertStringContainsString('id="gl-total-debit">57,000.00<', $html, '25,000 + 25,000 reversed + 7,000');
        $this->assertStringContainsString('id="gl-total-credit">57,000.00<', $html);

        $one = $this->page(['account_id' => $this->acc['2300']]);
        $this->assertStringContainsString('id="gl-closing">7,000.00<', $one, 'the wrong advance and its reversal net to zero');
    }

    /** Legend hamesha dikhta hai; koi reversal na ho to ginti sifar. */
    public function test_a_page_without_reversals_shows_zero_counts_and_no_colour(): void
    {
        $html = $this->page(['date_from' => '2026-10-13', 'date_to' => '2026-10-13']);

        $this->assertMatchesRegularExpression('#id="gl-legend-counts">.*?>0 red<.*?>0 amber<#s', $html);
        $this->assertStringNotContainsString('class="gl-reversal"', $html);
        $this->assertStringNotContainsString('class="gl-reversed"', $html);
    }
}
