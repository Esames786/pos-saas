@extends(isset($posRuntime) && $posRuntime->isEdge() ? 'layouts.pos' : 'layouts.app')
{{-- W-A: every endpoint of this shared screen comes from the runtime map; Online controllers pass no runtime → the Cloud one. --}}
@php $posRuntime = $posRuntime ?? app(\App\Support\Pos\CloudPosRuntimeFactory::class)->make(); @endphp

@section('title', 'Create Sales Return')

@push('styles')
<style>
    /* Big, easy −/+ stepper beside the box — replaces the tiny native spinner. */
    .return-qty-group .btn.return-step {
        font-size: 1.3rem; font-weight: 700; line-height: 1;
        min-width: 46px; padding: .35rem .6rem;
    }
    .return-qty-group .return-qty { font-size: 1.05rem; font-weight: 600; -moz-appearance: textfield; }
    .return-qty-group .return-qty::-webkit-outer-spin-button,
    .return-qty-group .return-qty::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
</style>
@endpush

@section('content')
@php
    // RETURN-NO-BILL-1: two ways on one screen. The tabs keep what the POS passed (embed, its counter).
    $mode = $mode ?? 'bill';
    // The no-bill way is a Cloud feature (Master switch) AND a runtime capability: the Branch Server has no processNoBillReturn twin,
    // so on Edge the tab never renders (capability returnWithoutBill OFF — see docs/status/edge-capability-differences.md).
    $noBillOn = \App\Support\TenantFeatures::on(\App\Support\TenantFeatures::RETURN_NO_BILL) && $posRuntime->can('returnWithoutBill');
    $keep = array_filter(['embed' => request('embed'), 'terminal_id' => request('terminal_id')]);
    $tabUrl = fn (array $extra) => $posRuntime->route('salesReturnCreatePage') . (($q = http_build_query($keep + $extra)) !== '' ? '?' . $q : '');
@endphp
<div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-3">
    <div>
        <h1 class="mb-1">Create Sales Return</h1>
        <p class="fw-medium text-muted mb-0">
            @if($mode === 'no_bill')
                The customer has no bill: add the items coming back, at today's price at most — stock goes back into its batch and the refund posts to the ledger.
            @else
                Search a paid sale, review its details, then return items — stock comes back and refunds post to the ledger.
            @endif
        </p>
    </div>
    <a href="{{ $posRuntime->route('salesReturnIndexPage') }}" class="btn btn-light">Back</a>
</div>

@if($noBillOn)
<nav class="mb-3" aria-label="How the item comes back">
    <ul class="nav nav-pills gap-2">
        <li class="nav-item">
            <a class="nav-link {{ $mode === 'bill' ? 'active' : 'border' }}" href="{{ $tabUrl([]) }}" @if($mode === 'bill') aria-current="page" @endif>
                <i class="ti ti-receipt me-1" aria-hidden="true"></i>With bill
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $mode === 'no_bill' ? 'active' : 'border' }}" href="{{ $tabUrl(['mode' => 'no_bill']) }}" @if($mode === 'no_bill') aria-current="page" @endif>
                <i class="ti ti-receipt-off me-1" aria-hidden="true"></i>Without bill
            </a>
        </li>
    </ul>
</nav>
@endif

@if($errors->any())
    <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
@endif

@if($mode === 'no_bill' && $noBillOn)
    @include('tenant.sales-returns.partials.no-bill')
@else

{{-- Step 1: find sale — searchable, branch-scoped --}}
<div class="card mb-3 {{ $salesOrder ? '' : 'border-primary-subtle' }}">
    <div class="card-header"><strong>Find Sale</strong> <span class="text-muted small ms-2">search by sale no, customer name, or phone — only your branches' paid sales appear</span></div>
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-md-7">
                <label for="sale-picker" class="form-label required">Sale</label>
                <select id="sale-picker" class="form-select">
                    @if($salesOrder)
                        <option value="{{ $salesOrder->id }}" selected>
                            {{ $salesOrder->sale_no }} — {{ $salesOrder->branch?->name }} — {{ number_format($salesOrder->grand_total, 2) }}
                        </option>
                    @endif
                </select>
                <div class="form-text">Start typing e.g. <code>SO-2026…</code>, a customer name, or a phone number.</div>
            </div>
        </div>
    </div>
