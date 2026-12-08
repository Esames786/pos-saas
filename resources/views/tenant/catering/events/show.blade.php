@extends('layouts.app')

@section('title', 'Event ' . $event->event_no)

@section('content')
{{-- KASHIF-CATERING-NO-RELOAD-1: every action on this page posts in place and
     the workspace re-renders from the response — the operator never loses
     scroll position or an open panel to a full page reload. --}}
<div id="event-workspace">
@include('tenant.catering.events.partials.workspace-ajax')
<style>
    /* KASHIF-LEGACY-ALIGN-6: the working tables stay inside one screen — an
       operator should not horizontal-scroll a bill. Tighter paddings, smaller
       detail font; the hidden sidebar (POS-style) buys the rest. */
    #lines-table th, #lines-table td { padding: .3rem .4rem; }
    .cost-details-row .table { font-size: 13px; }
    .cost-details-row .table th, .cost-details-row .table td { padding: .4rem .5rem; }

    /* PUNCH-ENTRY-TABLE-1 — the entry block: an ERP grid, not a card. Thin
       borders, compact controls, and the Material Breakdown identifiable
       without becoming a second table. */
    #punch-table { background: #fff; }
    #punch-table th, #punch-table td { padding: .35rem .5rem; vertical-align: middle; }
    #punch-table thead th {
        background: var(--bs-tertiary-bg, #f6f7f9); font-size: 12px; font-weight: 600;
        letter-spacing: .01em; color: var(--bs-secondary-color, #5b6470); white-space: nowrap;
    }
    /* A quiet tint — enough to say "this is the material section", not enough
       to make the operator look at it before the item. */
    #punch-table thead th.punch-mat-group { background: #f0f8f3; color: #2b7a5b; }
    #punch-table thead th.punch-mat-col { background: #f7fbf9; }
    #punch-table .form-control, #punch-table .form-select { min-height: 34px; font-size: 13px; }
    /* PUNCH-GRID-LEGIBILITY-1 (27 Sep) — malik: "interface thora bold karna
       hai, rows me professional colors, aur chhoti screen par bhi sab andar
       aaye aur bold ho."

       Har column ab `min-width` par hai, `width` par nahi: browser `width` ko
       tajweez samajhta hai aur jagah kam ho to us se neeche le jata hai —
       isi liye Qty ka khana sikuṛ kar sirf spinner reh gaya tha. `min-width`
       farsh hai: ab tang screen par table KHUD SCROLL hoti hai (wrapper par
       table-responsive pehle se hai) aur koi khana kuchla nahi jata. */

    /* Jo number parha jata hai wo bold aur qatar me seedha — tabular-nums ke
       baghair 1 aur 7 alag chaurai lete hain aur qatar tirchi lagti hai. */
    #punch-table input[type=number], #lines-table input[type=number],
    #punch-table .text-end, #lines-table .text-end {
        font-variant-numeric: tabular-nums;
    }
    #punch-table input[type=number], #lines-table input[type=number] {
        font-weight: 600;
    }
    #punch-table #punch-live-rate { font-size: 15px; }

    /* Rows: halka zebra aur hover. Rang sirf itna ke qatar aankh se na
       phisle — ye kaam ki grid hai, dashboard nahi. */
    /* `tr.line-row` likhna meri ghalti thi — wo class markup me hai hi nahi,
       aur rule khamoshi se kuch na karta. Asal qatarein #lines-body ki
       seedhi aulad hain; cost-details wali qatar us se alag rakhni hai,
       warna khuli tafseel bhi zebra me aa kar qatar tor deti hai. */
    #lines-body > tr:not(.cost-details-row):nth-of-type(even) > td { background: var(--bs-tertiary-bg, #fafbfc); }
    #lines-body > tr:not(.cost-details-row):hover > td { background: #eef4ff; }
    #lines-table thead th {
        background: var(--bs-tertiary-bg, #f6f7f9); font-weight: 600; font-size: 12px;
        color: var(--bs-secondary-color, #5b6470); white-space: nowrap;
        border-bottom: 2px solid var(--bs-border-color, #dee2e6);
    }
    /* Item ka naam wohi cheez hai jo operator sab se pehle dhoondta hai. */
    #lines-table tbody td:first-child { font-weight: 600; }

    /* Chhoti screen: table apne wrapper me scroll kare, aur us ka kinara
       nazar aaye — warna operator ko pata hi nahi chalta ke daayen aur
       columns hain. */
    #lines-table-wrap {
        border: 1px solid var(--bs-border-color, #dee2e6); border-radius: 6px;
    }

    /* PUNCH-ENTRY-FRAME-1 (27 Sep) — malik ne poore entry block ke gird ek
       laal daira bana kar likha: "is ko ek table mein, dark edges karo."

       Block teen tukron me bata hua tha — table, uske neeche khulay hue
       footer ke khane, aur uske neeche validation ki satar — aur teeno ke
       kinare itne halke thay ke safhe me ghul jate thay. Nazar ko ye ek cheez
       nahi lagti thi, teen lagti thi.

       Ab teeno EK frame ke andar hain, aur frame ka kinara gehra hai. Andar
       ki lakeerein jaan-boojh kar halki rakhi gayi hain: gehra bahar, halka
       andar — isi se aankh ko "ye ek table hai" ka ehsaas hota hai. Agar
       andar ki lakeerein bhi gehri kar dein to grid jaal ban jati hai aur
       adad parhna mushkil ho jata hai.

       GOL KINARE AUR `overflow: hidden` JAAN-BOOJH KAR NAHI. Isi safhe par
       ek dafa yehi keeda pakra ja chuka hai: `.table-responsive` ka
       `overflow-x: auto` dropdown ko kaat deta tha. Frame ke andar Kitchen
       Instructions ek select2 hai — us par `overflow: hidden` lagana wohi
       ghalti dobara karna hota. Seedhe kinare waise bhi ERP grid par zyada
       theek lagte hain. */
    #punch-bar { --punch-edge: #8b95a1; }
    #punch-frame { border: 1px solid var(--punch-edge); background: #fff; }
    #punch-frame > .table-responsive { border: 0; border-radius: 0; }
    #punch-table > :not(caption) > * > * { border-color: #e1e5ea; }
    #punch-table thead th { border-bottom: 2px solid var(--punch-edge); }
    #punch-tail {
        border-top: 1px solid var(--punch-edge);
        margin: 0; padding: .55rem .35rem;
        background: var(--bs-tertiary-bg, #f8f9fa);
    }
    #punch-live { margin: 0; padding: .4rem .6rem; background: #fff; }
    /* Khali satar apni jagah na ghere — punch se pehle yahan kuch hota hi
       nahi, aur ek khali patti frame ko neeche se dhundla kar deti hai. */
    #punch-live:not(:empty) { border-top: 1px dashed var(--punch-edge); }
    #punch-live:empty { display: none; }
    @media (max-width: 991.98px) {
        #punch-table th, #punch-table td { padding: .3rem .4rem; }
        #punch-table .form-control, #punch-table .form-select { font-size: 12.5px; }
    }
    /* The Material Breakdown reads as one section — a hairline down each side,
       and only a dotted rule BETWEEN materials so the product cells beside them
       are never cut through. */
    #punch-body td.punch-mat-cell { background: var(--bs-body-bg, #fff); }
    #punch-body tr.punch-mat-row td.punch-mat-cell { border-top: 1px dashed var(--bs-border-color, #dee2e6); }
    #punch-body td.pm-ok { background: #f8fcfa; }
    #punch-body td.pm-differs { background: #fffcf3; }
    #punch-body td.punch-span { background: #fff; }

    /* KASHIF-ORDER-PUNCH: dense rows, old-software grid height — the punch
       bar is where typing happens; landed rows read compact. */
    #lines-table .form-control, #lines-table .form-select {
        padding: 2px 8px; font-size: 13px; min-height: 30px;
    }
    #lines-table .select2-selection--multiple { min-height: 30px !important; font-size: 12px; }
    #lines-table .fs-12 { line-height: 1.3; }

    /* PUNCH MODE — SLIM rows: 10–20 items one screen, zero scrolling to work.
       Typing happens in the bar; the landed row is a thin line of facts.
       Hidden inputs still submit, so nothing typed is ever lost. */
    .punch-mode #lines-table td { padding: .15rem .4rem; }
    .punch-mode #lines-table input[name*="item_name_ur"],
    .punch-mode #lines-table .instr-select,
    .punch-mode #lines-table .select2-container,
    .punch-mode #lines-table input[name*="[instructions]"],
    .punch-mode #lines-table .quoted-live .fs-12,
    .punch-mode #lines-table .quoted-live .live-reason:placeholder-shown { display: none !important; }
    .punch-mode #lines-table .form-control, .punch-mode #lines-table .form-select {
        padding: 1px 6px; font-size: 12.5px; min-height: 26px;
    }
    .punch-mode #lines-table .quoted-live [data-field=quoted_rate] { width: 85px !important; }

    /* KASHIF-EVENT-FORM-3 — the grid answers the mouse: the row under the
       pointer lights up, its empty space opens the same edit the pencil does,
       and the two actions are big enough to hit without aiming. */
    .punch-mode #lines-body > tr[data-row] { cursor: pointer; }
    .punch-mode #lines-body > tr[data-row]:hover > td { background: var(--bs-primary-bg-subtle, #e8eefa); }
    .punch-mode #lines-body > tr.punch-detail:hover > td { background: inherit; }
    .punch-mode #lines-table .punch-edit,
    .punch-mode #lines-table .punch-edit-unsaved,
    .punch-mode #lines-table .remove-line,
    .punch-mode #lines-table .punch-remove {
        font-size: 19px; line-height: 1; padding: 4px 7px !important;
        border-radius: 6px;
    }
    .punch-mode #lines-table .punch-edit:hover,
    .punch-mode #lines-table .punch-edit-unsaved:hover { background: var(--bs-primary-bg-subtle, #e8eefa); }
    /* LINE-ORDER-1: a moved row is briefly marked, so a click that lands
       three rows down the page is still visible to the person who made it. */
    #lines-table tr.line-moved > td { background: var(--bs-warning-bg-subtle, #fff3cd) !important; transition: background .4s; }
    /* ROW-DRAG-1: a handle, not the whole row — a draggable row makes selecting
       a quantity impossible. It must not be selectable as text either, or a
       half-started gesture leaves a trail of highlight behind it. */
    #lines-table .line-drag {
        cursor: grab; user-select: none; -webkit-user-select: none;
        display: inline-block; padding: 2px 4px; font-size: 17px; line-height: 1;
    }
    #lines-table .line-drag:active { cursor: grabbing; }
    #lines-body.lines-dragging { user-select: none; -webkit-user-select: none; }
    /* Where the line would land — on the top or the bottom of the whole line. */
    #lines-body > tr.line-drop-before > td { box-shadow: inset 0 3px 0 0 var(--bs-primary, #0d6efd); }
    #lines-body > tr.line-drop-after > td { box-shadow: inset 0 -3px 0 0 var(--bs-primary, #0d6efd); }
    /* The line being carried fades, so WHAT is moving is as visible as where. */
    #lines-body > tr.line-being-dragged > td { opacity: .4; }
    .punch-mode #lines-table .line-up,
    .punch-mode #lines-table .line-down,
    .punch-mode #lines-table .remove-line:hover,
    .punch-mode #lines-table .punch-remove:hover { background: var(--bs-danger-bg-subtle, #fbe4e4); }
    /* The Urdu name is a document concern, not a punching one — the column goes
       (its input still submits, hidden, so nothing typed is ever lost).
       CHILD selectors only: a descendant rule reached inside the breakdown
       table nested in a row and silently ate ITS second column. */
    .punch-mode #lines-table > thead > tr > th:nth-child(2),
    .punch-mode #lines-table > tbody > tr[data-row] > td:nth-child(2) { display: none; }

    /* In punch mode the old editable Cost Details panel steps aside: editing
       happens in the bar, and every row shows the SAME compact breakdown. */
    .punch-mode #lines-table .cost-details-row,
    .punch-mode #lines-table [data-bs-target^="#cost-details-"] { display: none !important; }

    /* History is a timeline of small facts, not a paragraph. */
    .event-history-timeline { position: relative; padding-left: 1.4rem; }
    .event-history-timeline::before {
        content: ''; position: absolute; left: .42rem; top: .5rem; bottom: .5rem;
        width: 2px; background: var(--bs-border-color);
    }
    .event-history-entry { position: relative; }
    .event-history-entry::before {
        content: ''; position: absolute; left: -1.35rem; top: 1.15rem;
        width: 11px; height: 11px; border-radius: 50%;
        background: var(--bs-primary); box-shadow: 0 0 0 4px var(--bs-body-bg);
    }
    .history-change-grid { display: grid; grid-template-columns: minmax(125px, .8fr) 1fr auto 1fr; gap: .25rem .55rem; }
    .history-row-card { border-left: 3px solid var(--bs-primary); }
    @media (max-width: 575.98px) {
        .history-change-grid { grid-template-columns: 1fr; }
        .history-change-arrow { display: none; }
    }
</style>
@include('tenant.catering.partials.tooltips')
@include('tenant.catering.partials.submit-guard')
@php
    $current = $event->currentEstimate;
    $isDraft = $current && $current->isDraft();
    // CATERING-RESTORE-IN-PLACE-1 — a version Restore brought back, still
    // exactly as the customer received it. Shown in the editor; its first
    // CHANGED Save becomes the next revision (CateringEstimateController::update).
    $restoredEditable = $current && ! $isDraft && $event->isCommerciallyOpen()
        && (auth()->user()?->can('tenant.catering.estimates.update') ?? false)
        && app(\App\Services\Catering\CateringEstimateService::class)->isRestoredVersion($current);
    // The number the next revision will get — max+1, NOT current+1: a restored
    // Q1 sits below Q2, so its change becomes Q3.
    $nextVersionNo = (int) ($event->estimates->max('version_no') ?? 0) + 1;
    // Render callers that predate the instruction vocabulary may not pass it.
    $activeInstructions = $activeInstructions ?? collect();
    $statusBadge = match($event->status) {
        'confirmed', 'production_ready', 'released' => 'success',
        'quoted' => 'info',
        'completed', 'closed' => 'dark',
        'cancelled' => 'danger',
        default => 'secondary',
    };
@endphp

