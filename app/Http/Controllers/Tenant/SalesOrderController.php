<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Customer;
use App\Models\Tenant\DeliveryChannel;
use App\Models\Tenant\DeliveryRider;
use App\Models\Tenant\PaymentMethod;
use App\Models\Tenant\Product;
use App\Models\Tenant\RestaurantTableSession;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\Shift;
use App\Models\Tenant\Terminal;
use App\Services\Inventory\InventoryService;
use App\Services\Sales\SalesService;
use App\Services\Sales\SalesTotalsService;
use App\Services\Sales\ManagerApprovalService;
use App\Services\Sales\PromotionService;
use App\Services\Sales\ShiftService;
use App\Services\Printing\DirectPayPrintOrchestrator;
use App\Support\TenantClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SalesOrderController extends Controller
{
    public function index(Request $request)
    {
        // 'shift' rides along so each row's time can be shown in the timezone it was recorded in
        // without an N+1 (see TenantClock::saleTimezone).
        $query = SalesOrder::with(['branch', 'terminal', 'customer', 'createdBy', 'deliveryRider', 'shift'])
            ->orderByDesc('sale_date')
            ->orderByDesc('id');

        // USER-DATA-SCOPE-1: a terminal/order-type restricted operator only ever lists his own
        // sales — applied to the QUERY so a hand-edited filter cannot widen it.
        $scopeUser = auth('tenant')->user();
        app(\App\Services\Security\UserDataScope::class)->applyToSales($query, $scopeUser);

        // The Type filter only offers the order types this operator is assigned; a takeaway-only
        // cashier never sees (or can filter to) delivery. Unrestricted users get all four.
        $allowedOrderTypes = $scopeUser?->effectiveAllowedOrderTypes()
            ?? array_keys(\App\Models\Tenant\User::ORDER_TYPES);

        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('status')) {
            // POS-DRAFT-1: a POS draft is a held order flagged is_draft, so the "Draft" filter
            // surfaces both the pay-flow draft state and POS-parked drafts.
            if ($request->status === 'draft') {
                $query->where(fn ($q) => $q->where('status', 'draft')->orWhere('is_draft', true));
            } else {
                $query->where('status', $request->status);
            }
        }

        if ($request->filled('order_type') && in_array($request->order_type, $allowedOrderTypes, true)) {
            $query->where('order_type', $request->order_type);
        }

        // Date range on the sale date, in the branch's local day (Today / Yesterday / custom).
        $clock = app(\App\Support\TenantClock::class);
        $tz = $clock->displayTimezone(auth('tenant')->user(), null);
        $today = $clock->now($tz)->toDateString();
        [$from, $to] = match ($request->input('range')) {
            'today'     => [$today, $today],
            'yesterday' => [($y = \Illuminate\Support\Carbon::parse($today)->subDay()->toDateString()), $y],
            default     => [$request->input('date_from') ?: null, $request->input('date_to') ?: null],
        };
        if ($from && $to) {
            $query->whereBetween('sale_date', [
                \Illuminate\Support\Carbon::parse($from . ' 00:00:00', $tz)->utc(),
                \Illuminate\Support\Carbon::parse($to . ' 23:59:59', $tz)->utc(),
            ]);
        }

        return view('tenant.sales-orders.index', [
            'orders'     => $query->paginate(15)->withQueryString(),
            'branches'   => Branch::where('status', 'active')->orderBy('name')->get(),
            'orderTypes' => $allowedOrderTypes,
            'dateFrom'   => $from,
            'dateTo'     => $to,
        ]);
    }

    public function create()
    {
        return view('tenant.sales-orders.create', [
            'branches'       => Branch::where('status', 'active')->orderBy('name')->get(),
            'terminals'      => Terminal::where('status', 'active')->with('branch')->orderBy('name')->get(),
            'customers'      => Customer::where('status', 'active')->orderBy('name')->get(),
            'products'       => Product::with(['defaultVariant', 'variants', 'barcodes', 'branchPrices'])
                ->where('status', 'active')
                ->where('is_sellable', true)
                ->orderBy('name')
                ->get(),
            'paymentMethods' => PaymentMethod::where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, SalesService $salesService, InventoryService $inventoryService, SalesTotalsService $totalsService, \App\Services\Sales\SaleIdempotencyService $idempotency, \App\Services\Sales\KotCancellationService $cancellationService, DirectPayPrintOrchestrator $printOrchestrator, ManagerApprovalService $approvalService)
    {
        $data = $this->validateSale($request);
        if ($request->routeIs('tenant.pos.store')
            && (!isset($data['kot_print_intent']) || !isset($data['receipt_print_intent']))) {
            throw ValidationException::withMessages([
                'printing' => 'Choose the Direct Pay KOT and Receipt intent before completing the sale.',
            ]);
        }
        $directPayPrintState = isset($data['kot_print_intent'], $data['receipt_print_intent'])
            ? DirectPayPrintOrchestrator::initialState($data['kot_print_intent'], $data['receipt_print_intent'])
            : null;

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
            abort_if(app(\App\Services\Security\UserDataScope::class)->deniesSale(auth('tenant')->user(), $held), 403);
        }

        // BRANCH-OPERATING-MODE-1: a Local POS (active) branch runs sales on its
        // Branch Server — the cloud must not create them (split-brain guard).
        app(\App\Services\Edge\BranchOperatingModeService::class)
            ->assertSaleMutationAllowed(Branch::findOrFail($data['branch_id']));

        // RECALL-REPRINT-TERMINAL-2: the counter this operator is standing at, for routing any
        // void raised during checkout. Resolved HERE and carried into the transaction closure —
        // that closure does not capture $request, and reaching for it inside is a fatal error on
        // the Complete Sale path. Already validated against the operator's own terminals.
        $operatorTerminalId = app(\App\Services\Security\UserDataScope::class)
            ->operatorTerminalId(auth('tenant')->user(), $request->input('terminal_id'));

        // SALE-IDEMPOTENCY-1: one logical sale = one client_uuid. A retry / double
        // click / timeout replay of the same sale must never double-post.
        $clientUuid  = $idempotency->normalizeClientUuid($data['client_uuid'] ?? null);
        $payloadHash = $idempotency->buildPayloadHash($this->canonicalSalePayload($data));

        if ($clientUuid !== null && $existing = $idempotency->findFinalized($clientUuid)) {
            return $this->idempotentReplayOrThrow($request, $idempotency, $existing, $payloadHash, $printOrchestrator);
        }

        // A line that NAMES a product but carries no quantity used to be dropped silently here, so
        // an item punched with a blank quantity vanished off the bill with nothing said — the
        // customer is charged for less than was rung up and the kitchen ticket disagrees with the
        // till. Removing an item from a held order omits the line entirely, so that path is
        // unaffected; this only catches "product chosen, quantity blank or zero".
        $this->assertNoZeroQuantityLines($data['lines'] ?? []);

        $lines = collect($data['lines'])
            ->filter(fn ($line) => !empty($line['product_id']) && !empty($line['quantity']))
            ->values();

        $payments = collect($data['payments'])
            ->filter(fn ($payment) => !empty($payment['payment_method_id']) && !empty($payment['amount']))
            ->values();

        if ($lines->isEmpty()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'At least one product line is required.'], 422);
            }
            return back()->withErrors(['lines' => 'At least one product line is required.'])->withInput();
        }

        if ($payments->isEmpty()) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'At least one payment line is required.'], 422);
            }
            return back()->withErrors(['payments' => 'At least one payment line is required.'])->withInput();
        }

        // Idempotency fields stamped on the created/updated sale. client_uuid only
        // when supplied (else the model auto-generates one); hash always stored.
        $idempotencyFields = $clientUuid !== null
            ? ['client_uuid' => $clientUuid, 'client_payload_hash' => $payloadHash]
            : ['client_payload_hash' => $payloadHash];

        try {
            $sale = DB::connection('tenant')->transaction(function () use (
                $data, $lines, $payments, $salesService, $inventoryService, $totalsService, $idempotencyFields, $cancellationService, $directPayPrintState, $approvalService, $clientUuid, $operatorTerminalId
            ) {
                $branch   = Branch::findOrFail($data['branch_id']);
                $terminal = !empty($data['terminal_id']) ? Terminal::find($data['terminal_id']) : null;
                $shift    = $this->resolveOpenShift($terminal, $data['order_source'] ?? 'pos');
                // Business date for a NEW sale = the open shift's frozen date (falls back to the
                // branch business-tz calendar date). Crossing midnight never changes it.
                $businessDate = app(TenantClock::class)->businessDateForSale($shift, $branch);
                $orderType = $data['order_type'];

                // RECALL-HIDDEN-ITEM-2: the lines already saved on the bill being paid (line id => product id).
                $savedLineProducts = ! empty($data['held_sale_id'])
                    ? \App\Models\Tenant\SalesOrderLine::where('sales_order_id', (int) $data['held_sale_id'])->pluck('product_id', 'id')
                    : collect();

                // Resolve line prices first so SalesTotalsService gets accurate per-line data
                $resolvedLines = $lines->map(function ($line) use ($branch, $inventoryService, $savedLineProducts) {
                    $product = Product::with('unit')->findOrFail($line['product_id']);
                    $variant = $inventoryService->resolveVariant($product, $line['product_variant_id'] ?? null);
                    $qty     = (float) $line['quantity'];
                    $lineKind       = $line['line_kind'] ?? 'standard';

                    // PRODUCT-BOUNDARY-2: a normal POS line must be a saleable, POS-visible,
                    // active product. Combo header/component lines are managed by the combo
                    // system and are exempt (components are intentionally not POS-visible).
                    //
                    // RECALL-HIDDEN-ITEM-2 (15 Nov): "hidden" means the counter has no BUTTON for the item;
                    // the item is still sold (the product form says so: in a deal, as an add-on, or on the
                    // website). A website order carrying one could be recalled but never paid: "Singaporean
                    // Rice (Khass) is not available for POS sale" on a 4,500 bill. So an item that is ALREADY
                    // on the bill being paid — the same saved line, the same product — may be hidden. Ringing
                    // one up by hand is still refused, and so is a switched-off or not-for-sale item.
                    $alreadyOnBill = ! empty($line['sales_order_line_id'])
                        && (int) ($savedLineProducts[(int) $line['sales_order_line_id']] ?? 0) === (int) $product->id;
                    if (
                        $lineKind === 'standard'
                        && (! $product->is_sellable || $product->status !== 'active' || (! $product->is_pos_visible && ! $alreadyOnBill))
                    ) {
                        throw new RuntimeException($product->name . ' is not available for POS sale.');
                    }

                    $submittedPrice = isset($line['unit_price']) ? (float) $line['unit_price'] : null;
                    // MEDICAL-COUNTER-1: a line sold in a pack (Box / Strip / Tablet) — quantity in packs, the
                    // price of one pack; its tablets go beside it for stock. Off = null = today's line.
                    $pack = $lineKind === 'standard' ? \App\Support\CounterPacks::resolve($product, (array) $line, $qty) : null;
                    if ($pack && \App\Support\CounterPacks::serverPricesPacks()) {
                        // UNITS-PACKS F3: the normal counter's pack price is the server's — its own, else size × the branch price.
                        $submittedPrice = $pack['pack_own_price'] ? $pack['pack_price']
                            : round($pack['pack_size'] * $this->resolveSellingPrice($product, $variant, $branch->id, null), 2);
                    } elseif ($pack && $submittedPrice === null) {
                        $submittedPrice = $pack['pack_price'];
                    }
                    // …and the batch the cashier picked goes first (checked: this product's, this branch's, not expired).
                    $preferBatch = $lineKind === 'standard'
                        ? \App\Support\CounterPacks::preferredBatch($product, (int) $branch->id, $line['inventory_batch_id'] ?? null) : null;
                    // Combo header carries the bundle price; components are intentionally 0.
                    // Honour those exactly — never re-resolve a combo line from the catalog,
                    // or the server total drifts above what the customer pays.
                    $price = in_array($lineKind, ['combo_header', 'component'], true)
                        ? (float) ($submittedPrice ?? 0)
                        : $this->resolveSellingPrice($product, $variant, $branch->id, $submittedPrice);
                    $disc    = (float) ($line['discount_amount'] ?? 0);
                    $tax     = $this->resolveTaxAmount($product, $qty, $price, $disc,
                        isset($line['tax_amount']) ? (float) $line['tax_amount'] : null);

                    return array_merge((array) $line, [
                        '_product' => $product,
                        '_variant' => $variant,
                        'unit_price'      => $price,
                        'discount_amount' => $disc,
                        'tax_amount'      => $tax,
                        'product_id'      => $product->id,
                        'category_id'     => $product->category_id,
                        'modifiers'       => $this->normalizeLineModifiers($line['modifiers'] ?? null),
                        'client_line_key' => $line['client_line_key'] ?? null,
                        'parent_client_line_key' => $line['parent_client_line_key'] ?? null,
                        'line_kind'       => $line['line_kind'] ?? 'standard',
                        'combo_id'        => $line['combo_id'] ?? null,
                        'line_name'       => $line['line_name'] ?? null,
                        'pack_unit_id'    => $pack['pack_unit_id'] ?? null,
                        'pack_name'       => $pack['pack_name'] ?? null,
                        'pack_factor'     => $pack['pack_factor'] ?? null,
                        'pack_size'       => $pack['pack_size'] ?? null,
                        'base_quantity'   => $pack['base_quantity'] ?? null,
                        'inventory_batch_id' => $preferBatch,
                    ]);
                })->values()->toArray();

                $totals = $totalsService->calculate(
                    resolvedLines: $resolvedLines,
                    discountType:  $data['discount_type'],
                    discountValue: (float) ($data['discount_value'] ?? 0),
                    branchId:      $branch->id,
                    orderType:     $orderType,
                    promoCode:     $data['promo_code'] ?? null,
                    tipAmount:     (float) ($data['tip_amount'] ?? 0),
                    // CUSTOMER-UX-1: a branch with the delivery charge LOCKED always uses its
                    // configured default — the client-submitted value is never trusted.
                    deliveryCharge: ($orderType === 'delivery' && empty($data['restaurant_table_session_id']))
                        ? ($branch->delivery_charge_locked
                            ? (float) $branch->default_delivery_charge
                            : (float) ($data['delivery_charge_amount'] ?? 0))
                        : 0,
                );

                $manualDiscount = (float) $totals['manual_discount_amount'];
                $discountApproval = null;
                $discountNeedsManager = ($branch->manual_discount_approval_mode ?? Branch::MANUAL_DISCOUNT_MANAGER_REQUIRED)
                    !== Branch::MANUAL_DISCOUNT_AUTO_APPROVE;
                if ($manualDiscount > 0.009 && $discountNeedsManager) {
                    if (empty($data['manager_approval_id'])) {
                        throw ValidationException::withMessages([
                            'manager_approval_id' => 'Manager approval is required for a manual discount.',
                        ]);
                    }
                    $discountApproval = \App\Models\Tenant\ManagerApproval::find($data['manager_approval_id']);
                    if (! $discountApproval) {
                        throw ValidationException::withMessages(['manager_approval_id' => 'Manager approval was not found.']);
                    }
                    try {
                        $approvalService->consume($discountApproval, 'manual_discount', auth('tenant')->id(), [
                            'sales_order_id' => (int) ($data['held_sale_id'] ?? 0),
                            'branch_id' => (int) $branch->id,
                            'client_uuid' => (string) ($clientUuid ?? ''),
                            'discount_type' => (string) $data['discount_type'],
                            'discount_value' => round((float) ($data['discount_value'] ?? 0), 2),
                            'discount_amount' => round($manualDiscount, 2),
                        ]);
                    } catch (RuntimeException $exception) {
                        throw ValidationException::withMessages(['manager_approval_id' => $exception->getMessage()]);
                    }
                }

                $submittedPaymentTotal = round((float) $payments->sum(fn ($payment) => (float) $payment['amount']), 2);
                if (abs($submittedPaymentTotal - (float) $totals['grand_total']) > 0.01) {
                    throw ValidationException::withMessages([
                        'payments' => 'Applied payments must equal the final bill total.',
                    ]);
                }

                $tableSession = null;

                if (!empty($data['restaurant_table_session_id'])) {
                    $tableSession = RestaurantTableSession::with(['table.floor', 'waiter'])
                        ->where('branch_id', $branch->id)
                        ->whereIn('status', ['open', 'bill_requested'])
                        ->lockForUpdate()
                        ->find($data['restaurant_table_session_id']);

                    // `findOrFail` yahan cashier ko Laravel ka andruni paighaam dikhata tha:
                    // "No query results for model [RestaurantTableSession] 2147". Us se cashier ko
                    // na sabab pata chalta tha na agla qadam. (12 Sep 2026, Kashif Food table 9.)
                    if (! $tableSession) {
                        throw ValidationException::withMessages([
                            'restaurant_table_session_id' =>
                                'This table session is closed — payment cannot be completed. Reopen the table, or move this bill to an open table.',
                        ]);
                    }
                } elseif (!empty($data['held_sale_id'])) {
                    // If the held sale already has a session (auto-created on hold), inherit it
                    $heldForSession = SalesOrder::find($data['held_sale_id']);
                    if ($heldForSession?->restaurant_table_session_id) {
                        $tableSession = RestaurantTableSession::with(['table.floor', 'waiter'])
                            ->where('branch_id', $branch->id)
                            ->whereIn('status', ['open', 'bill_requested'])
                            ->lockForUpdate()
                            ->find($heldForSession->restaurant_table_session_id);
                    }
                }

                if ($orderType === 'dine_in' && !$tableSession) {
                    throw ValidationException::withMessages([
                        'restaurant_table_session_id' => 'Select an open table before completing a dine-in order.',
                    ]);
                }
                if ($tableSession && !auth('tenant')->user()?->allowsOrderType('dine_in')) {
                    abort(403, 'Your account is not allowed to use Dine In orders.');
                }

                // Guard: block accidental direct-pay against a table that still has open held orders
                if (
                    $tableSession
                    && empty($data['held_sale_id'])
                ) {
                    $hasOpenHeldOrders = SalesOrder::where('restaurant_table_session_id', $tableSession->id)
                        ->where('status', 'held')
                        ->exists();

                    if ($hasOpenHeldOrders) {
                        throw new RuntimeException('This table already has an open check. Recall it before taking payment.');
                    }
                }

                $saleFields = array_merge([
                    'branch_id'                   => $branch->id,
                    'terminal_id'                 => $terminal?->id,
                    'shift_id'                    => $shift?->id,
                    'customer_id'                 => $data['customer_id'] ?? null,
                    'promotion_id'                => $totals['promotion_id'],
                    'promo_code'                  => $totals['promo_code'],
                    'restaurant_floor_id'         => $tableSession?->table?->restaurant_floor_id,
                    'restaurant_table_id'         => $tableSession?->restaurant_table_id,
                    'restaurant_table_session_id' => $tableSession?->id,
                    // Dine-in inherits the session waiter; a non-session Quick Sale carries its own.
                    'restaurant_waiter_id'        => $tableSession?->restaurant_waiter_id
                        ?? ((! $tableSession && $orderType === 'quick_sale') ? ($data['restaurant_waiter_id'] ?? null) : null),
                    'customer_name'               => $data['customer_name'] ?? null,
                    'customer_phone'              => $data['customer_phone'] ?? null,
                    'customer_email'              => $data['customer_email'] ?? null,
                    'order_source'                => $data['order_source'] ?? 'pos',
                    'order_type'                  => $tableSession ? 'dine_in' : $orderType,
                    // Channel/rider are delivery-only attribution; never persist stale
                    // values when the effective order type is not delivery.
                    'delivery_channel_id'         => (! $tableSession && $orderType === 'delivery') ? ($data['delivery_channel_id'] ?? null) : null,
                    'delivery_rider_id'           => (! $tableSession && $orderType === 'delivery') ? ($data['delivery_rider_id'] ?? null) : null,
                    'delivery_address'            => (! $tableSession && $orderType === 'delivery') ? ($data['delivery_address'] ?? null) : null,
                    'delivery_charge_amount'      => $totals['delivery_charge_amount'] ?? 0,
                    // Vehicle number is captured for Quick Sale (drive-through) only — never for
                    // takeaway (client confirmed) and never stale on other types.
                    'vehicle_number'              => (! $tableSession && $orderType === 'quick_sale') ? ($data['vehicle_number'] ?? null) : null,
                    'business_date'               => $businessDate,
                    'subtotal'                    => $totals['subtotal'],
                    'discount_type'               => $data['discount_type'],
                    'discount_value'              => $data['discount_value'] ?? 0,
                    'discount_amount'             => $totals['discount_amount'],
                    'manager_approval_id'         => $discountApproval?->id,
                    'tax_amount'                  => $totals['tax_amount'],
                    'service_charge_amount'       => $totals['service_charge_amount'],
                    'tip_amount'                  => $totals['tip_amount'],
                    'grand_total'                 => $totals['grand_total'],
                    'notes'                       => $data['notes'] ?? null,
                ], $directPayPrintState ? ['direct_pay_print_state' => $directPayPrintState] : []);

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
                    // ONLINE-ORDERING-1: a website order stays a website order when the counter takes the
                    // money. The POS form always posts order_source=pos; without this the order would
                    // vanish from website reports and from the monthly website commission.
                    if ($sale->order_source === 'website') {
                        $saleFields['order_source'] = 'website';
                    }
                    $existingLines = $sale->lines()->get()->keyBy('id');
                    $providedLineIds = collect($resolvedLines)->pluck('sales_order_line_id')->filter()
                        ->map(fn ($id) => (int) $id)->unique();
                    $foreignLineIds = $providedLineIds->diff($existingLines->keys()->map(fn ($id) => (int) $id));
                    if ($foreignLineIds->isNotEmpty()) {
                        throw ValidationException::withMessages([
                            'lines' => 'One or more recalled line references do not belong to this order.',
                        ]);
                    }
                    $submittedQuantities = collect($resolvedLines)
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
                        $operatorTerminalId,
                    );
                    $cancellationBatch = $cancellationResult['batch'] ?? null;
                    $kotSentByLineId = $existingLines->mapWithKeys(fn ($line) => [$line->id => (float) $line->kot_sent_quantity])->all();
                    $sale->lines()->delete();
                    $sale->payments()->delete();
                    $sale->update(array_merge($saleFields, $idempotencyFields, [
                        'paid_amount'      => 0,
                        'change_amount'    => 0,
                        'status'           => 'draft',
                        'inventory_posted' => false,
                        'completed_at'     => null,
                        // POS-SHIFT-ATTRIBUTION-1: the shift follows the DRAWER the money went into,
                        // the business date follows the order.
                        //
                        // Both used to stay with the order, because business_date was being taken
                        // from the shift. It is its own column and is preserved on the line below,
                        // so the shift no longer has to be dragged along for it: a check opened
                        // before midnight still reports on its opening day, wherever it is paid.
                        //
                        // Keeping the opening shift put the cash in the wrong drawer. The Floor
                        // counter cannot take payment at all (no tenant.pos.store), yet every check
                        // opened there stayed on its shift — Rs 1,19,505 of expected cash on a shift
                        // whose drawer never saw a rupee, and a Rs 21,505 shortfall at close that was
                        // pure arithmetic. terminal_id already follows the paying counter; the shift
                        // now agrees with it. Falls back to the order's own shift when the payment
                        // path has none (manual / non-POS sources).
                        'shift_id'         => $shift?->id ?? $sale->shift_id,
                        'business_date'    => $sale->business_date?->toDateString() ?? $businessDate,
                    ]));
                } else {
                    // SALE-DATE-TRUTH-1: order ka waqt SIRF yahan lagta hai — jab order paida hota
                    // hai. Pehle ye $saleFields me tha, is liye held order recall ho kar pay hone
                    // par bhi dobara likh diya jaata tha: order ka waqt payment ka waqt ban jaata,
                    // aur receipt par wohi chhapta. Kashif ke 71% aur Khatri ke 50% orders par ye
                    // ho chuka hai (waqt khisakta hai, din nahi — is liye kisi report ya GL par
                    // asar nahi para). Payment ka apna waqt completed_at me alag mehfooz hai.
                    $sale = SalesOrder::create(array_merge($saleFields, $idempotencyFields, [
                        'sale_no'             => $salesService->nextSaleNo(),
                        'status'              => 'draft',
                        'sale_date'           => now(),
                        'created_by_user_id'  => auth('tenant')->id(),
                    ],
                        // ORDER-DAY-NO-1: the order number of the day (DI-129), given once here; a recalled order keeps its own.
                        app(\App\Services\Sales\OrderDayNumberService::class)->allocate((int) $saleFields['branch_id'], $saleFields['order_type'])
                    ));
                }

                // BUG-003 FIX: increment promo usage atomically with a guard so
                // concurrent sales cannot bypass the usage_limit. Must run inside
                // the sale transaction so it rolls back if the sale fails.
                if ($totals['promotion_id']) {
                    $updated = \App\Models\Tenant\Promotion::where('id', $totals['promotion_id'])
                        ->where(function ($q) {
                            $q->whereNull('usage_limit')
                              ->orWhereRaw('used_count < usage_limit');
                        })
                        ->increment('used_count');

                    if (! $updated) {
                        throw new RuntimeException('Promotion usage limit has been reached. Please try without the promo code.');
                    }
                }

                // Create lines using resolved prices
                $createdLinesByClientKey = [];
                foreach ($resolvedLines as $line) {
                    $product   = $line['_product'];
                    $variant   = $line['_variant'];
                    $qty       = (float) $line['quantity'];
                    $unitPrice = (float) $line['unit_price'];
                    $disc      = (float) $line['discount_amount'];
                    $lineTax   = (float) $line['tax_amount'];
                    $lineTotal = ($qty * $unitPrice) - $disc + $lineTax;
                    $parentClientKey = $line['parent_client_line_key'] ?? null;
                    $oldLineId = !empty($line['sales_order_line_id']) ? (int) $line['sales_order_line_id'] : null;
                    $sentQuantity = $oldLineId ? min((float) ($kotSentByLineId[$oldLineId] ?? 0), $qty) : 0;

                    $createdLine = $sale->lines()->create([
                        'parent_sales_order_line_id' => $parentClientKey && isset($createdLinesByClientKey[$parentClientKey])
                            ? $createdLinesByClientKey[$parentClientKey]->id
                            : null,
                        'line_kind'          => $line['line_kind'] ?? 'standard',
                        'combo_id'           => $line['combo_id'] ?? null,
                        'product_id'         => $product->id,
                        'product_variant_id' => $variant?->id,
                        'product_name'       => (($line['line_kind'] ?? 'standard') === 'combo_header' && !empty($line['line_name']))
                            ? $line['line_name']
                            : $product->name,
                        'variant_name'       => $variant?->name,
                        // MEDICAL-COUNTER-1: a pack line says its pack ("2 Strip"), not the tablet's code.
                        'unit_code'          => ! empty($line['pack_name']) ? mb_substr($line['pack_name'], 0, 20) : $product->unit?->code,
                        'quantity'           => $qty,
                        'unit_price'         => $unitPrice,
                        'unit_cost'          => 0,
                        'cost_total'         => 0,
                        'discount_amount'    => $disc,
                        'tax_amount'         => $lineTax,
                        'line_total'         => $lineTotal,
                        'modifiers'          => $line['modifiers'] ?? [],
                        'kitchen_note'       => \App\Support\ItemNote::clean($line['kitchen_note'] ?? null),
                        'kot_sent'           => $sentQuantity > 0,
                        'kot_sent_quantity'  => $sentQuantity,
                        'pack_unit_id'       => $line['pack_unit_id'] ?? null,
                        'pack_factor'        => $line['pack_factor'] ?? null,
                    ] + \App\Support\CounterPacks::sizeColumns('sales_order_lines', $line['pack_size'] ?? null) + \App\Support\LineQuantity::enteredColumns($line) + [
                        'base_quantity'      => $line['base_quantity'] ?? null,
                        'inventory_batch_id' => $line['inventory_batch_id'] ?? null,
                    ]);

                    if (!empty($line['client_line_key'])) {
                        $createdLinesByClientKey[$line['client_line_key']] = $createdLine;
                    }
                }

                if ($cancellationBatch) {
                    $sale->unsetRelation('lines');
                    // RECALL-REPRINT-TERMINAL-2: the correction belongs to the counter that voided.
                    $cancellationService->queueCorrectionReminders(
                        $sale,
                        $cancellationBatch,
                        false,
                        $operatorTerminalId,
                    );
                }

                foreach ($payments as $payment) {
                    $method   = PaymentMethod::findOrFail($payment['payment_method_id']);
                    $amount   = (float) $payment['amount'];
                    $tendered = isset($payment['tendered_amount']) && $payment['tendered_amount'] !== null
                        ? (float) $payment['tendered_amount']
                        : null;

                    if ($method->method_type === 'cash' && $tendered !== null && $tendered + 0.01 < $amount) {
                        throw ValidationException::withMessages([
                            'payments' => 'Cash tendered cannot be less than the amount applied. Collect the balance or apply an approved discount.',
                        ]);
                    }

                    $sale->payments()->create([
                        'payment_method_id' => $method->id,
                        'amount'            => $amount,
                        'tendered_amount'   => $tendered,
                        'change_amount'     => $method->method_type === 'cash' && $tendered !== null
                            ? max($tendered - $amount, 0)
                            : 0,
                        'bank_name'         => $payment['bank_name'] ?? null,
                        'account_no'        => $payment['account_no'] ?? null,
                        'transaction_ref'   => $payment['transaction_ref'] ?? null,
                        'card_last_four'    => $payment['card_last_four'] ?? null,
                        'cheque_no'         => $payment['cheque_no'] ?? null,
                        'cheque_date'       => $payment['cheque_date'] ?? null,
                        'notes'             => $payment['notes'] ?? null,
                    ]);
                }

                return $salesService->finalizePaidSale($sale);
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // SALE-IDEMPOTENCY-1/HARDEN-1: a concurrent identical request won the
            // race. Bounded retry until its (atomic) sale is visible, then replay /
            // conflict per the same rules. If it truly can't be resolved in budget,
            // return a retryable PENDING (never a 500) — the caller retries same uuid.
            if ($clientUuid !== null) {
                if ($winner = $idempotency->resolveFinalizedWithRetry($clientUuid)) {
                    return $this->idempotentReplayOrThrow($request, $idempotency, $winner, $payloadHash, $printOrchestrator);
                }
                throw new \App\Exceptions\SaleIdempotencyConflictException(null, \App\Exceptions\SaleIdempotencyConflictException::CODE_PENDING);
            }
            throw $e;
        } catch (RuntimeException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            return back()->withErrors(['sale' => $e->getMessage()])->withInput();
        }

        $printing = $directPayPrintState ? $printOrchestrator->orchestrate($sale) : null;

        return $this->saleResponse($request, $sale, false, $printing);
    }

    /**
     * SALE-IDEMPOTENCY-HARDEN-1: given an existing sale under this client_uuid,
     * decide replay vs conflict vs unverifiable — used by both the pre-check and
     * the concurrent-race resolution so they behave identically.
     *   verified hash matches   → replay (return existing sale)
     *   verified hash differs   → 409 SALE_IDEMPOTENCY_CONFLICT
     *   no stored hash          → 409 SALE_IDEMPOTENCY_UNVERIFIABLE (never silently replay)
     */
    private function idempotentReplayOrThrow(Request $request, \App\Services\Sales\SaleIdempotencyService $idempotency, SalesOrder $existing, string $payloadHash, DirectPayPrintOrchestrator $printOrchestrator)
    {
        if (! $idempotency->hasVerifiableHash($existing)) {
            throw new \App\Exceptions\SaleIdempotencyConflictException($existing->id, \App\Exceptions\SaleIdempotencyConflictException::CODE_UNVERIFIABLE);
        }

        if ($idempotency->payloadMatches($existing, $payloadHash)) {
            $printing = $existing->direct_pay_print_state
                ? $printOrchestrator->orchestrate($existing)
                : null;

            return $this->saleResponse($request, $existing, true, $printing);
        }

        throw new \App\Exceptions\SaleIdempotencyConflictException($existing->id);
    }

    /**
     * SALE-IDEMPOTENCY-1: unified sale response for a fresh sale or an idempotent
     * replay. The `idempotent_replay` flag lets the POS know this sale already
     * posted (it still ensures print jobs; see POS JS).
     */
    private function saleResponse(Request $request, SalesOrder $sale, bool $replay, ?array $printing = null): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'sale_id'           => $sale->id,
                'sale_no'           => $sale->sale_no,
                'redirect'          => url('/sales-orders/' . $sale->id),
                'idempotent_replay' => $replay,
                'printing'          => $printing,
            ]);
        }

        return redirect(url('/sales-orders/' . $sale->id))
            ->with('status', $replay ? 'This sale was already completed.' : 'Sale posted successfully.');
    }

    /**
     * SALE-IDEMPOTENCY-1: the customer's INTENDED sale, canonicalized for hashing.
     * INCLUDES the material intent (branch/terminal/customer/order type + delivery,
     * each line's product/variant/qty/price/discount/tax/modifiers/kind, and each
     * payment's method/amount/tender, plus discount/promo/tip). EXCLUDES CSRF, key
     * order, server-generated sale_no/ids, and browser-only fields.
     */
    private function canonicalSalePayload(array $data): array
    {
        // EDGE-LOCAL-POS-1: single source of truth shared with the offline Branch Server.
        return app(\App\Services\Sales\SaleIdempotencyService::class)->canonicalSalePayload($data);
    }

    public function show(SalesOrder $salesOrder)
    {
        // USER-DATA-SCOPE-1: out-of-scope sale ids are refused, not just hidden from the list.
        abort_if(
            app(\App\Services\Security\UserDataScope::class)->deniesSale(auth('tenant')->user(), $salesOrder),
            403,
            'This order belongs to another terminal or order type.'
        );

        $salesOrder->load([
            'branch',
            'terminal',
            'shift',
            'customer',
            'createdBy',
            'lines.product',
            'lines.variant',
            'payments.method',
            'ledgerEntries',
            'deliveryChannel',
            'deliveryRider',
            'riderAssignments',
        ]);

        $deliveryRiders = collect();
        if ($salesOrder->order_type === 'delivery') {
            $deliveryRiders = DeliveryRider::where('status', 'active')
                ->where(function ($query) use ($salesOrder) {
                    $query->whereNull('branch_id')->orWhere('branch_id', $salesOrder->branch_id);
                })
                ->orderBy('name')
                ->get();
        }

        return view('tenant.sales-orders.show', compact('salesOrder', 'deliveryRiders'));
    }

    public function updateRider(Request $request, SalesOrder $salesOrder)
    {
        abort_if(
            app(\App\Services\Security\UserDataScope::class)->deniesSale(auth('tenant')->user(), $salesOrder),
            403,
            'This order belongs to another terminal or order type.'
        );

        app(\App\Services\Edge\BranchOperatingModeService::class)
            ->assertSaleMutationAllowed(Branch::findOrFail($salesOrder->branch_id));

        $data = $request->validate([
            'delivery_rider_id' => ['required', 'integer', 'exists:delivery_riders,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $actor = auth('tenant')->user();

        DB::connection('tenant')->transaction(function () use ($salesOrder, $data, $actor) {
            $lockedSale = SalesOrder::whereKey($salesOrder->id)->lockForUpdate()->firstOrFail();

            abort_if(
                app(\App\Services\Security\UserDataScope::class)->deniesSale($actor, $lockedSale),
                403,
                'This order belongs to another terminal or order type.'
            );
            abort_unless($lockedSale->order_type === 'delivery', 422, 'Only delivery orders can have a rider.');
            abort_if(in_array($lockedSale->status, ['cancelled', 'returned'], true), 422, 'A closed order cannot be reassigned.');

            $channel = $lockedSale->deliveryChannel()->first();
            abort_if($channel && ! $channel->isOwn(), 422, 'External delivery-channel orders cannot be assigned to an internal rider.');

            $newRider = DeliveryRider::where('status', 'active')->find((int) $data['delivery_rider_id']);
            abort_unless($newRider, 422, 'Selected rider is not active.');
            abort_if(
                $newRider->branch_id && (int) $newRider->branch_id !== (int) $lockedSale->branch_id,
                422,
                'Selected rider is not active for this order branch.'
            );
            abort_if((int) $lockedSale->delivery_rider_id === (int) $newRider->id, 422, 'This rider is already assigned.');

            $oldRider = $lockedSale->deliveryRider()->first();
            $lockedSale->riderAssignments()->create([
                'branch_id' => $lockedSale->branch_id,
                'from_delivery_rider_id' => $oldRider?->id,
                'to_delivery_rider_id' => $newRider->id,
                'from_rider_name' => $oldRider?->name,
                'to_rider_name' => $newRider->name,
                'changed_by_user_id' => $actor?->id,
                'changed_by_name' => $actor?->name,
                'reason' => trim((string) ($data['reason'] ?? '')) ?: null,
                'created_at' => now(),
            ]);
            $lockedSale->update(['delivery_rider_id' => $newRider->id]);
        });

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Rider reassigned successfully.']);
        }

        return back()->with('status', 'Rider reassigned successfully.');
    }

    public function cancel(SalesOrder $salesOrder)
    {
        app(\App\Services\Edge\BranchOperatingModeService::class)
            ->assertSaleMutationAllowed(Branch::findOrFail($salesOrder->branch_id));

        if ($salesOrder->status === 'paid' || $salesOrder->inventory_posted) {
            return back()->withErrors([
                'sale' => 'Paid sale cannot be cancelled. Use sales return flow.',
            ]);
        }

        $salesOrder->update(['status' => 'cancelled']);

        return back()->with('status', 'Sale cancelled successfully.');
    }

    /**
     * Refuse a sale line that names a product with a zero / blank quantity.
     *
     * Validation already rejects an explicit 0 (min:0.001), but a BLANK quantity passed as
     * "nullable" and the line was then quietly filtered away — the item disappeared from the bill
     * and from the kitchen ticket with no error shown to the cashier. Fail loudly instead.
     */
    private function assertNoZeroQuantityLines(array $lines): void
    {
        foreach ($lines as $line) {
            if (empty($line['product_id'])) {
                continue;   // an empty spare row on the manual form — not a line at all
            }
            if ((float) ($line['quantity'] ?? 0) > 0) {
                continue;
            }

            throw ValidationException::withMessages([
                'lines' => 'Every item needs a quantity greater than zero. Remove the item instead of setting it to zero.',
            ]);
        }
    }

    private function validateSale(Request $request): array
    {
        $data = $request->validate([
            'branch_id'    => ['required', 'exists:branches,id'],
            'terminal_id'  => ['nullable', 'exists:terminals,id'],
            'customer_id'  => ['nullable', 'exists:customers,id'],
            'customer_name'  => ['nullable', 'string', 'max:190'],
            'customer_phone' => ['nullable', 'string', 'max:50'],
            'customer_email' => ['nullable', 'email', 'max:190'],
            'held_sale_id'                => ['nullable', 'exists:sales_orders,id'],
            'restaurant_table_session_id' => ['nullable', 'exists:restaurant_table_sessions,id'],
            'create_separate_order'       => ['nullable', 'boolean'],
            'order_source'        => ['nullable', Rule::in(['pos', 'manual'])],
            'client_uuid'         => ['nullable', 'string', 'max:36'],
            'kot_print_intent'    => ['nullable', Rule::in(['print', 'skip'])],
            'receipt_print_intent' => ['nullable', Rule::in(['print', 'skip'])],
            'order_type'          => ['required', Rule::in(['quick_sale', 'takeaway', 'dine_in', 'delivery'])],
            'delivery_channel_id' => ['nullable', 'exists:delivery_channels,id'],
            'delivery_rider_id'   => ['nullable', 'exists:delivery_riders,id'],
            'delivery_address'    => ['nullable', 'string', 'max:500'],
            'delivery_charge_amount' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            // Quick Sale requires a vehicle number AND a waiter; takeaway no longer captures a vehicle.
            'vehicle_number'      => ['nullable', 'string', 'max:50', 'required_if:order_type,quick_sale'],
            'restaurant_waiter_id' => ['nullable', 'integer', 'exists:restaurant_waiters,id', 'required_if:order_type,quick_sale'],
            'discount_type'       => ['required', Rule::in(['none', 'fixed', 'percent'])],
            'discount_value'      => ['nullable', 'numeric', 'min:0'],
            'promo_code'          => ['nullable', 'string', 'max:50'],
            'tip_amount'          => ['nullable', 'numeric', 'min:0'],
            'manager_approval_id' => ['nullable', 'exists:manager_approvals,id'],
            'notes'               => ['nullable', 'string'],

            'lines'                      => ['required', 'array'],
            'lines.*.product_id'         => ['nullable', 'exists:products,id'],
            'lines.*.sales_order_line_id' => ['nullable', 'integer'],
            'lines.*.product_variant_id' => ['nullable', 'exists:product_variants,id'],
            'lines.*.client_line_key'    => ['nullable', 'string', 'max:120'],
            'lines.*.parent_client_line_key' => ['nullable', 'string', 'max:120'],
            'lines.*.line_kind'          => ['nullable', Rule::in(['standard', 'combo_header', 'component', 'modifier'])],
            'lines.*.combo_id'           => ['nullable', 'exists:combos,id'],
            'lines.*.line_name'          => ['nullable', 'string', 'max:190'],
            'lines.*.quantity'           => ['nullable', 'numeric', 'min:0.001'],
            'lines.*.unit_price'         => ['nullable', 'numeric', 'min:0'],
            'lines.*.discount_amount'    => ['nullable', 'numeric', 'min:0'],
            'lines.*.tax_amount'         => ['nullable', 'numeric', 'min:0'],
            'lines.*.modifiers'          => ['nullable', 'string'],
            // ITEM-NOTE-1: the cashier's typed instruction for this item.
            'lines.*.kitchen_note'       => ['nullable', 'string', 'max:'.\App\Support\ItemNote::MAX],
            // MEDICAL-COUNTER-1: the pack a line is sold in (checked against the product in CounterPacks).
            'lines.*.pack_unit_id'       => ['nullable', 'integer'],
            'lines.*.entered_quantity'   => ['nullable', 'numeric', 'min:0'],
            'lines.*.entered_unit_code'  => ['nullable', 'string', 'max:10'],
            'lines.*.inventory_batch_id' => ['nullable', 'integer'],

            'void_items'                            => ['nullable', 'array'],
            'void_items.*.old_line_id'              => ['required_with:void_items', 'integer'],
            'void_items.*.reason_id'                => ['required_with:void_items', 'exists:void_reasons,id'],
            'void_items.*.quantity'                 => ['required_with:void_items', 'numeric', 'gt:0'],
            'void_items.*.manager_approval_id'      => ['nullable', 'exists:manager_approvals,id'],

            'payments'                         => ['required', 'array'],
            'payments.*.payment_method_id'     => ['nullable', 'exists:payment_methods,id'],
            'payments.*.amount'                => ['nullable', 'numeric', 'min:0.01'],
            'payments.*.tendered_amount'       => ['nullable', 'numeric', 'min:0'],
            'payments.*.bank_name'             => ['nullable', 'string', 'max:190'],
            'payments.*.account_no'            => ['nullable', 'string', 'max:190'],
            'payments.*.transaction_ref'       => ['nullable', 'string', 'max:190'],
            'payments.*.card_last_four'        => ['nullable', 'string', 'max:10'],
            'payments.*.cheque_no'             => ['nullable', 'string', 'max:190'],
            'payments.*.cheque_date'           => ['nullable', 'date'],
            'payments.*.notes'                 => ['nullable', 'string'],
        ]);

        // W2-B: every line's quantity made exact (3 decimals) and counted items whole, before price, stock or KOT reads it.
        $data['lines'] = \App\Support\LineQuantity::prepareSaleLines($data['lines']);

        return $this->validateDeliveryAttribution($data);
    }

    public function retryDirectPayPrinting(SalesOrder $salesOrder, DirectPayPrintOrchestrator $printOrchestrator)
    {
        if (!$salesOrder->direct_pay_print_state) {
            return response()->json(['message' => 'This sale has no Direct Pay print intent.'], 422);
        }
        if ($salesOrder->status !== 'paid') {
            return response()->json(['message' => 'Only a paid sale can resume Direct Pay printing.'], 422);
        }

        return response()->json([
            'sale_id' => $salesOrder->id,
            'sale_no' => $salesOrder->sale_no,
            'printing' => $printOrchestrator->orchestrate($salesOrder),
        ]);
    }

    private function validateDeliveryAttribution(array $data): array
    {
        if (($data['order_type'] ?? null) === 'delivery' && empty($data['customer_id'])) {
            // AGGREGATOR-CUSTOMER-OPTIONAL: an aggregator channel (Foodpanda etc.) owns the customer on
            // its own platform, so no customer record is required here. Own delivery still needs one —
            // we deliver, so we need the name/phone/address.
            $channel = ! empty($data['delivery_channel_id'])
                ? \App\Models\Tenant\DeliveryChannel::find($data['delivery_channel_id'])
                : null;
            if (! ($channel && $channel->type === 'aggregator')) {
                throw ValidationException::withMessages([
                    'customer_id' => 'Attach a customer before saving a delivery order.',
                ]);
            }
        }

        if (($data['order_type'] ?? null) !== 'delivery' || ! empty($data['restaurant_table_session_id'])) {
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

    private function resolveSellingPrice(Product $product, $variant, int $branchId, ?float $submittedPrice): float
    {
        // EDGE-LOCAL-POS-1: single source of truth shared with the offline Branch Server.
        return app(\App\Services\Sales\SalePricingService::class)
            ->resolveSellingPrice($product, $variant, $branchId, $submittedPrice);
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

    private function resolveTaxAmount(Product $product, float $quantity, float $unitPrice, float $lineDiscount, ?float $submittedTax): float
    {
        // EDGE-LOCAL-POS-1: single source of truth shared with the offline Branch Server.
        return app(\App\Services\Sales\SalePricingService::class)
            ->resolveTaxAmount($product, $quantity, $unitPrice, $lineDiscount, $submittedTax);
    }

    /**
     * SHIFT-TIMEZONE-BUSINESS-DATE-1 — resolve the open shift for a POS operation.
     *
     * A POS business operation requires an open shift on its terminal (universal — the rule
     * ignores terminals.requires_shift, so no terminal can bypass it). Non-POS order sources
     * (imported/online orders that never touch a terminal) are exempt. Delegates to the one
     * canonical ShiftService so Cloud and future Edge enforce identically.
     */
    private function resolveOpenShift(?Terminal $terminal, string $orderSource): ?Shift
    {
        $shiftService = app(ShiftService::class);

        // HARDEN-1: called inside the sale transaction — LOCK the open shift (FOR UPDATE) and
        // re-validate under the lock, so a concurrent shift close cannot close it out from under
        // this in-flight sale (no TOCTOU). Non-POS sources (imported/online) stay lenient.
        if ($orderSource === 'pos') {
            return $shiftService->lockOpenShiftForTerminal($terminal);
        }

        return $shiftService->activeShiftForTerminal($terminal);
    }
}
