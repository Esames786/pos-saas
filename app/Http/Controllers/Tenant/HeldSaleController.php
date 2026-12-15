<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Customer;
use App\Models\Tenant\DeliveryChannel;
use App\Models\Tenant\DeliveryRider;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductVariant;
use App\Models\Tenant\RestaurantTable;
use App\Models\Tenant\RestaurantTableSession;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Terminal;
use App\Services\Sales\SalesTotalsService;
use App\Services\Sales\KotCancellationService;
use App\Services\Sales\ShiftService;
use App\Services\Security\UserDataScope;
use App\Exceptions\ShiftException;
use App\Support\TenantClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HeldSaleController extends Controller
{
    public function index(Request $request)
    {
        $query = SalesOrder::with(['branch', 'customer', 'restaurantTable', 'restaurantWaiter'])
            ->where('status', 'held')
            ->orderByDesc('updated_at');
        app(UserDataScope::class)->applyToSales($query, auth('tenant')->user());

        if ($request->filled('table_session_id')) {
            $query->where('restaurant_table_session_id', $request->table_session_id);
        }

        $heldSales = $query->paginate(25);

        return view('tenant.held-sales.index', compact('heldSales'));
    }

    /** AJAX: list held sales for a branch (used by POS modal) */
    public function ajaxList(Request $request)
    {
        $branchId = $request->integer('branch_id');
        if ($branchId) {
            app(UserDataScope::class)->assertPosSelection(auth('tenant')->user(), $branchId, null);
        }

        // Same rule as Recent Orders: an operator only ever sees the order types he may run.
        $allowedTypes = auth("tenant")->user()?->effectiveAllowedOrderTypes() ?? [];
        $filterType = (string) $request->input('order_type', '');

        $sales = SalesOrder::with(['customer', 'lines', 'restaurantWaiter', 'restaurantTable',
                                   'deliveryChannel', 'deliveryRider'])
            ->where('status', 'held')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($allowedTypes, fn ($q) => $q->whereIn('order_type', $allowedTypes))
            ->when($filterType !== '' && in_array($filterType, $allowedTypes, true),
                fn ($q) => $q->where('order_type', $filterType))
            ->tap(fn ($query) => app(UserDataScope::class)->applyToSales($query, auth('tenant')->user()))
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get();

        return response()->json([
            'sales' => $sales->map(fn ($s) => [
                'id'                          => $s->id,
                'sale_no'                     => $s->sale_no,
                'is_draft'                    => (bool) $s->is_draft,
                'order_type'                  => $s->order_type,
                'branch_id'                   => (int) $s->branch_id,
                'terminal_id'                 => $s->terminal_id,
                'restaurant_table_session_id' => $s->restaurant_table_session_id,
                'restaurant_table_id'         => $s->restaurant_table_id,
                'delivery_channel_id'         => $s->delivery_channel_id,
                'delivery_rider_id'           => $s->delivery_rider_id,
                // List display: which channel took the order, and who is carrying it. An
                // aggregator carries its own — the rider column stays empty there on purpose.
                'delivery_channel'            => $s->deliveryChannel?->name,
                'delivery_channel_type'       => $s->deliveryChannel?->type,
                'delivery_rider'              => $s->deliveryRider?->name,
                'delivery_address'            => $s->delivery_address,
                'delivery_charge_amount'      => (float) $s->delivery_charge_amount,
                'vehicle_number'              => $s->vehicle_number,
                // Recall + list display: the attached waiter and dine-in table.
                'restaurant_waiter_id'        => $s->restaurant_waiter_id,
                'waiter'                      => $s->restaurantWaiter?->name,
                'table'                       => $s->restaurantTable?->table_no,
                'discount_type'               => $s->discount_type,
                'discount_value'              => (float) $s->discount_value,
                'customer'                    => $s->customer_name ?: $s->customer?->name ?: 'Walk-in',
                // CUSTOMER-UX-1: recall must restore the attached customer (chip + hidden fields).
                'customer_id'                 => $s->customer_id,
                'customer_name'               => $s->customer_name ?: $s->customer?->name,
                'customer_phone'              => $s->customer_phone ?: $s->customer?->phone,
                'total'                       => number_format($s->grand_total, 2),
                'items'                       => $s->lines->count(),
                'time'                        => $s->created_at->diffForHumans(),
                'notes'                       => $s->notes,
                'lines'                       => $s->lines->map(fn ($l) => [
                    'id'                 => (int) $l->id,
                    'product_id'         => (int) $l->product_id,
                    'product_variant_id' => $l->product_variant_id ? (int) $l->product_variant_id : null,
                    'parent_sales_order_line_id' => $l->parent_sales_order_line_id ? (int) $l->parent_sales_order_line_id : null,
                    'line_kind'          => $l->line_kind ?? 'standard',
                    'combo_id'           => $l->combo_id ? (int) $l->combo_id : null,
                    'quantity'           => (float) $l->quantity,
                    'unit_price'         => (float) $l->unit_price,
                    'discount_amount'    => (float) $l->discount_amount,
                    'tax_amount'         => (float) $l->tax_amount,
                    'line_total'         => (float) $l->line_total,
                    'product_name'       => $l->product_name,
                    'variant_name'       => $l->variant_name,
                    'unit_code'          => $l->unit_code,
                    'modifiers'          => $l->modifiers ?? [],
                    'kot_sent'           => (bool) $l->kot_sent,
                    'kot_sent_quantity'  => (float) ($l->kot_sent_quantity ?? 0),
                    'kitchen_note'       => $l->kitchen_note,
                    // MEDICAL-COUNTER-1: a recalled pack line comes back as the same pack and batch.
                    'pack_unit_id'       => $l->pack_unit_id ? (int) $l->pack_unit_id : null,
                    'pack_factor'        => $l->pack_factor ? (int) $l->pack_factor : null,
                'pack_size'          => \App\Support\CounterPacks::sizeOf($l) ?: null,
                // UNITS-PACKS F2: a line typed as "250 g" comes back as 250 g.
                'entered_quantity'   => $l->entered_quantity !== null ? (float) $l->entered_quantity : null,
                'entered_unit_code'  => $l->entered_unit_code ?? null,
                    'inventory_batch_id' => $l->inventory_batch_id ? (int) $l->inventory_batch_id : null,
                ])->values(),
            ]),
        ]);
    }

    /** AJAX: tables for branch (used by Change Order modal — auto-creates session on hold) */
    public function ajaxTableSessions(Request $request)
    {
        $branchId = $request->integer('branch_id');
        $scope = app(UserDataScope::class);
        if ($branchId) {
            $scope->assertPosSelection(auth('tenant')->user(), $branchId, null);
        }

        $tables = RestaurantTable::with(['openSession.waiter', 'floor'])
            ->where('status', 'active')
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when(! $branchId && $scope->hasBranchAssignments(auth('tenant')->user()),
                fn ($q) => $q->whereIn('branch_id', $scope->branchIds(auth('tenant')->user())))
            ->orderBy('table_no')
            ->limit(100)
            ->get();

        return response()->json([
            'sessions' => $tables->map(fn ($t) => [
                'table_id'   => $t->id,
                'session_id' => $t->openSession?->id,
                'label'      => 'Table ' . $t->table_no
                              . ($t->floor ? ' — ' . $t->floor->name : '')
                              . ($t->name && $t->name !== $t->table_no ? ' (' . $t->name . ')' : ''),
                'waiter'     => $t->openSession?->waiter?->name,
                'has_session' => !is_null($t->openSession),
            ])->values()->all(),
        ]);
    }

    /** AJAX: open held orders for a specific table session */
    public function tableSessionOpenOrders(RestaurantTableSession $restaurantTableSession)
    {
        app(UserDataScope::class)->assertPosSelection(
            auth('tenant')->user(),
            (int) $restaurantTableSession->branch_id,
            null
        );
        $restaurantTableSession->loadMissing(['table', 'waiter']);

        $orders = SalesOrder::with(['lines'])
            ->where('restaurant_table_session_id', $restaurantTableSession->id)
            ->where('status', 'held')
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'ok'               => true,
            'table_session_id' => $restaurantTableSession->id,
            'branch_id'        => $restaurantTableSession->branch_id,
            // Session detail lets the POS paint the session bar in place when continuing.
            'session'          => $this->sessionPayload($restaurantTableSession),
            // Full line payload lets the POS recall an order client-side (no reload).
            'orders'           => $orders->map(fn ($sale) => $this->openOrderPayload($sale, $restaurantTableSession))->values(),
        ]);
    }

    private function sessionPayload(RestaurantTableSession $session): array
    {
        $session->loadMissing(['salesOrders' => fn ($query) => $query->whereIn('status', ['held', 'paid'])]);

        return [
            'id'          => (int) $session->id,
            'session_no'  => $session->session_no,
            'table_id'    => (int) $session->restaurant_table_id,
            'table_no'    => $session->table?->table_no,
            'waiter_name' => $session->waiter?->name,
            'guest_count' => $session->guest_count,
            'status'      => $session->status,
            'branch_id'   => (int) $session->branch_id,
            'open_check'  => (float) $session->salesOrders->where('status', 'held')->sum('grand_total'),
        ];
    }

    private function openOrderPayload(SalesOrder $sale, RestaurantTableSession $session): array
    {
        return [
            'id'                          => (int) $sale->id,
            'sale_no'                     => $sale->sale_no,
            'order_type'                  => $sale->order_type,
            'terminal_id'                 => $sale->terminal_id,
            'restaurant_table_session_id' => $sale->restaurant_table_session_id,
            'restaurant_table_id'         => $sale->restaurant_table_id,
            'grand_total'                 => (float) $sale->grand_total,
            'grand_total_formatted'       => number_format((float) $sale->grand_total, 2),
            'items_count'                 => $sale->lines->count(),
            'created_at'                  => $sale->created_at?->format('d M Y H:i'),
            'updated_at'                  => $sale->updated_at?->diffForHumans(),
            'recall_url'                  => url('/pos?held_sale_id=' . $sale->id
                . '&table_session_id=' . $session->id
                . '&mode=dine_in&branch_id=' . $session->branch_id),
            'lines'                       => $sale->lines->map(fn ($l) => [
                'id'                 => (int) $l->id,
                'product_id'         => (int) $l->product_id,
                'product_variant_id' => $l->product_variant_id ? (int) $l->product_variant_id : null,
                'parent_sales_order_line_id' => $l->parent_sales_order_line_id ? (int) $l->parent_sales_order_line_id : null,
                'line_kind'          => $l->line_kind ?? 'standard',
                'combo_id'           => $l->combo_id ? (int) $l->combo_id : null,
                'quantity'           => (float) $l->quantity,
                'unit_price'         => (float) $l->unit_price,
                'discount_amount'    => (float) $l->discount_amount,
                'tax_amount'         => (float) $l->tax_amount,
                'line_total'         => (float) $l->line_total,
                'product_name'       => $l->product_name,
                'variant_name'       => $l->variant_name,
                'unit_code'          => $l->unit_code,
                'modifiers'          => $l->modifiers ?? [],
                'kot_sent'           => (bool) $l->kot_sent,
                'kot_sent_quantity'  => (float) ($l->kot_sent_quantity ?? 0),
                'kitchen_note'       => $l->kitchen_note,
                'pack_unit_id'       => $l->pack_unit_id ? (int) $l->pack_unit_id : null,
                'pack_factor'        => $l->pack_factor ? (int) $l->pack_factor : null,
                'pack_size'          => \App\Support\CounterPacks::sizeOf($l) ?: null,
                // UNITS-PACKS F2: a line typed as "250 g" comes back as 250 g.
                'entered_quantity'   => $l->entered_quantity !== null ? (float) $l->entered_quantity : null,
                'entered_unit_code'  => $l->entered_unit_code ?? null,
                'inventory_batch_id' => $l->inventory_batch_id ? (int) $l->inventory_batch_id : null,
            ])->values(),
        ];
    }

    public function create()
    {
        $branches      = Branch::where('status', 'active')->orderBy('name')->get();
        $terminals     = Terminal::orderBy('name')->get();
        $customers     = Customer::where('status', 'active')->orderBy('name')->get();
        $products      = Product::with(['barcodes', 'variants', 'branchPrices'])
            ->where('status', 'active')
            ->orderBy('name')
            ->get();
        $tableSessions = RestaurantTableSession::with(['table.floor', 'waiter'])
            ->where('status', 'open')
            ->orderByDesc('opened_at')
            ->get();

        return view('tenant.held-sales.create', compact(
            'branches', 'terminals', 'customers', 'products', 'tableSessions'
        ));
    }

    public function store(Request $request, SalesTotalsService $totalsService, KotCancellationService $cancellationService)
    {
        $data = $request->validate([
            'held_sale_id'                => 'nullable|exists:sales_orders,id',
            'branch_id'                   => 'required|exists:branches,id',
            'terminal_id'                 => 'nullable|exists:terminals,id',
            'order_type'                  => 'required|in:quick_sale,takeaway,dine_in,delivery',
            'delivery_channel_id'         => 'nullable|exists:delivery_channels,id',
            'delivery_rider_id'           => 'nullable|exists:delivery_riders,id',
            'delivery_address'            => 'nullable|string|max:500',
            'delivery_charge_amount'      => 'nullable|numeric|min:0|max:99999',
            // Quick Sale requires a vehicle number AND a waiter (drive-through attribution); takeaway
            // no longer captures a vehicle at all. required_if fires only for quick_sale.
            'vehicle_number'              => 'nullable|string|max:50|required_if:order_type,quick_sale',
            'restaurant_waiter_id'        => 'nullable|integer|exists:restaurant_waiters,id|required_if:order_type,quick_sale',
            'restaurant_table_session_id' => 'nullable|exists:restaurant_table_sessions,id',
            'restaurant_table_id'         => 'nullable|exists:restaurant_tables,id',
            'customer_id'                 => 'nullable|exists:customers,id',
            'customer_name'               => 'nullable|string|max:200',
            'customer_phone'              => 'nullable|string|max:50',
            'customer_email'              => 'nullable|email',
            'discount_type'               => 'required|in:none,fixed,percent',
            'discount_value'              => 'nullable|numeric|min:0',
            'promo_code'                  => 'nullable|string|max:50',
            'notes'                       => 'nullable|string',
            'lines'                       => 'required|array|min:1',
            'lines.*.product_id'          => 'required_with:lines.*.quantity|nullable|exists:products,id',
            'lines.*.sales_order_line_id' => 'nullable|integer',
            'lines.*.product_variant_id'  => 'nullable|exists:product_variants,id',
            'lines.*.client_line_key'      => 'nullable|string|max:120',
            'lines.*.parent_client_line_key' => 'nullable|string|max:120',
            'lines.*.line_kind'            => 'nullable|in:standard,combo_header,component,modifier',
            'lines.*.combo_id'             => 'nullable|exists:combos,id',
            'lines.*.line_name'            => 'nullable|string|max:190',
            'lines.*.quantity'            => 'nullable|numeric|min:0.001',
            'lines.*.unit_price'          => 'nullable|numeric|min:0',
            'lines.*.modifiers'           => 'nullable|string',
            // ITEM-NOTE-1: the cashier's typed instruction for this item.
            'lines.*.kitchen_note'        => 'nullable|string|max:'.\App\Support\ItemNote::MAX,
            // MEDICAL-COUNTER-1: the pack a line is sold in.
            'lines.*.pack_unit_id'        => 'nullable|integer',
            'lines.*.entered_quantity'    => 'nullable|numeric|min:0',
            'lines.*.entered_unit_code'   => 'nullable|string|max:10',
            'lines.*.inventory_batch_id'  => 'nullable|integer',
            'void_items'                  => 'nullable|array',
            'void_items.*.old_line_id'    => 'nullable|integer',
            'void_items.*.reason_id'      => 'required_with:void_items.*.old_line_id|exists:void_reasons,id',
            'void_items.*.quantity'       => 'required_with:void_items.*.old_line_id|numeric|gt:0',
            'void_items.*.manager_approval_id' => 'nullable|exists:manager_approvals,id',
            'void_items.*.product_name'   => 'nullable|string',
            'create_separate_order'       => 'nullable|boolean',
            // POS-DRAFT-1: park this held sale as a draft (the frontend then skips the KOT send).
            // A normal Hold posts false and clears the flag, printing the KOT as before.
            'save_as_draft'               => 'nullable|boolean',
        ]);

        // The order stays a normal held sale; is_draft only marks it for display + the skip-KOT
        // decision. Every save (draft OR hold) writes the current intent, so a Hold clears a draft.
        $isDraft = (bool) ($data['save_as_draft'] ?? false);

        $data = $this->validateDeliveryAttribution($data);
        // W2-B: the same quantity rules as a paid sale, so a held line can never hold what the sale would refuse.
        if (isset($data['lines']) && is_array($data['lines'])) {
            $data['lines'] = \App\Support\LineQuantity::prepareSaleLines($data['lines']);
        }

        if (($data['discount_type'] ?? 'none') !== 'none' || (float) ($data['discount_value'] ?? 0) > 0) {
            throw ValidationException::withMessages([
                'discount_value' => 'Manual discounts are applied with manager approval when taking payment, not while holding an order.',
            ]);
        }

        if (!auth('tenant')->user()?->allowsOrderType($data['order_type'])) {
            abort(403, 'Your account is not allowed to use this order type.');
        }

        app(\App\Services\Security\UserDataScope::class)->assertPosSelection(
            auth('tenant')->user(),
            (int) $data['branch_id'],
            ! empty($data['terminal_id']) ? (int) $data['terminal_id'] : null
        );
        if (! empty($data['held_sale_id'])) {
            $held = SalesOrder::where('status', 'held')->findOrFail((int) $data['held_sale_id']);
            abort_unless((int) $held->branch_id === (int) $data['branch_id'], 422, 'The recalled order belongs to another branch.');
            abort_if(app(UserDataScope::class)->deniesSale(auth('tenant')->user(), $held), 403);
        }

        // BRANCH-OPERATING-MODE-1: block cloud held-sale mutation for an active Local POS branch.
        app(\App\Services\Edge\BranchOperatingModeService::class)
            ->assertSaleMutationAllowed(\App\Models\Tenant\Branch::findOrFail($data['branch_id']));

        // SHIFT-TIMEZONE-BUSINESS-DATE-HARDEN-1: holding an order requires an open shift (universal,
        // no requires_shift bypass). The AUTHORITATIVE check is a row-locked re-validation INSIDE the
        // transaction (lockOpenShiftForTerminal, below) so a concurrent close cannot race between
        // check and write. ShiftException is caught around the transaction and returned as a clean
        // 422 (never a rolled-back 500).
        $terminal = !empty($data['terminal_id']) ? Terminal::find($data['terminal_id']) : null;

        // Same rule as a paid sale: a product chosen with a blank/zero quantity is an error, not a
        // line to drop quietly. Removing an item from a held order omits the line entirely.
        foreach ($data['lines'] ?? [] as $line) {
            if (! empty($line['product_id']) && (float) ($line['quantity'] ?? 0) <= 0) {
                throw ValidationException::withMessages([
                    'lines' => 'Every item needs a quantity greater than zero. Remove the item instead of setting it to zero.',
                ]);
            }
        }

        $lines = collect($data['lines'])->filter(fn ($l) => !empty($l['product_id']) && !empty($l['quantity']));

        if ($lines->isEmpty()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'At least one product line is required.'], 422);
            }
            return back()->withErrors(['lines' => 'At least one product line is required.'])->withInput();
        }

        $productsById = Product::whereIn('id', $lines->pluck('product_id')->filter()->unique())
            ->get(['id', 'category_id'])
            ->keyBy('id');

        // Build resolved lines for totals calculation (held sales use submitted prices)
        $resolvedLines = $lines->map(fn ($l) => [
            'product_id'      => (int) ($l['product_id'] ?? 0),
            'category_id'     => (int) ($productsById->get((int) ($l['product_id'] ?? 0))?->category_id ?? 0),
            'quantity'        => (float) ($l['quantity'] ?? 0),
            'unit_price'      => (float) ($l['unit_price'] ?? 0),
            'discount_amount' => 0,
            'tax_amount'      => 0,
        ])->values()->toArray();

        // Tip is always 0 on held sales — only applied at payment time. Delivery charge mirrors the
        // Review & Pay path (SalesOrderController): a locked branch uses its default, otherwise the
        // entered value; anything but a non-table delivery order is 0. Held sales previously omitted
        // this argument, so the charge silently dropped to 0 at hold time.
        $chargeBranch = \App\Models\Tenant\Branch::find((int) $data['branch_id']);
        $totals = $totalsService->calculate(
            resolvedLines: $resolvedLines,
            discountType:  $data['discount_type'],
            discountValue: (float) ($data['discount_value'] ?? 0),
            branchId:      (int) $data['branch_id'],
            orderType:     $data['order_type'],
            promoCode:     $data['promo_code'] ?? null,
            tipAmount:     0,
            deliveryCharge: ($data['order_type'] === 'delivery' && empty($data['restaurant_table_session_id']))
                ? ($chargeBranch && $chargeBranch->delivery_charge_locked
                    ? (float) $chargeBranch->default_delivery_charge
                    : (float) ($data['delivery_charge_amount'] ?? 0))
                : 0,
        );

        try {
        return DB::connection('tenant')->transaction(function () use (
            $request,
            $data,
            $lines,
            $totals,
            $cancellationService,
            $terminal,
            $isDraft,
        ) {

        // HARDEN-1: lock the open shift FIRST (before table-session / held-order locks) so all POS
        // writes acquire locks in a consistent order (shift -> record) and this can never commit
        // against a shift that a concurrent request has just closed.
        $shift = app(ShiftService::class)->lockOpenShiftForTerminal($terminal);

        $tableSession = null;
        if (!empty($data['restaurant_table_session_id'])) {
            // ⚠️ Status ki shart yahan LAZMI hai — wohi jo 6 satar neeche doosre branch me hai.
            // Iske baghair BAND session par bill hold ho jata tha aur phir KABHI pay nahi hota,
            // kyunke Pay ka raasta khuli session maangta hai. Kashif Food, 12 Sep 2026: session
            // 22:08:03 par band hui, bill 22:08:28 par us se chipak gaya, Rs 2,465 phans gaye.
            // Validation is ko nahi rok sakti — rule `exists:` hai, aur band session bhi "mojood" hai.
            // docs/plans/held-sale-dead-session-2026-09-12.md
            $tableSession = RestaurantTableSession::with('table')
                ->where('branch_id', $data['branch_id'])
                ->whereIn('status', ['open', 'bill_requested'])
                ->lockForUpdate()
                ->find($data['restaurant_table_session_id']);

            if (! $tableSession) {
                // Yahan CHUP-CHAAP us table ki maujooda khuli session par switch MAT karna: wahan
                // naye mehmaan baithe ho sakte hain aur do alag customers ka bill ek check me mil
                // jayega — ye masle se bura hoga. Saaf inkaar karo; cashier table dobara khol kar
                // 10 second me save kar lega.
                throw ValidationException::withMessages([
                    'restaurant_table_session_id' =>
                        'This table session is closed. Reopen the table or pick another one, then save the order.',
                ]);
            }

            $data['order_type'] = 'dine_in';
        } elseif (!empty($data['restaurant_table_id'])) {
            $tableSession = RestaurantTableSession::with('table')
                ->where('branch_id', $data['branch_id'])
                ->where('restaurant_table_id', $data['restaurant_table_id'])
                ->whereIn('status', ['open', 'bill_requested'])
                ->lockForUpdate()
                ->latest('opened_at')
                ->first();

            if (!$tableSession) {
                $tableSession = RestaurantTableSession::create([
                    'session_no'          => 'SES-' . now()->format('YmdHis') . '-' . random_int(100, 999),
                    'branch_id'           => $data['branch_id'],
                    'restaurant_table_id' => $data['restaurant_table_id'],
                    'opened_by_user_id'   => Auth::id(),
                    // Anchor the check to the shift that opened it; its business_date rides every
                    // round and never rolls over at midnight.
                    'opened_shift_id'     => $shift->id,
                    'business_date'       => $shift->business_date->toDateString(),
                    'status'              => 'open',
                    'opened_at'           => now(),
                ]);
                $tableSession->load('table');
            }

            $data['order_type'] = 'dine_in';
        }

        if ($data['order_type'] === 'dine_in' && !$tableSession) {
            throw ValidationException::withMessages([
                'restaurant_table_session_id' => 'Select an open table before saving a dine-in order.',
            ]);
        }
        if ($tableSession && !auth('tenant')->user()?->allowsOrderType('dine_in')) {
            abort(403, 'Your account is not allowed to use Dine In orders.');
        }

        // Business date for this round: an existing open check keeps its OWN business date (Add
        // Round never rolls it forward); a fresh check/quick hold inherits the current shift's.
        $businessDate = ($tableSession && $tableSession->business_date)
            ? $tableSession->business_date->toDateString()
            : $shift->business_date->toDateString();

        // Guard: prevent accidental duplicate held sales on the same table session
        // A table has one cashier-facing open check. Additional kitchen rounds
        // update that check; split billing remains the explicit separation flow.
        $createSeparateOrder = false;

        if ($tableSession && empty($data['held_sale_id']) && !$createSeparateOrder) {
            $openOrders = $this->tableOpenOrdersPayload($tableSession);

            if ($openOrders->isNotEmpty()) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'ok'               => false,
                        'code'             => 'TABLE_HAS_OPEN_ORDERS',
                        'message'          => 'This table already has an open check. Continue it to add the next round.',
                        'table_session_id' => $tableSession->id,
                        'branch_id'        => $tableSession->branch_id,
                        'session'          => $this->sessionPayload($tableSession->loadMissing(['table', 'waiter'])),
                        'orders'           => $openOrders,
                    ], 409);
                }

                return redirect(url('/restaurant/table-sessions/' . $tableSession->id . '/bill-preview'))
                    ->withErrors(['table' => 'This table already has an open check. Continue it to add the next round.']);
            }
        }

        $kotSentKeys = [];
        $kotSentByLineId = [];
        $cancellationBatch = null;

        if (!empty($data['held_sale_id'])) {
            $sale = SalesOrder::where('status', 'held')
                ->lockForUpdate()
                ->findOrFail($data['held_sale_id']);

            if ((int) $sale->branch_id !== (int) $data['branch_id']) {
                throw ValidationException::withMessages([
                    'branch_id' => 'A recalled order cannot be moved to another branch.',
                ]);
            }

            // MOVE-TABLE-CART-1: a held bill stays where it was made. The POS locks the order type and
            // table once a bill is held, so a save that names ANOTHER table session can only be a stale
            // cart. 22 Oct, Kashif Food: after Move Table the cart still held a car's quick sale, and the
            // next Hold re-homed it onto table 32 next to that table's own bill. Moving or merging tables
            // keeps or rewrites the bill's own session, so those never trip this.
            if ($tableSession && (int) $sale->restaurant_table_session_id !== (int) $tableSession->id) {
                $here = 'Table ' . ($tableSession->table?->table_no ?? $tableSession->restaurant_table_id);
                $there = $sale->restaurant_table_session_id
                    ? 'belongs to Table ' . (RestaurantTable::find($sale->restaurant_table_id)?->table_no ?? $sale->restaurant_table_id)
                    : 'is a ' . (['quick_sale' => 'Quick Sale', 'takeaway' => 'Takeaway', 'delivery' => 'Delivery'][$sale->order_type] ?? 'separate') . ' bill';
                throw ValidationException::withMessages([
                    'held_sale_id' => "Bill {$sale->sale_no} {$there}, not {$here}. Nothing was saved. "
                        . "Press Add Round, then add the items for {$here} again.",
                ]);
            }

            $existingLines = $sale->lines()->get()->keyBy('id');
            $providedLineIds = $lines->pluck('sales_order_line_id')->filter()->map(fn ($id) => (int) $id)->unique();
            $foreignLineIds = $providedLineIds->diff($existingLines->keys()->map(fn ($id) => (int) $id));
            if ($foreignLineIds->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'lines' => 'One or more recalled line references do not belong to this order.',
                ]);
            }
            $submittedQuantities = $lines
                ->filter(fn ($line) => !empty($line['sales_order_line_id']))
                ->mapWithKeys(fn ($line) => [(int) $line['sales_order_line_id'] => (float) $line['quantity']]);
            $voidItems = collect($data['void_items'] ?? [])->keyBy(fn ($item) => (int) ($item['old_line_id'] ?? 0));
            $detectedCancellations = [];

            foreach ($existingLines as $existingLine) {
                $sentQuantity = (float) $existingLine->kot_sent_quantity;
                if ($sentQuantity <= 0) {
                    continue;
                }

                $newQuantity = (float) $submittedQuantities->get($existingLine->id, 0);
                $cancelQuantity = max($sentQuantity - min($newQuantity, $sentQuantity), 0);
                if ($cancelQuantity <= 0) {
                    continue;
                }

                $voidItem = $voidItems->get($existingLine->id);
                if (!$voidItem || abs((float) $voidItem['quantity'] - $cancelQuantity) > 0.000001) {
                    throw ValidationException::withMessages([
                        'lines' => "A reason and exact cancellation quantity are required for {$existingLine->product_name} because it was sent to kitchen.",
                    ]);
                }

                $detectedCancellations[] = [
                    'line_id' => $existingLine->id,
                    'quantity' => $cancelQuantity,
                    'reason_id' => (int) $voidItem['reason_id'],
                    'manager_approval_id' => !empty($voidItem['manager_approval_id']) ? (int) $voidItem['manager_approval_id'] : null,
                ];
            }

            $cancellationResult = $cancellationService->recordLineCancellations(
                $sale,
                $detectedCancellations,
                (int) auth('tenant')->id(),
                // RECALL-REPRINT-TERMINAL-2: void at the counter the operator is standing at.
                app(UserDataScope::class)->operatorTerminalId(auth('tenant')->user(), $request->input('terminal_id')),
            );
            $cancellationBatch = $cancellationResult['batch'] ?? null;

            // BUG-014 FIX: include line_kind in the KOT key so a standalone product
            // and the same product appearing as a combo component never share a key
            // and incorrectly inherit each other's kot_sent status.
            //
            // KOT-SENT-POOL-1: the key holds a POOL that new lines draw down, never a per-line
            // stamp every matching line may take in full.
            //
            // Saving a held order deletes and re-creates its lines, so a line the POS could not
            // identify by id falls back to this key. Handing each such line the whole sent quantity
            // meant that ADDING a second helping of something already sent was born "already sent"
            // — delta zero, no KOT, and the kitchen never heard about food the customer is charged
            // for. Two identical sent lines also collapsed here, because mapWithKeys overwrites.
            //
            // So: SUM per key on the way in, and (below) let each line take only what it needs and
            // leave the rest for the next one.
            //
            // KOT-SENT-POOL-2: and the two halves must share ONE ledger. A line the POS names by id
            // takes its quantity from $kotSentByLineId — but it also has to come OUT of the pool,
            // or the pool still holds the full amount when the next, unnamed line reaches it and
            // hands the same quantity out twice. That is exactly what POOL-1 set out to stop, and
            // it survived in the commonest shape of all: the old line comes back BY ID and the new
            // helping comes back with none. Kashif Food, bill HS-20260902191935-749 — a second
            // Singaporean Rice (Midnight) added to a running check was born already sent, printed
            // nothing, and the kitchen never heard about food the customer was charged for. Four
            // bills carried the gap between 30 Aug and 2 Sep; the money on each was correct, the
            // cooking was not.
            //
            // The draw-down happens BEFORE any line is created, so it cannot depend on the order
            // the POS happens to submit lines in.
            $kotSentKeys = [];
            $kotSentPoolByLineId = [];
            foreach ($sale->lines()
                ->where(fn ($q) => $q->where('kot_sent', true)->orWhere('kot_sent_quantity', '>', 0))
                ->get(['id', 'product_id', 'product_variant_id', 'quantity', 'kot_sent_quantity', 'line_kind', 'combo_id']) as $l) {
                $sentQty = (float) $l->kot_sent_quantity > 0
                    ? (float) $l->kot_sent_quantity
                    : (float) $l->quantity;
                $key = $l->product_id
                    . ':' . ($l->product_variant_id ?? 0)
                    . ':' . ($l->line_kind ?? 'standard')
                    . ':' . ($l->combo_id ?? 0);
                $kotSentKeys[$key] = ($kotSentKeys[$key] ?? 0) + $sentQty;
                $kotSentPoolByLineId[(int) $l->id] = ['key' => $key, 'quantity' => $sentQty];
            }

            $kotSentByLineId = $sale->lines()
                ->where('kot_sent_quantity', '>', 0)
                ->pluck('kot_sent_quantity', 'id')
                ->map(fn ($quantity) => (float) $quantity)
                ->all();

            // KOT-SENT-POOL-2: whatever a named line carries is already accounted for — take its
            // whole prior sent quantity out of the pool. The whole amount, not the part it keeps:
            // any quantity it gave up was cancelled just above, and cancelled food must not be
            // left lying in the pool for a new line to inherit.
            $drainedLineIds = [];
            foreach ($lines as $line) {
                $namedId = !empty($line['sales_order_line_id']) ? (int) $line['sales_order_line_id'] : null;
                if (! $namedId || ! isset($kotSentPoolByLineId[$namedId]) || isset($drainedLineIds[$namedId])) {
                    // Each existing line is drained ONCE, however many submitted rows name it: a POS
                    // that splits one line into two carries the same id on both, and draining twice
                    // would take another line's sent quantity out of the pool with it.
                    continue;
                }
                $drainedLineIds[$namedId] = true;
                $taken = $kotSentPoolByLineId[$namedId];
                $kotSentKeys[$taken['key']] = max(($kotSentKeys[$taken['key']] ?? 0) - $taken['quantity'], 0);
            }

            $sale->lines()->delete();
            $sale->update([
                'branch_id'                   => $data['branch_id'],
                // HELD-SALE-TERMINAL-STAMP-1: terminal_id is set ONCE, when the order is created,
                // and never rewritten on a later save.
                //
                // The update used to mirror the create and wrote every posted field back, so the
                // counter that saved LAST became the order's owner: a T4 floor order recalled and
                // saved at T2 moved into T2's sales, T2's shift and T2's daily closing. The terminal
                // records which counter TOOK the order — a fact about the order — not who last
                // touched it. RECALL-REPRINT-TERMINAL-1 already said as much ("the sale row is NEVER
                // re-stamped, so cash/shift/closing stay with the original terminal") and added a
                // print-time override precisely so this row would not have to move.
                //
                // Add Round keeps the order's original shift + business date (preserve if the held
                // order predates the shift columns).
                'shift_id'                    => $sale->shift_id ?? $shift->id,
                'business_date'               => $sale->business_date?->toDateString() ?? $businessDate,
                'order_type'                  => $data['order_type'],
                'delivery_channel_id'         => $data['order_type'] === 'delivery' ? ($data['delivery_channel_id'] ?? null) : null,
                'delivery_rider_id'           => $data['order_type'] === 'delivery' ? ($data['delivery_rider_id'] ?? null) : null,
                'delivery_address'            => $data['order_type'] === 'delivery' ? ($data['delivery_address'] ?? null) : null,
                'delivery_charge_amount'      => $totals['delivery_charge_amount'] ?? 0,
                'vehicle_number'              => $data['order_type'] === 'quick_sale' ? ($data['vehicle_number'] ?? null) : null,
                'customer_id'                 => $data['customer_id'] ?? null,
                'customer_name'               => $data['customer_name'] ?? null,
                'customer_phone'              => $data['customer_phone'] ?? null,
                'customer_email'              => $data['customer_email'] ?? null,
                'promotion_id'                => $totals['promotion_id'],
                'promo_code'                  => $totals['promo_code'],
                'subtotal'                    => $totals['subtotal'],
                'discount_type'               => $data['discount_type'],
                'discount_value'              => $data['discount_value'] ?? 0,
                'discount_amount'             => $totals['discount_amount'],
                'tax_amount'                  => $totals['tax_amount'],
                'service_charge_amount'       => $totals['service_charge_amount'],
                'tip_amount'                  => 0,
                'grand_total'                 => $totals['grand_total'],
                'is_draft'                    => $isDraft,
                'notes'                       => $data['notes'] ?? null,
                'restaurant_table_session_id' => $tableSession?->id ?? $sale->restaurant_table_session_id,
                'restaurant_table_id'         => $tableSession?->restaurant_table_id ?? $sale->restaurant_table_id,
                // Dine-in inherits the session's waiter; Quick Sale carries its own (posted) waiter.
                'restaurant_waiter_id'        => $tableSession?->restaurant_waiter_id
                    ?? ($data['order_type'] === 'quick_sale' ? ($data['restaurant_waiter_id'] ?? null) : $sale->restaurant_waiter_id),
            ]);
        } else {
            $saleNo = 'HS-' . now()->format('YmdHis') . '-' . random_int(100, 999);
            $sale = SalesOrder::create([
                'sale_no'                     => $saleNo,
                'branch_id'                   => $data['branch_id'],
                'terminal_id'                 => $data['terminal_id'] ?? null,
                'shift_id'                    => $shift->id,
                'business_date'               => $businessDate,
                'order_source'                => 'pos',
                'order_type'                  => $data['order_type'],
                'delivery_channel_id'         => $data['order_type'] === 'delivery' ? ($data['delivery_channel_id'] ?? null) : null,
                'delivery_rider_id'           => $data['order_type'] === 'delivery' ? ($data['delivery_rider_id'] ?? null) : null,
                'delivery_address'            => $data['order_type'] === 'delivery' ? ($data['delivery_address'] ?? null) : null,
                'delivery_charge_amount'      => $totals['delivery_charge_amount'] ?? 0,
                'vehicle_number'              => $data['order_type'] === 'quick_sale' ? ($data['vehicle_number'] ?? null) : null,
                'customer_id'                 => $data['customer_id'] ?? null,
                'customer_name'               => $data['customer_name'] ?? null,
                'customer_phone'              => $data['customer_phone'] ?? null,
                'customer_email'              => $data['customer_email'] ?? null,
                'promotion_id'                => $totals['promotion_id'],
                'promo_code'                  => $totals['promo_code'],
                'sale_date'                   => now(),
                'subtotal'                    => $totals['subtotal'],
                'discount_type'               => $data['discount_type'],
                'discount_value'              => $data['discount_value'] ?? 0,
                'discount_amount'             => $totals['discount_amount'],
                'tax_amount'                  => $totals['tax_amount'],
                'service_charge_amount'       => $totals['service_charge_amount'],
                'tip_amount'                  => 0,
                'grand_total'                 => $totals['grand_total'],
                'status'                      => 'held',
                'is_draft'                    => $isDraft,
                'inventory_posted'            => false,
                'created_by_user_id'          => Auth::id(),
                'notes'                       => $data['notes'] ?? null,
                'restaurant_table_session_id' => $tableSession?->id,
                'restaurant_table_id'         => $tableSession?->restaurant_table_id,
                'restaurant_floor_id'         => $tableSession?->table?->restaurant_floor_id,
                // Dine-in inherits the session's waiter; Quick Sale carries its own (posted) waiter.
                'restaurant_waiter_id'        => $tableSession?->restaurant_waiter_id
                    ?? ($data['order_type'] === 'quick_sale' ? ($data['restaurant_waiter_id'] ?? null) : null),
            ]
                // ORDER-DAY-NO-1: the order number of the day (DI-129), given once when the order is first held; every
                // later KOT, the bill and a recall keep it.
                + app(\App\Services\Sales\OrderDayNumberService::class)->allocate((int) $data['branch_id'], $data['order_type']));
        }

        $createdLinesByClientKey = [];
        $savedLinePayload = [];

        foreach ($lines as $line) {
            $product = Product::with('unit')->find($line['product_id']);
            $variant = !empty($line['product_variant_id'])
                ? ProductVariant::find($line['product_variant_id'])
                : null;

            // MEDICAL-COUNTER-1: a line held in a pack keeps it (and its tablets) for the recall and the sale.
            $pack = $product && (($line['line_kind'] ?? 'standard') === 'standard')
                ? \App\Support\CounterPacks::resolve($product, (array) $line, (float) $line['quantity']) : null;
            if ($pack && \App\Support\CounterPacks::serverPricesPacks()) {
                // UNITS-PACKS F3: the normal counter's pack price is the server's — its own, else size × the branch price.
                $line['unit_price'] = $pack['pack_own_price'] ? $pack['pack_price']
                    : round($pack['pack_size'] * app(\App\Services\Sales\SalePricingService::class)->resolveSellingPrice($product, $variant, (int) $sale->branch_id, null), 2);
            } elseif ($pack && ! isset($line['unit_price'])) {
                $line['unit_price'] = $pack['pack_price'];
            }
            $preferBatch = $product && (($line['line_kind'] ?? 'standard') === 'standard')
                ? \App\Support\CounterPacks::preferredBatch($product, (int) $sale->branch_id, $line['inventory_batch_id'] ?? null) : null;

            $lineTotal = (float) $line['quantity'] * (float) ($line['unit_price'] ?? 0);

            // BUG-014 FIX: use the same 4-part key as the lookup above.
            $kotKey    = $line['product_id']
                . ':' . (($line['product_variant_id'] ?? null) ?? 0)
                . ':' . ($line['line_kind'] ?? 'standard')
                . ':' . (($line['combo_id'] ?? null) ?? 0);
            $oldLineId = !empty($line['sales_order_line_id']) ? (int) $line['sales_order_line_id'] : null;
            $newQty    = (float) $line['quantity'];

            // KOT-SENT-POOL-1: a line the POS identified by id keeps exactly its own sent quantity.
            // One it could not identify DRAWS from the key's pool and leaves the remainder behind,
            // so a second helping added later starts at zero sent and does reach the kitchen.
            if ($oldLineId) {
                $sentQty = $kotSentByLineId[$oldLineId] ?? 0;
            } else {
                $available = $kotSentKeys[$kotKey] ?? 0;
                $sentQty = min($available, $newQty);
                $kotSentKeys[$kotKey] = $available - $sentQty;
            }
            $kotSent   = $sentQty > 0 && $newQty <= $sentQty;
            $kotSentQty = min($sentQty, $newQty);
            $parentClientKey = $line['parent_client_line_key'] ?? null;

            $createdLine = $sale->lines()->create([
                'parent_sales_order_line_id' => $parentClientKey && isset($createdLinesByClientKey[$parentClientKey])
                    ? $createdLinesByClientKey[$parentClientKey]->id
                    : null,
                'line_kind'          => $line['line_kind'] ?? 'standard',
                'combo_id'           => $line['combo_id'] ?? null,
                'product_id'         => $line['product_id'],
                'product_variant_id' => $line['product_variant_id'] ?? null,
                'product_name'       => (($line['line_kind'] ?? 'standard') === 'combo_header' && !empty($line['line_name']))
                    ? $line['line_name']
                    : ($product?->name ?? ''),
                'variant_name'       => $variant?->name ?? null,
                'unit_code'          => $pack ? mb_substr($pack['pack_name'], 0, 20) : $product?->unit?->code,
                'quantity'           => $line['quantity'],
                'unit_price'         => $line['unit_price'] ?? 0,
                'unit_cost'          => 0,
                'cost_total'         => 0,
                'discount_amount'    => 0,
                'tax_amount'         => 0,
                'line_total'         => $lineTotal,
                'modifiers'          => $this->normalizeLineModifiers($line['modifiers'] ?? null),
                'kitchen_note'       => \App\Support\ItemNote::clean($line['kitchen_note'] ?? null),
                'kot_sent'           => $kotSent,
                'kot_sent_quantity'  => $kotSentQty,
                'pack_unit_id'       => $pack['pack_unit_id'] ?? null,
                'pack_factor'        => $pack['pack_factor'] ?? null,
            ] + \App\Support\CounterPacks::sizeColumns('sales_order_lines', $pack['pack_size'] ?? null) + ($pack ? [] : \App\Support\LineQuantity::enteredColumns($line)) + [
                'base_quantity'      => $pack['base_quantity'] ?? null,
                'inventory_batch_id' => $preferBatch,
            ]);

            if (!empty($line['client_line_key'])) {
                $createdLinesByClientKey[$line['client_line_key']] = $createdLine;
            }
            $savedLinePayload[] = [
                'id' => (int) $createdLine->id,
                'client_line_key' => $line['client_line_key'] ?? null,
                'kot_sent' => (bool) $createdLine->kot_sent,
                'kot_sent_quantity' => (float) $createdLine->kot_sent_quantity,
            ];
        }

        if ($cancellationBatch) {
            $sale->unsetRelation('lines');
            // RECALL-REPRINT-TERMINAL-2: the correction belongs to the counter that voided the line.
            $cancellationService->queueCorrectionReminders(
                $sale,
                $cancellationBatch,
                false,
                app(UserDataScope::class)->operatorTerminalId(auth('tenant')->user(), $request->input('terminal_id')),
            );
        }

        if ($request->expectsJson()) {
            return response()->json([
                'sale_id'                     => $sale->id,
                'sale_no'                     => $sale->sale_no,
                'is_draft'                    => (bool) $sale->is_draft,
                'restaurant_table_session_id' => $sale->restaurant_table_session_id,
                'lines'                       => $savedLinePayload,
            ]);
        }

        return redirect(url('/held-sales'))->with('status', "Held sale {$sale->sale_no} saved.");
        });
        } catch (ShiftException $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'code' => 'NO_OPEN_SHIFT', 'message' => $e->getMessage()], 422);
            }
            return back()->withErrors(['terminal_id' => $e->getMessage()])->withInput();
        }
    }

    private function validateDeliveryAttribution(array $data): array
    {
        if (($data['order_type'] ?? null) === 'delivery' && empty($data['customer_id'])) {
            throw ValidationException::withMessages([
                'customer_id' => 'Attach a customer before saving a delivery order.',
            ]);
        }

        if (($data['order_type'] ?? null) !== 'delivery' || ! empty($data['restaurant_table_session_id']) || ! empty($data['restaurant_table_id'])) {
            $data['delivery_channel_id'] = null;
            $data['delivery_rider_id'] = null;

            return $data;
        }

        if (empty($data['delivery_channel_id'])) {
            throw ValidationException::withMessages([
                'delivery_channel_id' => 'Select a delivery channel for delivery orders.',
            ]);
        }

        $channel = DeliveryChannel::where('is_active', true)->find($data['delivery_channel_id']);

        if (! $channel) {
            throw ValidationException::withMessages([
                'delivery_channel_id' => 'Selected delivery channel is not active.',
            ]);
        }

        if (! $channel->isOwn()) {
            $data['delivery_rider_id'] = null;

            return $data;
        }

        if (empty($data['delivery_rider_id'])) {
            throw ValidationException::withMessages([
                'delivery_rider_id' => 'Select a rider for own-delivery orders.',
            ]);
        }

        $rider = DeliveryRider::where('status', 'active')->find($data['delivery_rider_id']);

        if (! $rider || ($rider->branch_id && (int) $rider->branch_id !== (int) $data['branch_id'])) {
            throw ValidationException::withMessages([
                'delivery_rider_id' => 'Selected rider is not active for this branch.',
            ]);
        }

        return $data;
    }

    private function tableOpenOrdersPayload(RestaurantTableSession $tableSession)
    {
        return SalesOrder::with(['lines'])
            ->where('restaurant_table_session_id', $tableSession->id)
            ->where('status', 'held')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn ($sale) => $this->openOrderPayload($sale, $tableSession))
            ->values();
    }

    /**
     * HELD-SALE-DEAD-SESSION-1 / P3 — anaath bill ko kisi KHALI table par le jao.
     *
     * P1 bimari rokta hai (band session par bill banega hi nahi). Ye uska ILAJ hai: jo bill pehle se
     * anaath hain — ya kisi aur wajah se ho jayen — un ke liye cashier ka nikalne ka raasta. Warna
     * wohi hota hai jo hua: 7 Sep ko Rs 4,300 ka bill CANCEL karna para, 12 Sep ko Rs 2,465 ke liye
     * database me jana para.
     *
     * Dhaancha `RestaurantTableSessionController::merge()` se liya gaya — wo pehle se yehi kaam prod
     * par kar raha hai. Us se teen cheezein li gayi hain: (a) faisla transaction ke ANDAR lock par,
     * screen ki maloomat par nahi, (b) sirf `held` chalta hai — paid fiscal history apni jagah rehti
     * hai, (c) audit `notes` me.
     *
     * ⚠️ SAB SE BARA KHATRA: bill kisi OCCUPIED table par chala jaye. Tab do alag customers ka bill
     * ek check me mil jata hai — ye asal masle se kahin bura hai. Isi liye target table ka faisla
     * `lockForUpdate` ke andar us lamhe ki haalat par hota hai, na ke us par jo screen ne dekha tha.
     *
     * docs/plans/held-sale-dead-session-2026-09-12.md
     */
    public function reattachTable(Request $request, SalesOrder $salesOrder)
    {
        abort_unless(
            auth('tenant')->user()?->allowsOrderType('dine_in'),
            403,
            'Your account is not allowed to use Dine In orders.'
        );

        app(UserDataScope::class)->assertPosSelection(
            auth('tenant')->user(),
            (int) $salesOrder->branch_id,
            null,
        );

        app(\App\Services\Edge\BranchOperatingModeService::class)
            ->assertSaleMutationAllowed(Branch::findOrFail($salesOrder->branch_id));

        $data = $request->validate([
            'restaurant_table_id' => ['required', 'exists:restaurant_tables,id'],
            'terminal_id'         => ['required', 'exists:terminals,id'],
        ]);

        if ($salesOrder->status !== 'held') {
            // Paid bill kabhi na hile — merge ka wohi usool: "paid fiscal history stays".
            throw ValidationException::withMessages([
                'sale' => 'Only an open (held) bill can be moved to another table.',
            ]);
        }

        if ($salesOrder->order_type !== 'dine_in') {
            throw ValidationException::withMessages([
                'sale' => 'Only a dine-in bill belongs to a table.',
            ]);
        }

        $deadSession = $salesOrder->restaurant_table_session_id
            ? RestaurantTableSession::find($salesOrder->restaurant_table_session_id)
            : null;

        // Zinda session wala bill yahan se NAHI guzarta — us ke liye table board par Move hai, jo
        // dono taraf ke guards lagata hai. Ye raasta sirf MARI HUI session ke liye hai.
        if ($deadSession && in_array($deadSession->status, ['open', 'bill_requested'], true)) {
            throw ValidationException::withMessages([
                'sale' => 'This bill is still on a live table — use Move on the table board instead.',
            ]);
        }

        try {
            $session = DB::connection('tenant')->transaction(function () use ($salesOrder, $data, $deadSession) {
                $terminal = Terminal::where('branch_id', $salesOrder->branch_id)->find($data['terminal_id']);
                $shift    = app(ShiftService::class)->lockOpenShiftForTerminal($terminal);

                $table = RestaurantTable::where('branch_id', $salesOrder->branch_id)
                    ->lockForUpdate()
                    ->find($data['restaurant_table_id']);

                if (! $table) {
                    throw new \RuntimeException('That table does not belong to this branch.');
                }

                // ⚠️ Ye faisla YAHIN hota hai. Screen ki list tab bani thi jab table khali thi; click
                // tak kisi doosre counter ne wahan mehmaan bitha diye ho sakte hain.
                $occupied = RestaurantTableSession::where('restaurant_table_id', $table->id)
                    ->whereIn('status', ['open', 'bill_requested'])
                    ->lockForUpdate()
                    ->exists();

                if ($occupied) {
                    throw new \RuntimeException('That table is occupied now. Refresh the list and pick another one.');
                }

                $sale = SalesOrder::whereKey($salesOrder->id)->lockForUpdate()->first();

                if (! $sale || $sale->status !== 'held') {
                    throw new \RuntimeException('This bill changed while you were looking at it. Refresh and try again.');
                }

                // NAYI session banti hai, purani ZINDA nahi ki jati.
                //
                // Sirf safai ki baat nahi: `openSession()` us table ki sab se BARE id wali zinda
                // session dhoondta hai. Purani session ka id chhota hota hai, to agar us table par
                // koi naye id wali band session pari ho to board us bill ko dikhata hi nahi — ye
                // 12 Sep ki raat live hua. Nayi session ka id hamesha sab se bara hota hai.
                $session = RestaurantTableSession::create([
                    'session_no'          => 'TS-' . now()->format('YmdHis') . '-' . random_int(100, 999),
                    'branch_id'           => $sale->branch_id,
                    'restaurant_table_id' => $table->id,
                    'opened_by_user_id'   => Auth::id(),
                    'opened_shift_id'     => $shift->id,
                    'business_date'       => $shift->business_date->toDateString(),
                    'guest_count'         => 1,
                    'status'              => 'open',
                    'opened_at'           => now(),
                    'notes'               => 'Bill ' . $sale->sale_no . ' moved here from a closed session ('
                        . ($deadSession?->session_no ?? 'unknown') . ').',
                ]);

                // merge() ki tarah floor bhi sath jata hai — bill floor bhi carry karta hai.
                $sale->update([
                    'restaurant_floor_id'         => $table->restaurant_floor_id,
                    'restaurant_table_id'         => $table->id,
                    'restaurant_table_session_id' => $session->id,
                ]);

                $table->update(['status' => 'occupied']);

                return $session->load('table');
            });
        } catch (ShiftException $e) {
            throw ValidationException::withMessages(['terminal_id' => $e->getMessage()]);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['restaurant_table_id' => $e->getMessage()]);
        }

        return response()->json([
            'ok'                          => true,
            'sale_id'                     => (int) $salesOrder->id,
            'restaurant_table_session_id' => (int) $session->id,
            'restaurant_table_id'         => (int) $session->restaurant_table_id,
            'table_no'                    => $session->table?->table_no,
            'message'                     => 'Bill moved to table ' . ($session->table?->table_no ?? '') . '.',
        ]);
    }

    public function cancel(Request $request, SalesOrder $salesOrder, KotCancellationService $cancellationService)
    {
        abort_if(app(UserDataScope::class)->deniesSale(auth('tenant')->user(), $salesOrder), 403);
        app(\App\Services\Edge\BranchOperatingModeService::class)
            ->assertSaleMutationAllowed(\App\Models\Tenant\Branch::findOrFail($salesOrder->branch_id));

        $data = $request->validate([
            'reason_id' => ['required', 'integer', 'exists:void_reasons,id'],
            'manager_approval_id' => ['nullable', 'integer', 'exists:manager_approvals,id'],
        ]);

        $result = $cancellationService->cancelHeldOrder(
            $salesOrder,
            (int) $data['reason_id'],
            !empty($data['manager_approval_id']) ? (int) $data['manager_approval_id'] : null,
            (int) auth('tenant')->id(),
            // RECALL-REPRINT-TERMINAL-2: cancel at the counter the operator is standing at.
            app(UserDataScope::class)->operatorTerminalId(auth('tenant')->user(), $request->input('terminal_id')),
        );

        if (request()->expectsJson()) {
            return response()->json([
                'ok' => true,
                'cancel_kot_jobs' => collect($result['jobs'])->map(fn ($job) => [
                    'job_id' => $job->id,
                    'fallback' => empty($job->printer_id),
                    'preview_url' => url('/printing/documents/' . $job->id . '/kot'),
                ])->values(),
                'cancellation_reminder_jobs' => collect($result['reminder_jobs'] ?? [])->map(fn ($job) => [
                    'job_id' => $job->id,
                    'printer_id' => $job->printer_id,
                ])->values(),
            ]);
        }

        return redirect(url('/held-sales'))->with('status', 'Held sale cancelled.');
    }

    private function normalizeLineModifiers(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($value)) {
            return [];
        }

        return collect($value)
            ->filter(fn ($modifier) => is_array($modifier))
            ->map(fn ($modifier) => [
                'modifier_group_id'   => (int) ($modifier['modifier_group_id'] ?? 0),
                'modifier_group_name' => (string) ($modifier['modifier_group_name'] ?? ''),
                'modifier_id'         => (int) ($modifier['modifier_id'] ?? 0),
                'name'                => (string) ($modifier['name'] ?? ''),
                'price_delta'         => round((float) ($modifier['price_delta'] ?? 0), 2),
            ])
            ->filter(fn ($modifier) => $modifier['modifier_id'] > 0 && $modifier['name'] !== '')
            ->values()
            ->all();
    }
}
