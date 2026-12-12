{{-- CATERING-V1-CLOSURE-1 (§5): A4 final invoice rendered from the immutable
     issue-time snapshot — never from live estimate/advance rows. --}}
@php
    $isUr = $lang === 'ur';
    $isBoth = $lang === 'both';
    $t = function (string $en, string $ur) use ($isUr) { return $isUr ? $ur : $en; };
    $s = $invoice->snapshot;
@endphp
<!DOCTYPE html>
<html lang="{{ $isUr ? 'ur' : 'en' }}" dir="{{ $isUr ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8">
<title>{{ $invoice->invoice_no }} — Final Invoice</title>
<style>
    /* CATERING-A4-FIT-1 — wohi geometry jo quotation par lagai gayi.
       Ye document usi booking se banta hai, is liye is me utni hi lines hoti
       hain. 19 line wali booking ki invoice bilkul usi tarah doosre safhe par
       phatt-ti — ye andaza nahi, dono ka items table aur uski spacing bilkul
       aik jaisi hai. Aaj sirf is liye bach rahi thi ke maujooda tanha invoice
       chhoti hai. Tafseeli wajah estimate-style me likhi hai. */
    @page { size: A4 portrait; margin: 10mm; }
    * { box-sizing: border-box; }
    /* @page margin applies to PAPER only — on screen the sheet is drawn at real
       A4 size on a grey desk so the preview matches the printed output. Undone
       inside @media print so margins are never doubled. */
    html { background: #e5e7eb; }
    body {
        font-family: {{ $isUr ? "'Jameel Noori Nastaleeq', 'Urdu Typesetting', 'Noto Nastaliq Urdu', serif" : "Arial, Helvetica, sans-serif" }};
        color: #111827; font-size: {{ $isUr ? '16px' : '13px' }}; line-height: 1.5;
        width: 210mm; min-height: 297mm; margin: 12px auto; padding: 10mm;
        background: #fff; box-shadow: 0 2px 14px rgba(0,0,0,.18);
    }
    @media screen and (max-width: 230mm) {
        body { width: 100%; min-height: 0; margin: 0; padding: 8mm; box-shadow: none; }
    }
    @media print {
        html { background: #fff; }
        body { width: auto; min-height: 0; margin: 0; padding: 0; box-shadow: none; }
    }
    /* Nastaliq descenders clip at the body's Latin leading. */
    .ur { font-family: 'Jameel Noori Nastaleeq', 'Urdu Typesetting', 'Noto Nastaliq Urdu', serif; direction: rtl; line-height: 2; font-size: {{ $isUr ? '1em' : '1.28em' }}; }
    .doc-header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #111827; padding-bottom: 9px; }
    .brand { font-size: 26px; font-weight: bold; }
    .brand-sub { color: #6b7280; font-size: {{ $isUr ? '16px' : '12px' }}; }
    .doc-title { text-align: {{ $isUr ? 'left' : 'right' }}; }
    .doc-title h2 { margin: 0; font-size: 20px; }
    .meta-grid { display: flex; gap: 20px; margin: 10px 0; }
    .meta-box { flex: 1; border: 1px solid #d1d5db; border-radius: 6px; padding: 7px 12px; }
    .meta-box h4 { margin: 0 0 6px; font-size: {{ $isUr ? '15px' : '11px' }}; text-transform: uppercase; color: #6b7280; letter-spacing: 1px; }
    {{-- CATERING-DOC-META-1 — same fix as the quotation, stated again because
         this document keeps its own stylesheet rather than including
         estimate-style. Padding on the label, never flex `gap`: dompdf draws
         this sheet too and implements no gap, so a gap-only fix would look
         right on screen and still print "Addresssaima royal residency…". --}}
    .meta-row { display: flex; justify-content: space-between; padding: 2px 0; }
    .meta-row .k { color: #6b7280; flex: 0 0 auto; white-space: nowrap;
                   padding-{{ $isUr ? 'left' : 'right' }}: 14px; }
    .meta-row .v { min-width: 0; text-align: {{ $isUr ? 'left' : 'right' }}; word-wrap: break-word; }
    .meta-box .cap, .meta-box .name { text-transform: uppercase; }
    table.items { width: 100%; border-collapse: collapse; margin-top: 6px; }
    table.items th { background: #111827; color: #fff; padding: 8px; font-size: {{ $isUr ? '15px' : '12px' }}; text-align: {{ $isUr ? 'right' : 'left' }}; }
    table.items th.num, table.items td.num { text-align: {{ $isUr ? 'left' : 'right' }}; }
    table.items td { padding: 4px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; line-height: 1.35; }
    table.items tr:nth-child(even) td { background: #f9fafb; }
    .item-ur { color: #374151; font-size: 18px; }
    /* CATERING-DOC-SAME-LINES-1 — the booking confirmation's own two styles (estimate-body). */
    .line-mats-inline { font-size: 10px; color: #4b5563; margin-top: 2px; line-height: 1.5; }
    .compl-tag { font-size: 10px; color: #166534; font-weight: bold; }
    .totals { width: 46%; margin-{{ $isUr ? 'right' : 'left' }}: auto; margin-top: 10px; border-collapse: collapse; }
    .totals td { padding: 3px 8px; }
    .totals .k { color: #6b7280; }
    .totals .num { text-align: {{ $isUr ? 'left' : 'right' }}; }
    .totals .grand td { font-weight: bold; font-size: 15px; border-top: 2px solid #111827; }
    .totals .disc td { font-weight: bold; font-size: 14px; color: #92400e; background: #fef3c7;
                       border-top: 1.5px dashed #b45309; border-bottom: 1.5px dashed #b45309;
                       -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .totals .net td { font-weight: bold; font-size: 15px; }
    .totals .due td { font-weight: bold; font-size: 16px; border-top: 3px double #111827; }
    .paid-stamp { display: inline-block; border: 3px solid #15803d; color: #15803d; padding: 4px 18px; border-radius: 6px; font-size: 18px; font-weight: bold; transform: rotate(-4deg); }
    .adv { margin-top: 10px; width: 46%; margin-{{ $isUr ? 'right' : 'left' }}: auto; font-size: 12px; color: #6b7280; }
    .footer { margin-top: 16px; display: flex; justify-content: space-between; font-size: 12px; }
    .sig { border-top: 1px solid #9ca3af; padding-top: 4px; width: 200px; text-align: center; color: #6b7280; }
    /* Sits in the grey gutter beside the sheet; it used to overlap the header. */
    /* `.print-bar` ki jagah ab `partials/doc-toolbar-style` tay karti hai —
       button kaghaz par nahi, us ke UPAR WALI MEZ par. Yahan pehle
       `position: fixed; top: 10px; right: 10px` tha, aur chunke in safhon
       par `body` khud kaghaz hai, wo kona hamesha parche ke upar parta
       tha. 19 Oct ko malik ne nishan laga kar hatwaya. */
    /* Keep rows, totals and the paid stamp whole across a page break. */
    table.items thead { display: table-header-group; }
    table.items tr, .totals, .adv, .footer, .meta-box, .paid-stamp { break-inside: avoid; page-break-inside: avoid; }
</style>
{{-- Last, so it overrides — and only when a PDF is being drawn. --}}
@include('tenant.catering.documents.partials.doc-toolbar-style')
@include("tenant.catering.documents.partials.pdf-overrides")
</head>
<body>
{{-- CATERING-PROFORMA-1 (10 Oct) — ye kaghaz khud kehta hai ke wo final
     nahi hai.

     Shart `! $invoice->exists` hai, koi alag jhanda nahi: jo bill database
     me MEHFOOZ HI NAHI HUA wo proforma hai — aur ye baat ghalat ho hi nahi
     sakti. Ek alag $proforma variable har naye caller par dobara sahi
     likhna parta, aur ek din koi usay bhool jata. Bilkul yehi dalil kitchen
     sheet ke preview par pehle se likhi hui hai.

     Border aur weight se banaya gaya hai, background se nahi: browser print
     par background rang gira dete hain. --}}
@if(! $invoice->exists)
    <div style="border:2px dashed #b45309; color:#b45309; font-weight:bold;
                padding:6px 10px; margin-bottom:10px; text-align:center;
                letter-spacing:.04em; font-size:{{ $isUr ? '15px' : '12px' }}">
        {{ $t('PROFORMA — NOT A FINAL INVOICE', 'عارضی رسید — یہ حتمی بل نہیں') }}
        <span style="font-weight:normal">
            {{ $t('Figures follow the current order and can still change. The final invoice is issued after the event.',
                  'اعداد موجودہ آرڈر کے مطابق ہیں اور بدل سکتے ہیں۔ حتمی بل تقریب کے بعد بنتا ہے۔') }}
        </span>
    </div>
@endif
<div class="print-bar">
    <button onclick="window.print()" style="padding: 8px 18px; cursor: pointer;">Print</button>
    {{-- CATERING-SEND-INVOICE-DOC-1 — THEEK WAHIN jahan Print hai.

         Partial `$sendAction` par khari hai, aur wo SIRF controller ke screen
         wale raaste se aati hai. `?format=pdf` ko aur
         `CateringDocumentQueueService` ko (jo YEHI view render kar ke agent ke
         liye HTML jamati hai) wo nahi milti — warna chhapne wale kaghaz par
         toolbar bhi chhap jata. Proforma ko bhi nahi: us ki koi invoice hi nahi
         hoti, is liye bhejne ko kuch hai hi nahi. --}}
    @include('tenant.catering.documents.partials.send-to-network', ['kind' => $sendKind ?? \App\Services\Catering\CateringDocumentQueueService::KIND_FINAL_INVOICE])
</div>

<div class="doc-header">
    {{-- KAROBAR KA NAAM YAHAN SE HATA DIYA GAYA.

         Malik (11 Oct): "ye Kashif Kitchen hata do, jahan jahan print par
         naam aa raha hai — branch ya company ka." Parche apne chhape hue
         letterhead par nikalte hain, jis par naam pehle se mojood hai; yahan
         dobara likhna us ke theek upar ek doosra naam rakh deta hai.

         Us ki jagah ab chhapne ka waqt aata hai — wo khaana khali nahi
         chhora ja sakta tha, warna sar par sirf ek taraf matn rehta aur
         header ek taraf ko jhuk jata. --}}
    <div style="color:#6b7280;font-size:11px;">
        @include('tenant.catering.documents.partials.printed-at')
    </div>
    <div class="doc-title">
        <h2>{{ $invoice->exists ? $t('FINAL INVOICE', 'حتمی رسید') : $t('PROFORMA INVOICE', 'عارضی رسید') }}</h2>
        <div><strong>{{ $invoice->invoice_no }}</strong></div>
        <div style="color:#6b7280;">{{ $t('Event', 'تقریب') }}: {{ $s['event_no'] ?? '' }} / Q{{ $s['estimate_version'] ?? '' }}</div>
        <div style="color:#6b7280;">{{ $t('Issued', 'اجراء') }}: {{ $invoice->issued_at->format('d M Y') }}</div>
    </div>
</div>

<div class="meta-grid">
    <div class="meta-box">
        <h4>{{ $t('Customer', 'کسٹمر') }}</h4>
        <div class="name" style="font-weight:bold; font-size: 15px;">
            @if($isUr && !empty($s['customer_name_ur']))
                <span class="ur">{{ $s['customer_name_ur'] }}</span>
            @else
                {{ $s['customer_name'] ?? '' }}
                @if($isBoth && !empty($s['customer_name_ur']))
                    <span class="ur" style="font-weight:normal;"> — {{ $s['customer_name_ur'] }}</span>
                @endif
            @endif
        </div>
        @if(!empty($s['customer_phone']))<div class="meta-row"><span class="k">{{ $t('Phone', 'فون') }}</span><span class="v" dir="ltr">{{ $s['customer_phone'] }}</span></div>@endif
        @if(!empty($s['customer_address']))<div class="meta-row"><span class="k">{{ $t('Address', 'پتہ') }}</span><span class="v cap">{{ $s['customer_address'] }}</span></div>@endif
    </div>
    <div class="meta-box">
        <h4>{{ $t('Event', 'تقریب') }}</h4>
        @if(!empty($s['event_type']))<div class="meta-row"><span class="k">{{ $t('Type', 'قسم') }}</span><span class="v cap">{{ $s['event_type'] }}</span></div>@endif
        <div class="meta-row"><span class="k">{{ $t('Date', 'تاریخ') }}</span><span>{{ \Carbon\Carbon::parse($s['event_date'])->format('l, d F Y') }}</span></div>
        @if(!empty($s['service_time']))<div class="meta-row"><span class="k">{{ $t('Time', 'وقت') }}</span><span dir="ltr">{{ \Carbon\Carbon::parse($s['service_time'])->format('g:i A') }}</span></div>@endif
        @if(!empty($s['venue']))<div class="meta-row"><span class="k">{{ $t('Venue', 'مقام') }}</span><span class="v cap">{{ $s['venue'] }}</span></div>@endif
        <div class="meta-row"><span class="k">{{ $t('Guests (PAX)', 'مہمان') }}</span><span><strong>{{ number_format($s['pax'] ?? 0) }}</strong></span></div>
    </div>
</div>

<table class="items">
    <thead>
        <tr>
            <th style="width: 34px;">#</th>
            <th class="num" style="width: 70px;">{{ $t('Qty', 'مقدار') }}</th>
            <th style="width: 60px;">{{ $t('Unit', 'یونٹ') }}</th>
            <th>{{ $t('Item', 'آئٹم') }}</th>
            <th style="width: 20%;">{{ $t('Instructions', 'ہدایات') }}</th>
            <th class="num" style="width: 85px;">{{ $t('Rate', 'ریٹ') }}</th>
            <th class="num" style="width: 100px;">{{ $t('Amount', 'رقم') }}</th>
        </tr>
    </thead>
    <tbody>
        {{-- CATERING-DOC-SAME-LINES-1: each line shows what the booking confirmation shows for it — instructions, the
             material line, Complimentary. An invoice issued before 13 Dec 2026 has only the free note in its snapshot
             (immutable), so that is what it shows. --}}
        @foreach(($s['lines'] ?? []) as $line)
        <tr>
            <td>{{ $loop->iteration }}</td>
            <td class="num">{{ rtrim(rtrim(number_format($line['quantity'], 3), '0'), '.') }}</td>
            <td>{{ $line['unit_code'] ?? '' }}</td>
            <td>
                @if($isUr && !empty($line['item_name_ur']))
                    <span class="ur">{{ $line['item_name_ur'] }}</span>
                @else
                    {{ $line['item_name'] }}
                    @if($isBoth && !empty($line['item_name_ur']))
                        <div class="item-ur ur">{{ $line['item_name_ur'] }}</div>
                    @endif
                @endif
                @if(!empty($line['complimentary']))
                    <div class="compl-tag">{{ $t('Complimentary', 'اعزازی') }}</div>
                @endif
                @include('tenant.catering.documents.partials.line-materials', ['materials' => $line['materials'] ?? []])
            </td>
            <td>{{ $line['instruction_summary'] ?? $line['instructions'] ?? '' }}</td>
            <td class="num">{{ number_format($line['rate'], 2) }}</td>
            <td class="num">{{ number_format($line['amount'], 2) }}</td>
        </tr>
        @endforeach
    </tbody>
</table>

<table class="totals">
    <tr><td class="k">{{ $t('Subtotal', 'کل رقم') }}</td><td class="num">{{ number_format($invoice->subtotal, 2) }}</td></tr>
    @if($invoice->service_charge_amount > 0)
        <tr><td class="k">{{ $t('Service Charges', 'سروس چارجز') }}</td><td class="num">{{ number_format($invoice->service_charge_amount, 2) }}</td></tr>
    @endif
    @if($invoice->other_charge_amount > 0)
        <tr><td class="k">{{ $invoice->other_charge_label ?: $t('Other Charges', 'دیگر چارجز') }}</td><td class="num">{{ number_format($invoice->other_charge_amount, 2) }}</td></tr>
    @endif
    {{-- CATERING-TOTALS-ORDER-1 (27 Nov) — quotation wali tarteeb: Discount ho
         to pehle Total (Subtotal + charges), phir numaya Discount, phir Tax agar
         ho, phir Net Total. Discount na ho to kaghaz pehle jaisa. --}}
    @php
        $hasDiscount = (float) $invoice->discount_amount > 0;
        $beforeDiscount = (float) $invoice->subtotal + (float) $invoice->service_charge_amount + (float) $invoice->other_charge_amount;
    @endphp
    @if($hasDiscount)
        <tr class="grand"><td>{{ $t('Total', 'ٹوٹل') }}</td><td class="num">{{ number_format($beforeDiscount, 2) }}</td></tr>
        <tr class="disc"><td>{{ $t('Discount', 'رعایت') }}</td><td class="num">-{{ number_format($invoice->discount_amount, 2) }}</td></tr>
    @endif
    @if($invoice->tax_amount > 0)
        <tr><td class="k">{{ $t('Tax', 'ٹیکس') }}</td><td class="num">{{ number_format($invoice->tax_amount, 2) }}</td></tr>
    @endif
    <tr class="{{ $hasDiscount ? 'net' : 'grand' }}"><td>{{ $t('Net Total', 'کل واجب الادا') }}</td><td class="num">{{ number_format($invoice->grand_total, 2) }}</td></tr>
    {{-- CATERING-LIVE-BALANCE-1 (28 Sep) — ye do adad AB ke hain, invoice
         banne ke waqt ke nahi.

         Malik ne CI-20260925-0002 ka kaghaz bheja: "38,000 baqi" — jab ke
         wo poora paisa aa chuka tha. Wajah ye thi ke yahan
         `$invoice->advance_total` aur `$invoice->balance_due` parhe ja
         rahe the. Wo khaane invoice JAARI HOTE WAQT likhe jate hain aur
         phir kabhi nahi badalte — aur badal bhi nahi sakte: model par
         pehra hai ke jaari shuda invoice immutable hai. Us booking par
         paisa invoice se 70 SECOND baad aaya tha.

         Upar wale adad (subtotal, charges, net total) jaan-boojh kar
         SNAPSHOT se hi aate hain — wo us din ka sauda hain aur unhe badalna
         nahi chahiye. Sirf "kitna aaya" aur "kitna baqi" aaj ke hain.

         Hisaab yahin lagaya ja raha hai, controller me nahi: ye document
         do raaston se render hota hai (HTML aur PDF), aur kal koi teesra
         raasta banega. Controller me rakhne par har naye caller ko yaad
         rakhna parta — aur yehi bhool is kharabi ki jarh thi. --}}
    @php
        $live = app(\App\Services\Catering\CateringFinancialPositionService::class)->position($invoice->event);
    @endphp
    <tr><td class="k">{{ $t('Advances Received', 'ایڈوانس وصول شدہ') }}</td><td class="num">-{{ number_format($live['net_received'], 2) }}</td></tr>
    <tr class="due"><td>{{ $t('Balance Due', 'بقایا رقم') }}</td><td class="num">{{ number_format($live['balance_due'], 2) }}</td></tr>
</table>

@if($live['balance_due'] <= 0)
    <div style="text-align: {{ $isUr ? 'left' : 'right' }}; margin-top: 10px;">
        <span class="paid-stamp">{{ $t('FULLY PAID', 'مکمل ادا شدہ') }}</span>
    </div>
@endif

@if(!empty($s['advances']))
<div class="adv">
    <strong>{{ $t('Advance history', 'ایڈوانس کی تفصیل') }}:</strong>
    @foreach($s['advances'] as $advance)
        {{ \Carbon\Carbon::parse($advance['received_date'])->format('d M') }} — {{ number_format($advance['amount'], 2) }}@if(!empty($advance['reference'])) ({{ $advance['reference'] }}) @endif @if(!$loop->last), @endif
    @endforeach
</div>
@endif

<div class="footer">
    <div class="sig">{{ $t('Prepared By', 'تیار کردہ') }}</div>
    <div class="sig">{{ $t('Received By', 'وصول کنندہ') }}</div>
</div>
</body>
</html>
