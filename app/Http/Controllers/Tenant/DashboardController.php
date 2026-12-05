<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Branch;
use App\Models\Tenant\InventoryBatch;
use App\Models\Tenant\PrintJob;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\SalesOrderLine;
use App\Models\Tenant\Shift;
use App\Services\Reports\InventoryReportService;
use App\Services\Reports\SalesReportService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * KASHIF-CATERING-CALENDAR-1 — is catering actually on this tenant's plan?
     *
     * Entitlement, never permission. The two disagree here by design: every
     * Owner holds every tenant.* permission, so only the plan can answer this.
     */
    private function cateringEnabled(): bool
    {
        try {
            $plan = app('tenant')->subscription?->loadMissing('plan.enabledModules')->plan;

            return (bool) $plan?->hasEnabledModuleKey('catering');
        } catch (\Throwable) {
            // No bound tenant (console, tests without tenancy) — show nothing.
            return false;
        }
    }

    /**
     * HIDE-AMOUNTS-CATERING-1 — ONE arithmetic for "may this person read the money?", shared by
     * BOTH dashboard entry points.
     *
     * `catering-calendar` partial DO jagah se render hota hai: dashboard ke `@include` se, aur
     * is controller ke `cateringCalendar()` AJAX endpoint se. Us ka wahid paisa wala figure
     * ("Upcoming value") `@unless($fragment)` ke andar hai, is liye **AJAX fragment me abhi koi
     * raqam nahi jaati** — yani wahan koi leak nahi tha, aur ye daawa karna ghalat hoga.
     *
     * Phir bhi flag dono jagah bheja jata hai, do wajahon se: partial ka `$money` helper fail
     * CLOSED hai, aur kal koi raqam fragment ke andar aa gayi to wo khud-ba-khud mask hogi,
     * bhoolne ki gunjaish ke baghair. Ek hisaab, do caller — drift mumkin nahi.
     */
    private function maySeeAmounts(?int $selectedBranch): bool
    {
        return app(\App\Support\AmountVisibility::class)->allowsAcross(
            auth('tenant')->user(),
            $selectedBranch
                ? Branch::where('id', $selectedBranch)->get()
                : Branch::where('status', 'active')->get()
        );
    }

    /**
     * Older months, fetched only when the operator steps back past the default
     * three-month window. Keeps the first dashboard paint small on a kitchen
     * terminal with years of history behind it.
     */
    public function cateringCalendar(Request $request)
    {
        if (! $this->cateringEnabled()) {
            abort(404);
        }

        $anchor = $request->filled('month')
            ? \Carbon\CarbonImmutable::createFromFormat('Y-m', $request->string('month')->toString())->startOfMonth()
            : null;

        $branchId = $request->integer('branch_id') ?: null;

        return view('tenant.partials.catering-calendar', [
            'cateringCalendar' => app(\App\Services\Catering\CateringCalendarService::class)
                ->window($anchor, $branchId),
            'fragment' => true,
            // Bina is ke partial fail-closed ho kar mask kar deta (jo mehfooz hai magar owner se
            // bhi chhupa deta). Is liye yahan bhejna lazmi hai.
            'maySeeAmounts' => $this->maySeeAmounts($branchId),
        ]);
    }

    public function __invoke(Request $request, SalesReportService $salesService, InventoryReportService $inventoryService)
    {
        $branches       = Branch::where('status', 'active')->orderBy('name')->get();
        $selectedBranch = $request->integer('branch_id') ?: null;

        // USER-DATA-SCOPE-1: the dashboard defaults to the operator's own terminals + order types.
        // A user assigned all terminals and all order types is unrestricted and sees everything.
        $scopeUser = auth('tenant')->user();
        $scope     = app(\App\Services\Security\UserDataScope::class);

        // Today's sales stats
        $today = $salesService->todayStats($selectedBranch, $scopeUser);

        // SHIFT-POS-INTEGRATION-CLOSURE-1: operational "today" uses the BUSINESS calendar date in
        // each branch's business timezone (via TenantClock) — NEVER Laravel's UTC today(), which can
        // be a day behind for e.g. Asia/Karachi just after midnight. A single branch uses its own
        // business date; an all-branch dashboard lets each branch contribute its own current day.
        $clock = app(\App\Support\TenantClock::class);
        $businessDay = 'COALESCE(sales_orders.business_date, DATE(sales_orders.sale_date))';
        $applyToday = function ($query) use ($clock, $selectedBranch, $businessDay) {
            if ($selectedBranch) {
                return $query->whereRaw("$businessDay = ?", [$clock->operatingBusinessDate(\App\Models\Tenant\Branch::find($selectedBranch))]);
            }
            $map = $clock->operatingBusinessDatesByBranch();

            return $query->where(function ($q) use ($map, $businessDay) {
                foreach ($map as $bid => $date) {
                    $q->orWhere(fn ($w) => $w->where('sales_orders.branch_id', $bid)->whereRaw("$businessDay = ?", [$date]));
                }
                if (empty($map)) {
                    $q->whereRaw('1 = 0');
                }
            });
        };

        // Cash vs card today (split from payment methods).
        // DASHBOARD-CASH-RETURNS-1: the same bills the Today's Sales tile counts (paid + partially
        // returned + returned), minus the money handed back today by the same method. These tiles
        // used to count `paid` only, so ONE returned item took the WHOLE bill out of the tile
        // instead of just the refund (3 Dec, live: Cash 5,84,784 where 5,87,174 was kept).
        $paymentsToday = fn () => $applyToday(\App\Models\Tenant\SalePayment::query()
            ->join('sales_orders', 'sale_payments.sales_order_id', '=', 'sales_orders.id')
            ->join('payment_methods', 'sale_payments.payment_method_id', '=', 'payment_methods.id')
            ->whereIn('sales_orders.status', \App\Services\Reports\SalesReportEngine::POPULATION)
            ->when($selectedBranch, fn ($q) => $q->where('sales_orders.branch_id', $selectedBranch))
            ->tap(fn ($q) => $scope->applyToSales($q, $scopeUser, 'sales_orders')));
        $refundsToday = $salesService->todayRefundsByMethod($selectedBranch, $scopeUser);

        $cashToday = round((float) $paymentsToday()
            ->where('payment_methods.method_type', 'cash')
            ->sum('sale_payments.amount') - $refundsToday['cash'], 2);

        $cardToday = round((float) $paymentsToday()
            ->whereIn('payment_methods.method_type', ['card', 'bank_transfer'])
            ->sum('sale_payments.amount') - $refundsToday['card'], 2);

        // Open shifts (scoped to the operator's terminals, when he is terminal-restricted).
        $openShifts = Shift::where('status', 'open')
            ->when($selectedBranch, fn ($q) => $q->where('branch_id', $selectedBranch))
            ->when($scope->terminalIds($scopeUser), fn ($q, $t) => $q->whereIn('terminal_id', $t))
            ->count();

        // Failed print jobs (last 24h)
        $failedPrints = PrintJob::where('print_status', 'failed')
            ->where('created_at', '>=', now()->subDay())
            ->count();

        // Low stock
        $lowStockCount = $inventoryService->lowStockCount();

        // Expiry alerts (next 30 days) — PHARMACY-DEMO-1: only batches still on the shelf, in the
        // branch being looked at, the same rows the Expiry report lists.
        $expiryCount = InventoryBatch::whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', today()->addDays(30))
            ->whereHas('balances', fn ($q) => $q->where('quantity_on_hand', '>', 0))
            ->when($selectedBranch, fn ($q) => $q->where('branch_id', $selectedBranch))
            ->count();

        // DASHBOARD-OPEN-BILLS-1 — the money still sitting on the tables.
        //
        // Every tile above counts PAID work only, so a busy service is invisible until the bills are
        // settled: on 31 Aug Kashif Food showed Rs 82,795 while another Rs 47,235 sat on 23 open
        // checks — 36% of the day, nowhere on the page.
        //
        // These figures are EXPECTED, never earned. A held bill still changes: items get added or
        // cancelled, a discount lands, the total is rounded. So they are shown as their own small
        // line under the tile and are NEVER added into the tile's own number — that number has to
        // keep matching the Report Center and the day's closing.
        //
        // Cash and Card get NO such line, deliberately. A held bill has no payment row at all (0 of
        // them today), because the customer has not chosen a method yet — splitting the open total
        // into cash and card would be an invention, not a forecast.
        //
        // Same business-date window and same user scope as the tiles, or the two numbers would not
        // be comparable.
        $openBills = $applyToday(SalesOrder::query()
            ->whereIn('status', ['held', 'draft'])
            ->when($selectedBranch, fn ($q) => $q->where('branch_id', $selectedBranch))
            ->tap(fn ($q) => $scope->applyToSales($q, $scopeUser)))
            ->selectRaw('COUNT(*) as orders, COALESCE(SUM(grand_total), 0) as amount,
                         COALESCE(SUM(discount_amount), 0) as discount, COALESCE(SUM(tax_amount), 0) as tax')
            ->first();

        // DASHBOARD-DETAILS-1: the two bottom cards read the whole branch — what sells, and how
        // each day of the week compared. Both are computed ONLY for a role that may see them.
        // The blade's @can alone would not be enough: the queries would still run, and "hidden"
        // would mean rendered-then-dropped rather than never fetched.
        $maySeeDetails = (bool) auth('tenant')->user()?->can('tenant.dashboard.details');

        // Top 5 products today.
        // DASHBOARD-CASH-RETURNS-1: same bills as the tiles; each line counts only what the customer
        // KEPT — quantity and revenue scaled by (1 − returned / sold). A partly returned bill used to
        // vanish from this card entirely; a fully returned line now counts nothing, and a product
        // that nets to nothing drops off the list.
        $kept = '(1 - LEAST(COALESCE(sales_order_lines.returned_quantity, 0), sales_order_lines.quantity) / NULLIF(sales_order_lines.quantity, 0))';
        $topProducts = collect();
        if ($maySeeDetails) {
            $topProducts = $applyToday(SalesOrderLine::query()
                ->join('sales_orders', 'sales_order_lines.sales_order_id', '=', 'sales_orders.id')
                ->whereIn('sales_orders.status', \App\Services\Reports\SalesReportEngine::POPULATION)
                ->when($selectedBranch, fn ($q) => $q->where('sales_orders.branch_id', $selectedBranch))
                ->tap(fn ($q) => $scope->applyToSales($q, $scopeUser, 'sales_orders')))
                ->selectRaw("sales_order_lines.product_name, SUM(COALESCE(sales_order_lines.base_quantity, sales_order_lines.quantity) * COALESCE($kept, 0)) as qty_sold, SUM(sales_order_lines.line_total * COALESCE($kept, 0)) as revenue")
                ->groupBy('sales_order_lines.product_name')
                ->havingRaw('qty_sold > 0')
                ->orderByDesc('qty_sold')
                ->limit(5)
                ->get();
        }

        // Net sales history (window anchored to the current business date, not UTC now)
        $todayBusinessDate = $clock->operatingBusinessDate(
            $selectedBranch ? \App\Models\Tenant\Branch::find($selectedBranch) : null
        );

        // DASHBOARD-CATEGORY-TODAY-1 — maalik: "Top products ki list k bjae tmam category ki list
        // ajae". Har category aaj kitni biki — Report Center ke Categories section ka WOHI hisaab
        // (`byCategory()`), apna naya query nahi: deal apni category me (DEAL-CATEGORY-1), deal ke
        // hisse dobara nahi gine jaate, returns ghatte hain, aur user ke terminal/order type ki hadd
        // wahi jo report par lagti hai. Is liye ye card aur report ek din par hamesha ek hi raqam
        // batate hain. Sirf jinhein Top Products dikhta hai (dashboard.details), unhi ke liye chalta hai.
        $categoriesToday = [];
        if ($maySeeDetails) {
            $engine  = app(\App\Services\Reports\SalesReportEngine::class);
            $filters = $engine->normalizeFilters([
                'date_from'  => $todayBusinessDate,
                'date_to'    => $todayBusinessDate,
                'branch_ids' => $selectedBranch ? [$selectedBranch] : [],
            ]);
            // The dashboard's "All branches" means every branch the user may see — exactly what
            // applyToSales() gives the Top Products card beside it — not the user's default branch.
            $filters['_branch_filter_present'] = true;
            $filters = $scope->applyToReportFilters($filters, $scopeUser);
            $categoriesToday = collect($engine->byCategory($filters))
                ->filter(fn ($row) => abs((float) $row['net_qty']) > 0.0001 || abs((float) $row['net_value']) > 0.004)
                ->sortByDesc('net_value')
                ->values()
                ->all();
        }

        // DASHBOARD-8DAY-1 — maalik: "yaha last 7 days nhi, last 8 days ana chahye". Wajah amli
        // hai: aaj ka din ADHOORA hota hai (17 Sep par 106 order jab baaqi dinon par ~400), is
        // liye 7 ka window sirf 6 MUKAMMAL din deta tha — aur hafte ka wohi din, jis se maalik
        // moqabla karta hai, window se bahar gir jata tha.
        //
        // ⚠️ Ye ginti EK jagah rehni chahiye. Neeche ka comment khud batata hai ke label ka
        // window data ke window se alag ho jane par card "—" chhapne laga tha; is liye start
        // date AUR labels dono isi constant se nikalte hain, do jagah likhe hue 8 se nahi.
        $windowDays  = 8;
        $windowStart = \Illuminate\Support\Carbon::parse($todayBusinessDate)
            ->subDays($windowDays - 1)->toDateString();

        // The row labels come from the SAME window as the data. They used to be built in the Blade
        // from `now()`, which is the UTC calendar date — so between midnight in Karachi and
        // midnight UTC the table asked for keys the query had never produced and printed "—" for
        // the day that was actually trading.
        $salesWindowKeys = collect(range($windowDays - 1, 0))
            ->map(fn ($back) => \Illuminate\Support\Carbon::parse($todayBusinessDate)->subDays($back)->toDateString())
            ->all();
        // DASHBOARD-7DAY-POPULATION-1: ask the same authority the tile above asks, instead of
        // running a second query here. This card used to count `paid` only and subtract no
        // returns, so a returned bill disappeared from it while the tile still counted it —
        // "Orders Today 295" over a row reading 291 for the same day, and, on a day with a
        // PARTIAL return, real kept revenue missing from the history as well.
        $salesWindowRows = collect();
        if ($maySeeDetails) {
            $salesWindowRows = collect($salesService->dailyStats($windowStart, $todayBusinessDate, $selectedBranch, $scopeUser))
                ->map(fn (array $row) => (object) $row)
                ->sortKeys();
        }

        // KASHIF-CATERING-CALENDAR-1 — the booking diary, for catering tenants only.
        //
        // Gated on the plan's ENTITLEMENT, not on @can. deploy.sh grants the Owner
        // every tenant.* permission regardless of plan, so a permission check here
        // would put a catering widget on a restaurant's dashboard. Null means the
        // widget is not rendered at all, not merely hidden.
        $calendarService = $this->cateringEnabled()
            ? app(\App\Services\Catering\CateringCalendarService::class)
            : null;
        $cateringCalendar = $calendarService?->window(null, $selectedBranch);
        // KASHIF-CATERING-OPERATOR-UI-1: the owner KPI cards and the next-7-days
        // list, from the same presentation authority as the calendar itself.
        $cateringKpis = $calendarService?->kpis($selectedBranch);
        $cateringNextSeven = $calendarService ? $calendarService->nextDays(7, $selectedBranch) : [];

        // HIDE-AMOUNTS-1: the tiles follow the same branch flag as the closing screens. On "All
        // Branches" there is no single branch to ask about, so allowsAcross() fails CLOSED — one
        // restricted branch in view masks the tiles. Showing the money because the question was
        // ambiguous is the one answer that cannot be defended.
        //
        // HIDE-AMOUNTS-CATERING-1: ab wohi hisaab `maySeeAmounts()` me hai, taake AJAX se
        // render hone wala calendar fragment bhi bilkul yehi jawab paye.
        $maySeeAmounts = $this->maySeeAmounts($selectedBranch);

        // SAAS-BILLING-WHATSAPP-1 — paise ki do alag cheezein, jaan boojh kar alag.
        //
        // "Dena hai" = jo invoice jari ho chuka aur baqi hai. "Ban raha hai" = is mahine ka chalta
        // hua WhatsApp kharcha, jo abhi DRAFT hai aur dena nahi. Dono ko aik jaisa dikhana logon ko
        // ya ghalat wali ki adaegi karwata hai ya be-waja ghabrata hai.
        $billing = $this->billingSummary();

        // DASHBOARD-CARDS-WHEN-USED-1 (owner, 2 Nov): Tax and Expiry only where they mean something — the same rule as
        // Service Charge and Tips below them. Tax: a branch charges tax, or tax was taken / sits on an open bill today.
        // Expiry: the business tracks expiry (a product or a stock batch carries it), or an alert exists.
        $showTax = Branch::where('status', 'active')->where('is_tax_enabled', true)->exists()
            || (float) ($today['total_tax'] ?? 0) > 0 || (float) ($openBills->tax ?? 0) > 0;
        $showExpiry = $expiryCount > 0
            || \App\Models\Tenant\Product::where('has_expiry', true)->exists()
            || InventoryBatch::whereNotNull('expiry_date')->exists();

        return view('tenant.dashboard', compact(
            'branches', 'selectedBranch', 'today',
            'cashToday', 'cardToday', 'openShifts', 'failedPrints',
            'lowStockCount', 'expiryCount', 'topProducts', 'categoriesToday', 'salesWindowRows', 'salesWindowKeys', 'windowDays',
            'todayBusinessDate', 'openBills',
            'cateringCalendar', 'cateringKpis', 'cateringNextSeven',
            'maySeeAmounts', 'billing', 'showTax', 'showExpiry'
        ));
    }

    /**
     * Agla bill kis din banega — tenant ke apne `invoice_day` se.
     *
     * Jis mahine me wo din aa chuka, agla mahina. 31 wala din chhote mahine me us ke aakhri din par
     * chala jata hai, warna February me us tenant ka din aata hi nahi.
     */
    private function nextInvoiceDate(int $tenantId): ?string
    {
        $day = (int) (\App\Models\Master\Subscription::where('tenant_id', $tenantId)->value('invoice_day') ?? 0);
        if ($day < 1) {
            return null;
        }

        $now = \Carbon\CarbonImmutable::now(app('tenant')->timezone ?: config('app.timezone'));
        $month = $now->day >= $day ? $now->addMonthNoOverflow() : $now;

        return $month->day(min($day, $month->endOfMonth()->day))->format('d M Y');
    }

    /**     * Platform ke paise: kya dena hai, aur kya ban raha hai.
     *
     * Master connection par, kyunke ye Bingoo ka tenant se hisaab hai, tenant ka apna karobar nahi.
     * Nakami nigal li jati hai: ye dashboard har roz har user ke saamne khulta hai, aur billing ke
     * aik sawal par poora safha gira dena us se kahin bura hai ke ye khana na dikhe.
     *
     * @return array<string, mixed>
     */
    private function billingSummary(): array
    {
        $empty = ['due' => 0.0, 'dueCount' => 0, 'accruing' => 0.0, 'accruingMessages' => 0,
            'accruingWhatsApp' => 0.0, 'accruingWebsite' => 0.0, 'accruingOrders' => 0,
            'invoices' => [], 'total' => 0.0, 'accruingPeriod' => null];

        try {
            if (! app()->bound('tenant')) {
                return $empty;
            }
            $tenantId = app('tenant')->id;

            $due = \App\Models\Master\SubscriptionInvoice::where('tenant_id', $tenantId)
                ->whereIn('status', ['issued', 'partially_paid', 'overdue'])
                ->where('balance_amount', '>', 0);

            // BILLING-TENANT-CYCLE-1 — chalta hua bill ab KHULI rows se nikalta hai, kisi draft
            // invoice se nahi.
            //
            // Pehle WhatsApp ki apni `addon` invoice banti thi aur ye khana us ka total parhta tha.
            // Ab wo invoice banti hi nahi: usage mahana invoice ka hissa hai. To "ab tak kitna bana"
            // ka jawab wohi rows hain jo abhi KISI invoice se bandhi nahi.
            //
            // Is ka aik acha asar ye bhi hai ke cycle ke din ye khana APNE AAP sifar ho jata hai —
            // us lamhe sab rows invoice se bandh jati hain. Koi alag reset chalana nahi paRta.
            $openWa = \App\Models\Master\WhatsAppMessage::where('tenant_id', $tenantId)->whereNull('invoice_id');
            $openWeb = \App\Models\Master\WebsiteOrderCharge::where('tenant_id', $tenantId)->whereNull('invoice_id');

            $waAmount = round((float) (clone $openWa)->sum('rate_charged'), 2);
            $webAmount2 = round((float) (clone $openWeb)->sum('amount'), 2);


            // DASHBOARD-BILLING-ONE-BOX-1 — khud invoice ki satrein, taake modal un ko dikha sake.
            // Dashboard par sirf AIK aankRa hai (kul); kya kya mila kar wo bana, wo khulne par nazar
            // aata hai. Sirf jama likh dena aur tafseel na dena wo soorat hai jahan log raqam par
            // bharosa nahi karte aur phone uthate hain.
            $rows = (clone $due)->orderBy('due_date')->get()->map(fn ($i) => [
                'no' => $i->invoice_no,
                'type' => $i->invoice_type,
                'period' => $i->period_start && $i->period_end
                    ? \Carbon\CarbonImmutable::parse($i->period_start)->format('d M').' – '
                        .\Carbon\CarbonImmutable::parse($i->period_end)->format('d M Y')
                    : null,
                'due_date' => $i->due_date ? \Carbon\CarbonImmutable::parse($i->due_date)->format('d M Y') : null,
                'overdue' => $i->due_date && \Carbon\CarbonImmutable::parse($i->due_date)->isPast(),
                'balance' => (float) $i->balance_amount,
                'url' => url('/billing/invoices/'.$i->id),
            ])->all();

            $dueTotal = (float) (clone $due)->sum('balance_amount');
            $accruingTotal = round($waAmount + $webAmount2, 2);

            return [
                'due' => $dueTotal,
                'dueCount' => (int) (clone $due)->count(),
                'invoices' => $rows,
                // Kul = jo abhi dena hai + jo is mahine ban raha hai. Dono aik hi number me jama
                // hote hain kyunke malik ne yehi maanga, magar modal me ye DO alag hisson me rehte
                // hain — accruing abhi qabil-e-adaegi nahi, aur us par "due" likhna ghalat hota.
                // Card par sirf DENA HAI. Chalta hua bill apne alag khane me hai — malik ne kaha
                // "jaise pehle alag box aa raha tha wo bilkul theek tha". Dono ko jama kar dena us
                // cheez ko "due" dikhata hai jo abhi maangi hi nahi gayi.
                'total' => $dueTotal,
                // Agla bill kis din banega — tenant ka apna din. Ye khana isi din sifar hoga, aur
                // likh dena behtar hai: warna log poochhte hain ke ye raqam kab maangi jayegi.
                'accruingPeriod' => $this->nextInvoiceDate($tenantId),
                'accruing' => $accruingTotal,
                'accruingMessages' => (int) (clone $openWa)->count(),
                'accruingWhatsApp' => $waAmount,
                'accruingWebsite' => $webAmount2,
                'accruingOrders' => (int) (clone $openWeb)->where('kind', 'sale')->count(),
            ];
        } catch (\Throwable $e) {
            report($e);

            return $empty;
        }
    }
}