<div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
    <div>
        <h1 class="mb-1">{{ $event->event_no }}
            <span class="badge bg-{{ $statusBadge }} align-middle fs-12">{{ ucwords(str_replace('_', ' ', $event->status)) }}</span>
        </h1>
        <div class="text-muted">
            {{ $event->event_type ?? 'Event' }} · {{ $event->event_date->format('d M Y') }}
            @if($event->service_time) · {{ \Carbon\Carbon::parse($event->service_time)->format('g:i A') }} @endif
            · {{ number_format($event->pax) }} PAX
        </div>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        {{-- KASHIF-LEGACY-ALIGN-6: full-width working screen, like the POS —
             the sidebar hides on entry, this button brings it back.
             CATERING-SIDEBAR-COLLAPSE-1: button aur uska script ab ek sanjhe
             partial me hain, kyunke fehrist wali screen bhi yehi chahti thi. --}}
        @include('tenant.catering.partials.sidebar-collapse')
        {{-- KASHIF-EVENT-HISTORY-1: the booking's memory, one click away. --}}
        <button type="button" class="btn btn-light" data-bs-toggle="offcanvas" data-bs-target="#eventHistoryOffcanvas">
            <i class="ti ti-history me-1"></i>History
        </button>
        <a href="{{ url('/catering/events') }}" class="btn btn-light">Back</a>
        @if($current && $current->lines->isNotEmpty())
            @can('tenant.catering.documents.estimate')
                <div class="btn-group">
                    <a target="_blank" href="{{ url('/catering/documents/estimate/' . $current->id . '?lang=en') }}" class="btn btn-outline-secondary"
                       data-bs-toggle="tooltip" title="Opens the A4 quotation and lets you print it on any printer through the browser. Posts nothing."><i class="ti ti-printer me-1"></i>A4 Estimate</a>
                    <a target="_blank" href="{{ url('/catering/documents/estimate/' . $current->id . '?lang=ur') }}" class="btn btn-outline-secondary"
                       data-bs-toggle="tooltip" title="اردو — A4 only. Urdu cannot be rendered on a thermal printer.">اردو</a>
                    <a target="_blank" href="{{ url('/catering/documents/estimate/' . $current->id . '?lang=both') }}" class="btn btn-outline-secondary"
                       data-bs-toggle="tooltip" title="English and Urdu on one A4 sheet.">Both</a>
                    {{-- KASHIF-CATERING-PDF-1: the same document as a file, to
                         attach or keep. English only — the renderer cannot shape
                         Nastaliq, and it says so rather than printing nonsense. --}}
                    <a target="_blank" href="{{ url('/catering/documents/estimate/' . $current->id . '?lang=en&format=pdf') }}" class="btn btn-outline-secondary"
                       data-bs-toggle="tooltip" title="Downloads the same A4 quotation as a PDF file. English only — for Urdu use the اردو document and your browser's Print → Save as PDF."><i class="ti ti-file-type-pdf me-1"></i>PDF</a>
                </div>
                @include('tenant.catering.partials.document-print', [
                    'action' => url('/catering/documents/estimate/' . $current->id . '/print'),
                    'label' => 'Print Quotation',
                    'kind' => \App\Services\Catering\CateringDocumentQueueService::KIND_QUOTATION,
                    'printers' => $printers ?? collect(),
                    'permission' => 'tenant.catering.documents.estimate-print',
                ])
            @endcan
        @endif
        @if($event->isCommerciallyOpen())
            @can('tenant.catering.events.edit')
                {{-- KASHIF-CATERING-NO-RELOAD-2: editing happens beside the work,
                     in an offcanvas — the operator never leaves the booking. --}}
                <button type="button" class="btn btn-outline-primary" data-bs-toggle="offcanvas"
                        data-bs-target="#editEventOffcanvas">Edit Event</button>
            @endcan
            @if(in_array($event->status, ['draft', 'quoted']))
                {{-- KASHIF-CATERING-OPERATOR-UI-1: Confirm Booking is a decision
                     made on a quotation the customer has seen and agreed to. While
                     the quotation is still an editable draft the next action is
                     Finalize Quotation, and showing a green Confirm here made the
                     wrong step look like the obvious one. --}}
                @if(! $current || $current->status === 'accepted')
                    @can('tenant.catering.events.confirm')
                        <form method="POST" action="{{ url('/catering/events/' . $event->id . '/confirm') }}" class="d-inline">
                            @csrf
                            <button class="btn btn-success"
                                    data-bs-toggle="tooltip"
                                    title="Marks the booking as agreed so advances, production and the final invoice unlock. No money is posted and no stock moves yet."
                                    onclick="return confirm('Confirm this booking?')">Confirm Booking</button>
                        </form>
                    @endcan
                @elseif($isDraft)
                    <span class="text-muted fs-12 align-self-center"
                          data-bs-toggle="tooltip"
                          title="Finalize the quotation below first — a booking is confirmed on a quotation the customer has agreed to, not on an editable draft.">
                        <i class="ti ti-info-circle me-1"></i>Finalize the quotation to confirm
                    </span>
                @endif
            @endif
            @can('tenant.catering.events.cancel')
                <button class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#cancelModal"
                        title="Closes the booking permanently and records why. Any advance already received stays on the ledger.">
                    Cancel Booking
                </button>
            @endcan
            {{-- CATERING-STATUS-ROLLBACK-1 — one step back, or restore a
                 cancelled booking. Shown only when the SERVICE says there is
                 somewhere to go, so the screen can never offer a step the
                 POST would refuse. --}}
            @can('tenant.catering.events.move-back')
                @if(! empty($backTarget))
                    <button class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#moveBackModal"
                            title="Take this booking back to {{ str_replace('_', ' ', $backTarget) }}. Payments, invoices and stock are untouched.">
                        <i class="ti ti-arrow-back-up me-1"></i>{{ $event->isCancelled() ? 'Restore Booking' : 'Move Back' }}
                    </button>
                @endif
            @endcan
        @endif
    </div>
</div>

{{-- The impact header belongs INSIDE the content section and BELOW the page
     header. Placed above @section it rendered outside the layout body and sat
     underneath the fixed top nav. --}}
<div class="d-flex justify-content-end mb-2">
    <button class="btn btn-sm btn-light" type="button" data-bs-toggle="collapse"
            data-bs-target="#event-operation-guide" aria-expanded="false" aria-controls="event-operation-guide">
        <i class="ti ti-info-circle me-1"></i>Operation guide
    </button>
</div>
<div class="collapse" id="event-operation-guide">
@include("tenant.catering.partials.screen-impact", ["manages" => "One booking end to end — quotation, advances, production and the final invoice.", "managesUr" => "ایک بکنگ مکمل — تخمینہ، پیشگی، پیداوار اور حتمی بل۔", "finance" => "Recording an advance and issuing the final invoice both post to the general ledger", "stock" => "Only when materials are issued against a production release", "prints" => "Estimate and final invoice as A4, kitchen sheet to the printers", "reversible" => "partly", "note" => "While the estimate is a draft nothing at all is posted. Cancelling after an advance has been received does NOT refund it — the money stays on the ledger and becomes credit owed to the customer, settled by the separate Refund action.", "noteUr" => "ڈرافٹ کی حالت میں کچھ پوسٹ نہیں ہوتا۔ پیشگی رقم کے بعد منسوخی سے رقم خود بخود واپس نہیں ہوتی — وہ گاہک کا کریڈٹ بن جاتی ہے اور ریفنڈ کے ذریعے واپس کی جاتی ہے۔"])
</div>

@if(session('status'))
    <div class="alert alert-success">{{ session('status') }}</div>
@endif
@if($errors->any())
    <div class="alert alert-danger">{{ $errors->first() }}</div>
@endif

{{-- CATERING-V1-CLOSURE-1 (§2): costing readiness — send/confirm are refused
     server-side while hard blockers exist; this panel explains why up front. --}}
@if($costingReadiness !== null)
    @if(! $costingReadiness['ready'])
        <div class="alert alert-danger">
            <div class="fw-bold mb-1"><i class="ti ti-lock-x me-1"></i>Quotation cannot be sent or confirmed — cost basis incomplete:</div>
            <ul class="mb-0">
                @foreach($costingReadiness['blockers'] as $blocker)
                    <li>{{ $blocker }}</li>
                @endforeach
            </ul>

            {{-- CATERING-ADOPT-PUNCHED-RATE-1 — the way THROUGH the wall.

                 Before this, a dish with no cost block could only be fixed by
                 leaving the booking, opening Cost Blocks and adding a part by
                 hand. What operators actually added was an empty block at rate
                 0, purely to open the door — "Chatni", "Paratha (Pcs)" and
                 "Decoration" on the live tenant all carry one, and Decoration
                 sold for 45,000 with a cost basis of nothing.

                 So the offer is made where the wall is, carrying the rate the
                 operator already typed on this quotation. --}}
            {{-- `$estimate` is NOT a variable this view has — the first version
                 of this block used it, the URL came out as
                 /catering/estimates//send, and the button did nothing. The
                 estimate here is the event's current one, and it is named in
                 the condition too so the form cannot render without it. --}}
            @if(! empty($rateOffers) && $isDraft && $event->currentEstimate)
                @can('tenant.catering.estimates.send')
                <form method="POST" action="{{ url('/catering/estimates/' . $event->currentEstimate->id . '/send') }}"
                      class="mt-3 pt-3 border-top">
                    @csrf
                    <div class="fw-semibold fs-13 mb-2">
                        Yahin se rate de sakte hain — wohi jo aap ne is quotation par likha hai:
                    </div>

                    @foreach($rateOffers as $offer)
                        <label class="d-flex align-items-start gap-2 mb-1 fs-13">
                            <input type="checkbox" class="form-check-input mt-1 flex-shrink-0"
                                   name="adopt_punched_rate[]" value="{{ $offer['product_id'] }}" checked>
                            <span>
                                <strong>{{ $offer['name'] }}</strong> —
                                is quotation ka rate <strong>{{ number_format($offer['rate'], 2) }}</strong>@if($offer['unit']) / {{ $offer['unit'] }}@endif
                                ko hi is dish ka rate bana dein
                            </span>
                        </label>
                    @endforeach

                    {{-- Said before anything happens, because this is the part an
                         operator would not guess: one booking's price becomes the
                         dish's price on every quotation after it. --}}
                    <div class="alert alert-warning py-2 px-3 mt-2 mb-2 fs-13">
                        <i class="ti ti-alert-triangle me-1"></i>
                        Ye rate <strong>aage banne wali har quotation</strong> par bhi lagega — sirf is booking par nahi.
                        Cost Blocks screen se jab chahein badal sakte hain.
                    </div>

                    <button type="submit" class="btn btn-sm btn-warning"
                            onclick="return confirm('Chune hue dishes ka rate is quotation wala bana kar quotation bhej dein?\n\nYe rate aage ki har quotation par bhi lagega.')">
                        <i class="ti ti-check me-1"></i>Rate bana kar quotation bhejo
                    </button>
                </form>
                @endcan
            @endif
        </div>
    @elseif($isDraft)
        {{-- COSTING-STATUS-COMPACT-1 (27 Sep) — malik: "remove this success and
             warning or show it in toast so space will be free on this screen".

             Green banner poori chaurai le kar ye kehta tha ke sab theek hai —
             yani jab karne ko kuch nahi hota, tab sab se zyada jagah leta tha.
             Ab ek line. --}}
        <div class="d-flex align-items-center gap-2 text-success fs-13 mb-2">
            <i class="ti ti-shield-check"></i>Costing basis complete
        </div>
    @endif
    @if($costingReadiness['warnings'] !== [])
        {{-- TOAST JAAN-BOOJH KAR NAHI. Toast ghayab ho jata hai, aur ye asal
             maloomat hai — kis dish ka rate qeemat me kuch nahi jor raha. Jo
             cheez operator ko dobara parhni par sakti hai wo safhe par rehni
             chahiye, bas chhoti shakl me: ginti bahar, tafseel click par. --}}
        <div class="mb-2">
            <button class="btn btn-sm btn-link text-warning-emphasis p-0 fs-13 text-decoration-none"
                    type="button" data-bs-toggle="collapse" data-bs-target="#costing-notes">
                <i class="ti ti-alert-triangle me-1"></i>{{ count($costingReadiness['warnings']) }}
                costing {{ \Illuminate\Support\Str::plural('note', count($costingReadiness['warnings'])) }}
                <span class="text-body-secondary">— bhejne se rokte nahi</span>
                <i class="ti ti-chevron-down ms-1"></i>
            </button>
            <div class="collapse" id="costing-notes">
                <ul class="mb-0 mt-1 fs-13 text-body-secondary">
                    @foreach($costingReadiness['warnings'] as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
@endif

<div class="card mb-2" id="event-booking-summary">
    <button class="card-header bg-body border-0 d-flex align-items-center justify-content-between gap-3 text-start"
            type="button" data-bs-toggle="collapse" data-bs-target="#event-booking-details"
            aria-expanded="false" aria-controls="event-booking-details">
        <span class="d-flex align-items-center flex-wrap gap-2">
            <strong><i class="ti ti-user me-1"></i>{{ $event->customer_name }}</strong>
            @if($event->customer_phone)<span class="text-muted">{{ $event->customer_phone }}</span>@endif
            <span class="badge bg-light text-dark border"><i class="ti ti-calendar me-1"></i>{{ $event->event_date->format('d M Y') }}</span>
            <span class="badge bg-light text-dark border"><i class="ti ti-clock me-1"></i>{{ $event->service_time ? \Carbon\Carbon::parse($event->service_time)->format('g:i A') : '—' }}</span>
            <span class="badge bg-light text-dark border"><i class="ti ti-map-pin me-1"></i>{{ $event->venue ?? '—' }}</span>
            <span class="badge bg-light text-dark border">{{ number_format($event->pax) }} PAX</span>
        </span>
        <span class="text-muted text-nowrap fs-12">Details <i class="ti ti-chevron-down ms-1"></i></span>
    </button>
</div>
<div class="row g-3 mb-2 collapse" id="event-booking-details">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h5 class="mb-0">Customer</h5></div>
            <div class="card-body">
                <div class="fw-bold">{{ $event->customer_name }}</div>
                @if($event->customer_name_ur)
                    <div dir="rtl" lang="ur" class="fs-16">{{ $event->customer_name_ur }}</div>
                @endif
                <div class="text-muted mt-2">
                    @if($event->customer_phone)<div><i class="ti ti-phone me-1"></i>{{ $event->customer_phone }}</div>@endif
                    @if($event->customer_email)<div><i class="ti ti-mail me-1"></i>{{ $event->customer_email }}</div>@endif
                    @if($event->customer_address)<div><i class="ti ti-map-pin me-1"></i>{{ $event->customer_address }}</div>@endif
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header"><h5 class="mb-0">Event Details</h5></div>
            <div class="card-body">
                <div class="row">
                    <dt class="col-5 text-muted">Booking Date</dt><dd class="col-7">{{ $event->booking_date->format('d M Y') }}</dd>
                    <dt class="col-5 text-muted">Event Date</dt><dd class="col-7">{{ $event->event_date->format('d M Y') }}</dd>
                    <dt class="col-5 text-muted">Service Time</dt><dd class="col-7">{{ $event->service_time ? \Carbon\Carbon::parse($event->service_time)->format('g:i A') : '—' }}</dd>
                    <dt class="col-5 text-muted">Venue</dt><dd class="col-7">{{ $event->venue ?? '—' }}</dd>
                    <dt class="col-5 text-muted">PAX</dt><dd class="col-7">{{ number_format($event->pax) }}</dd>
                    <dt class="col-5 text-muted">Branch</dt><dd class="col-7">{{ $event->branch?->name ?? '—' }}</dd>
                    @if($event->notes)<dt class="col-5 text-muted">Notes</dt><dd class="col-7">{{ $event->notes }}</dd>@endif
                    @if($event->isCancelled())
                        {{-- Recorded at cancellation. Older cancellations predate this
                             field and legitimately have none — an invented reason would
                             be a fabricated record, so the absence is shown plainly. --}}
                        <dt class="col-5 text-danger">Cancelled</dt>
                        <dd class="col-7">
                            @if($event->cancel_reason)
                                {{ $event->cancel_reason }}
                            @else
                                <span class="text-muted fst-italic">No reason was recorded for this cancellation.</span>
                            @endif
                            @if($event->cancelled_at)
                                <div class="fs-12 text-muted mt-1">{{ $event->cancelled_at->format('d M Y g:i A') }}</div>
                            @endif
                        </dd>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

@if($current)
<div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <h5 class="mb-0">
            Estimate {{ $current->displayNo() }}
            <span class="badge bg-{{ $isDraft ? 'secondary' : ($current->status === 'accepted' ? 'success' : 'info') }}">{{ ucfirst($current->status) }}</span>
            @unless($isDraft)<i class="ti ti-lock ms-1" title="Commercially immutable"></i>@endunless
        </h5>
        <div class="d-flex gap-2">
            @if($isDraft && $event->isCommerciallyOpen())
                @can('tenant.catering.estimates.reprice')
                    {{-- RECALC-ASKS-TO-SAVE-1: this posts to the server and the
                         workspace is re-rendered from what the server HAS. Rows
                         punched but not yet saved are not there, so they are
                         swept away by the redraw. The handler below stops that
                         happening silently. --}}
                    <form method="POST" data-reprice action="{{ url('/catering/estimates/' . $current->id . '/reprice') }}">
                        @csrf
                        <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="tooltip"
                                title="Recomputes the internal material cost from each dish's recipe and the Material Rate Book. Changes no customer price, moves no stock, posts nothing to finance.">
                            <i class="ti ti-calculator me-1"></i>Recalculate Cost
                        </button>
                    </form>
                @endcan
                @can('tenant.catering.estimates.send')
                    {{-- CATERING-REVISION-MONEY-1 — finalising a REVISION is the
                         moment the new figure becomes what the customer owes.
                         The confirm shows the move rather than announcing it
                         afterwards on the statement. --}}
                    <form method="POST" action="{{ url('/catering/estimates/' . $current->id . '/send') }}" id="finalize-form">
                        @csrf
                        <button class="btn btn-sm btn-primary" data-bs-toggle="tooltip"
                                title="Validates the costing, freezes this quotation so the customer's copy can never change underneath them, and emails it if the customer has an address."
                                id="finalize-btn">
                            Finalize Quotation
                        </button>
                    </form>
                @endcan
            @endif
            @if($current->status === 'sent')
                @can('tenant.catering.estimates.accept')
                    <form method="POST" action="{{ url('/catering/estimates/' . $current->id . '/accept') }}">
                        @csrf
                        <button class="btn btn-sm btn-success" data-bs-toggle="tooltip"
                                title="Records that the customer agreed to this quotation. Nothing is posted to finance — confirm the booking to unlock advances and production.">Customer Accepted</button>
                    </form>
                @endcan
            @endif
            @unless($isDraft)
                @can('tenant.catering.estimates.email')
                    {{-- KASHIF-CATERING-EMAIL-1: a deliberate (re)send of the frozen
                         quotation. Mutates nothing; each attempt gets its own log row. --}}
                    <form method="POST" action="{{ url('/catering/estimates/' . $current->id . '/email') }}" class="d-inline">
                        @csrf
                        <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="tooltip"
                                title="{{ $event->customer_email ? 'Emails this quotation to '.$event->customer_email.'. Sending again is a deliberate new delivery.' : 'No customer email on file — add one on Edit Event first.' }}"
                                onclick="return confirm('Email quotation Q{{ $current->version_no }} to the customer now?')">
                            <i class="ti ti-mail-forward me-1"></i>Email to Customer
                        </button>
                    </form>
                @endcan
            @endunless
            {{-- Not on a restored version: there the editor is open and its
                 changed Save IS the revision, so a second button would only
                 make an unchanged copy — the very thing Restore stopped doing. --}}
            @if(! $isDraft && ! $restoredEditable && $event->isCommerciallyOpen())
                @can('tenant.catering.estimates.revise')
                    {{-- CATERING-REVISION-MONEY-1 — a revision is a FINANCIAL act
                         once money has been received, because what the customer
                         owes is read from whichever quotation is current. The
                         confirm says so rather than leaving it to be discovered
                         from a balance that quietly changed. --}}
                    <form method="POST" action="{{ url('/catering/estimates/' . $current->id . '/revise') }}" id="revise-form">
                        @csrf
                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="tooltip"
                                title="Opens Q{{ $current->version_no + 1 }} as a fresh editable draft and marks Q{{ $current->version_no }} superseded. The old quotation is kept for your records, never deleted."
                                id="revise-btn">
                            Create Revision
                        </button>
                    </form>
                @endcan
            @endif
        </div>
    </div>

    @if(($isDraft || $restoredEditable) && $event->isCommerciallyOpen())
    {{-- ── Draft estimate builder ─────────────────────────────────────── --}}
    @can('tenant.catering.estimates.update')
    <form method="POST" action="{{ url('/catering/estimates/' . $current->id) }}" id="estimate-form">
        @csrf @method('PUT')
        <div class="card-body p-0">
            @if($restoredEditable)
            <div class="alert alert-warning rounded-0 border-0 border-bottom mb-0 py-2 fs-13" id="restored-version-note">
                <i class="ti ti-history me-1"></i>
                <strong>Ye wapas laayi gayi Q{{ $current->version_no }} hai</strong> — wohi jo graahak ko bheji gayi thi.
                Kuch badal kar <strong>Save</strong> karenge to <strong>Q{{ $nextVersionNo }}</strong>
                nayi revision banegi aur wohi main hogi; Q{{ $current->version_no }} waisi hi mehfooz rahegi.
                Bina badle Save se kuch nahi banta.
                <div class="fs-12 text-muted mt-1">Kisi dish ka rate ya material badalna ho to us row ki pencil se badlein — wahin wale chhote buttons pehle Save ke baad khulenge.</div>
            </div>
            @endif
            {{-- KASHIF-ORDER-PUNCH §B2 — the guided punch (approved mockup, on
                 the live pipeline): item → Qty → OWN/PARTY → linked materials
                 auto-fill EK-EK karke (rate/KG editable, گاہک share on the same
                 row) → final Enter saves the row and applies every adjustment
                 through the SAME block authorities. Making stays background. --}}
            <div class="p-3 border-bottom" id="punch-bar" style="background:var(--bs-tertiary-bg,#f8f9fa)">
                {{-- PUNCH-ENTRY-TABLE-1 — the punch area as ONE block.
                     Product fields on the outside, Material Breakdown grouped in
                     the middle. A dish with two materials shows the second
                     DIRECTLY BELOW the first, under the same five columns —
                     never a second group of five columns sideways, because a
                     material belongs to the line being punched.
                     The main quotation table below is untouched. --}}
                <div class="d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2">
                    <span class="fs-12 text-muted">Item chunein — uske material neeche ki taraf, unhi columns me barhte hain.</span>
                    <span class="fs-12 text-muted"><kbd>Enter</kbd> next · <kbd>Ctrl</kbd>+<kbd>Enter</kbd> save · <kbd>Esc</kbd> cancel</span>
                </div>
                {{-- PUNCH-ENTRY-FRAME-1 — table, footer ke khane aur validation
                     ki satar EK frame ke andar, taake ye teen cheezein nahi,
                     ek table lagey. --}}
                <div id="punch-frame">
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle" id="punch-table">
                        <thead>
                            <tr>
                                <th rowspan="2" style="min-width:250px;">Item</th>
                                <th rowspan="2" style="min-width:110px;" class="text-end">Qty</th>
                                <th rowspan="2" style="min-width:110px;" class="text-end">System Rate</th>
                                <th rowspan="2" style="min-width:120px;" class="text-end">Customer Rate</th>
                                <th colspan="5" class="text-center punch-mat-group">Material Breakdown</th>
                            </tr>
                            <tr>
                                <th class="punch-mat-col" style="min-width:160px;">Material</th>
                                <th class="punch-mat-col text-end" style="min-width:100px;">Rate</th>
                                <th class="punch-mat-col text-end" style="min-width:110px;">Required Qty</th>
                                <th class="punch-mat-col text-end" style="min-width:100px;">Own</th>
                                <th class="punch-mat-col text-end" style="min-width:100px;">Party</th>
                            </tr>
                        </thead>
                        <tbody id="punch-body">
                            {{-- The product cells are rendered ONCE and never rebuilt: the
                                 item picker is a select2, and re-rendering it would tear
                                 out the very control the operator is typing into. Only the
                                 material cells are redrawn, and the rowspan on these cells
                                 is adjusted to match how many there are. --}}
                            <tr id="punch-entry-row">
                                <td class="punch-span">
                                    <select id="punch-item" class="form-select form-select-sm" data-placeholder="361 ya biryani…"></select>
                                </td>
                                <td class="punch-span text-end">
                                    <input id="punch-qty" type="number" step="0.001" min="0.001"
                                           class="form-control form-control-sm text-end d-none punch-step" value="10">
                                    <div class="fs-12 text-muted text-uppercase mt-1" id="punch-unit"></div>
                                </td>
                                {{-- KASHIF-EVENT-FORM-3: the customer rate is EDITABLE right
                                     here, for every item — including one with no cost blocks.
                                     Left alone it follows the system rate; typed over, it
                                     becomes this line's agreed rate through the same override
                                     authority the Cost Details panel uses. --}}
                                <td class="punch-span text-end">
                                    <strong id="punch-live-rate" class="d-none punch-step">0.00</strong>
                                    <div class="fs-12 text-muted d-none punch-step">per <span id="punch-price-unit">unit</span></div>
                                </td>
                                <td class="punch-span text-end">
                                    <input id="punch-customer-rate" type="number" step="0.01" min="0"
                                           class="form-control form-control-sm text-end d-none punch-step" placeholder="system">
                                </td>
                                <td class="punch-mat-cell text-muted fs-12" colspan="5">Item chunte hi is ke material yahan aa jayenge.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                {{-- PUNCH-ENTRY-FOOTER-1 — ye chaar khane pehle table ke daayen
                     sire par thay, jahan "Save Row" safhe se bahar nikal jata tha.
                     Ab entry block ke neeche, poori chaurai me: dono text ke khanon
                     ko zyada jagah, aur Save hamesha nazar me. --}}
                <div id="punch-tail" class="row g-2 align-items-end">
                    <div class="col-12 col-lg-5">
                        <label class="form-label fs-12 text-muted mb-1">Kitchen Instructions</label>
                        {{-- The managed vocabulary, right in the punch — the same
                             list the line carries afterwards. --}}
                        <select id="punch-instr-ids" class="form-select form-select-sm d-none punch-step" multiple
                                data-placeholder="Select / type instruction…">
                            @foreach($activeInstructions as $instr)
                                <option value="{{ $instr->id }}">{{ $instr->label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12 col-lg-4">
                        <label class="form-label fs-12 text-muted mb-1">Additional Note</label>
                        <input id="punch-instr" type="text" class="form-control form-control-sm d-none punch-step"
                               placeholder="Select / type note…">
                    </div>
                    <div class="col-6 col-lg-1 text-end">
                        <div class="form-label fs-12 text-muted mb-1">Line Amount</div>
                        <strong id="punch-live-amount" class="d-none punch-step fs-15">0.00</strong>
                    </div>
                    <div class="col-6 col-lg-2 text-end text-nowrap">
                        <button type="button" class="btn btn-warning btn-sm fw-bold d-none punch-step" id="punch-commit">Save Row</button>
                        <button type="button" class="btn btn-link btn-sm text-muted p-0 ms-2 d-none punch-step" id="punch-cancel">Esc</button>
                    </div>
                </div>
                <div id="punch-live" class="fs-13 text-muted"></div>
                </div>
            </div>
            <div class="table-responsive" id="lines-table-wrap">
                <table class="table mb-0" id="lines-table">
                    <thead>
                        <tr>
                            <th style="min-width:170px;">Item</th>
                            <th style="min-width:110px;">Urdu Name</th>
                            <th style="min-width:90px;" class="text-end">Qty</th>
                            <th style="min-width:90px;">Unit</th>
                            <th style="min-width:105px;" class="text-end"
                                data-bs-toggle="tooltip" title="System Calculated Rate: what the configured materials and making charges work out to per selling unit.">System Rate</th>
                            <th style="min-width:120px;" class="text-end"
                                data-bs-toggle="tooltip" title="Customer Quoted Rate: what the customer actually pays per selling unit. It follows the system rate unless an agreed override is recorded.">Customer Rate</th>
                            <th style="min-width:105px;" class="text-end">Amount</th>
                            <th style="min-width:140px;">Instructions</th>
                            <th style="width:36px;"></th>
                        </tr>
                    </thead>
                    <tbody id="lines-body">
                        {{-- KASHIF-CATERING-OPERATOR-UI-1: existing lines render
                             SERVER-SIDE so a block-costed line can show its
                             calculated vs quoted rate apart and open its Cost
                             Details without leaving the booking. The old
                             builder rendered every line in JS with one
                             ambiguous editable "Rate" — a number the server
                             rightly ignored for block lines, which made the
                             screen lie about what typing in it would do. --}}
                        @foreach($current->lines as $i => $line)
                        @php $lineBlocks = $line->costBlocks; $lineHasBlocks = $lineBlocks->isNotEmpty(); @endphp
                        <tr data-row="s{{ $i }}" @if($lineHasBlocks) data-rate="{{ $line->rate }}" @endif>
                            <td>
                                <div class="fw-semibold">{{ $line->item_name }}</div>
                                @if($lineHasBlocks)
                                    <button class="btn btn-link btn-sm p-0 align-baseline d-block fs-12" type="button"
                                            data-bs-toggle="collapse" data-bs-target="#cost-details-{{ $line->id }}">
                                        Cost Details
                                    </button>
                                @endif
                                <input type="hidden" name="lines[{{ $i }}][line_uuid]" value="{{ $line->line_uuid }}">
                                <input type="hidden" name="lines[{{ $i }}][product_id]" value="{{ $line->product_id }}">
                                <input type="hidden" name="lines[{{ $i }}][item_name]" value="{{ $line->item_name }}">
                            </td>
                            <td><input type="text" dir="rtl" lang="ur" class="form-control form-control-sm"
                                       name="lines[{{ $i }}][item_name_ur]" value="{{ $line->item_name_ur }}"></td>
                            <td><input type="number" step="0.001" min="0.001"
                                       class="form-control form-control-sm text-end line-qty"
                                       name="lines[{{ $i }}][quantity]"
                                       value="{{ rtrim(rtrim(number_format($line->quantity, 3, '.', ''), '0'), '.') }}" required></td>
                            <td>
                                <select class="form-select form-select-sm" name="lines[{{ $i }}][unit_id]">
                                    <option value="">—</option>
                                    @foreach($units as $u)
                                        <option value="{{ $u->id }}" @selected((string) $line->unit_id === (string) $u->id)>{{ $u->code }}</option>
                                    @endforeach
                                </select>
                            </td>
                            <td class="text-end align-middle">
                                @if($lineHasBlocks)
                                    {{ number_format($line->calculated_rate ?? 0, 2) }}
                                @else
                                    <span class="text-muted" title="This line is not priced from cost blocks">—</span>
                                @endif
                            </td>
                            <td class="text-end align-middle">
                                @if($lineHasBlocks)
                                    {{-- KASHIF-CLIENT-MENU-5: the quoted rate is edited RIGHT HERE,
                                         in real time, like the legacy screen — through the same
                                         override/use-calculated authorities as Cost Details. A rate
                                         that differs still needs its reason; equal puts the line
                                         back on the calculation. --}}
                                    <div class="quoted-live"
                                         data-act-quote="{{ url('/catering/estimate-lines/' . $line->id . '/quoted-rate') }}"
                                         data-act-calc="{{ url('/catering/estimate-lines/' . $line->id . '/use-calculated-rate') }}"
                                         data-calc="{{ (float) $line->calculated_rate }}"
                                         data-overridden="{{ $line->hasQuotedRateOverride() ? 1 : 0 }}">
                                        {{-- CATERING-RESTORE-IN-PLACE-1: on a restored version
                                             Apply would write straight onto the customer's paper,
                                             so the box is read-only there; the row's pencil
                                             carries a new rate with Save, which makes the revision. --}}
                                        <input type="number" step="0.01" min="0" data-field="quoted_rate"
                                               value="{{ number_format($line->rate, 2, '.', '') }}"
                                               @unless($isDraft) readonly title="Rate badalne ke liye row ki pencil use karein" @endunless
                                               class="form-control form-control-sm text-end live-rate" style="width:110px;margin-left:auto">
                                        @if($line->hasQuotedRateOverride())
                                            <div class="fs-12 text-warning-emphasis" title="{{ $line->rate_override_reason }}">agreed rate</div>
                                        @endif
                                        @if($isDraft)
                                        <input type="text" data-field="reason" maxlength="255"
                                               value="{{ $line->rate_override_reason }}"
                                               placeholder="why this rate?" class="form-control form-control-sm mt-1 live-reason d-none">
                                        <button type="button" class="btn btn-sm btn-outline-primary mt-1 live-apply d-none">Apply rate</button>
                                        @endif

                                        {{-- KASHIF-ORDER-PUNCH §A: Complimentary is an ITEM flag
                                             (Catering Products screen) — a flagged item lands at
                                             zero by itself. The row only SHOWS the state and offers
                                             the way back; the per-row trigger link is gone. --}}
                                        @if($line->hasQuotedRateOverride() && (float) $line->rate === 0.0)
                                            <span class="badge bg-success-subtle text-success-emphasis fs-12 mt-1 d-inline-block">Complimentary · اعزازی</span>
                                            @if($isDraft)
                                            <div class="mt-1"
                                                 data-act="{{ url('/catering/estimate-lines/' . $line->id . '/use-calculated-rate') }}"
                                                 data-act-method="POST">
                                                <button type="button" class="btn btn-link btn-sm p-0 fs-12 js-act">Charge it instead</button>
                                            </div>
                                            @endif
                                        @endif
                                    </div>
                                    <input type="hidden" name="lines[{{ $i }}][rate]" value="{{ $line->rate }}">
                                @else
                                    <input type="number" step="0.01" min="0"
                                           class="form-control form-control-sm text-end line-rate"
                                           name="lines[{{ $i }}][rate]" value="{{ $line->rate }}" required>
                                @endif
                            </td>
                            <td class="text-end align-middle line-amount">0.00</td>
                            <td>
                                {{-- KASHIF-CATERING-INSTRUCTIONS-1: managed selections
                                     from the vocabulary + the free note beside them. --}}
                                @if($activeInstructions->isNotEmpty() || $line->managedInstructions->isNotEmpty())
                                    <select class="form-select form-select-sm instr-select" multiple
                                            name="lines[{{ $i }}][instruction_ids][]"
                                            data-placeholder="Kitchen instructions…">
                                        @foreach($activeInstructions as $instr)
                                            <option value="{{ $instr->id }}"
                                                    @selected($line->managedInstructions->contains('id', $instr->id))>{{ $instr->label }}</option>
                                        @endforeach
                                        {{-- A selection whose entry was later deactivated must
                                             survive the next save, so it stays selectable here. --}}
                                        @foreach($line->managedInstructions->whereNotIn('id', $activeInstructions->pluck('id')) as $instr)
                                            <option value="{{ $instr->id }}" selected>{{ $instr->label }}</option>
                                        @endforeach
                                    </select>
                                @else
                                    <input type="hidden" name="lines[{{ $i }}][instruction_ids]" value="">
                                @endif
                                <input type="text" class="form-control form-control-sm mt-1"
                                       name="lines[{{ $i }}][instructions]" value="{{ $line->instructions }}"
                                       placeholder="Additional note">
                            </td>
                            <td class="align-middle text-nowrap">
                                {{-- LINE-ORDER-1: the quotation prints in the order
                                     these rows sit in — sort_order follows the posted
                                     order and every document reads it back. So moving
                                     a row here IS moving it on the customer's paper. --}}
                                {{-- ROW-DRAG-1: a handle, not the whole row — dragging anywhere
                                     on the row would make selecting a quantity impossible. --}}
                                <span class="line-drag text-muted me-1" draggable="true" title="Drag to reorder"><i class="ti ti-grip-vertical"></i></span>
                                <button type="button" class="btn btn-sm btn-link text-muted line-up p-0 me-1" title="Move up"><i class="ti ti-arrow-up"></i></button>
                                <button type="button" class="btn btn-sm btn-link text-muted line-down p-0 me-1" title="Move down"><i class="ti ti-arrow-down"></i></button>
                                <button type="button" class="btn btn-sm btn-link text-primary punch-edit p-0 me-1" title="Edit this item"><i class="ti ti-pencil"></i></button>
                                <button type="button" class="btn btn-sm btn-link text-danger remove-line p-0" title="Remove this item"><i class="ti ti-x"></i></button>
                            </td>
                        </tr>
                        @if($lineHasBlocks)
                        <tr class="collapse cost-details-row" id="cost-details-{{ $line->id }}">
                            <td colspan="9" class="bg-body-secondary">
                                @include('tenant.catering.events.partials.line-cost-details', [
                                    'line' => $line, 'current' => $current, 'event' => $event,
                                ])
                            </td>
                        </tr>
                        @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{-- KASHIF-ORDER-PUNCH: the punch bar IS how items are added — one
                 entry point, old-software style. Custom/free-text items go
                 through the same bar (type any name → Enter). --}}
            <div class="p-3 d-none" id="add-line-wrap">
                <button type="button" class="btn btn-sm btn-outline-primary" id="add-line">
                    <i class="ti ti-plus me-1"></i>Add Item
                </button>
            </div>
        </div>
        <div class="card-body border-top">
            <div class="row justify-content-end">
                <div class="col-xl-5 col-lg-6">
                    <div class="border rounded shadow-sm overflow-hidden" id="estimate-totals-card">
                    <div class="px-3 py-2 bg-body-secondary fw-semibold">Quotation Total</div>
                    <table class="table table-sm mb-0 align-middle">
                        <tr>
                            <td class="text-muted">Subtotal</td>
                            <td class="text-end" id="t-subtotal">0.00</td>
                        </tr>
                        <tr>
                            <td class="text-muted">Service Charges</td>
                            <td class="text-end" style="width:180px;">
                                <input type="number" step="0.01" min="0" class="form-control form-control-sm text-end t-input"
                                       name="service_charge_amount" value="{{ $current->service_charge_amount }}">
                            </td>
                        </tr>
                        <tr>
                            <td>
                                <input type="text" class="form-control form-control-sm" name="other_charge_label"
                                       placeholder="Other charge (label)" value="{{ $current->other_charge_label ?? 'Fare' }}">
                            </td>
                            <td class="text-end">
                                <input type="number" step="0.01" min="0" class="form-control form-control-sm text-end t-input"
                                       name="other_charge_amount" value="{{ $current->other_charge_amount }}">
                            </td>
                        </tr>
                        <tr>
                            <td class="text-muted">
                                <div class="d-flex gap-1">
                                    <select name="discount_type" class="form-select form-select-sm t-input" style="width:110px;">
                                        <option value="none" @selected($current->discount_type === 'none')>No Disc.</option>
                                        <option value="fixed" @selected($current->discount_type === 'fixed')>Fixed</option>
                                        <option value="percent" @selected($current->discount_type === 'percent')>%</option>
                                    </select>
                                    <input type="number" step="0.01" min="0" class="form-control form-control-sm t-input"
                                           name="discount_value" value="{{ $current->discount_value }}">
                                </div>
                            </td>
                            <td class="text-end text-danger" id="t-discount">0.00</td>
                        </tr>
                        <tr>
                            <td class="text-muted">Tax</td>
                            <td class="text-end">
                                <input type="number" step="0.01" min="0" class="form-control form-control-sm text-end t-input"
                                       name="tax_amount" value="{{ $current->tax_amount }}">
                            </td>
                        </tr>
                        <tr class="fw-bold fs-18 table-warning">
                            <td>NET TOTAL</td>
                            <td class="text-end" id="t-grand">0.00</td>
                        </tr>
                    </table>
                    </div>
                    @if($current->estimated_material_cost !== null)
                        <div class="border rounded p-2 mt-2 bg-light">
                            <div class="d-flex justify-content-between">
                                <span class="text-muted">Estimated Material Cost</span>
                                <span>{{ number_format($current->estimated_material_cost, 2) }}</span>
                            </div>
                            <div class="d-flex justify-content-between fw-bold {{ ($current->grand_total - $current->estimated_material_cost) < 0 ? 'text-danger' : 'text-success' }}">
                                <span>Estimated Margin</span>
                                <span>{{ number_format($current->grand_total - $current->estimated_material_cost, 2) }}</span>
                            </div>
                            <div class="text-muted fs-12">Internal figures — never printed on customer documents.</div>
                        </div>
                    @endif
                    <div class="text-end mt-3">
                        <button type="submit" class="btn btn-primary">Save Estimate <span class="fs-12 opacity-75">(Ctrl+S)</span></button>
                    </div>
                    {{-- KASHIF-ORDER-PUNCH §B: the shortcuts, VISIBLE — the
                         client asked for the old software's keyboard habit. --}}
                    <div class="text-muted fs-12 mt-2" style="line-height:2">
                        <kbd>/</kbd> item search &nbsp;·&nbsp; <kbd>Tab</kbd> agla khana &nbsp;·&nbsp;
                        <kbd>Shift+Tab</kbd> peeche &nbsp;·&nbsp; <kbd>Enter</kbd> field action &nbsp;·&nbsp;
                        <kbd>Ctrl+S</kbd> Save Estimate &nbsp;·&nbsp; <kbd>Ctrl+P</kbd> Print Bill &nbsp;·&nbsp;
                        <kbd>Esc</kbd> panel band
                    </div>
                </div>
            </div>
        </div>
    </form>
    @endcan
    @else
    {{-- ── Immutable estimate view ────────────────────────────────────── --}}
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Urdu Name</th>
                        <th class="text-end">Qty</th>
                        <th>Unit</th>
                        <th class="text-end">Rate</th>
                        <th class="text-end">Amount</th>
                        <th>Instructions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($current->lines as $line)
                    @php $blocks = $line->costBlocks; @endphp
                    <tr>
                        <td>
                            {{ $line->item_name }}
                            @if($blocks->isNotEmpty())
                                {{-- Compact by default: a twenty-dish quotation
                                     with every breakdown open is a wall. --}}
                                <button class="btn btn-link btn-sm p-0 align-baseline d-block fs-12"
                                        type="button" data-bs-toggle="collapse"
                                        data-bs-target="#cost-details-{{ $line->id }}">
                                    Cost Details
                                </button>
                            @endif
                        </td>
                        <td dir="rtl" lang="ur">{{ $line->item_name_ur }}</td>
                        <td class="text-end">{{ rtrim(rtrim(number_format($line->quantity, 3), '0'), '.') }}</td>
                        <td>{{ $line->unit_code }}</td>
                        <td class="text-end">
                            {{ number_format($line->rate, 2) }}
                            @if($line->hasQuotedRateOverride())
                                <div class="fs-12 text-muted">
                                    calculated {{ number_format($line->calculated_rate, 2) }}
                                </div>
                            @endif
                        </td>
                        <td class="text-end">
                            {{ number_format($line->amount, 2) }}
                            @if($line->lump_sum_amount > 0)
                                <div class="fs-12 text-muted">
                                    includes {{ number_format($line->lump_sum_amount, 2) }} once
                                </div>
                            @endif
                        </td>
                        <td>{{ $line->instructionSummary() }}</td>
                    </tr>

                    @if($blocks->isNotEmpty())
                    <tr class="collapse" id="cost-details-{{ $line->id }}">
                        <td colspan="7" class="bg-body-secondary">
                            @include("tenant.catering.events.partials.line-cost-details", [
                                "line" => $line, "current" => $current, "event" => $event,
                            ])
                        </td>
                    </tr>
                    @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-body border-top">
        <div class="row justify-content-end">
            <div class="col-lg-4">
                <table class="table table-sm mb-0">
                    <tr><td class="text-muted">Subtotal</td><td class="text-end">{{ number_format($current->subtotal, 2) }}</td></tr>
                    @if($current->service_charge_amount > 0)
                        <tr><td class="text-muted">Service Charges</td><td class="text-end">{{ number_format($current->service_charge_amount, 2) }}</td></tr>
                    @endif
                    @if($current->other_charge_amount > 0)
                        <tr><td class="text-muted">{{ $current->other_charge_label ?? 'Other Charges' }}</td><td class="text-end">{{ number_format($current->other_charge_amount, 2) }}</td></tr>
                    @endif
                    @if($current->discount_amount > 0)
                        <tr><td class="text-muted">Discount</td><td class="text-end text-danger">-{{ number_format($current->discount_amount, 2) }}</td></tr>
                    @endif
                    @if($current->tax_amount > 0)
                        <tr><td class="text-muted">Tax</td><td class="text-end">{{ number_format($current->tax_amount, 2) }}</td></tr>
                    @endif
                    <tr class="fw-bold fs-16"><td>Net Total</td><td class="text-end">{{ number_format($current->grand_total, 2) }}</td></tr>
                </table>
            </div>
        </div>
    </div>
    @endif
</div>
@endif

{{-- ── Money + Production ────────────────────────────────────────────────
     KASHIF-CATERING-CUSTOMER-CREDIT-1: this card used to show only receipts,
     and only ever a balance clamped at zero. A booking holding more than it had
     billed for read as 0.00 and offered nothing to do about it. Both directions
     are now shown, and the position is named for whichever way it runs. --}}
@php $advanceTotal = $event->advances->sum('amount'); @endphp
<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
                <h5 class="mb-0">Receipts &amp; Refunds</h5>
                <div class="d-flex gap-2">
                    {{-- CATERING-ADVANCE-CONFIRMED-ONLY-1 (8 Dec): new money only on a
                         confirmed booking. Before that the button gives way to a line
                         that says what to do first. The store action checks the same rule. --}}
                    @if($event->canTakeAdvance() && $position['balance_due'] > 0)
                        @can('tenant.catering.advances.store')
                            <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#advanceModal"
                                    title="Posts the payment to the general ledger and increases the selected cash/bank balance.">Record Advance</button>
                        @endcan
                    @elseif(! $event->isCancelled() && $position['balance_due'] > 0)
                        @can('tenant.catering.advances.store')
                            <span class="text-muted fs-12 align-self-center text-end" id="advance-needs-confirmation">
                                <i class="ti ti-lock me-1"></i>Advance only after <strong>Confirm Booking</strong>
                                <br><span class="fs-11">Pehle booking confirm karein, phir advance lein.</span>
                            </span>
                        @endcan
                    @endif
                    @if($position['refund_ceiling'] > 0)
                        @can('tenant.catering.refunds.store')
                            <button class="btn btn-sm btn-warning" data-bs-toggle="modal" data-bs-target="#refundModal"
                                    title="Pays the customer back what they are owed. Posts to the general ledger and reduces the selected cash/bank balance.">
                                <i class="ti ti-arrow-back-up me-1"></i>Refund Customer
                            </button>
                        @endcan
                    @endif
                </div>
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tbody>
                        {{-- CATERING-ADVANCE-VOID-1 — darj shuda receipt ki ghalti
                             theek karne ka raasta. Pehle koi nahi tha: receipt
                             ek baar darj ho jaye to bas ho gayi.

                             Do alag karwaiyan hain aur ye farq jaan-boojh kar
                             hai. Reference sirf ek label hai — usay badalne se
                             paisa nahi hilta. Amount ke saath paisa hilta hai,
                             is liye wo badli NAHI jati: receipt ulti hoti hai
                             aur sahi nayi darj hoti hai. --}}
                        @php $mayVoid = ! $event->finalInvoice; @endphp
                        @forelse($event->advances as $advance)
                        <tr>
                            <td>{{ $advance->received_date->format('d M Y') }}</td>
                            <td>{{ $advance->paymentMethod?->name ?? '—' }}</td>
                            <td class="text-muted">{{ $advance->reference }}</td>
                            <td class="text-end">{{ number_format($advance->amount, 2) }}</td>
                            <td class="text-end pe-2" style="width:1%; white-space:nowrap;">
                                @can('tenant.catering.advances.update-reference')
                                    <button type="button" class="btn btn-link btn-sm p-0 text-muted adv-ref-btn"
                                            data-id="{{ $advance->id }}"
                                            data-reference="{{ $advance->reference }}"
                                            data-notes="{{ $advance->notes }}"
                                            title="Slip number ya note theek karein. Rakam nahi badalti aur koi entry nahi banti.">
                                        <i class="ti ti-pencil"></i>
                                    </button>
                                @endcan
                                @if($mayVoid)
                                    @can('tenant.catering.advances.void')
                                        <button type="button" class="btn btn-link btn-sm p-0 text-danger ms-2 adv-void-btn"
                                                data-id="{{ $advance->id }}"
                                                data-amount="{{ number_format($advance->amount, 2) }}"
                                                data-date="{{ $advance->received_date->format('d M Y') }}"
                                                title="Ghalat darj hui receipt ko ulta karein — journal ulti hoti hai aur cash/bank wapas ho jata hai.">
                                            <i class="ti ti-ban"></i>
                                        </button>
                                    @endcan
                                @endif
                            </td>
                        </tr>
                        @empty
                        <tr><td colspan="5" class="text-center text-muted py-3">No advances recorded.</td></tr>
                        @endforelse

                        {{-- Ulti hui receipts yahan NAZAR aati hain magar kisi
                             ginti me nahi. Inhein chhupa dena aasan tha aur
                             ghalat hota: screen par ek khala reh jata aur koi
                             na jaanta ke us din paisa aaya tha aur phir wapas
                             gaya. --}}
                        @foreach($voidedAdvances as $voided)
                        <tr class="text-muted">
                            <td><s>{{ $voided->received_date->format('d M Y') }}</s></td>
                            <td><s>{{ $voided->paymentMethod?->name ?? '—' }}</s></td>
                            <td>
                                <span class="badge bg-danger-subtle text-danger-emphasis fs-11">VOIDED</span>
                                <span class="fs-11">{{ $voided->void_reason }}</span>
                            </td>
                            <td class="text-end"><s>{{ number_format($voided->amount, 2) }}</s></td>
                            <td class="text-end">
                                @if($voided->posting_type === \App\Models\Tenant\CateringAdvance::POSTING_ADVANCE)
                                    @include('tenant.finance.voided-entries.partials.purge-button', ['purgeType' => 'catering_receipt', 'purgeId' => $voided->id,
                                        'purgeLabel' => 'Catering receipt #' . $voided->id, 'purgeDate' => $voided->received_date->format('d M Y'),
                                        'purgeAmount' => number_format($voided->amount, 2)])
                                @endif
                            </td>
                        </tr>
                        @endforeach

                        @foreach($event->refunds as $refund)
                        <tr class="text-warning-emphasis">
                            <td>{{ $refund->refund_date->format('d M Y') }}</td>
                            <td>Refund · {{ $refund->paymentMethod?->name ?? '—' }}</td>
                            <td class="text-muted">{{ $refund->refund_no }}</td>
                            <td class="text-end">({{ number_format($refund->amount, 2) }})</td>
                            <td></td>
                        </tr>
                        @endforeach

                        @if($event->advances->isNotEmpty())
                        <tr class="fw-bold">
                            <td colspan="3">Received{{ $position['refunded'] > 0 ? ', less refunds' : '' }}</td>
                            <td class="text-end">{{ number_format($position['net_received'], 2) }}</td>
                            <td></td>
                        </tr>
                        <tr class="fw-bold">
                            <td colspan="3">
                                {{ $headline['label'] }}
                                <span class="fw-normal text-muted fs-12">
                                    @if($position['billed_source'] === 'invoice') vs invoice
                                    @elseif($position['billed_source'] === 'cancelled') · nothing billed, booking cancelled
                                    @elseif($current) vs Q{{ $current->version_no }}
                                    @endif
                                </span>
                            </td>
                            <td class="text-end text-{{ $headline['tone'] }}">{{ number_format($headline['amount'], 2) }}</td>
                            <td></td>
                        </tr>
                        @endif
                    </tbody>
                </table>
            </div>
            <div class="card-footer text-muted fs-12">
                @if($position['customer_credit'] > 0)
                    <i class="ti ti-alert-triangle text-warning"></i>
                    This booking is holding <strong>{{ number_format($position['customer_credit'], 2) }}</strong>
                    that belongs to the customer. No further payment can be taken until it is refunded,
                    or the quotation is raised to cover it.
                @else
                    <i class="ti ti-alert-circle text-primary"></i>
                    Recording an advance <strong>posts to the general ledger</strong> and increases the
                    mapped cash/bank balance. It does not move stock.
                @endif
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex align-items-center justify-content-between">
                <h5 class="mb-0">Production</h5>
                {{-- CATERING-EDIT-AFTER-RELEASE-1 (1 Oct) — ye tanbeeh wo cheez hai jo
                     release ke baad editing ko qabil-e-bardasht banati hai.

                     Ab quotation release ke BAAD bhi badli ja sakti hai (malik ki
                     farmaish — graahak aksar usi din item barha deta hai). Magar jo
                     kaghaz bawarchi-khane me laga hua hai wo purani quotation ka hai,
                     aur us ka chup chaap purana ho jana sab se bura nateeja hota:
                     bawarchi 10 KG pakata aur bill 12 KG ka banta, aur kisi ko pata
                     bhi na chalta.

                     Ginti version se nahi, release ke apne `catering_estimate_id` se
                     hoti hai — yani us se jo us parche ne WAQAI istemaal kiya tha. --}}
                @if($event->hasStaleRelease())
                    <span class="badge bg-warning-transparent text-warning fs-12">
                        <i class="ti ti-alert-triangle me-1"></i>quotation revised after release
                    </span>
                @endif
                @if($current && ! $current->isDraft() && in_array($event->status, ['quoted', 'confirmed', 'production_ready']))
                    @can('tenant.catering.production-releases.store')
                        <form method="POST" action="{{ url('/catering/events/' . $event->id . '/production-releases') }}">
                            @csrf
                            <button class="btn btn-sm btn-success" data-bs-toggle="tooltip"
                                    title="Freezes the dish list into a kitchen sheet and queues it to the mapped kitchen printers. Still moves no stock — that happens when you issue materials."
                                    onclick="return confirm('Release production for {{ $event->event_no }}? This creates an immutable kitchen snapshot (no stock is moved).')">
                                <i class="ti ti-chef-hat me-1"></i>Release Production
                            </button>
                        </form>
                    @endcan
                @endif
            </div>
            <div class="card-body p-0">
                <table class="table table-sm mb-0">
                    <tbody>
                        @forelse($event->productionReleases as $release)
                        <tr>
                            <td><a href="{{ url('/catering/production-releases/' . $release->id) }}">{{ $release->release_no }}</a></td>
                            <td>{{ $release->released_at->format('d M Y g:i A') }}</td>
                            <td><span class="badge bg-{{ $release->status === 'released' ? 'success' : 'danger' }}">{{ ucfirst($release->status) }}</span></td>
                        </tr>
                        @empty
                        <tr><td colspan="3" class="text-center text-muted py-3">
                            Not released yet.
                            @if($current && $current->isDraft())
                                <div class="fs-12">Finalize the quotation first.</div>
                            @endif
                        </td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

{{-- ── Billing & closure (CATERING-V1-CLOSURE-1 §5) ─────────────────── --}}
@php $invoice = $event->finalInvoice; $liveBalance = $position['balance_due']; @endphp
<div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-between flex-wrap gap-2">
        <h5 class="mb-0">Billing &amp; Closure</h5>
        <div class="d-flex gap-2">
            {{-- CATERING-VOID-BUTTON-1 (13 Oct) — poori booking khaton se nikalna.

                 Ye is module ka sab se bara hathyar hai, is liye teen rukawatein
                 jaan boojh kar lagai gayi hain: sirf Owner; wajah likhna lazmi;
                 aur tasdeeq ke liye booking ka NUMBER khud likhna parta hai.
                 Sirf "OK" is liye kaafi nahi ke is kaam ka anjaam wapas nahi
                 hota, aur ye screen un dozens bookings jaisi dikhti hai jo roz
                 kholi jati hain.

                 Button sirf tab jab khaton me waqai kuch hai — warna ye ek
                 khatarnak button hai jo kuch karta hi nahi. --}}
            @can('tenant.catering.final-invoices.void-everything')
                @if(! $event->isCancelled() && ($voidPreview['entries'] ?? 0) > 0)
                    <button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal"
                            data-bs-target="#void-everything-modal">
                        <i class="ti ti-trash me-1"></i>Cancel &amp; void all money
                    </button>
                @endif
            @endcan
            {{-- CATERING-NOTHING-FREEZES-BEFORE-EVENT-1 (10 Oct) — event ka din
                 guzre baghair bill nahi banta. Button chhupane ke BAJAYE wajah
                 likhi ja rahi hai: chup chaap gayab button operator ko ye
                 sochne par majboor karta hai ke kuch toota hua hai.

                 Hadd `event_date < aaj` hai (event ke din bhi nahi) — wohi jo
                 service lagati hai. Yahan sirf dikhane ka faisla hai; rokta
                 service hi hai, kyunke screen par chhupa hua button kisi ko
                 POST karne se nahi rokta. --}}
            {{-- BLOCK form, inline `@php(...)` NAHI: Blade `@php(` se aage pehle
                 `@endphp` tak sab nigal jata hai, aur is file me agla block 400
                 satar neeche hai. Yehi ghalti 9 Oct ko ek baar ho chuki hai —
                 safha 500 dene laga tha aur lint ne nahi pakra tha. --}}
            @php $eventDayPassed = $event->event_date && $event->event_date->toDateString() < app(\App\Support\TenantClock::class)->now()->toDateString(); @endphp
            @if(! $invoice && $current && ! $current->isDraft() && ! $eventDayPassed)
                <span class="badge bg-info-transparent text-info fs-12" data-bs-toggle="tooltip"
                      title="Event guzarne ke baad hi final invoice banta hai. Us se pehle order badla ja sakta hai aur Proforma chhapi ja sakti hai.">
                    <i class="ti ti-lock-open me-1"></i>Final invoice event ke baad
                </span>
                @can('tenant.catering.documents.proforma-invoice')
                    {{-- Proforma yahan, usi jagah jahan operator asli bill dhoondta
                         hai. Alag kone me rakhne par wo mil hi nahi pata aur log
                         bill banane ki koshish karte rehte hain. --}}
                    <div class="btn-group btn-group-sm">
                        <a target="_blank" class="btn btn-outline-secondary"
                           href="{{ url('/catering/documents/proforma-invoice/'.$event->id.'?lang=en') }}"><i class="ti ti-file-invoice me-1"></i>Proforma</a>
                        <a target="_blank" class="btn btn-outline-secondary"
                           href="{{ url('/catering/documents/proforma-invoice/'.$event->id.'?lang=ur') }}">اردو</a>
                    </div>
                @endcan
            @endif
            @if(! $invoice && $current && ! $current->isDraft() && $eventDayPassed && in_array($event->status, ['confirmed', 'production_ready', 'released']))
                @can('tenant.catering.final-invoices.store')
                    <form method="POST" action="{{ url('/catering/events/' . $event->id . '/final-invoice') }}">
                        @csrf
                        <button class="btn btn-sm btn-primary" data-bs-toggle="tooltip"
                                title="Posts revenue and receivables to the general ledger, applies advances already received, and freezes the document. This cannot be edited or deleted afterwards."
                                onclick="return confirm('Issue the final invoice for {{ $event->event_no }}? This posts to the general ledger and freezes the document permanently.')">
                            Issue Final Invoice
                        </button>
                    </form>
                @endcan
            @endif
            @if($invoice)
                @can('tenant.catering.documents.final-invoice')
                    <div class="btn-group">
                        <a target="_blank" href="{{ url('/catering/documents/final-invoice/' . $invoice->id . '?lang=en') }}" class="btn btn-sm btn-outline-secondary"><i class="ti ti-printer me-1"></i>A4 Invoice</a>
                        <a target="_blank" href="{{ url('/catering/documents/final-invoice/' . $invoice->id . '?lang=ur') }}" class="btn btn-sm btn-outline-secondary">اردو</a>
                        <a target="_blank" href="{{ url('/catering/documents/final-invoice/' . $invoice->id . '?lang=both') }}" class="btn btn-sm btn-outline-secondary">Both</a>
                    </div>
                @endcan
                @can('tenant.catering.final-invoices.email')
                    {{-- KASHIF-CATERING-EMAIL-1: deliberate (re)send of the frozen invoice. --}}
                    <form method="POST" action="{{ url('/catering/final-invoices/' . $invoice->id . '/email') }}" class="d-inline">
                        @csrf
                        <button class="btn btn-sm btn-outline-secondary" data-bs-toggle="tooltip"
                                title="{{ $event->customer_email ? 'Emails invoice '.$invoice->invoice_no.' to '.$event->customer_email.'.' : 'No customer email on file — add one on Edit Event first.' }}"
                                onclick="return confirm('Email invoice {{ $invoice->invoice_no }} to the customer now?')">
                            <i class="ti ti-mail-forward me-1"></i>Email Invoice
                        </button>
                    </form>
                @endcan
                @can('tenant.catering.documents.final-invoice')
                    @include('tenant.catering.partials.document-print', [
                        'action' => url('/catering/documents/final-invoice/' . $invoice->id . '/print'),
                        'label' => 'Send invoice to printer',
                        'kind' => \App\Services\Catering\CateringDocumentQueueService::KIND_FINAL_INVOICE,
                        'printers' => $printers ?? collect(),
                        'permission' => 'tenant.catering.documents.final-invoice-print',
                    ])
                @endcan
                @if($event->status === 'completed')
                    @can('tenant.catering.events.close')
                        <form method="POST" action="{{ url('/catering/events/' . $event->id . '/close') }}">
                            @csrf
                            <button class="btn btn-sm btn-dark" {{ ! $headline['settled'] ? 'disabled title=Unsettled-money-blocks-closure' : '' }}
                                    onclick="return confirm('Close event {{ $event->event_no }}?')">
                                Close Event
                            </button>
                        </form>
                    @endcan
                @endif
            @endif
        </div>
    </div>
    <div class="card-body">
        @if($invoice)
            <div class="row">
                <dt class="col-3 text-muted">Invoice</dt><dd class="col-9">{{ $invoice->invoice_no }} · issued {{ $invoice->issued_at->format('d M Y g:i A') }} <i class="ti ti-lock" title="Immutable"></i></dd>
                <dt class="col-3 text-muted">Net Total</dt><dd class="col-9">{{ number_format($invoice->grand_total, 2) }}</dd>
                <dt class="col-3 text-muted">Received</dt>
                <dd class="col-9">
                    {{ number_format($position['net_received'], 2) }}
                    @if($position['refunded'] > 0)
                        <span class="fs-12 text-muted">— {{ number_format($position['gross_received'], 2) }} taken, {{ number_format($position['refunded'], 2) }} refunded</span>
                    @endif
                </dd>
                <dt class="col-3 text-muted">{{ $headline['label'] }}</dt>
                <dd class="col-9 fw-bold text-{{ $headline['tone'] }}">
                    {{ number_format($headline['amount'], 2) }}
                    @if($position['balance_due'] > 0)
                        <span class="fs-12 fw-normal text-muted">— record the final payment as an advance to enable closure.</span>
                    @elseif($position['customer_credit'] > 0)
                        <span class="fs-12 fw-normal text-muted">— the invoice could not absorb all of it. Refund the difference to close the booking.</span>
                    @else
                        <span class="badge bg-success">Fully settled</span>
                    @endif
                </dd>
            </div>
        @else
            <div class="text-muted">
                No final invoice yet — available once the booking is confirmed.
                <span class="d-block mt-1">
                    <i class="ti ti-alert-circle text-primary"></i>
                    Issuing it <strong>posts revenue and receivables to the general ledger</strong>,
                    applies any advances against the invoice, and freezes the document permanently.
                </span>
            </div>
        @endif
    </div>
</div>

@if(! $event->isCancelled())
@can('tenant.catering.advances.store')
{{-- ── Cancel booking (item 9) ───────────────────────────────────────────
     The reason becomes part of the record, and the advance situation is stated
     here rather than discovered afterwards: money already received stays on the
     ledger, because a cancel button must not rewrite the books. --}}
@can('tenant.catering.events.cancel')
@if($event->isOpen())
<div class="modal fade" id="cancelModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="{{ url('/catering/events/' . $event->id . '/cancel') }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">Cancel {{ $event->event_no }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                @if($advanceTotal > 0)
                    <div class="alert alert-warning">
                        <i class="ti ti-alert-triangle me-1"></i>
                        <strong>{{ number_format($position['net_received'], 2) }}</strong> has already been received
                        against this booking.
                        <span class="d-block mt-1">
                            Cancelling does <strong>not</strong> refund it. The payment stays on the
                            ledger exactly as recorded. A cancelled booking bills nothing, so this money
                            becomes <strong>credit owed to the customer</strong>, and the Refund
                            action on this page is how you hand it back — deliberately, and on its own record.
                        </span>
                    </div>
                @else
                    <div class="alert alert-light border">
                        <i class="ti ti-info-circle me-1"></i>
                        No advance has been received, so nothing financial changes.
                    </div>
                @endif

                <label class="form-label" for="cancel_reason">
                    Why is this being cancelled? <span class="text-danger">*</span>
                </label>
                <textarea id="cancel_reason" name="cancel_reason" class="form-control" rows="3" required
                          minlength="3" maxlength="2000"
                          placeholder="e.g. customer postponed the wedding to November"></textarea>
                <div class="form-text">Kept on the booking permanently. This cannot be undone.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Keep booking</button>
                <button type="submit" class="btn btn-danger">Cancel this booking</button>
            </div>
        </form>
    </div>
</div>
@endif
@endcan

{{-- CATERING-STATUS-ROLLBACK-1 — the confirm for moving a booking back.

     Says plainly what is NOT affected, because that is the question an operator
     actually has: cancelling never refunded anything, and neither does this. --}}
@can('tenant.catering.events.move-back')
@if(! empty($backTarget))
<div class="modal fade" id="moveBackModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="{{ url('/catering/events/' . $event->id . '/move-back') }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">
                    {{ $event->isCancelled() ? 'Restore' : 'Move back' }} — {{ $event->event_no }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-secondary">
                    This booking goes from <strong>{{ str_replace('_', ' ', $event->status) }}</strong>
                    back to <strong>{{ str_replace('_', ' ', $backTarget) }}</strong>.
                    <span class="d-block mt-1 fs-12">
                        Payments, invoices and stock are <strong>not</strong> affected — nothing is refunded,
                        reversed or deleted. Only the booking's stage changes.
                    </span>
                    @if($backTargetIsAssumed)
                        <span class="d-block mt-1 fs-12 text-warning-emphasis">
                            This booking was cancelled before the system recorded where it came from,
                            so it returns to <strong>draft</strong> rather than a guess.
                        </span>
                    @endif
                    @if($event->status === 'quoted')
                        <span class="d-block mt-1 fs-12 text-warning-emphasis">
                            The quotation becomes editable again — the copy the customer already has
                            will no longer match what the system holds. Use <em>Create Revision</em> instead
                            if they should be given new paper.
                        </span>
                    @endif
                </div>
                <label class="form-label">Why? <span class="text-danger">*</span></label>
                <input type="text" name="reason" class="form-control" required minlength="3" maxlength="2000"
                       placeholder="e.g. customer wants to change the menu">
                <div class="form-text">Kept on the booking's history permanently.</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn btn-secondary">
                    {{ $event->isCancelled() ? 'Restore booking' : 'Move it back' }}
                </button>
            </div>
        </form>
    </div>
</div>
@endif
@endcan

<div class="modal fade" id="advanceModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="{{ url('/catering/events/' . $event->id . '/advances') }}" class="modal-content" id="advance-form">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">Record Advance — {{ $event->event_no }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-6">
                        <label class="form-label">Amount <span class="text-danger">*</span></label>
                        <input type="number" step="0.01" name="amount" class="form-control" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Received Date <span class="text-danger">*</span></label>
                        <input type="date" name="received_date" class="form-control" value="{{ app(\App\Support\TenantClock::class)->now()->format('Y-m-d') }}" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Payment Method</label>
                        <select name="payment_method_id" class="form-select">
                            <option value="">—</option>
                            @foreach($paymentMethods as $method)
                                <option value="{{ $method->id }}">{{ $method->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Reference</label>
                        <input type="text" name="reference" class="form-control" placeholder="Slip / transaction #">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Notes</label>
                        <input type="text" name="notes" class="form-control">
                    </div>
                    {{-- CATERING-OVERPAYMENT-1 §4 (revised) — taking more than the
                         bill is still a DECISION, but it is no longer a box ticked
                         in advance. Money arrives in instalments: three payments of
                         100,000 against a 250,000 bill cross the total on the
                         third, and nobody knew that when they opened this form. So
                         the system does the arithmetic and asks at the moment it
                         becomes true. The hidden field carries the answer. --}}
                    <input type="hidden" name="allow_overpayment" id="adv-overpay" value="0">
                    {{-- §4b — the same box takes a MINUS to hand credit back, and
                         anything other than a plain payment has to say why. --}}
                    <div class="col-12 d-none" id="adv-reason-wrap">
                        <label class="form-label">Reason <span class="text-danger">*</span></label>
                        <input type="text" name="overpayment_reason" class="form-control" maxlength="255"
                               placeholder="Why more than the bill, or why money is going back">
                    </div>
                </div>
                {{-- This line used to claim the opposite of what the action does:
                     it said no GL or cash-bank posting happened, while the very
                     same submit posts a journal entry and moves the drawer. --}}
                <div class="text-muted fs-12 mt-2">
                    Posts to the general ledger and increases the selected cash/bank balance.
                    Amount still due: {{ number_format($position['balance_due'], 2) }}.
                    @if($position['refundable'] > 0)
                        Credit held: {{ number_format($position['refundable'], 2) }} — a MINUS amount hands it back.
                    @else
                        A minus amount hands credit back, once there is any.
                    @endif
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn btn-primary">Record Advance</button>
            </div>
        </form>
    </div>
</div>
@endcan
@endif

{{-- CATERING-ADVANCE-VOID-1 — ulta karne aur reference theek karne ke parche.
     Jaan-boojh kar Record Advance ke "booking cancelled nahi" aur "balance
     baqi hai" wali shart se BAHAR: ghalat darj hui receipt theek karni padti
     hai chahe booking ki haalat kuch bhi ho. --}}
@canany(['tenant.catering.advances.void', 'tenant.catering.advances.update-reference'])
    @include('tenant.catering.partials.advance-fix-modals', ['returnCustomer' => null])
@endcanany

{{-- ── Refund the customer ───────────────────────────────────────────────
     Deliberately OUTSIDE the "not cancelled" guard above. A cancelled booking
     is precisely when someone needs their money back, so the one action that
     settles it must still be reachable there. --}}
@can('tenant.catering.refunds.store')
@if($position['refund_ceiling'] > 0)
<div class="modal fade" id="refundModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" action="{{ url('/catering/events/' . $event->id . '/refunds') }}" class="modal-content" id="refund-form">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">Refund Customer — {{ $event->event_no }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-warning">
                    <i class="ti ti-alert-triangle me-1"></i>
                    @if($position['refundable'] > 0)
                        This booking owes the customer <strong>{{ number_format($position['refundable'], 2) }}</strong>,
                        out of <strong>{{ number_format($position['refund_ceiling'], 2) }}</strong> received.
                    @else
                        <strong>{{ number_format($position['refund_ceiling'], 2) }}</strong> has been received on this
                        booking and <strong>none of it is credit</strong> — every rupee is covering the bill.
                    @endif
                    <span class="d-block mt-1 fs-12">
                        This pays real money out: it posts to the general ledger and reduces the selected
                        cash/bank balance. The original receipts are never altered — this is recorded
                        beside them, as its own numbered document.
                    </span>
                </div>
                <div class="row g-3">
                    <div class="col-6">
                        <label class="form-label">Amount <span class="text-danger">*</span></label>
                        {{-- The ceiling that never moves: money that never arrived
                             cannot be handed back, whatever anyone is allowed to do.
                             Going past the CREDIT is a different matter — allowed,
                             with authority and a reason — so the box accepts it and
                             the confirm below is what asks. --}}
                        <input type="number" step="0.01" min="0.01" max="{{ $position['refund_ceiling'] }}"
                               name="amount" class="form-control" id="refund-amount"
                               value="{{ $position['refundable'] > 0 ? $position['refundable'] : '' }}" required>
                        <div class="form-text">
                            At most {{ number_format($position['refund_ceiling'], 2) }} — everything received.
                            @if($position['refundable'] > 0)
                                Up to {{ number_format($position['refundable'], 2) }} is the customer's own credit.
                            @endif
                        </div>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Refund Date <span class="text-danger">*</span></label>
                        <input type="date" name="refund_date" class="form-control" value="{{ app(\App\Support\TenantClock::class)->now()->format('Y-m-d') }}" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Paid From <span class="text-danger">*</span></label>
                        <select name="payment_method_id" class="form-select" required>
                            <option value="" disabled selected>Choose an account…</option>
                            @foreach($paymentMethods as $method)
                                <option value="{{ $method->id }}">{{ $method->name }}</option>
                            @endforeach
                        </select>
                        {{-- Required here, unlike on a receipt. Cash can honestly
                             turn up without a named account; money leaving has to
                             leave from somewhere. --}}
                        <div class="form-text">
                            The cash or bank the money leaves from. It must be linked
                            to a live account, or the refund is refused.
                        </div>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Reference</label>
                        <input type="text" name="reference" class="form-control" placeholder="Cheque / transaction #">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Why is this being refunded? <span class="text-danger">*</span></label>
                        <input type="text" name="reason" class="form-control" required maxlength="255"
                               placeholder="e.g. booking cancelled by customer">
                        <div class="form-text">Kept on the refund permanently.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn btn-warning">Pay the customer back</button>
            </div>
        </form>
    </div>
</div>
@endif
@endcan

{{-- ── Booking statement ─────────────────────────────────────────────────
     Every financial event on this booking, in order, ending on exactly the
     figure shown above. Both come from one service, so a customer adding up
     the rows can never reach a different answer from the screen. --}}
@if(count($ledger) > 0)
<div class="card mb-3">
    <div class="card-header d-flex align-items-center justify-content-between">
        <h5 class="mb-0">Booking Statement</h5>
        <span class="fs-12 text-muted">Every receipt, refund and bill on this booking</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>What happened</th>
                        <th>Reference</th>
                        <th class="text-end">Money in</th>
                        <th class="text-end">Money out</th>
                        <th class="text-end">Charged</th>
                        <th class="text-end">Position</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($ledger as $row)
                    <tr class="{{ $row['informational'] ? 'text-muted' : '' }}">
                        <td class="text-nowrap">{{ $row['date'] }}</td>
                        <td>
                            {{ $row['type'] }}
                            @if($row['note'])
                                <div class="fs-12 text-muted">{{ $row['note'] }}</div>
                            @endif
                        </td>
                        <td class="text-muted fs-12">{{ $row['reference'] ?? '—' }}</td>
                        <td class="text-end">{{ $row['money_in'] > 0 ? number_format($row['money_in'], 2) : '' }}</td>
                        <td class="text-end">{{ $row['money_out'] > 0 ? number_format($row['money_out'], 2) : '' }}</td>
                        <td class="text-end">{{ $row['charged'] > 0 ? number_format($row['charged'], 2) : '' }}</td>
                        <td class="text-end fw-semibold {{ $row['running'] > 0 ? 'text-warning' : ($row['running'] < 0 ? 'text-danger' : '') }}">
                            {{ number_format(abs($row['running']), 2) }}
                            @if($row['running'] > 0)
                                <span class="fs-12 fw-normal">Cr</span>
                            @elseif($row['running'] < 0)
                                <span class="fs-12 fw-normal">Dr</span>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer text-muted fs-12">
        <strong>Cr</strong> is money the business is holding for the customer;
        <strong>Dr</strong> is money the customer still owes. Applying an advance moves nothing —
        it records that money already held is now covering the bill.
    </div>
</div>
@endif

@if($event->estimates->count() > 1)
<div class="card mb-3">
    <div class="card-header"><h5 class="mb-0">Version History</h5></div>
    <div class="card-body p-0">
        <table class="table table-sm mb-0">
            <thead><tr><th>Version</th><th>Status</th><th class="text-end">Net Total</th><th>Sent</th><th>Superseded</th><th></th></tr></thead>
            <tbody>
                @php $clock = app(\App\Support\TenantClock::class); @endphp
                @foreach($event->estimates as $version)
                <tr class="{{ $version->id === $current?->id ? 'table-active' : '' }}">
                    <td>Q{{ $version->version_no }}</td>
                    <td><span class="badge bg-{{ $version->status === 'accepted' ? 'success' : ($version->status === 'draft' ? 'secondary' : 'info') }}">{{ ucfirst($version->status) }}</span>
                        @if($restoredEditable && $version->id === $current?->id)
                            <span class="badge bg-warning-subtle text-warning-emphasis" title="Restore se wapas aayi — abhi yehi main quotation hai">Restored</span>
                        @endif
                    </td>
                    <td class="text-end">{{ number_format($version->grand_total, 2) }}</td>
                    <td>{{ $version->sent_at ? $clock->format($version->sent_at, 'd M Y g:i A') : '—' }}</td>
                    <td>{{ $version->superseded_at ? $clock->format($version->superseded_at, 'd M Y g:i A') : '—' }}</td>
                    <td class="text-end">
                        <a href="{{ url('/catering/documents/estimate/' . $version->id) }}" target="_blank"
                           class="btn btn-link btn-sm p-0 fs-12 me-2">View</a>
                        {{-- KASHIF-EVENT-HISTORY-2 → CATERING-RESTORE-IN-PLACE-1:
                             this version comes back AS ITSELF; the current one
                             steps aside. No new version is made. The confirm
                             names the money move: no receipt changes, but what
                             the customer owes follows the restored total. --}}
                        @if($version->status === \App\Models\Tenant\CateringEstimate::STATUS_SUPERSEDED && $event->isCommerciallyOpen())
                            @can('tenant.catering.estimates.restore-version')
                            <span data-act="{{ url('/catering/estimates/' . $version->id . '/restore-version') }}"
                                  data-act-method="POST">
                                <button type="button" class="btn btn-outline-secondary btn-sm js-act"
                                        data-confirm="Q{{ $version->version_no }} wapas main quotation ban jayegi — koi nayi Q nahi banegi.{{ $current ? ' Abhi wali Q'.$current->version_no.' ek taraf rakh di jayegi (zaroorat ho to wapas la sakte hain).' : '' }} Koi receipt ya refund nahi hilta, magar graahak ka total {{ $current ? number_format($current->grand_total, 2).' se ' : '' }}{{ number_format($version->grand_total, 2) }} ho jayega. Kitchen sheet aur proforma bhi Q{{ $version->version_no }} dikhayenge.">
                                    Restore
                                </button>
                            </span>
                            @endcan
                        @endif
                    </td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif
@can('tenant.catering.events.edit')
@if($event->isCommerciallyOpen())
{{-- KASHIF-CATERING-NO-RELOAD-2 — Edit Event beside the work. data-no-ajax
     keeps the generic workspace engine away: this form has its OWN handler,
     because a validation mistake must keep the panel open with every typed
     value intact, and only a SUCCESS closes it and re-renders the details. --}}
<div class="offcanvas offcanvas-end" tabindex="-1" id="editEventOffcanvas" style="width:min(720px,95vw)">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title">Edit Event {{ $event->event_no }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
    </div>
    <div class="offcanvas-body">
        <form method="POST" action="{{ url('/catering/events/' . $event->id) }}"
              data-event-ajax="refresh" data-no-ajax>
            @csrf
            @method('PUT')
            @include('tenant.catering.events.partials.event-form-fields', ['event' => $event])
            <button type="submit" class="btn btn-primary">Save Changes</button>
        </form>
    </div>
</div>
@endif
@endcan
{{-- KASHIF-EVENT-HISTORY-1 — the unified timeline: every remembered state of
     the booking, each with its way back. Money and released production appear
     nowhere here on purpose: they already happened, and no revert touches them. --}}
@php
    $revisions = $revisions ?? collect();
    $historyClock = app(\App\Support\TenantClock::class);
@endphp
<div class="offcanvas offcanvas-end" tabindex="-1" id="eventHistoryOffcanvas" style="width:min(920px,98vw)">
    <div class="offcanvas-header border-bottom">
        <h5 class="offcanvas-title"><i class="ti ti-history me-1"></i>History — {{ $event->event_no }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas"></button>
    </div>
    <div class="offcanvas-body">
        @if($revisions->isEmpty())
            <div class="text-muted">
                No remembered states yet — history starts with the next save on this booking.
            </div>
        @else
            <div class="event-history-timeline">
                @foreach($revisions as $i => $rev)
                    @php
                        $groups = $rev->change_groups ?? ['event' => [], 'charges' => [], 'rows' => []];
                        $hasStructuredChanges = !empty($groups['event']) || !empty($groups['charges']) || !empty($groups['rows']);
                    @endphp
                    <article class="event-history-entry card mb-3 shadow-sm">
                        <div class="card-body py-3">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <div>
                                <strong class="fs-14">{{ \App\Services\Catering\CateringEventHistoryService::ACTIONS[$rev->action] ?? ucfirst(str_replace('_', ' ', $rev->action)) }}</strong>
                                @if($rev->changedBy)<span class="fs-12 text-muted ms-1">by {{ $rev->changedBy->name }}</span>@endif
                            </div>
                            <time class="text-muted fs-12 text-nowrap">{{ $historyClock->format($rev->changed_at, 'd M Y g:i A') }}</time>
                        </div>

                        @if(! $hasStructuredChanges && $rev->change_summary)
                            <div class="fs-13 mt-1">{{ $rev->change_summary }}</div>
                        @endif

                        @if(!empty($groups['event']) || !empty($groups['charges']))
                            <section class="mt-3">
                                <div class="text-uppercase fw-semibold text-muted fs-12 mb-2"><i class="ti ti-calendar-event me-1"></i>Event & quotation</div>
                                <div class="history-change-grid fs-13">
                                    @foreach(array_merge($groups['event'], $groups['charges']) as $change)
                                        <strong>{{ $change['label'] }}</strong>
                                        <span class="text-muted text-break">{{ $change['before'] }}</span>
                                        <i class="ti ti-arrow-right history-change-arrow text-primary"></i>
                                        <span class="fw-semibold text-break">{{ $change['after'] }}</span>
                                    @endforeach
                                </div>
                            </section>
                        @endif

                        @if(!empty($groups['rows']))
                            <section class="mt-3">
                                <div class="text-uppercase fw-semibold text-muted fs-12 mb-2"><i class="ti ti-list-details me-1"></i>Item rows</div>
                                <div class="vstack gap-2">
                                    @foreach($groups['rows'] as $rowChange)
                                        <div class="history-row-card bg-body-tertiary rounded px-3 py-2">
                                            <div class="d-flex align-items-center gap-2 mb-1">
                                                <span class="badge bg-dark">Row {{ $rowChange['row'] }}</span>
                                                <strong>{{ $rowChange['item'] }}</strong>
                                                <span class="badge bg-{{ $rowChange['kind'] === 'added' ? 'success' : ($rowChange['kind'] === 'removed' ? 'danger' : 'primary') }}-subtle text-{{ $rowChange['kind'] === 'added' ? 'success' : ($rowChange['kind'] === 'removed' ? 'danger' : 'primary') }}-emphasis">{{ ucfirst($rowChange['kind']) }}</span>
                                            </div>
                                            <div class="history-change-grid fs-13">
                                                @foreach($rowChange['changes'] as $change)
                                                    <span class="text-muted">{{ $change['label'] }}</span>
                                                    <span class="text-muted text-break">{{ $change['before'] }}</span>
                                                    <i class="ti ti-arrow-right history-change-arrow text-primary"></i>
                                                    <span class="fw-semibold text-break">{{ $change['after'] }}</span>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </section>
                        @endif

                        @if($i > 0 && $event->isCommerciallyOpen())
                            @can('tenant.catering.events.revisions.revert')
                            <div class="mt-2"
                                 data-act="{{ url('/catering/events/' . $event->id . '/revisions/' . $rev->id . '/revert') }}"
                                 data-act-method="POST">
                                <button type="button" class="btn btn-outline-secondary btn-sm js-act"
                                        data-confirm="Event ko {{ $historyClock->format($rev->changed_at, 'd M Y g:i A') }} wali halat par wapas le jayen? Paisa (advance/refund) aur kitchen ko nikla saman nahi badlega — sirf booking ki details, items aur rates.">
                                    <i class="ti ti-arrow-back-up me-1"></i>Is halat par wapas jao
                                </button>
                            </div>
                            @endcan
                        @elseif($i === 0)
                            <div class="fs-12 text-success mt-2"><i class="ti ti-circle-check me-1"></i>Current state</div>
                        @endif
                        </div>
                    </article>
                @endforeach
            </div>
            <div class="text-muted fs-12 mt-3 border-top pt-2">
                Wapsi kabhi history nahi mitati — har wapsi khud ek nayi entry banti hai.
                Advances, refunds, invoices aur nikla hua saman kisi wapsi se nahi badalte.
            </div>
        @endif
    </div>
</div>
@include('tenant.catering.events.partials.event-form-support')
</div>{{-- /#event-workspace --}}

{{-- CATERING-VOID-BUTTON-1 (13 Oct) — poori booking khaton se nikalne ka dabba.

     Yahan jaan boojh kar koi "kya aap pakke hain?" wala aam sawal nahi hai. Wo
     sawal log parhte hi nahi — wo bas Haan dabate hain. Is ke bajaye SACH likha
     hai: kaun sa khaata kitna hilega, asal adad me, aur wo adad usi jagah se
     aate hain jahan se asal kaam hota hai (`voidPreview()`).  --}}
@can('tenant.catering.final-invoices.void-everything')
    @if(! $event->isCancelled() && ($voidPreview['entries'] ?? 0) > 0)
        <div class="modal fade" id="void-everything-modal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form method="POST" action="{{ url('/catering/events/'.$event->id.'/void-everything') }}">
                    @csrf
                    <div class="modal-content">
                        <div class="modal-header bg-danger-transparent">
                            <h5 class="modal-title text-danger">
                                <i class="ti ti-alert-triangle me-1"></i>Cancel booking &amp; void all money
                            </h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="fs-13 mb-2">
                                <strong>{{ $event->event_no }}</strong> cancel ho jayegi
                                @if($voidPreview['invoice_no'])
                                    , bill <strong>{{ $voidPreview['invoice_no'] }}</strong> void
                                @endif
                                @if($voidPreview['receipts'] > 0)
                                    , aur <strong>{{ $voidPreview['receipts'] }}</strong> receipt void.
                                @else
                                    .
                                @endif
                            </p>

                            <div class="border rounded p-2 mb-3">
                                <div class="fs-12 text-muted mb-1">Khaton se ye nikal jayega:</div>
                                <table class="table table-sm mb-0 fs-13">
                                    @foreach($voidPreview['accounts'] as $code => $khaata)
                                        <tr>
                                            <td class="text-muted" style="width:70px">{{ $code }}</td>
                                            <td>{{ $khaata['name'] }}</td>
                                            <td class="text-end fw-semibold {{ $khaata['delta'] < 0 ? 'text-danger' : 'text-success' }}">
                                                {{ number_format($khaata['delta'], 2) }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                            </div>

                            <div class="fs-12 text-muted mb-3">
                                {{ $voidPreview['entries'] }} ulti entries banengi. Purani entries
                                <strong>mitengi nahi</strong> — record par rehti hain.
                                Ye wapas nahi hota.
                            </div>

                            {{-- VOID-ON-ORIGINAL-DATE-1: a test/wrong booking is wiped on each entry's own date. --}}
                            @include('partials.void-date-choice', ['originalDate' => null, 'idPrefix' => 'evall'])

                            <div class="mb-3">
                                <label class="form-label fs-13 mb-1">Wajah <span class="text-danger">*</span></label>
                                <input type="text" name="reason" class="form-control" required maxlength="500"
                                       placeholder="misal: test entry thi">
                                <div class="fs-12 text-muted mt-1">Record par hamesha ke liye rehti hai.</div>
                            </div>

                            {{-- Number khud likhwana — "OK" se kaam nahi chalta. --}}
                            <div>
                                <label class="form-label fs-13 mb-1">
                                    Tasdeeq ke liye <code>{{ $event->event_no }}</code> likhein
                                    <span class="text-danger">*</span>
                                </label>
                                <input type="text" name="confirm_event_no" class="form-control" required
                                       autocomplete="off" placeholder="{{ $event->event_no }}">
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-sm btn-light" data-bs-dismiss="modal">Rehne do</button>
                            <button type="submit" class="btn btn-sm btn-danger">Khaton se nikal do</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endcan
@include('tenant.finance.voided-entries.partials.purge-modal')
@endsection

@push('scripts')
<script>
// KASHIF-LEGACY-ALIGN-6 ka sidebar wala hissa ab
// tenant.catering.partials.sidebar-collapse me hai — wohi partial upar header
// me shamil hai aur wohi fehrist wali screen bhi istemaal karti hai. Us ka
// sabaq (yaad NAHI rakhna) wahin likha hai.

// A silent JS failure at the counter reads as "Enter did nothing". Any
// uncaught error surfaces IN the punch bar, red, with file:line — so the
// next screenshot carries the diagnosis instead of a mystery.
['error', 'unhandledrejection'].forEach(function (kind) {
    window.addEventListener(kind, function (e) {
        var el = document.getElementById('punch-live');
        if (!el) return;
        var msg = e.message || (e.reason && (e.reason.message || String(e.reason))) || '?';
        var where = e.filename ? (e.filename.split('/').pop() + ':' + e.lineno) : '';
        el.innerHTML = '<b style="color:#B4423B">JS error: ' + msg + ' ' + where + '</b>';
    });
});

// KASHIF-CATERING-OPERATOR-UI-1 [data-act] actions — ALWAYS on, not only on
// drafts: History revert and version Restore live on sent/confirmed events
// too. Posts through the workspace pipeline; a destructive-feeling action
// carries data-confirm and asks first.
$(document).on('click', '.js-act', function () {
    const confirmMsg = $(this).data('confirm');
    if (confirmMsg && ! window.confirm(confirmMsg)) return;
    const box = $(this).closest('[data-act]');
    const fd = new FormData();
    fd.append('_token', '{{ csrf_token() }}');
    const method = String(box.data('act-method') || 'POST').toUpperCase();
    if (method !== 'POST') fd.append('_method', method);
    box.find('[data-field]').each(function () {
        fd.append($(this).data('field'), $(this).val());
    });
    window.cateringAjaxSubmit(box.data('act'), fd);
});
// Enter inside a Cost Details control fires that control's action — not the
// surrounding Save Estimate form.
$(document).on('keydown', '[data-act] input', function (e) {
    if (e.key === 'Enter') {
        e.preventDefault();
        $(this).closest('[data-act]').find('.js-act').first().trigger('click');
    }
});

// Client entry contract: both fields are quantities somebody will physically
// provide. They add up to the kitchen total; neither silently subtracts from
// or clamps the other.
function syncSplit(box) {
    const ours = Math.max(0, parseFloat(box.find('.split-ours').val()) || 0);
    const customer = Math.max(0, parseFloat(box.find('.split-customer').val()) || 0);
    box.find('.split-total').val(+(ours + customer).toFixed(4));
}
$(document).on('input', '.supply-split .split-customer, .supply-split .split-ours', function () {
    syncSplit($(this).closest('.supply-split'));
});

// The part's system rate hides behind one small "change rate" click.
$(document).on('click', '.js-rate-toggle', function () {
    $(this).prev('.rate-edit').removeClass('d-none').find('input').trigger('focus');
    $(this).addClass('d-none');
});

// CATERING-OVERPAYMENT-1 §4/§4b (revised) — the arithmetic decides, and it
// asks at the moment the answer changes.
//
// This used to be a checkbox ticked before the amount was typed, which had the
// operator deciding something they could not yet know. Money arrives in
// instalments: 100,000 three times against a 250,000 bill crosses the total on
// the third payment, and nothing about the first two announced it. So the
// screen compares what is being taken against what is still due, reveals the
// Reason box the moment it goes past, and asks out loud on submit.
(function () {
    const form = document.getElementById('advance-form');
    const amount = document.querySelector('#advanceModal [name=amount]');
    const flag = document.getElementById('adv-overpay');
    const wrap = document.getElementById('adv-reason-wrap');
    if (! form || ! amount || ! wrap) return;

    // The figures the decision is made against, taken from the same position()
    // the controller will use — not recomputed here, where it could drift.
    const due = {{ (float) $position['balance_due'] }};
    const canOverpay = @json(auth()->user()?->can('tenant.catering.advances.overpay') ?? false);

    const typed = () => Math.round((parseFloat(amount.value) || 0) * 100) / 100;
    const overpaying = () => typed() > due;

    // A reason is owed for any departure from a plain payment: money taken
    // beyond the bill, or money going back. Asking unconditionally would train
    // people to fill it with nothing.
    const sync = function () {
        const owed = typed() < 0 || overpaying();
        wrap.classList.toggle('d-none', ! owed);
        const box = wrap.querySelector('input');
        if (box) box.required = owed;
        if (! overpaying()) flag.value = '0';
    };

    amount.addEventListener('input', sync);
    sync();

    let answered = false;

    // One press, one receipt. Money leaving or arriving twice because a
    // response was slow is the worst kind of bug: it looks like nothing
    // happened, so the operator helps by pressing again.
    const lockSubmit = function (theForm) {
        theForm.querySelectorAll('button[type=submit], button:not([type])').forEach(function (b) {
            b.disabled = true;
            b.dataset.wasLabel = b.innerHTML;
            b.innerHTML = 'Saving…';
        });
    };

    // Every submit that actually leaves — overpayment or not — locks first.
    form.addEventListener('submit', function () {
        if (overpaying() && ! answered) return;   // the confirm path locks itself
        if (form.checkValidity && ! form.checkValidity()) return;
        lockSubmit(form);
    });

    form.addEventListener('submit', function (e) {
        if (! overpaying() || answered) return;

        e.preventDefault();

        // The reason is mandatory, and the browser's own way of saying so is
        // useless here: `required` blocks the submit BEFORE this handler runs,
        // and its bubble appears against a field that is often below the fold.
        // The operator sees a button that does nothing. So it is said out loud
        // and the cursor is put in the box.
        const reasonBox = wrap.querySelector('input');
        if (reasonBox && reasonBox.value.trim() === '') {
            Swal.fire({
                title: 'A reason is needed',
                html: 'This is <b>' + money(typed() - due) + '</b> more than the '
                    + money(due) + ' due. Say why in one line — it is kept on the receipt.',
                icon: 'info',
            }).then(function () {
                wrap.classList.remove('d-none');
                reasonBox.focus();
            });

            return;
        }

        // Refused on the screen as well as at the controller. The controller is
        // the authority — it drops the flag for anyone without the permission —
        // but being told plainly beats submitting into a refusal.
        if (! canOverpay) {
            Swal.fire({
                title: 'Not allowed',
                html: 'This is more than the <b>' + due.toLocaleString(undefined, {minimumFractionDigits: 2}) + '</b> still due, '
                    + 'and you do not have permission to take more than the bill.',
                icon: 'error',
            });
            return;
        }

        const extra = (typed() - due).toLocaleString(undefined, {minimumFractionDigits: 2});

        Swal.fire({
            title: 'More than the amount due',
            html: 'Only <b>' + due.toLocaleString(undefined, {minimumFractionDigits: 2}) + '</b> is still due on this booking.<br>'
                + 'The extra <b>' + extra + '</b> will be held as the customer\'s money — <b>not income</b> — '
                + 'and stays owed back to them until it is used or refunded.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, take the full amount',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#0d6efd',
        }).then(function (r) {
            if (! r.isConfirmed) return;
            flag.value = '1';
            answered = true;
            lockSubmit(form);
            if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
        });
    });
})();

// CATERING-REFUND-BEYOND-CREDIT-1 — money going OUT gets the same treatment as
// money coming in: the screen compares what is being handed back against what
// is actually the customer's, and asks out loud when it goes further.
//
// Refunding within the credit returns money the business was merely holding.
// Refunding past it returns money that was PAYING A BILL — the balance due goes
// straight back up by the difference — and that is a different act, not a
// larger one. Whoever is doing it should be told so in those words before it
// happens, not discover it on the statement afterwards.
(function () {
    const form = document.getElementById('refund-form');
    const amount = document.getElementById('refund-amount');
    if (! form || ! amount) return;

    const credit = {{ (float) $position['refundable'] }};
    const ceiling = {{ (float) $position['refund_ceiling'] }};
    const billed = {{ (float) $position['billed'] }};
    const received = {{ (float) $position['gross_received'] }};
    const applied = {{ (float) $position['applied'] }};
    const dueNow = {{ (float) $position['balance_due'] }};
    const canGoBeyond = @json(auth()->user()?->can('tenant.catering.refunds.beyond-credit') ?? false);

    const money = (n) => n.toLocaleString(undefined, {minimumFractionDigits: 2});
    const typed = () => Math.round((parseFloat(amount.value) || 0) * 100) / 100;

    let answered = false;

    form.addEventListener('submit', function (e) {
        if (typed() <= credit || answered) return;

        e.preventDefault();

        // Refused on the screen as well as at the model guard. The guard is the
        // authority — it holds for every caller, including a hand-written post —
        // but being told plainly beats submitting into a refusal.
        if (! canGoBeyond) {
            Swal.fire({
                title: 'Not allowed',
                html: credit > 0
                    ? 'Only <b>' + money(credit) + '</b> of this booking is the customer\'s own credit. '
                      + 'Handing back more than that returns money which is covering the bill, '
                      + 'and you do not have permission to do it.'
                    : 'None of the <b>' + money(ceiling) + '</b> received is credit — every rupee is covering '
                      + 'the bill — and you do not have permission to hand back money that is paying for the booking.',
                icon: 'error',
            });
            return;
        }

        const beyond = typed() - credit;
        const fromCredit = Math.min(typed(), credit);

        // §5 — every figure the decision rests on, so nothing has to be
        // worked out in the operator's head. The two highlighted rows are
        // the ones that change: what comes out of the customer's own money,
        // and what reopens as a debt they owe again.
        const row = (label, value, tone) =>
            '<tr><td style="text-align:left;padding:2px 10px 2px 0">' + label + '</td>'
            + '<td style="text-align:right;padding:2px 0;white-space:nowrap"'
            + (tone ? ' class="' + tone + '"><b>' : '>') + money(value)
            + (tone ? '</b>' : '') + '</td></tr>';

        Swal.fire({
            title: 'This goes past the customer\'s credit',
            html: '<table style="margin:0 auto;font-size:13px">'
                + row('Invoice / bill', billed)
                + row('Total received', received)
                + row('Applied to the bill', applied)
                + row('Customer credit available', credit)
                + '<tr><td colspan="2"><hr style="margin:6px 0"></td></tr>'
                + row('Refunding', typed())
                + row('&nbsp;&nbsp;taken from credit', fromCredit)
                + row('&nbsp;&nbsp;reopens as money owed to you', beyond, 'text-danger')
                + '<tr><td colspan="2"><hr style="margin:6px 0"></td></tr>'
                + row('Balance due afterwards', dueNow + beyond, 'text-danger')
                + row('Credit left afterwards', credit - fromCredit)
                + '</table>'
                + '<p style="margin:10px 0 0;font-size:12px">The <b>' + money(beyond) + '</b> beyond the credit '
                + 'is money that is <b>covering the bill</b> — handing it back puts the balance due '
                + 'straight back up by that amount.</p>',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Yes, pay it back anyway',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#d9534f',
        }).then(function (r) {
            if (! r.isConfirmed) return;
            answered = true;
            if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
        });
    });
})();

// CATERING-REVISION-MONEY-1 — revising and finalising are FINANCIAL acts once
// money has been received, and the screen now says so.
//
// Nothing the system calculated was ever wrong. What it never did was mention
// that what the customer owes is read from whichever quotation is current — so
// replacing that quotation moves the balance, and the operator found out by
// noticing it afterwards. Both figures come from position(), the same authority
// the controller uses; none of this is recomputed in the browser.
(function () {
    const money = (n) => Number(n).toLocaleString(undefined, {minimumFractionDigits: 2});

    const received = {{ (float) $position['gross_received'] }};
    const billed = {{ (float) $position['billed'] }};
    const dueNow = {{ (float) $position['balance_due'] }};
    const creditNow = {{ (float) $position['customer_credit'] }};

    // ── Create Revision ────────────────────────────────────────────────────
    const reviseForm = document.getElementById('revise-form');
    const reviseBtn = document.getElementById('revise-btn');

    if (reviseForm && reviseBtn) {
        let answered = false;

        reviseForm.addEventListener('submit', function (e) {
            if (answered) return;
            e.preventDefault();

            const go = function () { answered = true; reviseForm.submit(); };

            // No money on the booking: this is an ordinary document decision.
            if (received <= 0) {
                Swal.fire({
                    title: 'Create revision Q{{ $current->version_no + 1 }}?',
                    html: 'Q{{ $current->version_no }} is kept and marked superseded — it is never deleted.<br>'
                        + 'The booking goes back to <b>draft</b> so the new figures can be agreed deliberately.',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'Create revision',
                    cancelButtonText: 'Cancel',
                    confirmButtonColor: '#0d6efd',
                }).then(r => { if (r.isConfirmed) go(); });

                return;
            }

            // Money HAS been received. Say what that means before anything moves.
            Swal.fire({
                title: 'This booking is holding money',
                html: '<table style="margin:0 auto;font-size:13px">'
                    + '<tr><td style="text-align:left;padding:2px 10px 2px 0">Quoted (Q{{ $current->version_no }})</td>'
                    + '<td style="text-align:right;padding:2px 0">' + money(billed) + '</td></tr>'
                    + '<tr><td style="text-align:left;padding:2px 10px 2px 0">Already received</td>'
                    + '<td style="text-align:right;padding:2px 0"><b>' + money(received) + '</b></td></tr>'
                    + (dueNow > 0
                        ? '<tr><td style="text-align:left;padding:2px 10px 2px 0">Still due</td>'
                          + '<td style="text-align:right;padding:2px 0">' + money(dueNow) + '</td></tr>'
                        : '')
                    + (creditNow > 0
                        ? '<tr><td style="text-align:left;padding:2px 10px 2px 0">Held as credit</td>'
                          + '<td style="text-align:right;padding:2px 0">' + money(creditNow) + '</td></tr>'
                        : '')
                    + '</table>'
                    + '<p style="margin:10px 0 0;font-size:12px">What the customer owes is read from the '
                    + '<b>current</b> quotation. Changing the items on Q{{ $current->version_no + 1 }} will '
                    + '<b>change the balance</b> — no payment is moved, refunded or reversed.</p>'
                    + '<p style="margin:6px 0 0;font-size:12px">The booking also returns to <b>draft</b>, '
                    + 'so someone must confirm the new figures.</p>',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, create Q{{ $current->version_no + 1 }}',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#0d6efd',
            }).then(r => { if (r.isConfirmed) go(); });
        });
    }

    // ── Finalize ───────────────────────────────────────────────────────────
    const finalizeForm = document.getElementById('finalize-form');

    if (finalizeForm) {
        // The version this one replaced, so the move can be shown rather than
        // described. Null on a first quotation — nothing has been replaced.
        //
        // CATERING-RESTORE-IN-PLACE-1: "replaced" = the version that stepped
        // aside MOST RECENTLY, not the next number down. They were the same
        // while versions only ever moved forward; a Q3 made from a restored Q1
        // replaced Q1, and "Q2" would show the customer a move from figures
        // they were no longer being billed.
        @php
            $previous = collect($versions ?? [])
                ->where('id', '!=', $current->id)
                ->where('status', \App\Models\Tenant\CateringEstimate::STATUS_SUPERSEDED)
                ->sortByDesc(fn ($v) => [optional($v->superseded_at)->getTimestamp() ?? 0, $v->version_no])
                ->first();
        @endphp
        const previousTotal = {{ $previous ? (float) $previous->grand_total : 'null' }};
        const newTotal = {{ (float) $current->grand_total }};

        let answered = false;

        finalizeForm.addEventListener('submit', function (e) {
            if (answered) return;
            e.preventDefault();

            const go = function () { answered = true; finalizeForm.submit(); };

            // A first quotation with no money on it is the plain case.
            if (previousTotal === null && received <= 0) {
                Swal.fire({
                    title: 'Finalize this quotation?',
                    text: 'Finalizing freezes it — changes afterwards require a new revision.',
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonText: 'Finalize',
                    cancelButtonText: 'Cancel',
                    confirmButtonColor: '#0d6efd',
                }).then(r => { if (r.isConfirmed) go(); });

                return;
            }

            const dueAfter = Math.max(newTotal - received, 0);
            const creditAfter = Math.max(received - newTotal, 0);
            const row = (label, value, tone) =>
                '<tr><td style="text-align:left;padding:2px 10px 2px 0">' + label + '</td>'
                + '<td style="text-align:right;padding:2px 0;white-space:nowrap"'
                + (tone ? ' class="' + tone + '"><b>' : '>') + money(value)
                + (tone ? '</b>' : '') + '</td></tr>';

            Swal.fire({
                title: 'Finalize Q{{ $current->version_no }}?',
                html: '<table style="margin:0 auto;font-size:13px">'
                    + (previousTotal !== null ? row('Previous quotation', previousTotal) : '')
                    + row('This quotation', newTotal)
                    + row('Already received', received)
                    + '<tr><td colspan="2"><hr style="margin:6px 0"></td></tr>'
                    + (creditAfter > 0
                        ? row('Owed back to the customer', creditAfter, 'text-warning-emphasis')
                        : row('Balance due afterwards', dueAfter, dueAfter > 0 ? 'text-danger' : ''))
                    + '</table>'
                    + '<p style="margin:10px 0 0;font-size:12px">Finalizing freezes this quotation — '
                    + 'changes afterwards require a new revision.</p>'
                    + (creditAfter > 0
                        ? '<p style="margin:6px 0 0;font-size:12px">The customer has paid <b>more</b> than this '
                          + 'quotation. The difference becomes money owed back to them.</p>'
                        : ''),
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Finalize',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#0d6efd',
            }).then(r => { if (r.isConfirmed) go(); });
        });
    }
})();

// KASHIF-ORDER-PUNCH §B: the old software's keyboard, on this screen.
// '/' focuses the item picker; Ctrl+S saves the estimate (not the browser
// page); Ctrl+P opens the customer bill preview (not the print dialog).
document.addEventListener('keydown', function (e) {
    if (e.key === '/' && !['INPUT','TEXTAREA','SELECT'].includes(document.activeElement.tagName)) {
        const s = document.querySelector('#lines-body .product-select');
        if (s && window.jQuery) { e.preventDefault(); $(s).select2('open'); }
        return;
    }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        const f = document.getElementById('estimate-form');
        if (f) { e.preventDefault(); if (f.requestSubmit) f.requestSubmit(); else $(f).trigger('submit'); }
        return;
    }
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'p') {
        e.preventDefault();
        window.open('{{ $current ? url('/catering/documents/estimate/' . $current->id) : url('/catering/events/' . $event->id) }}', '_blank');
    }
});
</script>
{{-- The editor's script follows the editor: a restored version shows it too. --}}
@if($current && ($isDraft || $restoredEditable) && $event->isCommerciallyOpen())
@php
    // Build the JS payloads in PHP, NOT inline inside @json(...). Blade matches a directive
    // argument with a RECURSIVE paren regex; on a long multi-line payload that
    // match hits PCRE limits and SILENTLY TRUNCATES, emitting an unbalanced
    // bracket — invalid PHP that `view:cache` still reports as "cached successfully".
    // KASHIF-CATERING-OPERATOR-UI-1: existing lines render server-side now (so a
    // block-costed line can show calculated vs quoted apart, with Cost Details
    // inline); this script only manages NEWLY ADDED rows and the running totals.
    $unitsPayload = $units->map(fn ($u) => ['id' => $u->id, 'code' => $u->code, 'name' => $u->name])->values();
    $instructionsPayload = $activeInstructions->map(fn ($i) => ['id' => $i->id, 'label' => $i->label])->values();
@endphp
<script>
$(function () {
    const units = @json($unitsPayload);
    const profiles = @json($profileMap);
    const instructions = @json($instructionsPayload);
    const defaultPax = {{ (int) $event->pax }};

    // Name indexes continue after the HIGHEST index present in the DOM — read
    // fresh every time, because the workspace re-renders in place after each
    // action and a stale counter would collide with the new server rows.
    function nextRowIndex() {
        let max = -1;
        $('#lines-body [name^="lines["]').each(function () {
            const m = /^lines\[(\d+)\]/.exec($(this).attr('name') || '');
            if (m) max = Math.max(max, parseInt(m[1], 10));
        });
        return max + 1;
    }

    function instructionOptions() {
        return instructions.map(i => `<option value="${i.id}">${_.escape(i.label)}</option>`).join('');
    }

    function initInstrSelect(scope) {
        $(scope || document).find('.instr-select').each(function () {
            if ($(this).hasClass('select2-hidden-accessible')) return;
            $(this).select2({ width: '100%', placeholder: $(this).data('placeholder') || 'Kitchen instructions…' });
        });
    }

    function unitOptions(selectedId) {
        let html = '<option value="">—</option>';
        units.forEach(u => {
            html += `<option value="${u.id}" ${String(selectedId) === String(u.id) ? 'selected' : ''}>${u.code}</option>`;
        });
        return html;
    }

    function addRow(line) {
        line = line || {};
        const i = nextRowIndex();
        const row = $(`
            <tr data-row="${i}">
                <td>
                    <select class="form-select form-select-sm product-select" name="lines[${i}][product_id]"></select>
                    <input type="hidden" name="lines[${i}][item_name]" class="line-name" value="${_.escape(line.item_name || '')}">
                    <input type="hidden" name="lines[${i}][line_uuid]" value="${_.escape(line.line_uuid || '')}">
                </td>
                <td><input type="text" dir="rtl" lang="ur" class="form-control form-control-sm line-name-ur" name="lines[${i}][item_name_ur]" value="${_.escape(line.item_name_ur || '')}"></td>
                <td><input type="number" step="0.001" min="0.001" class="form-control form-control-sm text-end line-qty" name="lines[${i}][quantity]" value="${line.quantity || defaultPax || 1}" required></td>
                <td><select class="form-select form-select-sm line-unit" name="lines[${i}][unit_id]">${unitOptions(line.unit_id)}</select></td>
                <td class="text-end align-middle text-muted line-calc" title="A block-costed dish prices itself from its Cost Blocks">—</td>
                <td><input type="number" step="0.01" min="0" class="form-control form-control-sm text-end line-rate" name="lines[${i}][rate]" value="${line.rate || 0}" required></td>
                <td class="text-end align-middle line-amount">0.00</td>
                <td>
                    ${instructions.length ? `<select class="form-select form-select-sm instr-select" multiple name="lines[${i}][instruction_ids][]" data-placeholder="Kitchen instructions…">${instructionOptions()}</select>` : ''}
                    <input type="text" class="form-control form-control-sm mt-1" name="lines[${i}][instructions]" value="${_.escape(line.instructions || '')}" placeholder="Additional note">
                </td>
                <td class="align-middle text-nowrap">
                    <button type="button" class="btn btn-sm btn-link text-primary punch-edit p-0 me-1" title="Edit this item"><i class="ti ti-pencil"></i></button>
                    <button type="button" class="btn btn-sm btn-link text-danger remove-line p-0" title="Remove this item"><i class="ti ti-x"></i></button>
                </td>
            </tr>`);
        $('#lines-body').append(row);
        initInstrSelect(row);

        const select = row.find('.product-select');
        select.select2({
            width: '100%',
            // PUNCH-NO-FREE-TEXT-1: closed here too. Shutting one door and
            // leaving the other open would only move the problem one screen
            // across — this picker built the same unbacked line.
            placeholder: 'Search products…',
            ajax: {
                url: '{{ url('/ajax/products') }}',
                dataType: 'json',
                delay: 200,
                data: params => ({ q: params.term, sellable: 1, page: params.page || 1 }),
                processResults: data => ({ results: data.results || [], pagination: data.pagination || {} }),
            },
        });

        if (line.product_id) {
            select.append(new Option(line.product_text || line.item_name, line.product_id, true, true)).trigger('change');
        } else if (line.item_name) {
            select.append(new Option(line.item_name, line.item_name, true, true)).trigger('change');
        }

        select.on('select2:select', function (e) {
            const data = e.params.data;
            const isProduct = /^\d+$/.test(String(data.id));
            const name = (data.text || '').replace(/^[^—]*—\s*/, '');
            row.find('.line-name').val(name);
            if (isProduct) {
                const p = profiles[data.id];
                if (p) {
                    if (p.rate > 0) row.find('.line-rate').val(p.rate);
                    // KASHIF-CLIENT-MENU-3: a block-costed dish shows its price the
                    // moment it is picked. The rate box locks — this number comes
                    // from the dish's Cost Blocks; after Save the full breakdown
                    // (Cost Details) appears on the line, where agreed-rate
                    // overrides live. Typing here would be discarded on save
                    // anyway, and a box that lies is how operators get lost.
                    if (p.blocks) {
                        row.find('.line-rate').val(p.rate).prop('readonly', true)
                            .attr('title', 'Priced from Cost Blocks — adjust in Cost Details below');
                        row.find('.line-calc').text(Number(p.rate).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}))
                            .removeClass('text-muted');
                        // KASHIF-CLIENT-MENU-4: the client wants the FULL Cost
                        // Details panel the moment a dish is picked — exactly as
                        // on a saved line. The panel lives on the line's saved
                        // snapshot, so the honest way to show it instantly is to
                        // SAVE instantly: submit through the same no-reload
                        // pipeline, and the workspace re-renders with the row
                        // server-side — breakdown, Customer Supplied, quantity
                        // override and all. One authority, zero duplication.
                        setTimeout(function () {
                            window.__openNewestPanel = true; // the fresh line arrives with its panel OPEN
                            var f = document.getElementById('estimate-form');
                            if (f) { if (f.requestSubmit) f.requestSubmit(); else $(f).trigger('submit'); }
                        }, 50);
                    } else {
                        row.find('.line-rate').prop('readonly', false).removeAttr('title');
                        row.find('.line-calc').text('—').addClass('text-muted');
                    }
                    if (p.unit_id) row.find('.line-unit').val(String(p.unit_id));
                    if (p.name_ur && !row.find('.line-name-ur').val()) row.find('.line-name-ur').val(p.name_ur);
                    if (p.minimum_qty > 0 && parseFloat(row.find('.line-qty').val() || 0) < p.minimum_qty) {
                        row.find('.line-qty').val(p.minimum_qty);
                    }
                }
            } else {
                // free-text line: id === text, no product_id submitted
                row.find('.product-select').attr('name', '');
                row.find('.line-name').val(data.id);
            }
            recalc();
        });

        return row;
    }

    function recalc() {
        let subtotal = 0;
        // Only LINE rows carry money. Saying so directly matters: the old
        // 'every tr except one class' also reached into the tables nested
        // inside a row's breakdown.
        $('#lines-body > tr[data-row]').each(function () {
            const qty = parseFloat($(this).find('.line-qty').val()) || 0;
            // A block-costed line's quoted rate is not an input here — the row
            // carries it as data-rate and it only changes through Cost Details.
            const rate = $(this).find('.line-rate').length
                ? (parseFloat($(this).find('.line-rate').val()) || 0)
                : (parseFloat($(this).data('rate')) || 0);
            const amount = Math.round(qty * rate * 100) / 100;
            $(this).find('.line-amount').text(amount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}));
            subtotal += amount;
        });
        const svc = parseFloat($('[name=service_charge_amount]').val()) || 0;
        const other = parseFloat($('[name=other_charge_amount]').val()) || 0;
        const tax = parseFloat($('[name=tax_amount]').val()) || 0;
        const dType = $('[name=discount_type]').val();
        const dVal = parseFloat($('[name=discount_value]').val()) || 0;
        let discount = 0;
        if (dType === 'fixed') discount = Math.min(dVal, subtotal);
        if (dType === 'percent') discount = Math.round(subtotal * Math.min(dVal, 100)) / 100;
        const grand = Math.max(subtotal + svc + other + tax - discount, 0);
        const fmt = n => n.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        $('#t-subtotal').text(fmt(subtotal));
        $('#t-discount').text(discount > 0 ? '-' + fmt(discount) : '0.00');
        $('#t-grand').text(fmt(grand));
    }

    // Minimal escape helper (no lodash dependency in this template).
    const _ = { escape: s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])) };

    $(document).on('click', '#add-line', () => addRow());
    $(document).on('input change', '.line-qty, .line-rate, .t-input', recalc);
    $(document).on('click', '.remove-line', function () {
        // A row travels with everything that belongs to it — its breakdown
        // included.
        lineGroup($(this).closest('tr[data-row]')).remove();
        recalc();
    });

    // KASHIF-CATERING-OPERATOR-UI-1: Cost Details actions post through a form
    // built on the fly. They cannot be real <form> tags — this whole table sits
    // inside the estimate form, and HTML silently drops a nested form, which is
    // why these controls could never live on the draft screen before.
    // [data-act]/.js-act handlers moved to the ALWAYS-ON script block above:
    // History revert and version Restore live on sent/confirmed events too,
    // where this draft-only block never renders.

    // KASHIF-CLIENT-MENU-5: real-time quoted rate on the row. Typing a rate
    // that differs from the calculation reveals the reason + Apply (the same
    // override authority Cost Details uses); typing it back equal offers
    // 'Use calculated'. Nothing here invents a third pricing path.
    $(document).on('input', '.quoted-live [data-field=quoted_rate]', function () {
        const box = $(this).closest('.quoted-live');
        const calc = parseFloat(box.attr('data-calc')) || 0;
        const v = parseFloat(this.value) || 0;
        const differs = Math.abs(v - calc) > 0.009;
        const hadOverride = box.attr('data-overridden') === '1';
        box.find('.live-reason').toggleClass('d-none', ! differs);
        box.find('.live-apply')
            .toggleClass('d-none', ! (differs || hadOverride))
            .text(differs ? 'Apply rate' : 'Use calculated');
    });
    $(document).on('click', '.quoted-live .live-apply', function () {
        const box = $(this).closest('.quoted-live');
        const differs = ! box.find('.live-reason').hasClass('d-none');
        const fd = new FormData();
        fd.append('_token', '{{ csrf_token() }}');
        if (differs) {
            const reason = (box.find('[data-field=reason]').val() || '').trim();
            if (! reason) {
                box.find('[data-field=reason]').addClass('is-invalid').focus();
                return; // a different rate still needs its why
            }
            fd.append('_method', 'PUT');
            fd.append('quoted_rate', box.find('[data-field=quoted_rate]').val());
            fd.append('reason', reason);
            window.cateringAjaxSubmit(box.attr('data-act-quote'), fd);
        } else {
            window.cateringAjaxSubmit(box.attr('data-act-calc'), fd);
        }
    });

    // ── KASHIF-ORDER-PUNCH §B2 — the guided punch ────────────────────────────
    // item → Qty → OWN/PARTY → materials ek-ek (rate/KG/گاہک) → Enter = row.
    // The row lands through the NORMAL form save; the material adjustments then
    // post through the SAME block authorities and the workspace refreshes once.
    let punch = null;
    const punchFmt = n => (+(+n).toFixed(4)).toString();
    // Block labels carry their provenance ("Beef — market estimate — owner to
    // confirm"). That belongs in Cost Details, not in a punch row: the operator
    // is looking for the word "Beef".
    const punchShort = s => String(s || '').split(' — ')[0].trim();

    function initPunchBar() {
        const el = $('#punch-item');
        if (!el.length) return;
        if (!el.hasClass('select2-hidden-accessible')) {
            el.select2({
                width: '100%', placeholder: '361 ya biryani…',
                // PUNCH-NO-FREE-TEXT-1 — a line may only be a dish that exists.
                //
                // This bar used to accept free text via select2 tagging. PUNCH-SEARCH-MATCH-1
                // demoted the typed term below the real matches, which stopped it
                // hijacking a search — but it left the door open, and typing an id
                // that does not exist, "5834", still built a line: no product, no
                // unit, rate 0.00. A quotation line with nothing behind it is worse
                // than a refusal, because it looks priced and reaches the customer.
                //
                // The owner's rule, and it is the right one: an item or id that does
                // not exist must not be enterable. select2 now offers nothing when
                // nothing matches, so Enter does nothing and the operator sees the
                // catalogue has no such dish. Lines that ALREADY carry free text
                // (imported before this rule) still display and still save — the
                // rule stops new ones, it does not rewrite history.
                // Open the first page immediately while keeping code/name
                // search available in the same focused control.
                minimumInputLength: 0,
                ajax: {
                    url: '{{ url('/ajax/products') }}', dataType: 'json', delay: 150,
                    data: params => ({ q: params.term, sellable: 1, page: params.page || 1 }),
                    processResults: data => ({ results: data.results || [], pagination: data.pagination || {} }),
                },
            });
            el.on('select2:select', punchPick);
        }
        // Old-software loop: the row just landed → the item box opens itself,
        // ready for the NEXT code. No reaching down into the table.
        document.body.classList.add('punch-mode');
        setTimeout(() => {
            if (! punch && document.visibilityState !== 'hidden') el.select2('open');
        }, 150);
    }

    // Clicking a row's empty space is the same as clicking its pencil — the
    // operator aims at the line they mean, not at a 12-pixel icon. Anything
    // interactive inside the row keeps its own behaviour.
    $(document).on('click', '.punch-mode #lines-body > tr[data-row]', function (e) {
        if ($(e.target).closest('input,select,button,a,label,.select2,.quoted-live,[data-act]').length) return;
        const row = $(this);
        const pencil = row.find('.punch-edit, .punch-edit-unsaved').first();
        if (pencil.length) { pencil.trigger('click'); }
    });

    // Row click → its punched data comes BACK UP into the bar for editing;
    // Enter updates the same row. The values are read from the row's own
    // snapshot panel (the quoted truth), block ids included.
    // A SAVED row edits the same way a punched one does: click it and its
    // settings come up into the bar. Enter writes them back as hidden inputs on
    // that row — still nothing saved until Save Estimate, exactly like a new
    // punch. Add and edit behave identically, which is the whole point.
    $(document).on('click', '.punch-mode #lines-body tr[data-row]:not(.punch-row) .punch-edit', function (e) {
        e.preventDefault();
        e.stopPropagation();
        const row = $(this).closest('tr');
        const idx = (row.find('[name^="lines["]').first().attr('name').match(/lines\[(\d+)\]/) || [])[1];
        if (idx === undefined) return;
        const collapseBtn = row.find('[data-bs-target^="#cost-details-"]');
        const lineId = collapseBtn.length ? (collapseBtn.attr('data-bs-target').match(/cost-details-(\d+)/) || [])[1] : null;
        const panel = lineId ? $('#cost-details-' + lineId) : $();
        const qty = parseFloat(row.find('.line-qty').val() || row.find('[name$="[quantity]"]').val()) || 0;

        const mats = punchMatsFromRow(row, idx, qty);
        const productId = row.find('[name="lines[' + idx + '][product_id]"]').val();
        const profile = productId ? (profiles[productId] || {}) : {};
        punch = {
            productId: productId || null,
            name: row.find('.fw-semibold').first().text().trim() || row.find('.line-name').val() || '',
            nameUr: row.find('[name="lines[' + idx + '][item_name_ur]"]').val() || '',
            unitId: row.find('[name$="[unit_id]"]').val() || null,
            unitCode: row.find('[name$="[unit_id]"] option:selected').text().trim() || 'KG',
            dishRate: profile.rate || (parseFloat(row.data('rate')) || 0),
            blocks: row.find('.quoted-live').length > 0,
            currentQuotedRate: parseFloat(row.find('[name="lines[' + idx + '][rate]"]').val()) || 0,
            currentOverridden: row.find('.quoted-live').attr('data-overridden') === '1',
            party: profile.party !== false,
            mode: mats.some(m => m.cust > 0) ? 'PARTY' : 'OWN',
            mats, editRow: row.attr('data-row'), editIdx: idx, editSaved: true,
            customerRateTouched: true,
        };
        $('#punch-item').empty().append(new Option('EDIT — ' + punch.name, 'edit', true, true)).trigger('change');
        loadPunchInstructions(row, idx);
        $('.punch-step').removeClass('d-none');
        // PUNCH-REQUIRED-QTY-1 — the quantity FIRST. punchRenderMats() reads
        // #punch-qty to work out each material's Required figure, so rendering
        // before setting it answered for the PREVIOUS quantity: the live screen
        // showed "Required 15 KG" beside an Own of 42 on a 28 KG dish.
        $('#punch-qty').val(qty);
        punchRenderMats();
        $('#punch-customer-rate').val(punch.currentQuotedRate);
        $('#punch-qty').trigger('focus').trigger('select');
        punchLive();
    });

    // Click an UNSAVED punch row → its data comes back up into the bar; Enter
    // rebuilds that same row.
    $(document).on('click', '.punch-mode #lines-body tr.punch-row .punch-edit-unsaved', function (e) {
        e.preventDefault();
        e.stopPropagation();
        const row = $(this).closest('tr');
        const idx = (row.find('[name^="lines["]').first().attr('name').match(/lines\[(\d+)\]/) || [])[1];
        const val = f => row.find('[name="lines[' + idx + '][' + f + ']"]').val();
        const qty = parseFloat(row.find('.line-qty').val()) || 0;

        const mats = [];
        row.find('[name*="[materials]["][name$="[label]"]').each(function () {
            const j = (this.name.match(/\[materials\]\[(\d+)\]/) || [])[1];
            const g = k => row.find('[name="lines[' + idx + '][materials][' + j + '][' + k + ']"]').val();
            const total = parseFloat(g('kg')) || 0;
            const cust = Math.min(parseFloat(g('cust')) || 0, total);
            mats.push({
                label: this.value, name: this.value, unit: 'KG',
                ratio: qty > 0 ? total / qty : 0,
                rate: parseFloat(g('rate')) || 0, origRate: parseFloat(g('rate')) || 0,
                own: Math.max(0, total - cust), cust,
                // CATERING-PUNCH-OWN-FOLLOWS-QTY-1 — `ownTouched: true` yahan se
                // hata diya gaya. Wo kehta tha "operator ne khud likha hai",
                // magar sach ye tha ke ye adad PICHHLI baar likha gaya tha —
                // aur us ki wajah se qty badalne par Own hilta hi nahi tha.
                // Ab us ki NISBAT yaad rakhi jati hai aur adad qty ke saath
                // chalta hai; `ownTouched` sirf is baar ke haath se likhe par.
                ownTouched: false,
                ownRatio: qty > 0 ? Math.max(0, total - cust) / qty : 0,
                custTouched: false,
                custRatio: qty > 0 ? cust / qty : 0,
            });
        });

        const productId = val('product_id');
        const profile = productId ? (profiles[productId] || {}) : {};
        punch = {
            productId: productId || null, name: val('item_name'), nameUr: val('item_name_ur') || '',
            unitId: val('unit_id') || null, unitCode: row.find('td').eq(3).text().trim() || 'KG',
            dishRate: profile.rate || 0,
            blocks: !!profile.blocks,
            currentQuotedRate: parseFloat(val('rate')) || 0,
            currentOverridden: val('rate_action') === 'override',
            party: profile.party !== false,
            mode: mats.some(m => m.cust > 0) ? 'PARTY' : 'OWN',
            mats, editRow: row.attr('data-row'), editIdx: idx,
            customerRateTouched: true,
        };

        $('#punch-item').empty().append(new Option('EDIT — ' + punch.name, 'edit', true, true)).trigger('change');
        $('#punch-instr').val(val('instructions') || '');
        const ids = row.find('[name="lines[' + idx + '][instruction_ids][]"]').map(function () { return this.value; }).get();
        $('#punch-instr-ids').val(ids).trigger('change');
        $('.punch-step').removeClass('d-none');
        // PUNCH-REQUIRED-QTY-1 — the quantity FIRST. punchRenderMats() reads
        // #punch-qty to work out each material's Required figure, so rendering
        // before setting it answered for the PREVIOUS quantity: the live screen
        // showed "Required 15 KG" beside an Own of 42 on a 28 KG dish.
        $('#punch-qty').val(qty);
        punchRenderMats();
        $('#punch-customer-rate').val(punch.currentQuotedRate);
        $('#punch-qty').trigger('focus').trigger('select');
        punchLive();
    });

    function punchPick(e) {
        const id = e.params.data.id;
        const name = (e.params.data.text || '').replace(/^[^—]*—\s*/, '');
        const p = profiles[id] || {};
        // PUNCH-EDIT-SWAP-1 — a product picked WHILE EDITING is still an edit.
        //
        // This rebuilt `punch` from nothing on every pick, so the row being
        // edited was forgotten and punchCommit took the "new row" path: the row
        // was left untouched and a second one appeared at the bottom. Three
        // identical Chicken Karahi Shanwari lines on a live quotation came from
        // exactly this.
        const editing = punch && punch.editRow ? punch : null;
        punch = {
            productId: /^\d+$/.test(String(id)) ? id : null,
            name, nameUr: p.name_ur || '', unitId: p.unit_id || null, mode: 'OWN',
            party: p.party !== false,
            dishRate: p.rate || 0,
            blocks: !!p.blocks,
            unitCode: p.unit_code || '—',
            mats: (p.mats || []).map(m => ({ ...m, own: null, cust: 0, ownTouched: false, origRate: m.rate })),
            customerRateTouched: false,
            // Carried, so the row keeps its place instead of being duplicated.
            editRow: editing ? editing.editRow : null,
            editIdx: editing ? editing.editIdx : null,
            editSaved: editing ? editing.editSaved : false,
            productChanged: editing ? true : false,
        };
        clearPunchInstructions();
        $('#punch-unit').text('');
        $('.punch-step').removeClass('d-none');
        // PUNCH-ENTRY-TABLE-1: there is no supply MODE any more. The item says
        // whether the customer may supply at all, and each material carries its
        // own Own and Party boxes — so the question the switch asked had nothing
        // left to ask, and a mode that could disagree with the boxes is gone.
        punchRenderMats();
        // Swapping the dish does not mean re-typing how much of it.
        $('#punch-qty').val(editing ? (parseFloat($('#punch-qty').val()) || 10) : 10)
            .trigger('focus').trigger('select');
        punchLive();
    }

    function punchNote(t) { $('#punch-live').html('<span class="text-warning-emphasis">' + _.escape(t) + '</span>'); }

    /**
     * STACKED-MATERIAL-ROW-1 (step 3) — the owner's columns.
     *
     * Material · Rate · Required Qty · Own · Party, stacked so a dish with two
     * materials shows the second directly beneath the first under the same
     * headings. Required is what the recipe asks for at this quantity; Own is
     * what we supply, and starts there; Party is what the customer brings.
     *
     * The input CLASSES are unchanged on purpose — pm-rate, pm-own, pm-cust.
     * Every handler, the Enter walk and the totals already speak to those, so
     * this is a rearrangement of what the operator sees and nothing else. That
     * is the whole promise of this rebuild, and keeping the classes is how it
     * is kept rather than merely stated.
     */
    /**
     * PUNCH-ENTRY-TABLE-1 — the five Material Breakdown cells of ONE material.
     *
     * Required Qty is the RECIPE's answer at this quantity and is read-only: it
     * is what the dish asks for. Own is what we will actually send and Party
     * what the customer brings, and those two are the operator's to set. When
     * their sum leaves the recipe — 42 KG of beef on a 28 KG dish — that is a
     * deliberate decision, so it is SHOWN rather than corrected.
     *
     * The classes pm-rate / pm-req / pm-own / pm-cust are unchanged. Every
     * handler, the Enter walk and the totals already speak to them, and keeping
     * them is what makes this a rearrangement of what is seen rather than a
     * rewrite of what happens.
     */
    /**
     * CATERING-PUNCH-OWN-FOLLOWS-QTY-1 — "Own ke khaane me kya hona chahiye"
     * ka jawab, EK jagah.
     *
     * Malik (2 Oct): "jaise add karte hue qty daalte waqt Own bhi barh jata
     * hai, waise hi edit karte waqt hona chahiye."
     *
     * Pehle ye faisla AATH jagah alag alag likha tha — `m.ownTouched ? m.own
     * : qty * m.ratio` — aur edit ka raasta har material par `ownTouched`
     * laga deta tha, is liye edit me Own kabhi hilta hi nahi tha. Required 6
     * se 15 ho jata aur Own 6 par jama rehta: screen 15 KG maangti aur sirf 6
     * KG ginti.
     *
     * Ab do nisbatein hain:
     *   • naya row  — `ratio`, yani NUSKHE ki nisbat
     *   • edit      — `ownRatio`, yani us saude ki apni nisbat (own ÷ qty)
     *
     * Edit par nuskhe ki nisbat lagana ghalat hota: us line par kisi ne
     * jaan-boojh kar nuskhe se zyada likha tha (nuskha 4 KG, likha 6 KG), aur
     * qty badalte hi us faisle ko nuskhe par wapas kheench lena us ka iraada
     * mita deta. Nisbat qayam rehti hai, adad qty ke saath chalta hai.
     *
     * `ownTouched` ka matlab ab wohi hai jo naye row par hai: "is baar operator
     * ne khud haath se likha hai" — us ke baad Own rukk jata hai.
     */
    function punchOwnFor(m, qty) {
        if (m.ownTouched) { return Math.max(0, parseFloat(m.own) || 0); }
        const r = (m.ownRatio != null) ? m.ownRatio : (m.ratio || 0);

        return Math.max(0, qty * r);
    }

    /**
     * Wohi baat Party ke liye. Agar Own qty ke saath barhe aur Party wahin
     * jami rahe, to split ki SHAKAL bigar jati hai: 4+2 ka sauda qty dugni
     * karne par 8+2 ban jata aur Required 12 maangta — har party wali satar
     * foran "mukhtalif" ho jati. Dono apni apni nisbat se chalte hain.
     */
    function punchCustFor(m, qty) {
        if (m.custTouched) { return Math.max(0, parseFloat(m.cust) || 0); }
        const r = (m.custRatio != null) ? m.custRatio : 0;

        return Math.max(0, r ? qty * r : (parseFloat(m.cust) || 0));
    }

    function punchMatCells(m, i, qty) {
        const esc = s => _.escape(String(s == null ? '' : s));
        const required = qty * m.ratio;
        const own = punchOwnFor(m, qty);
        // party_allowed is the ITEM's answer today. Asked per material here, so
        // that the day it becomes a per-material column only this line changes.
        const partyAllowed = m.partyAllowed !== undefined
            ? m.partyAllowed !== false
            : punch.party !== false;

        return '<td class="punch-mat-cell" data-i="' + i + '">'
                + '<span class="badge bg-secondary-subtle text-secondary-emphasis me-1">' + (i + 1) + '</span>'
                + '<span class="fw-semibold">' + esc(punchShort(m.name || m.label)) + '</span>'
                + '<div class="fs-12 text-muted mt-1">'
                    + (m.sku ? '<span class="me-1">' + esc(m.sku) + '</span>' : '')
                    + (partyAllowed
                        ? '<span class="badge bg-success-subtle text-success-emphasis">PARTY ALLOWED</span>'
                        : '<span class="badge bg-secondary-subtle text-secondary-emphasis">OWN ONLY</span>')
                + '</div>'
            + '</td>'
            + '<td class="punch-mat-cell text-end" data-i="' + i + '">'
                + '<input class="form-control form-control-sm text-end pm-rate" data-i="' + i + '" value="' + esc(m.rate) + '">'
            + '</td>'
            + '<td class="punch-mat-cell text-end" data-i="' + i + '">'
                + '<span class="pm-req fw-semibold" data-i="' + i + '">' + punchFmt(required) + '</span>'
                + ' <span class="fs-12 text-muted">' + esc(m.unit || '') + '</span>'
            + '</td>'
            + '<td class="punch-mat-cell text-end" data-i="' + i + '">'
                + '<input class="form-control form-control-sm text-end pm-own" data-i="' + i + '" value="' + punchFmt(own) + '">'
            + '</td>'
            + '<td class="punch-mat-cell text-end" data-i="' + i + '">'
                + '<input class="form-control form-control-sm text-end pm-cust" data-i="' + i + '" value="' + punchFmt(punchCustFor(m, qty)) + '"'
                + (partyAllowed ? '' : ' disabled title="Is item par party supply band hai"') + '>'
            + '</td>';
    }

    /**
     * Draw the selected item's materials into the entry block.
     *
     * ONLY the material cells are redrawn. The product cells — the item picker
     * above all — are rendered once and left alone: rebuilding them would tear
     * out the select2 the operator is typing into. What changes here is their
     * rowspan, so the block stays one visual line however many materials it has.
     */
    function punchRenderMats() {
        const $row = $('#punch-entry-row');
        if (! $row.length) return;

        $('#punch-body .punch-mat-row').remove();
        $row.find('.punch-mat-cell').remove();

        const mats = (punch && punch.mats) || [];
        const anchor = $row.find('#punch-customer-rate').closest('td');
        $row.find('.punch-span').attr('rowspan', Math.max(1, mats.length));

        if (! mats.length) {
            anchor.after('<td class="punch-mat-cell text-muted fs-12" colspan="5">'
                + (punch ? 'Is item ka koi linked material nahi — rate seedha item ka hai.'
                         : 'Item chunte hi is ke material yahan aa jayenge.') + '</td>');
            punchValidate();

            return;
        }

        const qty = parseFloat($('#punch-qty').val()) || 0;
        anchor.after(punchMatCells(mats[0], 0, qty));

        // Inserted in reverse so each lands directly under the entry row and the
        // finished order reads 1, 2, 3 downward.
        for (let j = mats.length - 1; j >= 1; j--) {
            $row.after('<tr class="punch-mat-row">' + punchMatCells(mats[j], j, qty) + '</tr>');
        }

        punchValidate();
    }

    /**
     * Own + Party against what the recipe asked for — quietly.
     *
     * A material whose split matches the recipe is marked valid; one that does
     * not is marked as a DIFFERENCE, not an error, because the difference is
     * usually the point (28 KG of biryani carrying 42 KG of beef). The status
     * line says the same thing in words, and neither shouts.
     */
    function punchValidate() {
        if (! punch) { $('#punch-live').empty(); return; }

        const qty = parseFloat($('#punch-qty').val()) || 0;
        const mats = punch.mats || [];
        let matched = 0;

        mats.forEach((m, i) => {
            const required = qty * m.ratio;
            const own = punchOwnFor(m, qty);
            const cust = punchCustFor(m, qty);
            const ok = Math.abs((own + cust) - required) < 0.0005;
            if (ok) matched++;
            $('#punch-body .punch-mat-cell[data-i="' + i + '"]')
                .toggleClass('pm-ok', ok)
                .toggleClass('pm-differs', ! ok);
        });

        if (! mats.length) {
            $('#punch-live').html('<span class="text-muted">Material rows: 0 — is item ki qeemat seedhi hai.</span>');

            return;
        }

        const verdict = matched === mats.length
            ? '<span class="text-success-emphasis fw-semibold">OK — har material ka split recipe se mel khata hai</span>'
            : '<span class="text-warning-emphasis fw-semibold">' + (mats.length - matched)
                + ' material recipe se mukhtalif hain</span> <span class="text-muted">(jaan boojh kar ho to theek hai)</span>';

        $('#punch-live').html('<span class="text-muted">Material rows:</span> <b>' + mats.length + '</b>'
            + ' <span class="text-muted ms-2">Supply validation:</span> ' + verdict);
    }
   $(document).on('input', '#punch-qty', function () {
        if (!punch) return;
        const qty = parseFloat(this.value) || 0;
        $('#punch-body .pm-own').each(function () {
            this.value = punchFmt(punchOwnFor(punch.mats[+this.dataset.i], qty));
        });
        // CATERING-PUNCH-OWN-FOLLOWS-QTY-1 — Party bhi saath chalti hai.
        // Sirf Own ko hilana aur Party ko jama rakhna split ki SHAKAL bigaar
        // deta: 4+2 ka sauda qty dugni karne par 8+2 ban jata aur Required 12
        // maangta — har party wali satar foran "mukhtalif" ho jati.
        $('#punch-body .pm-cust').each(function () {
            this.value = punchFmt(punchCustFor(punch.mats[+this.dataset.i], qty));
        });
        // Required is the recipe's answer at THIS quantity, so it moves with it.
        $('#punch-body .pm-req').each(function () {
            this.textContent = punchFmt(qty * punch.mats[+this.dataset.i].ratio);
        });
        punchRefreshTotals();
        punchLive();
    });
    $(document).on('input', '#punch-body input.pm-rate, #punch-body input.pm-own, #punch-body input.pm-cust', function () {
        const i = +this.dataset.i, m = punch.mats[i];
        if (this.classList.contains('pm-own')) { m.ownTouched = true; m.own = parseFloat(this.value) || 0; }
        if (this.classList.contains('pm-rate')) { m.rate = parseFloat(this.value) || 0; }
        // CATERING-PUNCH-OWN-FOLLOWS-QTY-1 — Party par bhi wohi qaida: haath se
        // likhte hi wo qty ka peechha chhor deti hai.
        if (this.classList.contains('pm-cust')) { m.custTouched = true; m.cust = parseFloat(this.value) || 0; }
        punchRefreshTotals();
        punchLive();
    });
    /** Kept its name and its callers; the total column is gone, so what it
     *  refreshes now is whether each split still matches the recipe. */
    function punchRefreshTotals() {
        punchValidate();
    }
    function punchLive() {
        if (!punch) return;
        const qty = parseFloat($('#punch-qty').val()) || 0;
        // The status line belongs to punchValidate() now — it says the same
        // thing the columns already show, and says whether the splits still
        // match the recipe.
        punchValidate();
        const calc = punchLineCalc(qty);
        const money = n => (+n || 0).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        $('#punch-price-unit').text(punch.unitCode || 'unit');
        $('#punch-live-rate').text(money(calc.rate));
        if (! punch.customerRateTouched) {
            // Fresh rows follow the live system rate until the operator types
            // an agreed rate. Edited rows are already marked as touched.
            $('#punch-customer-rate').val(calc.rate.toFixed(2));
        }
        // An agreed rate typed by the operator wins; left empty, the line
        // follows the system rate and the amount says so.
        const agreed = parseFloat($('#punch-customer-rate').val());
        const useRate = (isFinite(agreed) && $('#punch-customer-rate').val() !== '') ? agreed : calc.rate;
        $('#punch-live-amount').text(money(useRate * qty));
    }
    $(document).on('input', '#punch-customer-rate', function () {
        if (punch) punch.customerRateTouched = true;
        punchLive();
    });
    $(document).on('focus click', '#punch-customer-rate', function () {
        this.select();
    });

    // Enter ki qatar: qty → (O/P) → rate→kg→(گاہک) per material → commit.
    /**
     * PUNCH-TAB-ORDER-1 — the walk follows the order the operator asked for:
     * Qty → Customer rate → note → supply split → the material rows.
     *
     * The rate used to sit almost LAST, after every cost-block row, so an
     * operator agreeing a price had to tab through the whole breakdown to reach
     * the one figure they were changing. The markup above was reordered to
     * match, so plain Tab and this Enter walk agree — two orders that disagree
     * is how a keyboard screen stops being a keyboard screen.
     *
     * Committing is unaffected: plain Enter only walks, Ctrl+Enter saves the row
     * from anywhere in the bar. (The note being last no longer commits anything;
     * that comment described an older behaviour.)
     */
    // RECALC-ASKS-TO-SAVE-1 — Recalculate must not swallow unsaved work.
    //
    // Recalculate Cost recomputes from the SAVED quotation and the workspace is
    // then redrawn from the server's answer. Anything punched but not yet saved
    // is not in that answer, so it vanished — no warning, no trace, and the
    // operator had just spent minutes typing it.
    //
    // Capture phase on purpose: the ajax pipeline listens for submit on the
    // document too, and this has to be able to stop it before it posts.
    document.addEventListener('submit', function (e) {
        const form = e.target;
        if (! (form instanceof HTMLFormElement) || ! form.hasAttribute('data-reprice')) return;

        const fresh = document.querySelectorAll('#lines-body tr.punch-row').length;
        const edited = document.querySelectorAll('.punch-staged').length;
        if (! fresh && ! edited) return;

        const what = [
            fresh ? fresh + ' nayi row' : null,
            edited ? edited + ' edit ki hui row' : null,
        ].filter(Boolean).join(' aur ');

        const proceed = window.confirm(
            what + ' abhi tak save nahi hui.\n\n'
            + 'Recalculate Cost save-shuda quotation se chalta hai aur screen dobara '
            + 'server se banti hai — ye rows us me nahi hongi, is liye zaya ho jayengi.\n\n'
            + 'Pehle Save Estimate (Ctrl+S) karein, phir Recalculate.\n\n'
            + 'Phir bhi jari rakhna hai?'
        );

        if (! proceed) {
            e.preventDefault();
            e.stopPropagation();
        }
    }, true);
    // LINE-ORDER-1 — the operator arranges the quotation, and the paper follows.
    //
    // `saveDraftLines` writes `sort_order = $index` from the order the lines are
    // POSTED in, and every document reads them back with `orderBy('sort_order')`.
    // So the order of these rows already decides the order on the customer's
    // quotation and the kitchen sheet — it simply could not be changed.
    //
    // A block-costed line is followed by its own Cost Details row. Moving the
    // line without it would leave the breakdown behind, attached to whatever row
    // happened to land above it, so the pair moves together.
    // A line can be followed by its breakdown, and there are TWO kinds: a
    // SAVED line carries `.cost-details-row`, a freshly punched one carries
    // `.punch-detail`. The first version of this only knew about the saved kind,
    // so moving an unsaved row left its own breakdown sitting under whichever
    // line landed above it. Both kinds travel with their line.
    function lineGroup(row) {
        const $row = $(row);

        // A line is not always one <tr>: a block-costed one carries its Cost
        // Details row and a freshly punched one its breakdown row. Naming the
        // kinds one by one is what once left an unsaved row's breakdown behind,
        // so this stops naming them — everything up to the NEXT line row belongs
        // to this line.
        return $row.add($row.nextUntil('tr[data-row]'));
    }

    // The indices in `lines[i][...]` are rewritten after every move. PHP would
    // honour the posted order anyway, but an order that depends on how the
    // browser happens to serialise a form is a promise nobody wrote down.
    function renumberLines() {
        $('#lines-body > tr[data-row]').each(function (position) {
            $(this).find('[name^="lines["]').each(function () {
                this.name = this.name.replace(/^lines\[\d+\]/, 'lines[' + position + ']');
            });
        });

        // ROW-DRAG-2: an edit in flight remembers its row TWICE — by data-row,
        // which never changes, and by index, which is exactly what was just
        // rewritten. Left stale, the edit would be written into whichever line
        // now sits at the old position. Repaired here, once, so every way a row
        // can move is covered — the ARROWS carried this hazard unguarded from
        // the day they shipped.
        if (punch && punch.editRow) {
            const name = $('#lines-body > tr[data-row="' + punch.editRow + '"]')
                .find('[name^="lines["]').first().attr('name') || '';
            const at = name.match(/^lines\[(\d+)\]/);
            if (at) punch.editIdx = at[1];
        }
    }

    $(document).on('click', '.line-up, .line-down', function (e) {
        e.preventDefault();
        e.stopPropagation();
        const row = $(this).closest('tr[data-row]');
        const group = lineGroup(row);

        if ($(this).hasClass('line-up')) {
            const above = row.prevAll('tr[data-row]').first();
            if (! above.length) return;
            group.insertBefore(above);
        } else {
            const below = row.nextAll('tr[data-row]').first();
            if (! below.length) return;
            group.insertAfter(lineGroup(below).last());
        }

        renumberLines();
        markMoved(row);
    });

    /** A moved row is briefly marked, so a click that lands three rows down the
     *  page is still visible to the person who made it. */
    function markMoved(row) {
        row.addClass('line-moved');
        setTimeout(() => row.removeClass('line-moved'), 600);
    }

    /**
     * ROW-DRAG-1 — the same move, made with the mouse.
     *
     * The arrows are NOT replaced: HTML5 drag exists on neither a touch screen
     * nor a keyboard, so on a counter tablet they remain the only way.
     *
     * Neither path works out an order of its own — both move lineGroup() and
     * then call renumberLines(). The printed quotation reads this order back
     * (`sort_order` follows the POSTED sequence), so an order computed in two
     * places is a customer's paper that can disagree with the screen it was
     * made on.
     */
    let dragRow = null;

    /** The LINE a pointer is over — a breakdown row belongs to the line above. */
    function dropTargetRow(el) {
        const $el = $(el);

        return $el.is('tr[data-row]') ? $el : $el.prevAll('tr[data-row]').first();
    }

    function clearDropMarks() {
        $('#lines-body > tr').removeClass('line-drop-before line-drop-after');
    }

    $(document).on('dragstart', '.line-drag', function (e) {
        // ROW-DRAG-2: this once refused the drag whenever a punch was open, and
        // the punch bar stays open until a commit or Escape — so it was nearly
        // always. A cancelled dragstart does not end the gesture; the browser
        // turns it into a text selection, and the row never moved. The index
        // that guard protected is repaired in renumberLines() instead.
        const $src = $(this).closest('tr[data-row]');
        dragRow = $src.attr('data-row');
        const dt = e.originalEvent.dataTransfer;
        dt.effectAllowed = 'move';
        // Firefox refuses to begin a drag that carries nothing.
        dt.setData('text/plain', dragRow);
        $('#lines-body').addClass('lines-dragging');
        lineGroup($src).addClass('line-being-dragged');
    });

    $(document).on('dragover', '#lines-body > tr', function (e) {
        if (dragRow === null) return;
        // Without this the browser never fires a drop at all.
        e.preventDefault();
        e.originalEvent.dataTransfer.dropEffect = 'move';

        const target = dropTargetRow(this);
        clearDropMarks();
        if (! target.length || target.attr('data-row') === dragRow) return;

        // ROW-DRAG-3 — only rows the operator can SEE define where a line begins
        // and ends. A block-costed line's group ends with its COLLAPSED Cost
        // Details row, and that row broke this twice: its bounding rect is all
        // zeros, so the midpoint test answered "below" almost always, and the
        // marker was then painted onto a row nobody can see. Lines with no cost
        // blocks have no hidden row, which is why the indicator appeared to work
        // on some rows and vanish on others.
        const visible = lineGroup(target).filter(function () { return this.offsetParent !== null; });
        const first = visible.length ? visible.first() : target;
        const last = visible.length ? visible.last() : target;
        const top = first[0].getBoundingClientRect().top;
        const bottom = last[0].getBoundingClientRect().bottom;

        if (e.originalEvent.clientY > (top + bottom) / 2) {
            last.addClass('line-drop-after');
        } else {
            first.addClass('line-drop-before');
        }
    });

    $(document).on('drop', '#lines-body > tr', function (e) {
        if (dragRow === null) return;
        e.preventDefault();

        const target = dropTargetRow(this);
        const moving = $('#lines-body > tr[data-row="' + dragRow + '"]');
        const after = $('#lines-body > tr.line-drop-after').length > 0;
        clearDropMarks();

        // A row cannot be dropped into itself.
        if (! target.length || ! moving.length || target.attr('data-row') === dragRow) return;

        const group = lineGroup(moving);
        if (after) {
            group.insertAfter(lineGroup(target).last());
        } else {
            group.insertBefore(target);
        }

        renumberLines();
        markMoved(moving);
    });

    $(document).on('dragend', '.line-drag', function () {
        clearDropMarks();
        $('#lines-body').removeClass('lines-dragging');
        $('#lines-body > tr').removeClass('line-being-dragged');
        dragRow = null;
    });

    /**
     * The Enter walk, in the order the owner punches:
     *
     *   Qty → Customer Rate → (each material) Rate → Own → Party
     *        → Kitchen Instructions → Additional Note
     *
     * PUNCH-ENTRY-TABLE-1 moved the note to the END. It used to sit before the
     * materials, which meant the operator typed a note about a dish whose
     * quantities they had not entered yet.
     *
     * PUNCH-WALK-VISIBLE-1 — the walk visits what the operator can SEE and type
     * into, not what this function remembers putting in the list. focus() on a
     * hidden element does nothing at all: leaving one in trapped the caret and
     * made the material rows unreachable by keyboard. A disabled Party box
     * stalls it the same way, which is exactly what an OWN ONLY material has.
     */
    function punchSeq() {
        const seq = [
            document.getElementById('punch-qty'),
            document.getElementById('punch-customer-rate'),
        ];

        $('#punch-body .pm-rate').each(function () {
            const i = this.dataset.i;
            seq.push(
                this,
                document.querySelector('#punch-body .pm-own[data-i="' + i + '"]'),
                document.querySelector('#punch-body .pm-cust[data-i="' + i + '"]')
            );
        });

        seq.push(
            document.getElementById('punch-instr-ids'),
            document.getElementById('punch-instr')
        );

        return seq.filter(el => el && ! el.disabled && el.offsetParent !== null);
    }
    /**
     * PUNCH-COMMIT-ANYWHERE-1 — Ctrl+Enter belongs to the SCREEN, not to the bar.
     *
     * It used to be delegated on #punch-bar and so did nothing in three places
     * the caret honestly lands: with either select2 dropdown open (that list is
     * appended to <body>, outside the bar) and after a click on the page. The
     * operator's report was exactly that — "sometimes it works" — which is worse
     * than a missing shortcut, because it teaches them not to trust it.
     *
     * CAPTURE phase on purpose: select2 stops Enter from propagating, since it
     * uses the key to choose the highlighted option. Capture runs first.
     *
     * A dialog on top keeps its own keys. And plain Enter is NOT moved here — it
     * only ever walks to the next field, and a stray Enter somewhere else on the
     * page must never punch a half-typed line.
     */
    document.addEventListener('keydown', function (e) {
        if (! punch) return;
        if (e.key !== 'Enter' || ! (e.ctrlKey || e.metaKey)) return;
        if (e.target && e.target.closest && e.target.closest('.modal.show, .offcanvas.show')) return;

        e.preventDefault();
        e.stopPropagation();
        punchCommit();
    }, true);

    $(document).on('keydown', '#punch-bar', function (e) {
        if (!punch) return;
        if (e.key === 'Escape') { punchReset(); return; }

        if (e.key !== 'Enter') return;
        e.preventDefault();
        const seq = punchSeq(), at = seq.indexOf(document.activeElement);
        if (at > -1 && at < seq.length - 1) { seq[at + 1].focus(); seq[at + 1].select && seq[at + 1].select(); }
    });
    $(document).on('click', '#punch-cancel', punchReset);
    $(document).on('click', '#punch-commit', punchCommit);
    function punchReset() {
        punch = null;
        $('#punch-item').val(null).trigger('change');
        $('.punch-step').addClass('d-none');
        $('#punch-live').empty();
        $('#punch-customer-rate').val('');
        $('#punch-unit').text('');
        clearPunchInstructions();
        // The entry block goes back to one row and its waiting line.
        punchRenderMats();
    }

    function clearPunchInstructions() {
        $('#punch-instr').val('');
        $('#punch-instr-ids option.punch-temporary').remove();
        $('#punch-instr-ids').val([]).trigger('change');
    }

    function loadPunchInstructions(row, idx) {
        clearPunchInstructions();
        const source = row.find('[name="lines[' + idx + '][instruction_ids][]"]');
        source.each(function () {
            const id = String(this.value);
            if (! $('#punch-instr-ids option[value="' + id + '"]').length) {
                $('#punch-instr-ids').append(new Option($(this).text() || id, id, false, false)).find('option:last').addClass('punch-temporary');
            }
        });
        $('#punch-instr-ids').val(source.map(function () { return String(this.value); }).get()).trigger('change');
        $('#punch-instr').val(row.find('[name="lines[' + idx + '][instructions]"]').val() || '');
    }

    // KASHIF-ORDER-PUNCH §B3 — NOTHING is saved until the operator saves.
    //
    // Enter builds a row ON SCREEN and nothing else: no request, no snapshot,
    // no half-written quotation. Every setting the punch collected rides along
    // as hidden inputs and reaches the server in ONE act when Save Estimate is
    // pressed — where the controller applies each material through the same
    // block authority the Cost Details panel uses. Refresh before saving and
    // the booking is exactly as it was: that is what "not saved" must mean.

    function punchLineCalc(qty) {
        // making = the dish's own per-unit rate minus what its materials
        // contribute at their ORIGINAL rates; it never appears in the punch,
        // exactly as the old software kept it in the background.
        const baseMats = punch.mats.reduce((s, m) => s + (m.ratio * m.origRate), 0);
        const making = Math.max(0, (punch.dishRate || 0) - baseMats);
        let amount = making * qty;
        punch.mats.forEach(m => {
            const own = punchOwnFor(m, qty);
            amount += own * m.rate;
        });
        amount = Math.round(Math.max(0, amount) * 100) / 100;
        return { amount, rate: qty > 0 ? Math.round((amount / qty) * 100) / 100 : 0 };
    }

    // The ONE breakdown — read-only, identical on a fresh punch and on a saved
    // row. Materials, who brings what, and the making charge the punch keeps in
    // the background. Editing happens in the bar above, never in here.
    function punchDetailHtml(mats, qty, dishRate) {
        const esc = s => _.escape(String(s == null ? '' : s));
        const money = n => (+n || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const baseMats = mats.reduce((s, m) => s + (m.ratio * (m.origRate ?? m.rate)), 0);
        const makingPU = Math.max(0, (dishRate || 0) - baseMats);

        return '<table class="table table-sm mb-0 fs-12" style="max-width:680px">'
            + '<thead><tr><th>Part</th><th class="text-end">Rate</th><th class="text-end">Kitchen</th>'
            + '<th class="text-end">Hum denge</th><th class="text-end">Party dega</th><th class="text-end">We charge</th></tr></thead><tbody>'
            + mats.map(m => {
                const ours = punchOwnFor(m, qty);
                const cust = punchCustFor(m, qty);
                const total = ours + cust;
                return '<tr><td>' + esc(punchShort(m.name || m.label)) + '</td>'
                    + '<td class="text-end">' + money(m.rate) + '</td>'
                    + '<td class="text-end fw-semibold">' + punchFmt(total) + '</td>'
                    + '<td class="text-end">' + punchFmt(ours) + '</td>'
                    + '<td class="text-end text-success-emphasis">' + punchFmt(cust) + '</td>'
                    + '<td class="text-end">' + money(ours * m.rate) + '</td></tr>';
            }).join('')
            + (makingPU > 0
                ? '<tr><td>Making <span class="text-muted">(background)</span></td><td class="text-end">'
                    + money(makingPU) + '</td><td class="text-end">—</td><td class="text-end">—</td><td class="text-end">—</td>'
                    + '<td class="text-end">' + money(makingPU * qty) + '</td></tr>'
                : '')
            + '</tbody></table>';
    }

    // Read a SAVED row's materials out of the snapshot panel it carries.
    function punchMatsFromRow(row, idx, qty) {
        const mats = [];
        const staged = row.find('[name*="[materials]["][name$="[label]"]');
        if (staged.length) {
            staged.each(function () {
                const j = (this.name.match(/\[materials\]\[(\d+)\]/) || [])[1];
                const g = k => row.find('[name="lines[' + idx + '][materials][' + j + '][' + k + ']"]').val();
                const total = parseFloat(g('kg')) || 0;
                const cust = Math.min(parseFloat(g('cust')) || 0, total);
                mats.push({ label: this.value, name: this.value, unit: 'KG', ratio: qty > 0 ? total / qty : 0,
                    rate: parseFloat(g('rate')) || 0, origRate: parseFloat(g('rate')) || 0,
                    own: Math.max(0, total - cust), cust,
                    // CATERING-PUNCH-OWN-FOLLOWS-QTY-1 — nisbat, na ke jama hua adad.
                    ownTouched: false, ownRatio: qty > 0 ? Math.max(0, total - cust) / qty : 0,
                    custTouched: false, custRatio: qty > 0 ? cust / qty : 0 });
            });

            return mats;
        }

        const btn = row.find('[data-bs-target^="#cost-details-"]');
        const lineId = btn.length ? (btn.attr('data-bs-target').match(/cost-details-(\d+)/) || [])[1] : null;
        if (! lineId) return mats;
        $('#cost-details-' + lineId).find('table tbody tr').each(function () {
            const r = $(this);
            const totalInp = r.find('.split-total');
            if (! totalInp.length) return; // charges stay in the background
            const label = r.find('td').first().clone().children().remove().end().text().trim();
            const rate = parseFloat(r.find('.rate-edit [data-field=rate]').val()) || 0;
            const total = parseFloat(totalInp.val()) || 0;
            const cust = Math.min(parseFloat(r.find('.split-customer').val()) || 0, total);
            mats.push({ label, name: label, unit: 'KG', ratio: qty > 0 ? total / qty : 0,
                rate, origRate: rate, own: Math.max(0, total - cust), cust,
                // CATERING-PUNCH-OWN-FOLLOWS-QTY-1 — nisbat, na ke jama hua adad.
                ownTouched: false, ownRatio: qty > 0 ? Math.max(0, total - cust) / qty : 0,
                custTouched: false, custRatio: qty > 0 ? cust / qty : 0 });
        });

        return mats;
    }

    // The operator's agreed rate if they typed one; the system rate otherwise.
    // Empty means "follow the system" — never zero.
    function punchAgreedRate(systemRate) {
        const v = $('#punch-customer-rate').val();
        const n = parseFloat(v);

        return (v !== '' && isFinite(n) && n >= 0) ? n : systemRate;
    }

    // Block pricing is protected server-side. Only an explicit intent travels
    // with Save Estimate; an untouched row keeps its existing agreed decision.
    function punchRateIntent(calcRate) {
        if (! punch.blocks) return null;
        const agreed = punchAgreedRate(calcRate);
        const changed = punch.currentQuotedRate === undefined
            || Math.abs(agreed - punch.currentQuotedRate) > 0.009;
        if (! changed) return null;

        return Math.abs(agreed - calcRate) > 0.009 ? 'override' : 'calculated';
    }

    function punchRowHtml(idx, qty, calc) {
        const esc = s => _.escape(String(s == null ? '' : s));
        const h = (f, v) => '<input type="hidden" name="lines[' + idx + '][' + f + ']" value="' + esc(v) + '">';
        const money = n => n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const instrIds = ($('#punch-instr-ids').val() || []);
        const instrLabels = $('#punch-instr-ids option:selected').map(function () { return $(this).text(); }).get();
        const note = $('#punch-instr').val();

        let mats = '';
        punch.mats.forEach((m, j) => {
            const own = punchOwnFor(m, qty);
            const cust = punchCustFor(m, qty);
            const total = own + cust;
            const p = 'lines[' + idx + '][materials][' + j + ']';
            mats += '<input type="hidden" name="' + p + '[label]" value="' + esc(m.label) + '">'
                + '<input type="hidden" name="' + p + '[kg]" value="' + esc(total) + '">'
                + '<input type="hidden" name="' + p + '[rate]" value="' + esc(m.rate) + '">'
                + '<input type="hidden" name="' + p + '[cust]" value="' + esc(cust) + '">';
        });

        const supply = punch.mats.filter(m => punchCustFor(m, qty) > 0)
            .map(m => punchShort(m.name || m.label) + ' ' + punchFmt(punchCustFor(m, qty))).join(', ');

        const detail = punchDetailHtml(punch.mats, qty, punch.dishRate);

        const agreedRate = punchAgreedRate(calc.rate);
        const rateIntent = punchRateIntent(calc.rate);
        const rateAuthority = rateIntent
            ? h('rate_action', rateIntent)
                + (rateIntent === 'override' ? h('rate_override_reason', 'Customer agreed rate entered in order punch') : '')
            : '';

        return '<tr data-row="p' + idx + '" data-rate="' + agreedRate + '" class="punch-row">'
            + '<td>'
                + '<button type="button" class="btn btn-link btn-sm p-0 me-1 punch-expand" title="Cost details">'
                + '<i class="ti ti-chevron-right"></i></button>'
                + esc(punch.name)
                + (supply ? '<span class="fs-12 text-success-emphasis ms-1">· customer: ' + esc(supply) + '</span>' : '')
                + (punch.productId ? h('product_id', punch.productId) : '')
                + h('item_name', punch.name) + h('item_name_ur', punch.nameUr || '')
                + h('rate', agreedRate) + rateAuthority
                + (punch.unitId ? h('unit_id', punch.unitId) : '')
                + (note ? h('instructions', note) : '')
                + instrIds.map(id => '<input type="hidden" name="lines[' + idx + '][instruction_ids][]" value="' + esc(id) + '">').join('')
                + mats
                + '<div class="fs-12 text-muted">not saved yet — Save Estimate</div>'
            + '</td>'
            + '<td></td>'
            + '<td><input type="number" step="0.001" min="0.001" class="form-control form-control-sm text-end line-qty" name="lines[' + idx + '][quantity]" value="' + qty + '" readonly></td>'
            + '<td class="fs-13">' + esc(punch.unitCode || '') + '</td>'
            + '<td class="text-end">' + money(calc.rate) + '</td>'
            + '<td class="text-end">' + money(agreedRate) + '</td>'
            + '<td class="text-end line-amount">' + money(agreedRate * qty) + '</td>'
            + '<td class="fs-12">'
                + (instrLabels.length || note
                    ? '<span class="badge bg-secondary-subtle text-secondary-emphasis" data-bs-toggle="tooltip" title="'
                        + esc(instrLabels.concat(note ? [note] : []).join(' · ')) + '">'
                        + '<i class="ti ti-note me-1"></i>' + (instrLabels.length + (note ? 1 : 0)) + '</span>'
                    : '')
            + '</td>'
            + '<td class="text-end text-nowrap">'
                + '<span class="line-drag text-muted me-1" draggable="true" title="Drag to reorder"><i class="ti ti-grip-vertical"></i></span>'
                + '<button type="button" class="btn btn-sm btn-link text-muted p-0 me-1 line-up" title="Move up"><i class="ti ti-arrow-up"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link text-muted p-0 me-1 line-down" title="Move down"><i class="ti ti-arrow-down"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link text-primary p-0 me-1 punch-edit-unsaved" title="Edit this item"><i class="ti ti-pencil"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link text-danger p-0 punch-remove" title="Remove">&times;</button>'
            + '</td>'
            + '</tr>'
            + '<tr class="punch-detail d-none" data-detail="p' + idx + '"><td colspan="9" class="bg-body-tertiary">' + detail + '</td></tr>';
    }

    /**
     * STACKED-MATERIAL-ROW-1 (step 1 of 5) — the owner's layout.
     *
     * The item, its quantity, its rates, its note and its actions stay ONE
     * visual block via rowspan; only the Material Breakdown grows downward, so a
     * dish with two materials shows the second directly beneath the first, under
     * the same Material / Rate / Required / CAT / PAR columns.
     *
     * The critical thing this shares with punchRowHtml is what it POSTS. Every
     * hidden input is identical — lines[i][materials][j][label|kg|rate|cust] and
     * the line's own fields — because the server, the block authorities, the
     * costing and the documents must not be able to tell which builder drew the
     * row. This is a change to how a line is ENTERED, and nothing else.
     *
     * Nothing calls this yet. punchRowHtml stays in charge until step 4, so the
     * old path keeps working while this one is checked.
     */
    function punchStackedRowHtml(idx, qty, calc) {
        const esc = s => _.escape(String(s == null ? '' : s));
        const h = (f, v) => '<input type="hidden" name="lines[' + idx + '][' + f + ']" value="' + esc(v) + '">';
        const money = n => n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const instrIds = ($('#punch-instr-ids').val() || []);
        const instrLabels = $('#punch-instr-ids option:selected').map(function () { return $(this).text(); }).get();
        const note = $('#punch-instr').val();

        const mats = punch.mats || [];
        // A dish with no materials still occupies one row of the breakdown, so
        // the rowspan arithmetic below never reaches zero.
        const span = Math.max(1, mats.length);

        const agreedRate = punchAgreedRate(calc.rate);
        const rateIntent = punchRateIntent(calc.rate);
        const rateAuthority = rateIntent
            ? h('rate_action', rateIntent)
                + (rateIntent === 'override' ? h('rate_override_reason', 'Customer agreed rate entered in order punch') : '')
            : '';

        // Everything the server reads, gathered in the first cell exactly as the
        // old builder gathered it.
        let hidden = (punch.productId ? h('product_id', punch.productId) : '')
            + h('item_name', punch.name) + h('item_name_ur', punch.nameUr || '')
            + h('rate', agreedRate) + rateAuthority
            + (punch.unitId ? h('unit_id', punch.unitId) : '')
            + (note ? h('instructions', note) : '')
            + instrIds.map(id => '<input type="hidden" name="lines[' + idx + '][instruction_ids][]" value="' + esc(id) + '">').join('');

        mats.forEach((m, j) => {
            const own = punchOwnFor(m, qty);
            const cust = punchCustFor(m, qty);
            const p = 'lines[' + idx + '][materials][' + j + ']';
            hidden += '<input type="hidden" name="' + p + '[label]" value="' + esc(m.label) + '">'
                + '<input type="hidden" name="' + p + '[kg]" value="' + esc(own + cust) + '">'
                + '<input type="hidden" name="' + p + '[rate]" value="' + esc(m.rate) + '">'
                // PARTY is decided by the ITEM, not by a switch. A material the
                // dish may not take from the customer still posts its zero —
                // a disabled input is not submitted, and a missing one would
                // leave whatever the server held before.
                + '<input type="hidden" name="' + p + '[cust]" value="' + esc(cust) + '">';
        });

        // The material cells, one line of the stack each.
        const matCells = (m, j) => {
            const own = punchOwnFor(m, qty);
            const cust = punchCustFor(m, qty);
            const partyAllowed = punch.party && m.partyAllowed !== false;

            return '<td class="fs-13">' + esc(punchShort(m.name || m.label))
                    + '<div class="fs-12 text-muted">' + (partyAllowed
                        ? '<span class="badge bg-success-subtle text-success-emphasis">PARTY ALLOWED</span>'
                        : '<span class="badge bg-secondary-subtle text-secondary-emphasis">OWN ONLY</span>') + '</div>'
                + '</td>'
                + '<td class="text-end fs-13">' + money(Number(m.rate) || 0) + '</td>'
                + '<td class="text-end fs-13">' + punchFmt(own + cust) + '</td>'
                + '<td class="text-end fs-13">' + punchFmt(own) + '</td>'
                + '<td class="text-end fs-13' + (partyAllowed ? '' : ' text-muted') + '">'
                    + (partyAllowed ? punchFmt(cust) : '—')
                + '</td>';
        };

        const blank = '<td class="fs-13 text-muted">—</td><td></td><td></td><td></td><td></td>';

        let html = '<tr data-row="p' + idx + '" data-rate="' + agreedRate + '" class="punch-row">'
            + '<td rowspan="' + span + '">'
                + esc(punch.name)
                + hidden
                + '<div class="fs-12 text-muted">not saved yet — Save Estimate</div>'
            + '</td>'
            + '<td rowspan="' + span + '"><input type="number" step="0.001" min="0.001" class="form-control form-control-sm text-end line-qty" name="lines[' + idx + '][quantity]" value="' + qty + '" readonly></td>'
            + '<td rowspan="' + span + '" class="text-end">' + money(calc.rate) + '<div class="fs-12 text-muted">per ' + esc(punch.unitCode || '') + '</div></td>'
            + '<td rowspan="' + span + '" class="text-end">' + money(agreedRate) + '</td>'
            + (mats.length ? matCells(mats[0], 0) : blank)
            + '<td rowspan="' + span + '" class="fs-12">'
                + (instrLabels.length || note
                    ? '<span class="badge bg-secondary-subtle text-secondary-emphasis" data-bs-toggle="tooltip" title="'
                        + esc(instrLabels.concat(note ? [note] : []).join(' · ')) + '">'
                        + '<i class="ti ti-note me-1"></i>' + (instrLabels.length + (note ? 1 : 0)) + '</span>'
                    : '')
            + '</td>'
            + '<td rowspan="' + span + '" class="text-end line-amount">' + money(agreedRate * qty) + '</td>'
            + '<td rowspan="' + span + '" class="text-end text-nowrap">'
                + '<button type="button" class="btn btn-sm btn-link text-muted p-0 me-1 line-up" title="Move up"><i class="ti ti-arrow-up"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link text-muted p-0 me-1 line-down" title="Move down"><i class="ti ti-arrow-down"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link text-primary p-0 me-1 punch-edit-unsaved" title="Edit this item"><i class="ti ti-pencil"></i></button>'
                + '<button type="button" class="btn btn-sm btn-link text-danger p-0 punch-remove" title="Remove">&times;</button>'
            + '</td>'
            + '</tr>';

        // Every material after the first is its own row carrying ONLY the
        // breakdown cells — the block above spans down over it.
        for (let j = 1; j < mats.length; j++) {
            html += '<tr class="punch-row-material" data-row-of="p' + idx + '">' + matCells(mats[j], j) + '</tr>';
        }

        return html;
    }
    // Row-click EDIT of an unsaved punch row: rebuild it in place.
    function punchCommitEdit() {
        const qty = parseFloat($('#punch-qty').val()) || 0;
        if (qty <= 0) { $('#punch-qty').focus(); return; }
        const row = $('#lines-body tr[data-row="' + punch.editRow + '"]');
        const idx = punch.editIdx;

        // A SAVED row is not rebuilt — its settings are STAGED on it as hidden
        // inputs and applied by the one save, exactly like a fresh punch.
        if (punch.editSaved) {
            row.find('[name*="[materials]["]').remove();
            const esc = s => _.escape(String(s == null ? '' : s));

            // PUNCH-EDIT-SWAP-1: this branch staged quantity, materials and
            // instructions but never the DISH. Carrying the edit forward without
            // this would have been worse than the duplicate it replaces — the row
            // would keep the old name while wearing the new dish's costing.
            //
            // The server already understands the swap: "A row whose product
            // changed is a different dish. Its old costing explains nothing about
            // the new one, so it starts again."
            if (punch.productChanged) {
                row.find('[name="lines[' + idx + '][product_id]"]').val(punch.productId || '');
                row.find('[name="lines[' + idx + '][item_name]"]').val(punch.name);
                row.find('[name="lines[' + idx + '][item_name_ur]"]').val(punch.nameUr || '');
                row.find('td').first().find('.fw-semibold').first().text(punch.name);
                if (punch.unitId) {
                    row.find('[name="lines[' + idx + '][unit_id]"]').val(punch.unitId).trigger('change');
                }
                // The old dish's breakdown belongs to the old dish.
                row.find('[name*="[instruction_ids]"]').remove();
                row.find('.quoted-live, .cost-details, [id^="cost-details-"]').remove();
            }
            let html = '';
            punch.mats.forEach((m, j) => {
                const own = punchOwnFor(m, qty);
                const cust = punchCustFor(m, qty);
                const total = own + cust;
                const p = 'lines[' + idx + '][materials][' + j + ']';
                html += '<input type="hidden" name="' + p + '[label]" value="' + esc(m.label) + '">'
                    + '<input type="hidden" name="' + p + '[kg]" value="' + esc(total) + '">'
                    + '<input type="hidden" name="' + p + '[rate]" value="' + esc(m.rate) + '">'
                    + '<input type="hidden" name="' + p + '[cust]" value="' + esc(cust) + '">';
            });
            row.find('td').first().append(html
                + '<div class="fs-12 text-muted punch-staged">edited — Save Estimate</div>');
            row.find('.line-qty, [name$="[quantity]"]').first().val(qty);
            const instrIds = ($('#punch-instr-ids').val() || []).map(String);
            const rowInstr = row.find('[name="lines[' + idx + '][instruction_ids][]"]');
            if (rowInstr.is('select')) {
                rowInstr.val(instrIds).trigger('change');
            } else {
                rowInstr.remove();
                instrIds.forEach(id => row.find('td').first().append(
                    '<input type="hidden" name="lines[' + idx + '][instruction_ids][]" value="' + esc(id) + '">'
                ));
            }
            row.find('[name="lines[' + idx + '][instructions]"]').val($('#punch-instr').val() || '');
            const calc = punchLineCalc(qty);
            const agreed = punchAgreedRate(calc.rate);
            const rateIntent = punchRateIntent(calc.rate);
            row.attr('data-rate', agreed);
            row.find('[name="lines[' + idx + '][rate_action]"], [name="lines[' + idx + '][rate_override_reason]"]').remove();
            if (rateIntent) {
                row.find('td').first().append(
                    '<input type="hidden" name="lines[' + idx + '][rate_action]" value="' + rateIntent + '">'
                    + (rateIntent === 'override'
                        ? '<input type="hidden" name="lines[' + idx + '][rate_override_reason]" value="Customer agreed rate entered in order punch">'
                        : '')
                );
            }
            if (punch.blocks) {
                row.find('.quoted-live [data-field=quoted_rate]').val(agreed.toFixed(2));
                row.find('[name="lines[' + idx + '][rate]"]').val(agreed);
            } else {
                row.find('.line-rate[name="lines[' + idx + '][rate]"]').val(agreed).trigger('input');
            }
            punchReset();
            recalc();
            setTimeout(() => $('#punch-item').select2('open'), 100);

            return;
        }

        // replaceWith() swaps ONE <tr>. The breakdown that belonged to the old
        // row has to go with it, or two rows answer to the same data-detail.
        lineGroup(row).not(row).remove();
        row.replaceWith(punchRowHtml(idx, qty, punchLineCalc(qty)));
        punchReset();
        recalc();
        setTimeout(() => $('#punch-item').select2('open'), 100);
    }

    function punchCommit() {
        if (!punch) return;
        if (punch.editRow) { punchCommitEdit(); return; }
        const qty = parseFloat($('#punch-qty').val()) || 0;
        if (qty <= 0) { $('#punch-qty').focus(); return; }

        const idx = nextRowIndex();
        $('#lines-body').append(punchRowHtml(idx, qty, punchLineCalc(qty)));
        punchReset();
        recalc();
        // The loop: the item box reopens itself for the next code.
        setTimeout(() => $('#punch-item').select2('open'), 100);
    }

    $(document).on('click', '.punch-remove', function () {
        lineGroup($(this).closest('tr[data-row]')).remove();
        recalc();
    });

    // Each row opens its own breakdown — making included, on demand only.
    $(document).on('click', '.punch-expand', function (e) {
        e.stopPropagation();
        const tr = $(this).closest('tr');
        const detail = $('[data-detail="' + (tr.attr('data-row-key') || tr.attr('data-row')) + '"]');
        detail.toggleClass('d-none');
        $(this).find('i').attr('class', detail.hasClass('d-none') ? 'ti ti-chevron-right' : 'ti ti-chevron-down');
    });
    // Runs at load AND after every in-place swap: fresh selects need select2,
    // an emptied estimate needs its first row, totals need recomputing.
    window.initEstimateBuilder = function () {
        initInstrSelect(document);
        // KASHIF-ORDER-PUNCH: with the punch bar present, the punch IS the ONLY
        // way items are added — no picker row below, no Add Item button, and
        // any leftover empty picker row from an older render is swept away.
        // Every SAVED row gets the same chevron and the same read-only
        // breakdown a punched row has — one language for the whole grid.
        if ($('#punch-bar').length) {
            $('#lines-body tr[data-row]').not('.punch-row').each(function () {
                const row = $(this);
                if (row.find('.punch-expand').length) return;
                const idx = (row.find('[name^="lines["]').first().attr('name') || '').match(/lines\[(\d+)\]/);
                if (! idx) return;
                const qty = parseFloat(row.find('.line-qty').val() || row.find('[name$="[quantity]"]').val()) || 0;
                const mats = punchMatsFromRow(row, idx[1], qty);
                if (! mats.length) return;
                const productId = row.find('[name="lines[' + idx[1] + '][product_id]"]').val();
                const profile = productId ? (profiles[productId] || {}) : {};
                const dishRate = profile.rate || (parseFloat(row.data('rate')) || 0);
                row.attr('data-row-key', 's' + idx[1]);
                row.find('td').first().prepend(
                    '<button type="button" class="btn btn-link btn-sm p-0 me-1 punch-expand" title="Cost details">'
                    + '<i class="ti ti-chevron-right"></i></button>');
                lineGroup(row).last().after('<tr class="punch-detail d-none" data-detail="s' + idx[1] + '">'
                    + '<td colspan="9" class="bg-body-tertiary">' + punchDetailHtml(mats, qty, dishRate) + '</td></tr>');
            });
        }

        if ($('#punch-bar').length) {
            // Sweep ONLY genuine empty picker rows — the JS-added kind that
            // carry a .product-select with nothing chosen. A server-rendered
            // line has neither control, and sweeping IT deleted the operator's
            // just-saved rows from the DOM — and, on the next save, from the
            // database. Never again.
            $('#lines-body tr').not('.cost-details-row').filter(function () {
                const sel = $(this).find('.product-select');
                return sel.length > 0 && !sel.val() && !$(this).find('.line-name').val();
            }).remove();
        } else {
            $('#add-line-wrap').removeClass('d-none');
            if ($('#lines-body tr').not('.cost-details-row').length === 0) {
                addRow();
            }
        }
        recalc();
        initPunchBar();
        if ($('#punch-instr-ids').length && !$('#punch-instr-ids').hasClass('select2-hidden-accessible')) {
            $('#punch-instr-ids').select2({ width: '100%', placeholder: 'Kitchen instructions…' });
        }
    };
    window.initEstimateBuilder();
});
</script>
@endif
@endpush
