<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Receipt — {{ $salesOrder->sale_no ?? $salesOrder->order_no }}</title>
    <style>
        @php
            $fontSize  = $layout?->font_size ?? 12;
            $paperSize = $layout?->paper_size ?? '80mm';
            $width     = match($paperSize) { '58mm' => '52mm', '80mm' => '72mm', default => '180mm' };

            // THE LAYOUT SETTING'S SIZE NOW REACHES THIS PREVIEW TOO.
            // The thermal receipt prints item lines and the totals block TALLER once font_size
            // crosses the same bands EscPosPayloadService::scaleFor() uses (receipts scale in
            // height only — the money columns need their width). This preview showed everything
            // at one flat px size, so the client compared a double-height paper bill with a small
            // uniform preview and rightly called them different. Item and totals rows now grow by
            // the same bands. The header staying smaller than the items is faithful: that is
            // exactly how the paper prints.
            //
            // A TABLE carries the growth safely — the amount column keeps its own cell, so unlike
            // the ESC/POS 42-character composition, bigger type here cannot break the alignment;
            // long names simply wrap inside their cell, as they already do.
            $growBand = match (true) { $fontSize <= 14 => 1.0, $fontSize <= 20 => 1.45, default => 1.9 };
            // Item rows carry their own size (item_font_size) so a long-name row can shrink without
            // touching the totals block — mirrors EscPosPayloadService's $rowTall. Null = document font.
            $itemFont = $layout?->item_font_size ?? $fontSize;
            $itemBand = match (true) { $itemFont <= 14 => 1.0, $itemFont <= 20 => 1.45, default => 1.9 };
            // RECEIPT-CUSTOMER-SIZE-1: Customer / Phone / Deliver to carry their own size, same bands as
            // the paper. NULL = no style attribute at all, so the preview stays byte-for-byte as before.
            $customerFont = $layout?->customer_font_size ?? null;
            $customerBand = $customerFont === null ? 1.0
                : match (true) { $customerFont <= 14 => 1.0, $customerFont <= 20 => 1.45, default => 1.9 };
            $customerStyle = $customerBand != 1.0 ? ' style="font-size: ' . $customerBand . 'em"' : '';
            // SHIFT-TIMEZONE-BUSINESS-DATE-HARDEN-1: print in the ORIGINAL operational timezone —
            // frozen shift tz first, then branch, then default — so changing the branch timezone
            // later never shifts a historical receipt/reprint's time.
            $clock = app(\App\Support\TenantClock::class);
            $printTz = $clock->normalize($salesOrder->shift?->timezone_name)
                ?? $clock->normalize($salesOrder->branch?->timezone)
                ?? \App\Support\TenantClock::DEFAULT_TIMEZONE;
            // ONE visibility rule, identical to EscPosPayloadService: no layout row at all means
            // show everything; once a row exists its stored value decides. Written as
            // "!( ... === false)" this blade showed a NULL column that the thermal payload hid,
            // so the on-screen preview and the paper could disagree.
            $show = fn (string $field) => $layout === null ? true : (bool) ($layout->{$field} ?? false);
            // Column divider lines between Item | Qty | Rate | Amount, matching the thermal `|`.
            $dividers = $show('show_column_dividers');
        @endphp
        /* THE ROLL STARTED A FINGER'S WIDTH DOWN THE PAGE.
           No @page rule was ever declared, so the browser applied its own default page size and
           ~10mm margins on every side. On a continuous roll that prints as a blank band above the
           receipt and wasted paper below it. "size: <width> auto" asks for a roll-height page
           instead of a sheet, and margin 0 hands the whole width back to us. */
        @page { size: {{ $width }} auto; margin: 0; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Courier New', Courier, monospace;
            font-size: {{ $fontSize }}px;
            width: {{ $width }};
            margin: 0 auto;
            padding: 4px;
            color: #000;
        }
        .center  { text-align: center; }
        .right   { text-align: right; }
        .bold    { font-weight: bold; }
        hr       { border: none; border-top: 1px dashed #000; margin: 4px 0; }
        table    { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td       { vertical-align: top; }
        /* ONE LINE PER ITEM, LIKE THE PAPER.
           This was a four-column table (Item/Qty/Price/Total) on a 72mm slip. There is not enough
           room for four columns, so the name was squeezed into a third of the width and
           "Chicken Biryani (1/2 kg)" wrapped over three lines — while the thermal receipt printed
           the same item on a single tidy line. That is why the final bill looked right and the
           preview did not. The description now carries the quantity, exactly as
           EscPosPayloadService::receipt() composes it, leaving the whole remaining width to the
           amount. Two columns also make the old number collision ("11,200.001,200.00")
           impossible rather than merely padded apart. */
        /* Item | Qty | Rate | Amount. table-layout:fixed + these widths give the numeric columns
           enough fixed room that Qty/Rate/Amount never overflow into each other, even for large
           values (2 / 1,200 / 2,400 collided as "21,2002,400" under auto layout). The name column
           WRAPS (word-break), so trimming its share costs extra lines, not readability. Font is
           unchanged — only the horizontal share of each column moved. */
        .item-name  { width: 46%; word-break: break-word; font-size: 0.85em; }
        .item-qty   { width: 12%; text-align: right; white-space: nowrap; padding-left: 4px; }
        .item-rate  { width: 20%; text-align: right; white-space: nowrap; padding-left: 4px; }
        .item-total { width: 22%; text-align: right; white-space: nowrap; padding-left: 4px; }
        /* A dashed rule under every item row, so each item reads as its own box — matches the
           separator the thermal receipt now prints after each item. */
        tbody.grow td { border-bottom: 1px dashed #999; padding: 3px 0; }
        /* WEBSITE-ADDON-OWN-LINE-1: an item and its paid add-on rows read as ONE box — the rule only after the last. */
        tbody.grow tr.has-addon td { border-bottom: none; }
        .totals td:first-child { width: 60%; text-align: right; padding-right: 4px; }
        .totals td:last-child  { width: 40%; text-align: right; white-space: nowrap; }
        /* What the customer reads — items and money — at the paper's scale. em, so the header
           font_size stays the base and the band multiplies it, print and screen alike. */
        .grow td { font-size: {{ $growBand }}em; }
        /* Item rows carry their own band (item_font_size); wins over .grow td as it is declared
           later with equal specificity. */
        tbody.items td { font-size: {{ $itemBand }}em; }
        /* Column divider lines — vertical rules between Item | Qty | Rate | Amount, drawn through
           the header and every row, matching the `|` the thermal ticket now prints. */
        table.col-div td { border-left: 1px solid #000; }
        table.col-div td:first-child { border-left: none; }
        .print-btn { display: block; margin: 12px auto; padding: 8px 24px; cursor: pointer; font-size: 14px; }
        /* 320px left the slip swimming in the modal and every character smaller than it needed
           to be. Screen-only: the printed page still sizes from the paper width via @page. */
        @media screen { body { width: 400px; } }
        @media print  {
            .print-btn, .no-print { display: none !important; }
            /* Own the full roll width: the outer margin is gone, so only a hair of padding to keep
               ink off the paper edge. */
            body { width: {{ $width }}; margin: 0; padding: 1mm 1.5mm 0; }
        }
    </style>
</head>
<body>
@php
    // Piece units ("2 EA") are noise on a ticket — print the number alone; real measures still show.
    $unitSuffix = fn ($code) => ($code && ! in_array(strtoupper(trim((string) $code)), ['EA','EACH','PC','PCS','PIECE','PIECES','NOS','NO','UNIT','UNITS','QTY'], true)) ? ' ' . $code : '';
    // Money WITHOUT a forced ".00" — a whole-rupee price shows "3,500", genuine paisa still show
    // ("449.50"). Nothing is rounded; only trailing zeros drop, freeing width for the item name.
    $money = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
@endphp

@if($show('show_logo') && $layout?->logo_path)
<div class="center" style="margin-bottom:4px">
    <img src="{{ asset('storage/' . $layout->logo_path) }}" style="max-width:80px;max-height:40px">
</div>
@endif

@if($show('show_branch_name'))
<div class="center bold">{{ $salesOrder->branch?->name }}</div>
@endif

@if($show('show_branch_address') && $salesOrder->branch?->address)
<div class="center">{{ $salesOrder->branch->address }}</div>
@endif

@if($show('show_branch_phone') && $salesOrder->branch?->phone)
<div class="center">Tel: {{ $salesOrder->branch->phone }}</div>
@endif

@if($show('show_tax_number') && $salesOrder->branch?->tax_number)
<div class="center">Tax No: {{ $salesOrder->branch->tax_number }}</div>
@endif

@if($layout?->header_text)
<div class="center" style="margin-top:4px">{{ $layout->header_text }}</div>
@endif

<hr>

<div class="bold center">{{ ($isPreview ?? false) ? 'BILL PREVIEW' : 'RECEIPT' }}</div>
@if($show('show_order_type'))
<div class="bold center">** {{ strtoupper(str_replace('_', ' ', $salesOrder->order_type ?? 'SALE')) }} **</div>
@endif

<hr>

{{-- ORDER-DAY-NO-1: the number the counter calls out (DI-129), big, above the long receipt number — only where the
     switch is SAVED on (never $show(): that treats a missing switch as on). Mirrors EscPosPayloadService::receipt(). --}}
@php $dayNoText = (data_get($layout, 'show_day_no') === true) ? trim((string) data_get($salesOrder, 'day_no', '')) : ''; @endphp
@if($dayNoText !== '')
<div class="center bold" style="font-size:2em;line-height:1.15">Order No: {{ $dayNoText }}</div>
@endif

@if($show('show_order_no'))
<div>Order: <span class="bold">{{ $salesOrder->sale_no ?? $salesOrder->order_no }}</span></div>
@endif

{{-- BILL-BARCODE-1: the bill number, big, for the billing counter's scanner. Only where the layout switch is
     SAVED on (never $show(): that treats a missing switch as on, and every tenant would get a barcode). --}}
@php
    $billCode = (data_get($layout, 'show_bill_barcode') === true)
        ? (data_get($salesOrder, 'bill_code') ?: (data_get($salesOrder, 'id') ? \App\Support\Code128::billCode((int) data_get($salesOrder, 'id')) : null))
        : null;
@endphp
@if($billCode)
<div class="center" style="margin:6px 0 2px">{!! \App\Support\Code128::svg($billCode, 60, 2) !!}</div>
<div class="center bold" style="font-size:1.25em;letter-spacing:.08em">{{ $billCode }}</div>
@endif

<div>Date: {{ ($salesOrder->sale_date ?? $salesOrder->created_at)?->copy()->timezone($printTz)->format('d/m/Y h:i A') }}</div>

@if($show('show_cashier_name') && $salesOrder->createdBy)
<div>Cashier: {{ $salesOrder->createdBy->name }}</div>
@endif

{{-- BOLD: what the rider reads at the door — who, which number, which address. Matches the
     thermal payload, which bolds the same lines. --}}
@if($show('show_customer_name'))
    @php
        $billCustomerName = $salesOrder->customer_name ?: $salesOrder->customer?->name;
        $billCustomerPhone = $salesOrder->customer_phone ?: $salesOrder->customer?->phone;
    @endphp
    @if($billCustomerName)<div class="bold"{!! $customerStyle !!}>Customer: {{ $billCustomerName }}</div>@endif
    @if($billCustomerPhone)<div class="bold"{!! $customerStyle !!}>Phone: {{ $billCustomerPhone }}</div>@endif
@endif

@if($show('show_table_info') && $salesOrder->restaurantTable)
<div>Table: {{ $salesOrder->restaurantTable->table_no }}</div>
@if($salesOrder->restaurantTableSession?->waiter)
<div>Waiter: {{ $salesOrder->restaurantTableSession->waiter->name }}</div>
@endif
@endif

@if($show('show_delivery_details'))
    @if($salesOrder->deliveryChannel)<div>Channel: {{ $salesOrder->deliveryChannel->name }}</div>@endif
    @if($salesOrder->deliveryRider)<div class="bold">Rider: {{ $salesOrder->deliveryRider->name }}{{ $salesOrder->deliveryRider->phone ? ' - ' . $salesOrder->deliveryRider->phone : '' }}</div>@endif
    @if($salesOrder->delivery_address)<div class="bold"{!! $customerStyle !!}>Deliver to: {{ $salesOrder->delivery_address }}</div>@endif
@endif
@if($show('show_vehicle_number') && $salesOrder->vehicle_number)
<div class="bold">Vehicle: {{ $salesOrder->vehicle_number }}</div>
@endif

<hr>

<table class="{{ $dividers ? 'col-div' : '' }}">
    <thead>
        <tr>
            <td class="item-name bold">Item</td>
            <td class="item-qty bold">Qty</td>
            <td class="item-rate bold">Rate</td>
            <td class="item-total bold">Amount</td>
        </tr>
    </thead>
    <tbody class="grow items">
        @foreach($salesOrder->lines as $line)
        @if(($line->line_kind ?? 'standard') === 'component') @continue @endif
        @php
            // WEBSITE-ADDON-OWN-LINE-1: a paid add-on is its own row (qty · rate · amount), same rule as the thermal bill.
            $addonParts = \App\Support\ReceiptAddonRows::forLine($line);
        @endphp
        <tr{!! $addonParts['rows'] !== [] ? ' class="has-addon"' : '' !!}>
            <td class="item-name">
                @if($show('show_item_codes') && $line->product?->barcode)
                    <small>{{ $line->product->barcode }}</small><br>
                @endif
                {{-- Item name in its own column; Qty / Rate / Amount keep theirs so the numbers
                     never collide. Modifiers and combo components read as indented sub-rows. --}}
                {{ $line->product_name }}
                {{-- DEAL-BILL-NO-VARIANT-1: a deal line carries its first item's default variant
                     ("Changezi Pulao Rice"); the bill names the deal only, exactly like the paper. --}}
                @if(($line->line_kind ?? 'standard') !== 'combo_header' && $line->variant_name && strcasecmp(trim($line->variant_name), trim((string) $line->product_name)) !== 0)
                    <small>({{ $line->variant_name }})</small>
                @endif
                {{-- MEDICAL-COUNTER-1: "2 Strip = 20 Tablet · B:PN2410-07 EXP:09/28" under a medicine sold in a pack. --}}
                @php($packLine = \App\Support\CounterPacks::receiptLine($line))
                @if($packLine)
                    <br><small>&nbsp;{{ $packLine }}</small>
                @endif
                @foreach($addonParts['labels'] as $modifier)
                    <br><small>&nbsp;+ {{ $modifier['name'] }}@if((float) ($modifier['price_delta'] ?? 0) !== 0.0) ({{ (float) $modifier['price_delta'] > 0 ? '+' : '' }}{{ number_format((float) $modifier['price_delta'], 2) }})@endif</small>
                @endforeach
                {{-- ITEM-NOTE-1: the typed instruction under the item's choices, only where the bill layout switch is on. --}}
                @if($line->kitchen_note && (($layout ?? null)?->show_item_note ?? null) === true)
                    <br><small>&nbsp;* {{ $line->kitchen_note }}</small>
                @endif
                {{-- COMBO-RECEIPT-NAME-ONLY: a deal shows its NAME only on the receipt / bill preview;
                     its components are not listed here (the KOT still carries every component). --}}
                @if(($line->line_kind ?? 'standard') !== 'combo_header')
                    @foreach($salesOrder->lines->where('parent_sales_order_line_id', $line->id) as $component)
                        <br><small>&nbsp;- {{ rtrim(rtrim(number_format((float) $component->quantity, 3, '.', ''), '0'), '.') }}{{ $unitSuffix($component->unit_code) }} x {{ $component->product_name }}</small>
                    @endforeach
                @endif
            </td>
            <td class="item-qty">{{ rtrim(rtrim(number_format((float) $line->quantity, 3, '.', ''), '0'), '.') }}{{ $unitSuffix($line->unit_code) }}</td>
            <td class="item-rate">{{ $money($addonParts['rate']) }}</td>
            <td class="item-total">{{ $money($addonParts['amount']) }}</td>
        </tr>
        @foreach($addonParts['rows'] as $addonRow)
        <tr @class(['addon-row', 'has-addon' => ! $loop->last])>
            <td class="item-name">&nbsp;+ {{ $addonRow['name'] }}</td>
            <td class="item-qty">{{ rtrim(rtrim(number_format((float) $addonRow['qty'], 3, '.', ''), '0'), '.') }}</td>
            <td class="item-rate">{{ $money($addonRow['rate']) }}</td>
            <td class="item-total">{{ $money($addonRow['amount']) }}</td>
        </tr>
        @endforeach
        @endforeach
    </tbody>
</table>

<hr>

<table class="totals grow">
    <tr>
        <td>Subtotal:</td>
        <td>{{ $money($salesOrder->subtotal) }}</td>
    </tr>
    @if($salesOrder->discount_amount > 0)
    <tr>
        <td>Discount:</td>
        <td>-{{ $money($salesOrder->discount_amount) }}</td>
    </tr>
    @endif
    @if($salesOrder->tax_amount > 0)
    <tr>
        <td>Tax:</td>
        <td>{{ $money($salesOrder->tax_amount) }}</td>
    </tr>
    @endif
    @if((float) ($salesOrder->delivery_charge_amount ?? 0) > 0)
    <tr>
        <td>Delivery Charge:</td>
        <td>{{ $money($salesOrder->delivery_charge_amount) }}</td>
    </tr>
    @endif
    @if((float) ($salesOrder->service_charge_amount ?? 0) > 0)
    <tr>
        <td>Service Charge:</td>
        <td>{{ $money($salesOrder->service_charge_amount) }}</td>
    </tr>
    @endif
    @if((float) ($salesOrder->tip_amount ?? 0) > 0)
    <tr>
        <td>Tip:</td>
        <td>{{ $money($salesOrder->tip_amount) }}</td>
    </tr>
    @endif
    <tr>
        <td class="bold">Total:</td>
        <td class="bold">{{ $money($salesOrder->grand_total) }}</td>
    </tr>
    @if($salesOrder->paid_amount > 0)
    <tr>
        <td>Paid:</td>
        <td>{{ $money($salesOrder->paid_amount) }}</td>
    </tr>
    @endif
    @if($salesOrder->change_amount > 0)
    <tr>
        <td>Change:</td>
        <td>{{ $money($salesOrder->change_amount) }}</td>
    </tr>
    @endif
</table>

{{-- TABLE-BILL-PREVIEW-PARITY-1 — sirf Table Bill Preview ye `tableBill` pass karta hai
     (RestaurantTableSessionController::renderTableBillReceipt). Koi aur caller — asli receipt,
     reprint, cart preview — ye variable deta hi nahi, is liye un sab ka output bilkul waisa hi
     rehta hai jaisa is block se pehle tha.

     Kaam do: (1) kai round wali table par har round ka number + total, taake cashier jama kiye
     hue bill ko wapas rounds se mila sake; (2) jo round pehle ada ho chuke, unki alag fehrist —
     wo upar ke Total me JAM NAHI hote, warna grahak se do baar paise maange jayein. --}}
@isset($tableBill)
    @if($tableBill['rounds']->isEmpty())
    <hr>
    <div class="center">No open rounds on this table.</div>
    @elseif($tableBill['rounds']->count() > 1)
    <hr>
    <div class="bold">Rounds ({{ $tableBill['rounds']->count() }}):</div>
    @foreach($tableBill['rounds'] as $round)
    <table class="totals">
        <tr>
            <td>{{ $round->sale_no }}</td>
            <td>{{ $money($round->grand_total) }}</td>
        </tr>
    </table>
    @endforeach
    @endif

    @if($tableBill['paid']->isNotEmpty())
    <hr>
    <div class="bold">Previously paid ({{ $tableBill['paid']->count() }}):</div>
    @foreach($tableBill['paid'] as $paidRound)
    <table class="totals">
        <tr>
            <td>{{ $paidRound->sale_no }}</td>
            <td>{{ $money($paidRound->grand_total) }}</td>
        </tr>
    </table>
    @endforeach
    <table class="totals">
        <tr>
            <td class="bold">Already settled:</td>
            <td class="bold">{{ $money($tableBill['paid']->sum('grand_total')) }}</td>
        </tr>
    </table>
    @endif
@endisset

@if($show('show_payment_breakdown') && $salesOrder->payments->isNotEmpty())
<hr>
<div class="bold">Payments:</div>
@foreach($salesOrder->payments as $payment)
<table class="totals">
    <tr>
        <td>{{ $payment->method?->name ?? ucfirst($payment->payment_method) }}:</td>
        <td>{{ $money($payment->tendered_amount ?? $payment->amount) }}</td>
    </tr>
</table>
@endforeach
@endif

<hr>

@if($layout?->footer_text)
<div class="center" style="margin-top:4px">{{ $layout->footer_text }}</div>
@else
<div class="center">Thank you for your visit!</div>
@endif
@if($show('show_bingoo_branding'))
<div class="center" style="margin-top:4px">BingooPos</div>
<div class="center">Bingoopos.com</div>
@endif

<div class="center" style="margin-top:4px; font-size:10px">
    {{ ($salesOrder->sale_date ?? $salesOrder->created_at)?->copy()->timezone($printTz)->format('d/m/Y H:i:s') }}
</div>

{{-- PRINT-OFFLINE-HERE-1: POS ki "Print Here" queue (?here=1) me ye buttons nahi — parchi pehle hi darj hai. --}}
@unless(request()->boolean('here'))
<div class="no-print" style="text-align:center;margin:12px 0;display:flex;gap:8px;justify-content:center">
    <button class="print-btn" style="margin:0" onclick="window.print()">🖨 Print</button>
    @if(!empty($job))
    <form method="POST" action="{{ $edgeMarkPrintedUrl ?? url('/printing/jobs/' . $job->id . '/mark-printed') }}" style="display:inline">
        @csrf
        <button type="submit" class="print-btn" style="margin:0;background:#198754;color:#fff;border:none;cursor:pointer">✔ Mark Printed</button>
    </form>
    @endif
</div>
@endunless

@if(!empty($job) && $job->printer?->printer_type === 'browser')
<script>
    window.addEventListener('load', function () {
        setTimeout(function () { window.print(); }, 300);
    });
</script>
@endif

</body>
</html>