</div>

@if($salesOrder)
@php
    $paymentSummary = $salesOrder->payments->map(fn ($p) => ($p->method?->name ?? 'Payment') . ' ' . number_format($p->amount, 2))->implode(' · ');
@endphp

{{-- Step 2: full order information --}}
<div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <span><strong>Sale <code>{{ $salesOrder->sale_no }}</code></strong>
            @if($salesOrder->status === 'partially_returned')
                <span class="badge bg-warning text-dark ms-1">Partially Returned</span>
            @else
                <span class="badge bg-success ms-1">Paid</span>
            @endif
        </span>
        <span class="small text-muted">{{ app(\App\Support\TenantClock::class)->formatSale($salesOrder, 'Y-m-d H:i') }}</span>
    </div>
    <div class="card-body row g-3 small">
        <div class="col-6 col-md-2"><div class="text-muted">Branch</div><div class="fw-semibold">{{ $salesOrder->branch?->name }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Order Type</div><div class="fw-semibold">{{ ucwords(str_replace('_', ' ', $salesOrder->order_type)) }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Terminal</div><div class="fw-semibold">{{ $salesOrder->terminal?->name ?? '—' }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Waiter</div><div class="fw-semibold">{{ $salesOrder->restaurantWaiter?->name ?? '—' }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Table</div><div class="fw-semibold">{{ $salesOrder->restaurantTable?->table_no ?? '—' }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Cashier</div><div class="fw-semibold">{{ $salesOrder->createdBy?->name ?? '—' }}</div></div>
        <div class="col-6 col-md-3"><div class="text-muted">Customer</div><div class="fw-semibold">{{ $salesOrder->customer?->name ?? $salesOrder->customer_name ?? 'Walk-in' }}{{ $salesOrder->customer_phone ? ' · ' . $salesOrder->customer_phone : '' }}</div></div>
        <div class="col-6 col-md-3"><div class="text-muted">Payments</div><div class="fw-semibold">{{ $paymentSummary ?: '—' }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Subtotal</div><div class="fw-semibold">{{ number_format($salesOrder->subtotal, 2) }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Discount</div><div class="fw-semibold">-{{ number_format($salesOrder->discount_amount, 2) }}</div></div>
        <div class="col-6 col-md-2"><div class="text-muted">Tax</div><div class="fw-semibold">+{{ number_format($salesOrder->tax_amount, 2) }}</div></div>
        @if((float) $salesOrder->service_charge_amount > 0)
            <div class="col-6 col-md-2"><div class="text-muted">Service Charge</div><div class="fw-semibold">+{{ number_format($salesOrder->service_charge_amount, 2) }}</div></div>
        @endif
        @if((float) $salesOrder->delivery_charge_amount > 0)
            <div class="col-6 col-md-2"><div class="text-muted">Delivery Charge</div><div class="fw-semibold">+{{ number_format($salesOrder->delivery_charge_amount, 2) }}</div></div>
        @endif
        @if((float) $salesOrder->tip_amount > 0)
            <div class="col-6 col-md-2"><div class="text-muted">Tip</div><div class="fw-semibold">+{{ number_format($salesOrder->tip_amount, 2) }}</div></div>
        @endif
        <div class="col-6 col-md-2"><div class="text-muted">Grand Total</div><div class="fw-bold">{{ number_format($salesOrder->grand_total, 2) }}</div></div>
        @if((float) $salesOrder->service_charge_amount > 0 || (float) $salesOrder->delivery_charge_amount > 0 || (float) $salesOrder->tip_amount > 0)
            <div class="col-12">
                <div class="alert alert-info py-2 mb-0">Item refunds include proportional line discount and tax. The delivery charge is refunded only when the whole order comes back — a partial return keeps it, because the trip was still made. Service and tip charges are shown for audit but are not automatically refunded.</div>
            </div>
        @endif
    </div>
</div>

{{-- Step 3: select lines to return --}}
<form method="POST" action="{{ $posRuntime->route('salesReturnStore') }}" novalidate id="return-form">
    @csrf
    {{-- UB-06: this form is posted once — a double click or a retry shows the return it already made --}}
    <input type="hidden" name="submission_key" value="{{ old('submission_key') ?: \App\Support\SubmissionKey::fresh() }}">
    <input type="hidden" name="sales_order_id" value="{{ $salesOrder->id }}">
    {{-- REFUND-SHIFT-1: the counter paying the refund (the POS Return button passes the one it is on) --}}
    <input type="hidden" name="terminal_id" value="{{ request()->integer('terminal_id') ?: '' }}">

    <div class="card mb-3">
        <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
            <strong>Select Lines to Return</strong>
            <span class="small text-muted">Suggested refund updates as you enter quantities.</span>
        </div>
        <div class="card-body table-responsive p-0">
            <table class="table table-nowrap align-middle mb-0">
                <caption class="visually-hidden">Sale lines available to return</caption>
                {{-- Headings may wrap to two lines so the whole row fits the card without a sideways scroll. --}}
                <thead class="table-light" style="white-space:normal">
                <tr>
                    <th scope="col">Product</th>
                    <th scope="col">Variant</th>
                    <th scope="col" class="text-end">Unit Price</th>
                    <th scope="col" class="text-end">Sold Qty</th>
                    <th scope="col" class="text-end">Already Returned</th>
                    <th scope="col" class="text-end">Returnable</th>
                    <th scope="col">Return Qty</th>
                    <th scope="col" class="text-end">Line Refund</th>
                </tr>
                </thead>
                <tbody>
                @foreach($salesOrder->lines as $i => $line)
                    @php
                        $returnable = (float) $line->quantity - (float) $line->returned_quantity;
                        $allocation = $returnAllocations->get($line->id, ['discount' => 0, 'tax' => 0]);
                        $remainingDiscount = max((float) $allocation['discount'] - (float) $line->returnLines->sum('discount_amount'), 0);
                        $remainingTax = max((float) $allocation['tax'] - (float) $line->returnLines->sum('tax_amount'), 0);
                        // Step the Return Qty the way the item was sold: whole units (unit_type 'quantity')
                        // jump by 1; weight/volume/length jump by 0.001. Falls back to the sold qty's own
                        // granularity when the product/unit is gone (deleted product on an old sale).
                        $qtyUnit = $line->product?->unit;
                        $qtyStep = $qtyUnit
                            ? ($qtyUnit->unit_type !== 'quantity' ? '0.001' : '1')
                            : (fmod((float) $line->quantity, 1.0) === 0.0 ? '1' : '0.001');
                        // MEDICAL-COUNTER-1: a line sold in a pack ("2 Strip") is returned in whole packs.
                        $inPack = $line->base_quantity !== null && \App\Support\CounterPacks::sizeOf($line) > 0;
                        if ($inPack) {
                            $qtyStep = '1';
                        }
                        $qtyUnitLabel = $line->unit_code ?: $qtyUnit?->code;
                        $qtyText = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ''), '0'), '.') . ($qtyUnitLabel ? ' ' . $qtyUnitLabel : '');
                        // RETURN-RESTOCK-1: only goods that sit on a shelf are asked; a perishable starts at "No".
                        $askShelf = (bool) ($line->product?->is_stock_tracked);
                        $shelfDefault = ! ($line->product?->is_perishable);
                        $canReturn = $returnable > 0;
                    @endphp
                    <tr class="return-line"
                        data-quantity="{{ (float) $line->quantity }}"
                        data-returned-qty="{{ (float) $line->returned_quantity }}"
                        data-price="{{ (float) $line->unit_price }}"
                        data-discount-per-unit="{{ $returnable > 0 ? $remainingDiscount / $returnable : 0 }}"
                        data-tax-per-unit="{{ $returnable > 0 ? $remainingTax / $returnable : 0 }}">
                        <td>
                            <input type="hidden" name="lines[{{ $i }}][sales_order_line_id]" value="{{ $line->id }}">
                            {{ $line->product_name }}
                        </td>
                        <td>{{ ($line->variant_name && $line->variant_name !== $line->product_name) ? $line->variant_name : '—' }}</td>
                        <td class="text-end">{{ number_format($line->unit_price, 2) }}</td>
                        <td class="text-end">{{ $qtyText($line->quantity) }}</td>
                        <td class="text-end">{{ $qtyText($line->returned_quantity) }}</td>
                        <td class="text-end">
                            <span class="badge {{ $returnable > 0 ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis' }}">{{ $qtyText($returnable) }}</span>
                            @if($inPack)<small class="d-block text-muted">1 {{ $line->unit_code }} = {{ rtrim(rtrim(number_format(\App\Support\CounterPacks::sizeOf($line), 4, '.', ''), '0'), '.') }} {{ $qtyUnit?->name ?? 'units' }}</small>@endif
                        </td>
                        <td>
                            {{-- Unit-aware stepper: the −/+ buttons jump by exactly one sold unit (whole = 1,
                                 weight/volume = 0.001), so returning is one click per unit instead of fighting
                                 a 0.001 spinner. readonly (NOT disabled) on a fully-returned line still posts
                                 its 0 so the backend keeps the other lines (a disabled input drops its value,
                                 which failed "lines.N.quantity is required" and blocked the whole return). --}}
                            <div class="input-group return-qty-group" style="width:172px;margin-left:auto">
                                <button type="button" class="btn btn-outline-secondary return-step" data-dir="-1"
                                        tabindex="-1" aria-label="Decrease return quantity" {{ $canReturn ? '' : 'disabled' }}>&minus;</button>
                                {{-- W2-B: after a refusal the cashier gets back what they typed, not zeros. --}}
                                <input type="number" step="{{ $qtyStep }}" min="0" max="{{ $returnable }}"
                                       name="lines[{{ $i }}][quantity]"
                                       class="form-control text-center return-qty"
                                       data-step="{{ $qtyStep }}"
                                       aria-label="Return quantity for {{ $line->product_name }}"
                                       value="{{ old('lines.' . $i . '.quantity', 0) }}"
                                       {{ $canReturn ? '' : 'readonly' }}>
                                <button type="button" class="btn btn-outline-secondary return-step" data-dir="1"
                                        tabindex="-1" aria-label="Increase return quantity" {{ $canReturn ? '' : 'disabled' }}>+</button>
                            </div>
                            @unless($canReturn)
                                <small class="text-muted d-block text-end mt-1">Fully returned</small>
                            @endunless
                            @if($askShelf && $canReturn)
                                {{-- RETURN-RESTOCK-1: under the stepper, not a column of its own (the row must fit the card).
                                     Back on shelf = back in stock (its own batch); thrown away = opened, spoilt. --}}
                                <select name="lines[{{ $i }}][restock]" class="form-select form-select-sm mt-1" style="width:172px;margin-left:auto"
                                        aria-label="Does {{ $line->product_name }} go back on the shelf?">
                                    @php $shelfPick = (string) old('lines.' . $i . '.restock', $shelfDefault ? '1' : '0'); @endphp
                                    <option value="1" @selected($shelfPick === '1')>Back on shelf</option>
                                    <option value="0" @selected($shelfPick === '0')>Thrown away</option>
                                </select>
                            @endif
                        </td>
                        <td class="text-end line-refund">0.00</td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot class="table-light fw-semibold">
                    <tr id="delivery-refund-row" class="d-none">
                        <td colspan="7" class="text-end">Plus Delivery Charge (whole order returned)</td>
                        <td class="text-end amt">0.00</td>
                    </tr>
                    <tr>
                        <td colspan="7" class="text-end">Suggested Refund</td>
                        <td class="text-end" id="suggested-refund">0.00</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><strong>Refund Details</strong></div>
        <div class="card-body row g-3">
            <div class="col-md-4">
                <label for="refund_method" class="form-label required">Refund Method</label>
                {{-- "— None —" used to be selectable AND the default: a return could be posted with
                     no refund method, which credits Undeposited Funds and records NO cash movement,
                     so money sat in suspense and the drawer never reconciled. Goods coming back
                     always means money going back — the method must be stated. --}}
                @php $refundDefault = old('refund_method', $defaultRefundMethod ?? null); @endphp
                <select id="refund_method" name="refund_method" required
                        class="form-select @error('refund_method') is-invalid @enderror">
                    <option value="" disabled @selected(! $refundDefault)>Select refund method</option>
                    <option value="cash"          @selected($refundDefault === 'cash')>Cash</option>
                    {{-- Non-cash refunds are a runtime capability (Edge: cash-only policy, hint from the runtime). --}}
                    @php $refundNonCashOff = ! $posRuntime->can('nonCashTender'); $refundHint = $posRuntime->labels['refundOnlineRequired'] ?? $posRuntime->capabilityHint('nonCashTender'); @endphp
                    <option value="bank_transfer" @selected($refundDefault === 'bank_transfer') @disabled($refundNonCashOff) @if($refundNonCashOff) title="{{ $refundHint }}" @endif>Bank Transfer</option>
                    <option value="card"          @selected($refundDefault === 'card') @disabled($refundNonCashOff) @if($refundNonCashOff) title="{{ $refundHint }}" @endif>Card</option>
                    <option value="other"         @selected($refundDefault === 'other') @disabled($refundNonCashOff) @if($refundNonCashOff) title="{{ $refundHint }}" @endif>Other</option>
                </select>
                @error('refund_method') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>

            <div class="col-md-3">
                <label for="refund_amount" class="form-label">Calculated Refund Amount</label>
                <input id="refund_amount" type="number" step="0.01" min="0"
                       name="refund_amount"
                       class="form-control @error('refund_amount') is-invalid @enderror"
                       value="{{ old('refund_amount', 0) }}" readonly>
                <div class="form-text">Based on selected item quantities, proportional line discount, and line tax.</div>
                @error('refund_amount') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>

            <div class="col-md-12">
                <label for="reason" class="form-label">Reason</label>
                <textarea id="reason" name="reason" rows="2"
                          class="form-control @error('reason') is-invalid @enderror">{{ old('reason') }}</textarea>
                @error('reason') <div class="invalid-feedback">{{ $message }}</div> @enderror
            </div>
        </div>
    </div>

    <div class="d-flex gap-2 mb-4">
        <button class="btn btn-primary" type="submit">Post Return</button>
        <a href="{{ $posRuntime->route('salesReturnIndexPage') }}" class="btn btn-light">Cancel</a>
    </div>
</form>
@endif

@push('scripts')
@unless($posRuntime->isEdge())
{{-- layouts.app (Online) does not carry the shared POS transport; layouts.pos (Edge) already does. --}}
<script>window.POS_RUNTIME = window.POS_RUNTIME || @json($posRuntime);</script>
@include('tenant.pos.js.pos-runtime')
@endunless
<script>
(function () {
    var $ = window.jQuery;

    // Sale picker: searchable, branch-scoped; picking reloads with the sale.
    if ($ && $.fn.select2) {
        $('#sale-picker').select2({
            width: '100%', placeholder: 'Search sale no / customer / phone…', minimumInputLength: 1,
            ajax: {
                url: @json($posRuntime->route('salesReturnSearch')), dataType: 'json', delay: 200, cache: false,
                data: function (params) { return { q: params.term || '', page: params.page || 1 }; },
                processResults: function (data, params) {
                    params.page = params.page || 1;
                    return { results: data.results || [], pagination: { more: !!(data.pagination && data.pagination.more) } };
                },
            },
        }).on('select2:select', function (e) {
            // keep how the page was opened (inside the POS window, and its counter) when another bill is picked — through the
            // runtime route (the shared screen is rendered on both runtimes; Edge has no /sales-returns/create URL)
            var keep = new URLSearchParams(window.location.search);
            keep.set('sales_order_id', e.params.data.id);
            window.location = @json($posRuntime->route('salesReturnCreatePage')) + '?' + keep.toString();
        });
    }

    var form = document.getElementById('return-form');
    if (!form) return;

    // Delivery still on the order after any earlier partial returns took their share.
    var outstandingDelivery = {{ (float) $outstandingDelivery }};

    /** Does every customer-facing line end up fully returned once this return posts? */
    function orderCompletelyReturned() {
        var complete = true;
        document.querySelectorAll('tr.return-line').forEach(function (row) {
            var qtyEl = row.querySelector('.return-qty');
            var takingNow = parseFloat(qtyEl && qtyEl.value || 0);
            var accountedFor = parseFloat(row.dataset.returnedQty || 0) + takingNow;
            if (accountedFor + 0.000001 < parseFloat(row.dataset.quantity || 0)) complete = false;
        });
        return complete;
    }

    function recalc() {
        var total = 0;
        document.querySelectorAll('tr.return-line').forEach(function (row) {
            var qtyEl = row.querySelector('.return-qty');
            var qty = parseFloat(qtyEl && qtyEl.value || 0);
            var max = parseFloat(qtyEl && qtyEl.max || 0);
            if (qtyEl) qtyEl.classList.toggle('is-invalid', qty > max);
            var gross = qty * parseFloat(row.dataset.price || 0);
            var discount = qty * parseFloat(row.dataset.discountPerUnit || 0);
            var tax = qty * parseFloat(row.dataset.taxPerUnit || 0);
            var refund = gross - discount + tax;
            row.querySelector('.line-refund').textContent = refund.toFixed(2);
            total += refund;
        });
        // The delivery charge comes back only when nothing of the order is left — mirror the
        // server rule exactly, or the posted refund would not match this preview and the sale
        // would be rejected at submit.
        var deliveryRow = document.getElementById('delivery-refund-row');
        var delivery = orderCompletelyReturned() ? outstandingDelivery : 0;
        if (deliveryRow) {
            deliveryRow.classList.toggle('d-none', delivery <= 0);
            deliveryRow.querySelector('.amt').textContent = delivery.toFixed(2);
        }
        total += delivery;

        document.getElementById('suggested-refund').textContent = total.toFixed(2);
        var refundMethod = document.getElementById('refund_method').value;
        document.getElementById('refund_amount').value = refundMethod ? total.toFixed(2) : '0.00';
        return total;
    }
    document.addEventListener('input', function (e) {
        if (e.target.classList && e.target.classList.contains('return-qty')) recalc();
    });
    // −/+ stepper: jump by exactly one sold unit, clamp to [0, returnable], then fire the same
    // input event the refund preview listens on. Float-safe for 0.001 (weight) increments.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('.return-step');
        if (!btn) return;
        var group = btn.closest('.return-qty-group');
        var input = group && group.querySelector('.return-qty');
        if (!input || input.hasAttribute('readonly')) return;
        var step = parseFloat(input.dataset.step) || 1;
        var dir = parseFloat(btn.dataset.dir) || 1;
        var max = parseFloat(input.max);
        var decimals = (String(step).split('.')[1] || '').length;
        var next = parseFloat(((parseFloat(input.value) || 0) + dir * step).toFixed(decimals));
        if (next < 0) next = 0;
        if (!isNaN(max) && next > max) next = max;
        input.value = next;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    document.getElementById('refund_method').addEventListener('change', recalc);

    form.addEventListener('submit', function (e) {
        if (this.dataset.confirmed) return;
        e.preventDefault();
        var totalQty = 0, over = false;
        document.querySelectorAll('tr.return-line .return-qty').forEach(function (el) {
            var q = parseFloat(el.value || 0);
            totalQty += q;
            if (q > parseFloat(el.max || 0)) over = true;
        });
        if (totalQty <= 0) {
            Swal.fire({ icon: 'warning', title: 'Nothing to return', text: 'Enter a return quantity on at least one line.' });
            return;
        }
        if (over) {
            Swal.fire({ icon: 'error', title: 'Quantity too high', text: 'A return quantity exceeds the returnable amount.' });
            return;
        }
        var f = this;
        var suggested = recalc();
        var refundMethod = document.getElementById('refund_method').value;
        var refund = parseFloat(document.getElementById('refund_amount').value || 0);
        if (refundMethod && Math.abs(refund - suggested) > 0.01) {
            Swal.fire({ icon: 'error', title: 'Refund amount mismatch', text: 'Use the calculated item refund of ' + suggested.toFixed(2) + '.' });
            return;
        }
        Swal.fire({
            title: 'Post this sales return?',
            html: 'Returned stock goes back into the branch.' + (refund > 0 ? '<br>Refund: <strong>' + refund.toFixed(2) + '</strong>' : '<br>No refund recorded.'),
            icon: 'question', showCancelButton: true, confirmButtonText: 'Post Return',
        }).then(function (res) {
            if (! res.isConfirmed) { return; }
            {{-- RETURN-MANAGER-APPROVAL-1: ask for the PIN only where the branch asks for it. This
                 modal is a convenience, NOT the guard — the controller refuses an unapproved return
                 whether or not this ever ran. --}}
            @if($needsManagerApproval)
                askManagerPin(f, refund);
            @else
                f.dataset.confirmed = '1'; f.submit();
            @endif
        });
    });

    @if($needsManagerApproval)
    /** The same verify endpoint the POS uses for cancellations, with its own action type. */
    // RETURN-PIN-KEYBOARD-1 (23 Dec 2026): no inputmode="numeric" — a PIN may hold letters, and a phone showed only a
    // number pad here, so a return could not be approved from a phone. The phone must not capitalise the first letter either.
    var RETURN_PIN_FIELD = { id: 'return-manager-pin', placeholder: 'Manager PIN', attrs: 'autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"' };
    function askManagerPin(form, refund) {
        Swal.fire({
            title: 'Manager approval',
            html: 'This branch needs a manager to approve a return.'
                + (refund > 0 ? '<br>Refund: <strong>' + refund.toFixed(2) + '</strong>' : '')
                // shared prompt: the Online PIN field (unchanged) or the Edge employee code + credential (one row)
                + POS.managerCredentialFieldsHtml(RETURN_PIN_FIELD),
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Approve & post',
            focusConfirm: false,
            // MANAGER-PIN-ENTER-1: Enter approves, like every manager code box — on the SHARED prompt (Edge: employee code +
            // credential; Online: PIN), so the first field is chosen by POS.managerCredentialFocus and Enter works from either.
            didOpen: function (popup) {
                POS.managerCredentialFocus(RETURN_PIN_FIELD);
                popup.querySelectorAll('input.swal2-input').forEach(function (box) { box.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); Swal.clickConfirm(); } }); });
            },
            preConfirm: function () {
                var credential = POS.managerCredentialFromPrompt(RETURN_PIN_FIELD);   // {pin} | {manager_employee_code, manager_credential}
                if (! credential) { Swal.showValidationMessage('Enter the manager PIN'); return false; }

                return fetch(@json($posRuntime->route('managerVerify')), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify(Object.assign(credential, {
                        action_type: 'sales_return',
                        // The figure the manager is reading as they type the PIN. The server binds
                        // the approval to it, and SalesReturnService independently refuses any
                        // amount that does not match what the chosen lines actually come to.
                        payload: {
                            sales_order_id: {{ (int) $salesOrder->id }},
                            branch_id: {{ (int) $salesOrder->branch_id }},
                            refund_method: document.getElementById('refund_method').value,
                            refund_amount: Math.round(refund * 100) / 100,
                        },
                    })),
                }).then(function (r) {
                    return r.json().then(function (d) {
                        if (! r.ok) { throw new Error(d.message || 'Approval failed'); }
                        return d;
                    });
                }).catch(function (e) {
                    Swal.showValidationMessage(e.message || 'Approval failed');
                    return false;
                });
            },
        }).then(function (res) {
            if (! res.isConfirmed || ! res.value || ! res.value.approval_id) { return; }
            var hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.name = 'manager_approval_id';
            hidden.value = res.value.approval_id;
            form.appendChild(hidden);
            form.dataset.confirmed = '1';
            form.submit();
        });
    }
    @endif

    recalc();
})();
</script>
@endpush
@endif
@endsection
