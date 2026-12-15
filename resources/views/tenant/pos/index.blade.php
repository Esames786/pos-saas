@extends('layouts.pos')

@section('title', ($kitchenTickets ?? true) ? 'Restaurant POS' : 'POS')

@section('content')
<style>
    .pos-shell {
        display: grid;
        grid-template-columns: minmax(0, 1fr) 500px;
        gap: 1rem;
        align-items: start;
    }

    .pos-products-panel { min-width: 0; }

    .pos-card {
        border: 1px solid #edf0f4;
        border-radius: 8px;
        background: #fff;
        box-shadow: 0 12px 34px rgba(15, 23, 42, .06);
    }

    .mode-tabs {
        display: flex;
        gap: .65rem;
        overflow-x: auto;
        padding: .15rem 0;
    }

    .mode-tab {
        border: 1px solid #e9ecef;
        background: #fff;
        border-radius: 999px;
        padding: .6rem 1rem;
        font-weight: 800;
        white-space: nowrap;
        cursor: pointer;
    }

    .mode-tab.active {
        background: #111827;
        color: #fff;
        border-color: #111827;
    }

    .category-strip {
        display: flex;
        /* Wrap onto extra rows instead of hiding categories behind a sideways scroll. */
        flex-wrap: wrap;
        gap: .6rem;
        padding-bottom: .25rem;
    }

    .category-pill {
        border: 1px solid #e9ecef;
        background: #fff;
        border-radius: 999px;
        min-height: 44px;
        padding: .6rem 1rem;
        font-size: .95rem;
        font-weight: 700;
        white-space: nowrap;
        cursor: pointer;
    }

    .category-pill.active {
        background: #111827;
        color: #fff;
        border-color: #111827;
    }

    /* CUSTOMER-UX-1: compact attached-customer chip near the order-type tabs */
    .pos-customer-chip {
        display: inline-flex;
        align-items: center;
        max-width: 420px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 999px;
        padding: .35rem .75rem;
        font-size: .875rem;
        white-space: nowrap;
        overflow: hidden;
    }
    .pos-customer-chip span { overflow: hidden; text-overflow: ellipsis; }

    .restaurant-board-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
        gap: .75rem;
        max-height: 330px;
        overflow-y: auto;
    }

    .restaurant-table-tile {
        border: 1px solid #edf0f4;
        border-radius: 8px;
        background: linear-gradient(180deg, #fff, #fbfcfd);
        padding: .85rem;
        text-align: left;
        transition: .15s ease;
    }

    .restaurant-table-tile:hover {
        transform: translateY(-2px);
        box-shadow: 0 12px 28px rgba(15, 23, 42, .10);
    }

    .restaurant-table-tile.available     { border-left: 6px solid #20c997; }
    .restaurant-table-tile.occupied      { border-left: 6px solid #fd7e14; }
    .restaurant-table-tile.reserved      { border-left: 6px solid #a855f7; }
    .restaurant-table-tile.bill_requested{ border-left: 6px solid #0d6efd; }
    .restaurant-table-tile.selected      { border: 2px solid #111827; border-left: 6px solid #111827; background: #f8fafc; box-shadow: 0 14px 34px rgba(15,23,42,.16); }
    .restaurant-table-tile.selected .status-chip { background: #111827; color: #fff; }

    .status-chip {
        border-radius: 999px;
        background: #f8fafc;
        padding: .25rem .55rem;
        font-size: .72rem;
        font-weight: 800;
    }

    .product-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
        gap: .7rem;
        /* POS-UX-1: tighter fit — more products visible per screen */
        max-height: calc(100vh - 300px);
        overflow-y: auto;
        padding-right: .25rem;
    }
@if($medicalCounter ?? false)
    /* MEDICAL-COUNTER-1: a list instead of picture tiles, and Box | Strip | Tablet boxes on a cart line. */
    #product-grid.med-list { display: block; padding-right: 0; border: 1px solid #e5e7eb; border-radius: 10px; }
    .med-list-h, .med-row { display: grid; grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr) minmax(0, 1.05fr) minmax(0, 1.45fr); gap: 10px; align-items: center; padding: 8px 12px; }
    .med-list-h { position: sticky; top: 0; z-index: 1; background: #f8fafc; border-bottom: 1px solid #e5e7eb; font-size: .7rem; font-weight: 800; color: #4b5563; text-transform: uppercase; letter-spacing: .03em; }
    .med-row { width: 100%; border: 0; border-bottom: 1px solid #eef2f6; background: #fff; text-align: left; font-size: .9rem; color: inherit; }
    .med-row:hover { background: #fafbfd; }
    .med-row.on { background: #fff8e6; box-shadow: inset 4px 0 0 #caa23f; }
    .med-row small, .med-sub { display: block; color: #6b7280; font-size: .76rem; }
    .med-price { font-variant-numeric: tabular-nums; font-size: .84rem; }
    .med-chip { display: inline-flex; align-items: center; border-radius: 999px; padding: 1px 8px; font-size: .72rem; font-weight: 800; white-space: nowrap; border: 0; }
    .med-ok { background: #e7f5ee; color: #155f3e; }
    .med-near { background: #fff0c7; color: #7a4f00; }
    .med-exp, .med-rx { background: #fdecec; color: #8e1c14; }
    .med-box { width: 64px; }
    .med-box span { display: block; font-size: .6rem; font-weight: 800; color: #6b7280; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .med-box input { height: 34px; text-align: right; padding: 0 6px; font-variant-numeric: tabular-nums; }
    .med-msg { font-size: .74rem; }
    .med-pick { background: #f8fafc; border-radius: 8px; padding: 6px; display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
    .med-pick button { text-align: left; border: 1px solid #cbd3de; border-radius: 8px; background: #fff; padding: 4px 8px; font-size: .78rem; }
    .med-pick button.on { border-color: #caa23f; box-shadow: inset 0 0 0 2px #caa23f; }
    .med-pick button.off { opacity: .55; }
    #med-subs { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 8px; border: 1px dashed #b8c2cf; border-radius: 10px; padding: 6px 10px; background: #f8fafc; font-size: .85rem; }
    #med-subs:empty { display: none; }
    #medKeysModal td { white-space: normal; vertical-align: middle; }
    #medKeysModal td:first-child { white-space: nowrap; width: 1%; padding-right: 14px; }

    /* MEDICAL-COUNTER-UX-1: more medicines in view — one tight row each, more room for the cart. */
    .med-line-wrap { padding: .35rem 0; }
    .med-line { display: grid; grid-template-columns: minmax(0, 1fr) auto 70px 22px; gap: 6px; align-items: center; }
    .med-l-main { min-width: 0; }
    .med-l-name { font-weight: 700; font-size: .9rem; line-height: 1.2; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .med-l-sub { display: flex; gap: 4px; flex-wrap: wrap; margin-top: 2px; }
    .med-l-sub .med-chip { font-size: .66rem; padding: 0 6px; }
    .med-l-boxes { display: flex; gap: 4px; }
    .med-l-boxes .med-box { width: 56px; margin: 0; }
    .med-l-boxes .med-box input { height: 30px; }
    .med-l-amt { text-align: right; font-variant-numeric: tabular-nums; font-size: .9rem; white-space: nowrap; }
    .med-l-x { line-height: 1; }
    /* categories on ONE line (slide sideways) so the list shows more medicines */
    #parent-category-strip, #child-category-strip { flex-wrap: nowrap; overflow-x: auto; scrollbar-width: thin; }
    #parent-category-strip .category-pill, #child-category-strip .category-pill { flex: 0 0 auto; min-height: 34px; }
    /* the yellow "Recalled" bar only when a bill IS recalled (its d-flex used to beat display:none) */
    #recalled-order-bar[style*="display:none"], #recalled-order-bar[style*="display: none"] { display: none !important; }
    /* slimmer action buttons: the cart gets the height */
    .pos-actions .btn { min-height: 36px; padding-top: .3rem; padding-bottom: .3rem; }
    .pos-actions .btn-lg { font-size: .95rem; }
    .med-pick button:focus { outline: 3px solid #092c4c; outline-offset: 1px; }
    /* the action buttons flow into TWO rows instead of three */
    .pos-actions { display: flex !important; flex-wrap: wrap; gap: 6px; }
    .pos-actions > .row { display: contents; }
    .pos-actions .col, .pos-actions .col-auto { flex: 1 1 auto; width: auto; max-width: none; padding: 0; margin: 0; }
    .pos-actions .col-auto { flex: 0 0 auto; }
    .pos-actions [hidden], .pos-actions .col[style*="display:none"], .pos-actions .col[style*="display: none"] { display: none !important; }
@endif

    /* TABLE-WORKSPACE-WIDTH-1 — ye POS ka sab se bhara modal hai: ek floor par 20+ table cards,
       aur har card par ab Bill Preview / Split / Held / Move ke button bhi. `modal-xl` 1140px par
       ruk jata hai, is liye counter ki chaurhi screen par aadhi jagah khali rehti thi aur cards
       5 column me sikur kar lamba scroll bana dete the. Sirf bade screen par chaurha kiya ja raha
       hai — 992px se neeche `modal-fullscreen-lg-down` pehle hi poori screen le leta hai, is liye
       tablet aur chhote counter par ek pixel nahi badalta. */
    @media (min-width: 992px) {
        .modal-dialog.table-workspace-dialog { max-width: min(1720px, 96vw); }
    }
    .table-workspace-panel { min-height: 420px; }
    .table-workspace-panel .restaurant-board-grid {
        grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
        max-height: none;
        overflow: visible;
    }
    .table-workspace-toolbar { position: sticky; top: 0; z-index: 2; background: #fff; }
    .table-workspace-view[hidden] { display: none !important; }
    .table-action-list { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: .75rem; }
    .pos-session-summary { min-width: 0; }
    .pos-session-summary .session-context { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    /* View Tables now lives in the page header, so the session bar carries ONLY live-session context
       (#pos-session-details / #pos-session-actions). Collapse it to nothing whenever it has no visible
       child (both .d-none = no active session), so an empty bar never eats a row. Overrides the inline
       display the mode-switch JS still sets, without touching that logic. */
    #pos-session-bar:not(:has(> :not(.d-none))) { display: none !important; }

    /* Recalled-order lock */
    .pos-controls-locked {
        opacity: .45;
        pointer-events: none;
        user-select: none;
        position: relative;
    }
    .pos-controls-locked::after {
        content: '';
        position: absolute;
        inset: 0;
        cursor: not-allowed;
    }

    .product-tile {
        border: 1px solid #edf0f4;
        border-radius: 8px;
        background: linear-gradient(180deg, #ffffff, #fbfcfd);
        padding: .85rem;
        min-height: 148px;
        cursor: pointer;
        transition: .15s ease;
        text-align: left;
        width: 100%;
        /* Column layout with the price row pinned to the bottom: long names can never
           push the price/badge outside the card or into the next grid row. */
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }

    .product-tile .tile-footer {
        margin-top: auto;
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: .25rem .5rem;
        padding-top: .35rem;
    }

    .product-tile .stock-badge { flex-shrink: 0; }

    .product-tile:hover,
    .product-tile:focus {
        transform: translateY(-2px);
        box-shadow: 0 14px 30px rgba(15, 23, 42, .10);
        outline: 3px solid rgba(13, 110, 253, .18);
    }

    .product-name {
        font-size: 0.9rem;
        line-height: 1.3;
        /* keep tiles uniform: at most 2 lines of name, ellipsis after. Reserve exactly two lines
           (min-height) so the SKU always sits BELOW the full name block — otherwise webkit
           mis-measures -webkit-line-clamp at fractional zoom (e.g. 90%) and the 2nd line bleeds
           over the SKU. */
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
        word-break: break-word;
        min-height: 2.6em;   /* 2 lines × 1.3 line-height */
    }
    .product-price { font-size: 1.08rem; white-space: nowrap; }

    .product-avatar {
        width: 36px;
        height: 36px;
        border-radius: 12px;
        display: grid;
        place-items: center;
        background: #f1f5f9;
        font-weight: 900;
        font-size: .8rem;
        margin-bottom: .4rem;
        overflow: hidden;
    }

    /* POS-UX-1: real product photos on tiles */
    .product-avatar.has-img { background: #fff; padding: 0; }
    .product-avatar.has-img img { width: 100%; height: 100%; object-fit: cover; border-radius: 12px; }

    .stock-badge {
        border-radius: 999px;
        background: #f8fafc;
        padding: .22rem .5rem;
        font-size: .75rem;
        font-weight: 800;
    }

    /* POS-UX-1: color language — green in stock, yellow low, red out, blue service */
    .stock-ok   { background: #dcfce7; color: #166534; }
    .stock-low  { background: #fff3cd; color: #7a5200; }
    .stock-out  { background: #fee2e2; color: #991b1b; }
    .stock-svc  { background: #dbeafe; color: #1e40af; }
    .stock-backorder { background: #ffedd5; color: #9a3412; }

    /* POS-UX-1: visible keyboard shortcut bar */
    .pos-shortcut-bar {
        display: flex; flex-wrap: wrap; gap: .4rem;
        padding: .35rem .6rem; margin-bottom: .5rem;
        background: #f8fafc; border: 1px solid #edf0f4; border-radius: 12px;
        font-size: .72rem; color: #475569;
    }
    .pos-shortcut-bar kbd {
        background: #0f172a; color: #fff; border-radius: 5px;
        padding: .1rem .35rem; font-size: .68rem;
    }

    .cart-panel {
        position: sticky;
        top: 88px;
        height: calc(100vh - 104px);
        display: flex;
        flex-direction: column;
        gap: .75rem;
    }

    .cart-section {
        display: flex;
        flex: 1 1 380px;
        min-height: 360px;
        flex-direction: column;
        margin-bottom: 0 !important;
    }

    .cart-items { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding-right: .25rem; }

    .payment-section,
    .pos-actions { flex: 0 0 auto; margin-bottom: 0 !important; }

    /* Charge bar — replaces the inline payment panel; opens the payment modal */
    .pos-charge-bar { flex: 0 0 auto; display: flex; align-items: center; gap: .75rem; padding: .6rem .8rem; margin-bottom: 0 !important; }
    .pos-charge-bar .pos-charge-amt { font-size: 1.6rem; font-weight: 800; line-height: 1.1; }
    .pos-actions .btn { min-height: 42px; padding-top: .45rem; padding-bottom: .45rem; }

    details.payment-section { overflow: hidden; }

    details.payment-section summary {
        display: flex;
        align-items: center;
        justify-content: space-between;
        cursor: pointer;
        list-style: none;
        padding: .8rem 1rem;
        font-weight: 800;
    }

    details.payment-section summary::-webkit-details-marker { display: none; }
    details.payment-section summary::after { content: '+'; font-size: 1.25rem; color: #667085; }
    details.payment-section[open] summary::after { content: '-'; }

    .cart-row {
        border-bottom: 1px solid #eef0f3;
        padding: .55rem 0;
    }

    .qty-btn {
        width: 32px;
        height: 32px;
        border-radius: 10px;
        border: 1px solid #dee2e6;
        background: #fff;
        font-weight: 900;
        cursor: pointer;
    }

    .pos-total-line {
        display: flex;
        justify-content: space-between;
        margin-bottom: .5rem;
    }

    .pos-grand-total { font-size: 1.55rem; font-weight: 900; }

    .keypad {
        display: grid;
        grid-template-columns: repeat(4, 1fr);
        gap: .45rem;
    }

    .keypad button {
        border: 1px solid #e9ecef;
        background: #fff;
        border-radius: 14px;
        padding: .75rem;
        font-weight: 900;
        cursor: pointer;
    }

    @media (max-width: 1199px) {
        .pos-shell      { grid-template-columns: 1fr; }
        .cart-panel     { position: static; height: auto; }
        .cart-section   { min-height: 280px; }
    }

    @media (min-width: 1200px) and (min-height: 720px) {
        .pos-shell {
            height: calc(100vh - 188px);
            min-height: 520px;
            align-items: stretch;
        }
        .pos-products-panel {
            display: flex;
            flex-direction: column;
            min-height: 0;
            overflow: hidden;
        }
        .product-grid {
            flex: 1 1 auto;
            min-height: 0;
            max-height: none;
        }
        .cart-panel {
            position: static;
            top: auto;
            height: 100%;
            min-height: 0;
            overflow: hidden;
        }
        .cart-section { min-height: 0; }
    }

    .waiter-roster {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(145px, 1fr));
        gap: .5rem;
    }

    .waiter-choice {
        border: 1px solid #e5e7eb;
        border-radius: 8px;
        background: #fff;
        color: #172033;
        display: flex;
        align-items: center;
        gap: .55rem;
        padding: .55rem;
        text-align: left;
    }

    .waiter-choice:hover,
    .waiter-choice.is-selected { border-color: #15244d; background: #f3f6ff; }

    .waiter-initials {
        width: 32px;
        height: 32px;
        display: grid;
        place-items: center;
        border-radius: 50%;
        background: #eaf0fb;
        color: #15244d;
        font-size: .75rem;
        font-weight: 800;
        flex: 0 0 auto;
    }

    .session-context { min-width: 0; }
    .session-context strong { font-size: 1rem; }

    #pos-sidebar-toggle {
        width: 38px;
        height: 38px;
        display: inline-grid;
        place-items: center;
    }
</style>

<div class="d-flex align-items-center flex-wrap gap-2 mb-3">
    <button type="button" class="btn btn-outline-secondary" id="pos-sidebar-toggle" title="Show navigation" aria-label="Show navigation">
        <i class="ti ti-layout-sidebar-left-expand"></i>
    </button>
    <h1 class="h3 mb-0">{{ ($kitchenTickets ?? true) ? 'Restaurant POS' : 'POS' }}</h1>
    {{-- View Tables sits right beside the title (dine-in only) with a small gap — not shoved into the
         far corner. Same id/handler; the session bar underneath carries only live-session context. --}}
    @if(in_array('dine_in', $allowedOrderTypes, true))
        <button type="button" id="view-tables-btn" class="btn btn-dark btn-sm ms-2">
            <i class="ti ti-layout-grid me-1"></i>View Tables
        </button>
    @endif
    {{-- Flash messages inline (compact) instead of each taking its own row. --}}
    @if(session('status'))
        <span class="alert alert-success py-1 px-2 mb-0 small d-inline-flex align-items-center" role="status">{{ session('status') }}</span>
    @endif
    @if($errors->any())
        <span class="alert alert-danger py-1 px-2 mb-0 small d-inline-flex align-items-center" role="alert">{{ $errors->first() }}</span>
    @endif
    {{-- A5: the shared runtime-status slot (fixed 28px x 260px box at the row's right end; row height stays 38px). --}}
    @include('tenant.pos.partials.pos-status-slot')
</div>

{{-- Selected table-session bar — JS-managed: always in the DOM, shown when a dine-in
     session is active. Filled by applyTableSession() so switching tables needs no reload. --}}
{{-- Tables belong to dine-in. An operator who cannot run dine-in orders (the delivery counter)
     never gets the table bar at all — every JS reference to it is null-guarded. --}}
@if(in_array('dine_in', $allowedOrderTypes, true))
<div id="pos-session-bar" class="pos-card px-3 py-2 mb-3 d-flex flex-wrap align-items-center gap-2 pos-session-summary"
     style="{{ $activeMode === 'dine_in' && $tableSession ? '' : 'display:none;' }}">
    <div class="session-context {{ $tableSession ? '' : 'd-none' }}" id="pos-session-details">
        <strong>Table <span id="pos-session-table-no">{{ $tableSession?->table?->table_no }}</span></strong>
        <span class="text-muted ms-1" id="pos-session-no">{{ $tableSession?->session_no }}</span>
        &middot; <span id="pos-session-waiter">{{ $tableSession?->waiter?->name ?? 'No waiter' }}</span>
        &middot; <span id="pos-session-guests">{{ $tableSession?->guest_count }}</span> guests
        &middot; Open check <strong id="pos-session-open-check">{{ number_format((float) ($tableSession?->salesOrders?->where('status', 'held')->sum('grand_total') ?? 0), 2) }}</strong>
    </div>
    <div class="d-flex gap-2 ms-auto flex-wrap {{ $tableSession ? '' : 'd-none' }}" id="pos-session-actions">
        @can('tenant.restaurant.table-sessions.bill-preview')
            <button type="button" id="pos-session-bill-preview" class="btn btn-sm btn-outline-dark"
                    data-session-id="{{ $tableSession?->id }}">Bill Preview</button>
        @endcan
        @can('tenant.restaurant.table-sessions.bill-requested')
            <form method="POST" id="pos-session-request-bill-form" class="d-inline"
                  action="{{ $tableSession ? $posRuntime->route('tableBillRequested', ['session' => $tableSession->id]) : '#' }}"
                  style="{{ $tableSession && $tableSession->status === 'open' ? '' : 'display:none;' }}">
                @csrf
                <button class="btn btn-sm btn-info" type="submit"
                        title="Signal that the guest wants their bill. Marks this table as 'Bill Requested' so the cashier knows to prepare and close it — it does not charge anything.">Request Bill</button>
            </form>
        @endcan
    </div>
</div>
@endif

@if($heldSale)
    <div class="alert alert-warning" role="status">
        Recalling held sale: <strong>{{ $heldSale->sale_no }}</strong>
    </div>
@endif

{{-- Mode tabs --}}
<div class="mb-3">
    <div class="d-flex align-items-center flex-wrap gap-2">
        <div class="mode-tabs" id="mode-tabs-wrapper" role="tablist" aria-label="POS Modes">
            @foreach(\App\Models\Tenant\User::ORDER_TYPES as $type => $label)
                @if(in_array($type, $allowedOrderTypes, true))
                    <button type="button" class="mode-tab {{ $activeMode === $type ? 'active' : '' }}" data-mode-tab="{{ $type }}">{{ $label }}</button>
                @endif
            @endforeach
        </div>
        {{-- CUSTOMER-UX-1: one Customer entry point + a compact chip for the attached customer --}}
        <div class="ms-auto d-flex align-items-center gap-2 flex-wrap" id="pos-customer-slot">
            <div id="pos-customer-chip" class="pos-customer-chip d-none">
                <i class="ti ti-user me-1"></i>
                <strong id="chip-cust-name"></strong>
                <span id="chip-cust-phone" class="text-muted small ms-1"></span>
                <span id="chip-cust-address" class="text-muted small ms-1 d-none"></span>
                <button type="button" class="btn-close ms-2" id="chip-cust-clear" aria-label="Remove customer" style="font-size:.6rem"></button>
            </div>
            @can('tenant.reports.center.index')
                {{-- POS-REPORT-LINK: open the full Sales Report Center (today) in a WINDOW on the same
                     screen (modal + lazy iframe) — same filters/sections/Send-to-Network/Print controls.
                     Scoped server-side to the operator's terminal/order-types. --}}
                @php $reportToday = app(\App\Support\TenantClock::class)->now()->toDateString(); @endphp
                <button type="button" class="btn btn-sm btn-outline-dark me-2" id="pos-report-btn"
                        data-bs-toggle="modal" data-bs-target="#posReportModal"
                        data-report-url="{{ $posRuntime->route('reportsCenter') }}?date_from={{ $reportToday }}&date_to={{ $reportToday }}&embed=1"
                        @disabled(! $posRuntime->can('reports'))
                        title="{{ $posRuntime->can('reports') ? 'Open the Sales Report Center (today)' : $posRuntime->capabilityHint('reports') }}">
                    <i class="ti ti-file-analytics me-1"></i>Report
                </button>
            @endcan
            @can('tenant.sales-returns.create')
                {{-- POS-RETURN-LINK: open Sales Returns in a WINDOW on the same screen (modal + lazy
                     iframe), like the Report button — search a paid sale and return items without
                     leaving the POS. --}}
                <button type="button" class="btn btn-sm btn-outline-danger me-2" id="pos-return-btn"
                        data-bs-toggle="modal" data-bs-target="#posReturnModal"
                        data-return-url="{{ $posRuntime->route('salesReturnCreatePage') }}?embed=1"
                        @disabled(! $posRuntime->can('salesReturn'))
                        title="{{ $posRuntime->can('salesReturn') ? 'Create a sales return (search a paid sale)' : $posRuntime->capabilityHint('salesReturn') }}">
                    <i class="ti ti-arrow-back-up me-1"></i>Return
                </button>
            @endcan
            @can('tenant.pos.quick-report-send')
                {{-- QUICK-REPORT-SEND-1: a trusted user emails/prints/streams a WHOLE-TENANT sales report
                     (no terminal/order-type scoping) — pick sections + categories/items/waiters/order-types. --}}
                @php $quickReportDate = app(\App\Support\TenantClock::class)->currentBusinessDate(); @endphp
                <button type="button" class="btn btn-sm btn-outline-primary me-2" id="pos-quick-report-btn"
                        data-bs-toggle="modal" data-bs-target="#quickReportModal"
                        @disabled(! $posRuntime->can('quickReport'))
                        title="{{ $posRuntime->can('quickReport') ? 'Send or print a sales report (all data)' : $posRuntime->capabilityHint('quickReport') }}">
                    <i class="ti ti-send me-1"></i>Quick Report
                </button>
            @endcan
            @if($posRuntime->route('offlineCounterInstall'))
                {{-- EDGE 0.9 (owner, 21 Nov 2026): self-service Install Offline Counter — route-null gate (Cloud: permitted users of an
                     Offline Edge tenant; Edge: always null), no mode branch. --}}
                <a href="{{ $posRuntime->route('offlineCounterInstall') }}" class="btn btn-sm btn-outline-secondary me-2" id="pos-offline-counter-btn"
                   title="Set up this PC to keep selling through the Branch Server when the internet is down">
                    <i class="ti ti-device-desktop-down me-1"></i>Install Offline Counter
                </a>
            @endif
            @if($medicalCounter ?? false)
                {{-- MEDICAL-COUNTER-1: every shortcut key, one click away (Ctrl+/ or F1 too) --}}
                <button type="button" class="btn btn-sm btn-dark me-2" data-med-keys title="All shortcut keys (Ctrl+/ or F1)">
                    <i class="ti ti-keyboard me-1"></i>Shortcuts <kbd class="ms-1 bg-light text-dark">Ctrl+/</kbd>
                </button>
            @endif
            <button type="button" class="btn btn-sm btn-outline-dark" id="pos-customer-btn"
                    data-bs-toggle="modal" data-bs-target="#customerModal">
                <i class="ti ti-user-search me-1"></i>Add / Search Customer
            </button>
        </div>
    </div>
</div>

{{-- POS form --}}
<form id="pos-sale-form" method="POST" action="{{ $posRuntime->route('saleStore') }}">
    @csrf
    <input type="hidden" name="order_source"                id="pos-order-source"      value="pos">
    {{-- SALE-IDEMPOTENCY-1: one logical sale = one client_uuid (survives retry/refresh) --}}
    <input type="hidden" name="client_uuid"                 id="client_uuid"                 value="">
    <input type="hidden" name="held_sale_id"                                            value="{{ $heldSale?->id }}">
    <input type="hidden" name="restaurant_table_session_id" id="restaurant_table_session_id" value="{{ $tableSession?->id ?? $heldSale?->restaurant_table_session_id }}">
    <input type="hidden" name="restaurant_table_id"         id="restaurant_table_id"         value="{{ $heldSale?->restaurant_table_id }}">
    <input type="hidden" name="create_separate_order"       id="create_separate_order"       value="{{ request()->boolean('create_separate_order') ? '1' : '0' }}">
    <input type="hidden" name="discount_type"  id="pos-discount-type"                  value="none">
    <input type="hidden" name="discount_value" id="pos-discount-value"                 value="0">
    <input type="hidden" name="promo_code"          id="pos-promo-code"                 value="">
    <input type="hidden" name="tip_amount"          id="pos-tip-amount"                 value="0">
    <input type="hidden" name="manager_approval_id" id="pos-manager-approval-id"        value="">
    @if($medicalCounter ?? false)
        {{-- MEDICAL-COUNTER-1: "Rx: Dr … · Patient …" for a sale with a prescription medicine. --}}
        <input type="hidden" name="notes" id="med-notes" value="">
    @endif
    <div id="dynamic-pos-inputs"></div>

    <div class="pos-shell">
        {{-- LEFT: products --}}
        <section class="pos-card p-3 pos-products-panel" aria-labelledby="products_heading">
            {{-- KHATRI-UX-2: ONE compact context row — branch/terminal collapse to a summary
                 with a Change modal (they are pre-selected and rarely change); vehicle inline. --}}
            <div class="d-flex align-items-center flex-wrap gap-2 mb-2" id="order-controls-row">
                <span class="small">
                    <i class="ti ti-building-store me-1"></i><strong id="ctx-branch-name"></strong>
                    <span class="text-muted mx-1">·</span><span id="ctx-terminal-name" class="text-muted"></span>
                </span>
                <div id="pos-shift-status" class="small" style="display:none">
                    <span class="badge bg-secondary" id="pos-shift-badge"></span>
                    <span id="pos-shift-detail" class="text-muted ms-1"></span>
                    <a href="{{ $posRuntime->route('shiftOpenPage') }}" id="pos-shift-open-link" class="ms-1" style="display:none">Open shift</a>
                    {{-- EDGE 0.9 CONTINUITY: "Continuing online shift (mirrored HH:MM:SS)" — or why it was not continued. Data-driven: the
                         shift-status answer carries `continuity.banner` (only a Branch Server ever sends it); same markup on both runtimes. --}}
                    <span id="pos-continuity-banner" class="badge bg-info text-dark ms-1 text-wrap text-start" style="display:none"></span>
                </div>
                {{-- POS-REMINDER-PAUSE-1: this terminal's Reminder slips — ON, or paused until its shift
                     closes. Hidden on a terminal with no Reminder rule; the state rides on the
                     shift-status poll, so a toggle at another POS shows up here too. --}}
                <div id="pos-reminder-status" class="small" style="display:none">
                    {{-- POS-RUNTIME: the same control in the same slot on both runtimes, gated by capability reminderPause (Cloud ON;
                         Branch Server ON since D2 — its twin stamps the local shift; a runtime with it off renders this disabled + hint). --}}
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0" id="pos-reminder-toggle"
                            @disabled(! $posRuntime->can('reminderPause')) @unless($posRuntime->can('reminderPause')) title="{{ $posRuntime->capabilityHint('reminderPause') }}" @endunless></button>
                </div>
                {{-- PRINT-OFFLINE-HERE-1: is counter ki parchi printer tak pahunchegi ya nahi — print agent ki
                     zindagi se, har 10 s (laal par har 3 s). Laal = parchi isi computer se niklegi. --}}
                {{-- Shared-view contract (Edge integration, 21 Nov 2026): the SAME hidden pill skeleton in both runtimes; it is
                     shown only by the poller, which starts only where the runtime map carries printHealth (Cloud). On the
                     Branch Server printHealth is null (it prints straight to the LAN printers), so the pill stays hidden. --}}
                <div id="pos-print-health" class="small" style="display:none">
                    <span class="pos-ph-pill" id="pos-print-health-pill" role="status" aria-live="polite">
                        <span class="pos-ph-dot" aria-hidden="true"></span><span id="pos-print-health-text"></span>
                    </span>
                </div>
                <div id="no-terminal-warning" class="small text-warning-emphasis" style="display:none">
                    <i class="ti ti-alert-triangle me-1"></i>No terminal — auto receipt/KOT print is off
                </div>
                {{-- POS-TERMINAL-PIN-1: an operator pinned to his own terminal gets no way in. The
                     server pins him too (UserDataScope::assertPosSelection) — this only spares him a
                     button that would always be refused. --}}
                @can(\App\Services\Security\UserDataScope::CHANGE_TERMINAL_PERMISSION)
                <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-bs-toggle="modal" data-bs-target="#posContextModal" title="Change branch or terminal">
                    <i class="ti ti-adjustments-horizontal me-1"></i>Change
                </button>
                @endcan
                {{-- VEHICLE-NUMBER-1: drive-through capture, QUICK SALE orders only (inline). Required
                     for quick sale (guarded in JS + server); takeaway no longer captures a vehicle. --}}
                <div id="vehicle-wrap" class="align-items-center gap-1" style="display:none">
                    <label for="vehicle_number" class="form-label small mb-0">Vehicle <span class="text-danger">*</span></label>
                    <input id="vehicle_number" name="vehicle_number" class="form-control form-control-sm d-inline-block ms-1"
                           style="width:150px" maxlength="50" placeholder="e.g. LEA-1234" value="{{ $heldSale?->vehicle_number }}"
                           title="Required for quick-sale / drive-through orders — printed on KOT and receipt so staff can match the order to the car.">
                </div>
                {{-- QUICK-SALE-WAITER-1: a waiter is mandatory on quick sale (attribution). Reuses the
                     branch waiter roster; posts restaurant_waiter_id on this (the sale) form. --}}
                <div id="qs-waiter-wrap" class="align-items-center gap-1" style="display:none">
                    <label for="qs-waiter-select" class="form-label small mb-0">Waiter <span class="text-danger">*</span></label>
                    <select id="qs-waiter-select" name="restaurant_waiter_id"
                            class="form-select form-select-sm d-inline-block ms-1" style="width:170px">
                        <option value="">Select waiter…</option>
                        @foreach($waiters as $w)
                            <option value="{{ $w->id }}" @selected(($heldSale?->restaurant_waiter_id) == $w->id)>{{ $w->name }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            {{-- PRINT-OFFLINE-HERE-1: agent chup ho aur is counter ki parchiyan line mein phansi hon. --}}
            <div id="pos-print-stuck" class="alert alert-danger py-2 px-3 mb-2 d-none" role="alert">
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <i class="ti ti-printer-off fs-4"></i>
                    <div class="flex-grow-1" style="min-width:220px">
                        <strong id="pos-print-stuck-title"></strong>
                        <div class="small" id="pos-print-stuck-detail"></div>
                    </div>
                    <button type="button" class="btn btn-sm btn-danger" id="pos-print-stuck-btn">
                        <i class="ti ti-printer me-1"></i>Sab yahin print karo
                    </button>
                </div>
            </div>

            {{-- Order type is driven by the mode tabs above; keep the select for the
                 form payload + existing JS, but never show the duplicate control. --}}
            <div class="d-none">
                <select id="order_type" name="order_type">
                    <option value="dine_in"    @selected($activeMode === 'dine_in')>Dine In</option>
                    <option value="takeaway"   @selected($activeMode === 'takeaway')>Takeaway</option>
                    <option value="quick_sale" @selected($activeMode === 'quick_sale')>Quick Sale</option>
                    <option value="delivery"   @selected($activeMode === 'delivery')>Delivery</option>
                </select>
            </div>
            {{-- CUSTOMER-UX-1: customer attaches via the Add/Search Customer modal (chip near
                 the order-type tabs). Hidden fields keep the form payload + existing JS ids. --}}
            {{-- TABLE-RESERVATION-2b: a fresh dine-in session (no held sale yet) pre-attaches the customer
                 carried over from the reservation; renderChip() shows it on load. Held sale always wins. --}}
            <input type="hidden" id="customer_id" name="customer_id" value="{{ $heldSale?->customer_id ?? $tableSession?->customer_id }}">
            <input type="hidden" id="customer_name" name="customer_name" value="{{ $heldSale?->customer_name ?? $heldSale?->customer?->name ?? $tableSession?->customer_name }}">
            <input type="hidden" id="customer_phone" name="customer_phone" value="{{ $heldSale?->customer_phone ?? $heldSale?->customer?->phone ?? $tableSession?->customer_phone }}">

            {{-- Branch/terminal selects live in this modal (INSIDE the form: values still post).
                 All ids are unchanged so every existing JS hook keeps working. --}}
            <div class="modal fade" id="posContextModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" style="max-width:420px">
                    <div class="modal-content">
                        <div class="modal-header py-2">
                            <h2 class="modal-title h6 mb-0">Branch &amp; Terminal</h2>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <label for="branch_id" class="form-label small mb-1 required">Branch</label>
                            <select id="branch_id" name="branch_id" class="form-select form-select-sm mb-3" required
                                    @disabled(! $posRuntime->can('branchSelect'))
                                    @unless($posRuntime->can('branchSelect')) title="{{ $posRuntime->capabilityHint('branchSelect') }}" @endunless>
                                @foreach($branches as $branch)
                                    <option value="{{ $branch->id }}"
                                        data-allow-negative="{{ $branch->allow_negative_stock ? 1 : 0 }}"
                                        data-delivery-charge="{{ (float) ($branch->default_delivery_charge ?? 0) }}"
                                        data-charge-locked="{{ $branch->delivery_charge_locked ? 1 : 0 }}"
                                        @selected((int) $selectedBranchId === (int) $branch->id)>
                                        {{ $branch->name }}
                                    </option>
                                @endforeach
                            </select>
                            {{-- A disabled select does not post: the bound branch still reaches the form. --}}
                            @unless($posRuntime->can('branchSelect'))
                                <input type="hidden" name="branch_id" value="{{ $selectedBranchId }}">
                            @endunless
                            <label for="terminal_id" class="form-label small mb-1">Terminal</label>
                            <select id="terminal_id" name="terminal_id" class="form-select form-select-sm">
                                <option value="">No Terminal</option>
                                @foreach($terminals as $terminal)
                                    <option value="{{ $terminal->id }}" data-branch="{{ $terminal->branch_id ?? '' }}">{{ $terminal->name }} &mdash; {{ $terminal->branch?->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="modal-footer py-2">
                            <button type="button" class="btn btn-sm btn-primary" data-bs-dismiss="modal">Done</button>
                        </div>
                    </div>
                </div>
            </div>

            {{-- DELIVERY-CHANNELS-1 + POS-UX-2: channel, rider + delivery address (delivery orders only) --}}
            <div class="row g-2 mb-2" id="delivery-panel" style="display:none">
                <div class="col-md-3">
                    <label for="delivery_channel_id" class="form-label small mb-1">Delivery Channel</label>
                    <select id="delivery_channel_id" name="delivery_channel_id" class="form-select form-select-sm">
                        <option value="">Select channel</option>
                        @foreach($deliveryChannels as $channel)
                            <option value="{{ $channel->id }}" data-type="{{ $channel->type }}" @selected($heldSale?->delivery_channel_id === $channel->id)>{{ $channel->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3" id="delivery-rider-wrap" style="display:none">
                    <label for="delivery_rider_id" class="form-label small mb-1">Rider</label>
                    <select id="delivery_rider_id" name="delivery_rider_id" class="form-select form-select-sm">
                        <option value="">Select rider</option>
                        @foreach($deliveryRiders as $rider)
                            <option value="{{ $rider->id }}" data-branch="{{ $rider->branch_id ?? '' }}" @selected($heldSale?->delivery_rider_id === $rider->id)>{{ $rider->name }}{{ $rider->phone ? ' - ' . $rider->phone : '' }}</option>
                        @endforeach
                    </select>
                </div>
                {{-- KHATRI-UX-2: address is captured via the Customer modal (shown on the chip);
                     a visible duplicate input was redundant. Hidden field keeps the payload + JS id. --}}
                <input type="hidden" id="delivery_address" name="delivery_address" value="{{ $heldSale?->delivery_address }}">
                <div class="col-md-2">
                    <label for="delivery_charge_amount" class="form-label small mb-1">Delivery Charge</label>
                    <input id="delivery_charge_amount" name="delivery_charge_amount" type="number" min="0" step="1"
                           class="form-control form-control-sm" placeholder="0"
                           value="{{ (float) ($heldSale?->delivery_charge_amount ?? 0) > 0 ? $heldSale->delivery_charge_amount : '' }}">
                </div>
            </div>

            <div class="row g-2 mb-2">
                <div class="col-12">
                    <label for="pos_search" class="form-label small mb-1 visually-hidden">Barcode / Product Search</label>
                    <input id="pos_search" class="form-control form-control-lg" placeholder="{{ ($medicalCounter ?? false) ? 'Scan barcode, or type brand / salt / SKU  (F2)' : 'Scan barcode or type product name / SKU' }}">
                </div>
            </div>

            <div class="mb-3">
                <div class="category-strip" id="parent-category-strip">
                    <button type="button" class="category-pill active" data-parent-category="">All</button>
                    {{-- POS-COMBO-CATEGORY-1: the flat "Deals" pill stays only while some combos are still
                         uncategorised. Once a tenant files every deal (e.g. a real "Deals" parent with
                         Al-Faham/Midnight/Platters children), that category tree is the deals entry. --}}
                    @if(count($combosPayload) && $hasUncategorizedCombos)
                        <button type="button" class="category-pill" data-parent-category="__deals__">Deals</button>
                    @endif
                    {{-- POS-COMBO-CATEGORY-1 + HIDE-EMPTY-TABS: only pills for categories with a visible
                         product OR a combo (see $pillCategoryIds); empty tabs are skipped. --}}
                    @foreach($categories as $category)
                        @if(in_array((int) $category->id, $pillCategoryIds, true))
                        <button type="button" class="category-pill" data-parent-category="{{ $category->id }}">
                            {{ $category->name }}
                        </button>
                        @endif
                    @endforeach
                </div>
            </div>

            <div class="mb-3" id="child-category-wrap" style="display:none;">
                <div class="category-strip" id="child-category-strip"></div>
            </div>

            {{-- POS-UX-2: heading + shortcuts on one slim line --}}
            @if($medicalCounter ?? false)
                {{-- MEDICAL-COUNTER-UX-1: the list has its own column header and the keys live in the top
                     "Shortcuts" button — no second key line (owner, 20 Oct: one bar, more space). --}}
                <h2 id="products_heading" class="visually-hidden">Items</h2>
            @else
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                <h2 id="products_heading" class="h6 mb-0">Products</h2>
            </div>
            @endif
            <div class="product-grid" id="product-grid" aria-live="polite"></div>
            @if($medicalCounter ?? false)
                <div id="med-subs" aria-live="polite"></div>
            @endif
        </section>

        {{-- RIGHT: cart + payment --}}
        <aside class="cart-panel">
            <section class="pos-card p-3 cart-section" aria-labelledby="cart_heading">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <h2 id="cart_heading" class="h5 mb-0">{{ $tableSession ? 'Table Cart' : 'Cart' }}</h2>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="toggle-calc-btn" title="Calculator"><i class="ti ti-calculator"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="clear-cart-btn" title="Clear cart"><i class="ti ti-trash"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-dark" id="start-fresh-btn" title="Start another order">
                            <i class="ti ti-plus me-1"></i><span id="start-fresh-label">New Order</span>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="new-sale-btn"
                                title="Start a completely new sale. Any open table check stays on its table and can be recalled later.">
                            <i class="ti ti-file-plus me-1"></i>New Sale
                        </button>
                    </div>
                </div>
                @if($tableSession)
                    <div class="alert alert-light border small mb-2">
                        Table <strong>{{ $tableSession->table?->table_no }}</strong>
                        &middot; {{ $tableSession->guest_count }} guests
                        &middot; {{ $tableSession->waiter?->name ?? 'No waiter' }}
                    </div>
                @endif
                <div class="cart-items" id="cart-items">
                    <p class="text-muted mb-0"><i class="ti ti-scan me-1"></i>No items yet. Scan a barcode or search for a product.</p>
                </div>
                @if($medicalCounter ?? false)
                    {{-- MEDICAL-COUNTER-1: shown while a medicine that needs a prescription is in the cart.
                         Doctor and patient go on the bill's notes; the sale waits for "Prescription seen".
                         MEDICAL-COUNTER-RX-POPUP-1 (owner, 20 Oct): asked in a popup when such a medicine is added —
                         Enter / Enter saves, no mouse; here only one line says what was entered. --}}
                    <div id="med-rx-box" class="border rounded px-2 py-1 mt-1" style="display:none;background:#fff6f5;border-color:#f5c6c2 !important">
                        <div class="d-flex gap-1 align-items-center">
                            <span class="med-chip med-rx flex-shrink-0" id="med-rx-title" title="Prescription">Rx</span>
                            <span class="small text-truncate flex-grow-1" id="med-rx-summary">Prescription not seen yet</span>
                            <button type="button" class="btn btn-sm btn-outline-danger text-nowrap" id="med-rx-open" aria-pressed="false" title="Prescription (Ctrl+Q)">Seen? <kbd class="ms-1">Ctrl+Q</kbd></button>
                        </div>
                    </div>

                    {{-- MEDICAL-COUNTER-RX-POPUP-1: Doctor → Enter → Patient → Enter = seen and saved; Ctrl+Enter saves; Esc = later. --}}
                    <div class="modal fade" id="medRxModal" tabindex="-1" aria-labelledby="medRxModalLabel" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header py-2">
                                    <h2 class="modal-title h5" id="medRxModalLabel"><span class="med-chip med-rx me-1">Rx</span> Prescription</h2>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" tabindex="-1"></button>
                                </div>
                                <div class="modal-body">
                                    <p class="small mb-3" id="med-rx-list"></p>
                                    <label for="med-rx-doctor" class="form-label small mb-1">Doctor</label>
                                    <input type="text" class="form-control mb-2" id="med-rx-doctor" maxlength="80" autocomplete="off">
                                    <label for="med-rx-patient" class="form-label small mb-1">Patient</label>
                                    <input type="text" class="form-control" id="med-rx-patient" maxlength="80" autocomplete="off">
                                    <p class="small text-muted mt-2 mb-0"><kbd>Enter</kbd> next box, then save · <kbd>Ctrl</kbd>+<kbd>Enter</kbd> save · <kbd>Esc</kbd> later</p>
                                </div>
                                <div class="modal-footer py-2">
                                    {{-- Tab goes Doctor → Patient → Seen only; Esc is "later" --}}
                                    <button type="button" class="btn btn-light" data-bs-dismiss="modal" tabindex="-1">Later (Esc)</button>
                                    <button type="button" class="btn btn-success" id="med-rx-seen">✓ Prescription seen (Enter)</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- MEDICAL-COUNTER-1: every shortcut key on one page (Ctrl+/ or F1, or the Shortcuts button). --}}
                    <div class="modal fade" id="medKeysModal" tabindex="-1" aria-labelledby="medKeysModalLabel" aria-hidden="true">
                        <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
                            <div class="modal-content">
                                <div class="modal-header py-2">
                                    <h2 class="modal-title h5" id="medKeysModalLabel"><i class="ti ti-keyboard me-2"></i>Shortcut keys</h2>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="row g-4 small">
                                        <div class="col-md-6">
                                            <h3 class="h6">Find &amp; add</h3>
                                            <table class="table table-sm mb-3"><tbody>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>F</kbd> or <kbd>F2</kbd></td><td>Go to the scan box</td></tr>
                                                <tr><td><kbd>↑</kbd> <kbd>↓</kbd></td><td>Choose in the list</td></tr>
                                                <tr><td><kbd>Enter</kbd></td><td>Add the chosen item (the cursor goes to its Strip box)</td></tr>
                                                <tr><td><kbd>Esc</kbd></td><td>Empty the scan box</td></tr>
                                                <tr><td><kbd>Tab</kbd></td><td>From the scan box into the cart</td></tr>
                                                <tr><td>Scan a bill (BL…)</td><td>A bill held at another counter comes up here to be paid</td></tr>
                                            </tbody></table>
                                            <h3 class="h6">Cart</h3>
                                            <table class="table table-sm mb-0"><tbody>
                                                <tr><td><kbd>Enter</kbd></td><td>Next box (Box → Strip → Tablet), then back to scan</td></tr>
                                                <tr><td><kbd>Tab</kbd> / <kbd>Shift</kbd>+<kbd>Tab</kbd></td><td>Next / previous box — only the scan box and the cart</td></tr>
                                                <tr><td><kbd>↑</kbd> <kbd>↓</kbd></td><td>Same box on the row above / below</td></tr>
                                                <tr><td><kbd>+</kbd> <kbd>−</kbd></td><td>One more / one less (in the scan box: the last item)</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>Del</kbd></td><td>Remove the item (in the scan box: the last one)</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>E</kbd> or <kbd>F6</kbd></td><td>Change the batch (expiry): <kbd>←</kbd> <kbd>→</kbd> choose, <kbd>Enter</kbd> takes it, <kbd>Esc</kbd> closes</td></tr>
                                                <tr><td><kbd>Esc</kbd></td><td>Back to the scan box</td></tr>
                                            </tbody></table>
                                        </div>
                                        <div class="col-md-6">
                                            <h3 class="h6">Bill</h3>
                                            <table class="table table-sm mb-3"><tbody>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>Enter</kbd></td><td>Pay now (exact cash) and print</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>P</kbd> or <kbd>F10</kbd></td><td>Review &amp; Pay window</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>S</kbd> or <kbd>F4</kbd></td><td>Hold sale</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>S</kbd> or <kbd>F7</kbd></td><td>Save as draft</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>H</kbd> or <kbd>F5</kbd></td><td>Held orders — recall (Ctrl+L too)</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>D</kbd> or <kbd>F8</kbd></td><td>Discount</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>B</kbd> or <kbd>F9</kbd></td><td>Bill preview</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>U</kbd> or <kbd>F3</kbd></td><td>Customer</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>Q</kbd></td><td>Prescription — doctor, patient, “Seen”</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>M</kbd></td><td>Calculator</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Alt</kbd>+<kbd>N</kbd></td><td>New sale</td></tr>
                                            </tbody></table>
                                            <h3 class="h6">Review &amp; Pay window</h3>
                                            <table class="table table-sm mb-3"><tbody>
                                                <tr><td><kbd>Enter</kbd> (in Tendered)</td><td>Complete sale — <kbd>F10</kbd> or <kbd>Ctrl</kbd>+<kbd>Enter</kbd> too</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>D</kbd></td><td>Go to the discount</td></tr>
                                                <tr><td class="text-nowrap"><kbd>Ctrl</kbd>+<kbd>B</kbd></td><td>Preview the bill</td></tr>
                                                <tr><td><kbd>Esc</kbd></td><td>Back</td></tr>
                                            </tbody></table>
                                            <h3 class="h6">Held orders window</h3>
                                            <table class="table table-sm mb-3"><tbody>
                                                <tr><td>Type / scan</td><td>Bill no, its barcode (BL…), customer or item</td></tr>
                                                <tr><td><kbd>↑</kbd> <kbd>↓</kbd> <kbd>Enter</kbd></td><td>Choose and bring it back</td></tr>
                                            </tbody></table>
                                            <h3 class="h6">Prescription (Rx) popup</h3>
                                            <p class="mb-3">Opens by itself when a medicine marked Rx is added (and at Review &amp; Pay if not seen yet). <kbd>Enter</kbd> Doctor → Patient → saves “Seen”; <kbd>Ctrl</kbd>+<kbd>Enter</kbd> saves; <kbd>Esc</kbd> later. Open it again: <kbd>Ctrl</kbd>+<kbd>Q</kbd>.</p>
                                            <h3 class="h6">Popups</h3>
                                            <p class="mb-0"><kbd>Enter</kbd> = OK. The cursor then goes back to the box you were in.</p>
                                        </div>
                                    </div>
                                </div>
                                <div class="modal-footer py-2"><span class="text-muted small me-auto">Open this list any time: <kbd>Ctrl</kbd>+<kbd>/</kbd> or <kbd>F1</kbd></span><button type="button" class="btn btn-dark" data-bs-dismiss="modal">Close (Esc)</button></div>
                            </div>
                        </div>
                    </div>
                @endif
            </section>

            {{-- Charge bar: always-visible total + opens the Payment modal (payment moved to a modal for space) --}}
            <div class="pos-card pos-charge-bar">
                <div class="flex-shrink-0">
                    <div class="text-muted small">Total</div>
                    <div class="pos-charge-amt" id="pos-charge-total">0.00</div>
                </div>
                {{-- Review & Pay opens the payment modal for EVERYONE (a restricted operator can still
                     apply a discount / promo and review the bill there). Taking the payment is gated
                     separately on the Complete Sale button below (tenant.pos.store). --}}
                <button type="button" class="btn btn-primary btn-lg flex-grow-1" id="review-pay-btn">
                    <i class="ti ti-cash-register me-1"></i>{{ $tableSession ? 'Close & Pay Bill' : 'Review & Pay' }}
                </button>
            </div>

            <section class="pos-card p-3 payment-section" id="calculator-panel" style="display:none;" aria-labelledby="calculator_heading">
                <h2 id="calculator_heading" class="h6 mb-2">Touch Keypad / Calculator</h2>
                <input id="calc-display" class="form-control mb-2" readonly>
                <div class="keypad">
                    @foreach(['7','8','9','/','4','5','6','*','1','2','3','-','0','.','C','+'] as $key)
                        <button type="button" data-key="{{ $key }}">{{ $key }}</button>
                    @endforeach
                    <button type="button" data-key="=" class="btn btn-dark" style="grid-column: span 4;">=</button>
                </div>
            </section>

            {{-- Recalled order indicator --}}
            <div id="recalled-order-bar" class="rounded-3 mb-2 px-3 py-2 d-flex align-items-center justify-content-between gap-2"
                 style="display:none;background:#fff3cd;border:1px solid #ffc107;">
                <div class="small fw-semibold text-warning-emphasis">
                    <i class="ti ti-lock me-1"></i>Recalled: <span id="recalled-order-no">—</span>
                    <span id="pos-draft-badge" class="badge bg-secondary ms-1" style="display:none;">DRAFT</span>
                </div>
                <div class="d-flex gap-1">
                    <button type="button" class="btn btn-sm btn-warning py-0 px-2" id="edit-order-btn"
                            style="font-size:.73rem;white-space:nowrap"
                            data-bs-toggle="modal" data-bs-target="#changeOrderModal"
                            disabled>
                        <i class="ti ti-settings me-1"></i>Edit Order
                    </button>
                </div>
            </div>

            <div class="d-grid gap-2 pos-actions">
                <div class="row g-2">
                    <div class="col">
                        <button type="button" class="btn btn-warning btn-lg w-100 text-dark fw-semibold" id="hold-sale-btn">
                            {{ $tableSession ? 'Save Order' : 'Hold Sale' }}
                        </button>
                    </div>
                    <div class="col-auto">
                        {{-- POS-DRAFT-1: small button beside Hold — parks the order WITHOUT sending the KOT
                             (recall/edit/preview/cancel identical; a later Hold prints the KOT + clears draft). --}}
                        <button type="button" class="btn btn-outline-warning btn-lg px-3 fw-semibold text-dark" id="save-draft-btn"
                                title="Save as Draft — parks the order without sending the KOT to the kitchen">
                            <i class="ti ti-file-pencil me-1"></i>Draft
                        </button>
                    </div>
                    <div class="col-auto">
                        <button type="button" class="btn btn-outline-secondary btn-lg px-3" id="held-orders-btn"
                                title="Held Orders (Ctrl+L)">
                            <i class="ti ti-layout-list"></i>
                        </button>
                    </div>
                    {{-- ONLINE-ORDERING-1: website orders (bell + badge). Only on a plan with Online Ordering;
                         stays hidden until this counter is routed for website orders or one is waiting.
                         CANONICAL MERGE (D8): the inbox is the Cloud capability `websiteOrders` (owner D4: a website order needs the
                         Cloud). The Online POS draws it for a plan with Online Ordering; a runtime without the capability draws the
                         SAME slot disabled with the runtime hint (identical geometry — the slot stays hidden until routed). --}}
                    @php
                        $websiteOrdersSlot = $posRuntime->can('websiteOrders') ? \App\Support\OnlineOrdering::enabledForTenant() : true;
                    @endphp
                    @if($websiteOrdersSlot)
                    <div class="col-auto" hidden>
                        <button type="button" class="btn btn-outline-danger btn-lg px-3 position-relative" id="web-orders-btn"
                                @disabled(! $posRuntime->can('websiteOrders')) title="{{ $posRuntime->can('websiteOrders') ? 'Website orders' : $posRuntime->capabilityHint('websiteOrders') }}">
                            <i class="ti ti-world-www"></i>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" id="web-orders-badge" hidden>0</span>
                        </button>
                    </div>
                    @endif
                </div>
                <div class="row g-2">
                    <div class="col">
                        <button type="button" class="btn btn-outline-secondary btn-lg w-100" id="bill-preview-btn"
                                title="Show / print the current bill (preview — not a tax receipt)">
                            <i class="ti ti-file-text me-1"></i>Bill / Preview
                        </button>
                    </div>
                    <div class="col">
                        <button type="button" class="btn btn-outline-secondary btn-lg w-100" id="completed-orders-btn"
                                title="Recent completed orders — reprint receipt / KOT">
                            <i class="ti ti-receipt-2 me-1"></i>Recent Orders
                        </button>
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col">
                        <button type="button" class="btn btn-outline-danger btn-lg w-100" id="cancel-order-btn">Cancel Order</button>
                    </div>
                    <div class="col" id="split-bill-wrap" style="display:none">
                        <button type="button" class="btn btn-outline-info btn-lg w-100" id="split-bill-link">Split Bill</button>
                    </div>
                    <div class="col-auto">
                        <button type="button" class="btn btn-outline-secondary btn-lg px-3" id="last-print-btn"
                                title="Print history">
                            <i class="ti ti-printer"></i>
                        </button>
                    </div>
                </div>
            </div>
        </aside>
    </div>

    {{-- Payment modal (opened by "Review & Pay"). Kept inside #pos-sale-form; all IDs
         preserved so the existing POS JS reads values by id regardless of location. --}}
    <div class="modal fade" id="paymentModal" tabindex="-1" aria-labelledby="paymentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable" style="max-width: min(92vw, 1320px)">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="paymentModalLabel"><span id="payment_heading">Payment</span></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-4">
                        {{-- LEFT: payment inputs --}}
                        <div class="col-lg-7">
                            <div class="row g-3">
                                <div class="col-sm-6">
                                    <label for="payment_method_id" class="form-label required">Payment Method</label>
                                    <select id="payment_method_id" class="form-select" required>
                                        @foreach($paymentMethods as $method)
                                            <option value="{{ $method->id }}" data-type="{{ $method->method_type }}" @selected($method->method_type === 'cash') @disabled(! $posRuntime->can('nonCashTender') && $method->method_type !== 'cash')>{{ $method->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-sm-6">
                                    <label for="tendered_amount" class="form-label">Tendered Amount</label>
                                    <input id="tendered_amount" type="number" step="0.01" min="0" class="form-control form-control-lg">
                                    <div class="d-flex gap-1 flex-wrap mt-1" id="quick-cash-buttons"></div>
                                </div>
                                <div class="col-12">
                                    <label for="transaction_ref" class="form-label">Reference / Card / Bank</label>
                                    <input id="transaction_ref" class="form-control" placeholder="Optional reference">
                                </div>
                                <div class="col-12">
                                    {{-- Promo Code Input --}}
                                    <div class="d-flex gap-1" id="promo-row">
                                        <input type="text" id="promo-code-input" class="form-control form-control-sm" placeholder="Promo code" style="text-transform:uppercase">
                                        <button type="button" class="btn btn-sm btn-outline-primary px-2" id="apply-promo-btn">Apply</button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary px-2 d-none" id="remove-promo-btn">✕</button>
                                    </div>
                                    <div id="promo-feedback" class="small mt-1"></div>
                                </div>
                                <div class="col-12">
                                    <div class="border rounded p-2" id="manual-discount-panel">
                                        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                                            <span class="fw-semibold small"><i class="ti ti-discount-2 me-1"></i>Manual Discount</span>
                                            <button type="button" class="btn btn-sm btn-outline-danger d-none" id="remove-discount-btn">
                                                <i class="ti ti-x me-1"></i>Remove
                                            </button>
                                        </div>
                                        <div class="row g-2">
                                            <div class="col-sm-4">
                                                <select id="manual-discount-type" class="form-select form-select-sm" aria-label="Discount type">
                                                    <option value="fixed">Fixed amount</option>
                                                    <option value="percent">Percentage</option>
                                                </select>
                                            </div>
                                            <div class="col-sm-4">
                                                <div class="input-group input-group-sm">
                                                    <span class="input-group-text" id="manual-discount-prefix">Rs</span>
                                                    <input id="manual-discount-value" type="number" min="0" step="0.01" class="form-control" placeholder="0.00">
                                                    <span class="input-group-text d-none" id="manual-discount-suffix">%</span>
                                                </div>
                                            </div>
                                            <div class="col-sm-4 d-grid">
                                                <button type="button" class="btn btn-sm btn-outline-primary" id="apply-discount-btn">
                                                    <i class="ti ti-check me-1"></i>Apply Discount
                                                </button>
                                            </div>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center gap-2 mt-2 d-none" id="short-tender-row">
                                            <span class="small text-danger" id="short-tender-message"></span>
                                            <button type="button" class="btn btn-sm btn-outline-warning" id="discount-shortfall-btn">Discount balance</button>
                                        </div>
                                        <div class="small mt-2" id="manual-discount-feedback"></div>
                                    </div>
                                </div>
                                <div class="col-12">
                                    {{-- Tip Buttons --}}
                                    <div class="d-flex gap-1 flex-wrap">
                                        <span class="small text-muted me-1 align-self-center">Tip:</span>
                                        <button type="button" class="btn btn-xs btn-outline-secondary tip-btn" @disabled(! $posRuntime->can('tipOnPaidSale')) data-tip-type="percent" data-tip-value="0">No Tip</button>
                                        <button type="button" class="btn btn-xs btn-outline-secondary tip-btn" @disabled(! $posRuntime->can('tipOnPaidSale')) data-tip-type="percent" data-tip-value="5">5%</button>
                                        <button type="button" class="btn btn-xs btn-outline-secondary tip-btn" @disabled(! $posRuntime->can('tipOnPaidSale')) data-tip-type="percent" data-tip-value="10">10%</button>
                                        <button type="button" class="btn btn-xs btn-outline-secondary tip-btn" @disabled(! $posRuntime->can('tipOnPaidSale')) data-tip-type="custom">Custom</button>
                                    </div>
                                </div>
                                {{-- Printing panel: live status + temporary (this-device) auto-print overrides --}}
                                <div class="col-12">
                                    <div class="border rounded p-2" id="print-pref-panel">
                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                            <span class="fw-semibold small"><i class="ti ti-printer me-1"></i>Printing</span>
                                            <span class="text-muted small" id="print-terminal-label">No terminal</span>
                                        </div>
                                        <div class="form-check form-switch mb-1">
                                            <input class="form-check-input" type="checkbox" id="auto-kot-toggle">
                                            <label class="form-check-label small" for="auto-kot-toggle">
                                                Auto-print Kitchen Ticket (KOT)
                                                <span class="text-muted d-block" id="kot-status-hint">—</span>
                                            </label>
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="auto-receipt-toggle">
                                            <label class="form-check-label small" for="auto-receipt-toggle">
                                                Auto-print Receipt
                                                <span class="text-muted d-block" id="receipt-status-hint">—</span>
                                            </label>
                                        </div>
                                        <div class="small text-muted mt-2">
                                            Reminder follows every accepted KOT round. Additional rounds use each printer's Auto/Ask setting.
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- RIGHT: totals summary --}}
                        <div class="col-lg-5">
                            <div class="border rounded p-3 bg-light h-100">
                                <div class="pos-total-line"><span>Subtotal</span><strong id="subtotal-view">0.00</strong></div>
                                <div class="pos-total-line d-none" id="promo-discount-row"><span id="promo-discount-label">Promo</span><strong id="promo-discount-view" class="text-success">−0.00</strong></div>
                                <div class="pos-total-line"><span>Discount</span><strong id="discount-view">0.00</strong></div>
                                <div class="pos-total-line"><span>Tax</span><strong id="tax-view">0.00</strong></div>
                                <div class="pos-total-line d-none" id="service-charge-row"><span>Service Charge</span><strong id="service-charge-view">0.00</strong></div>
                                <div class="pos-total-line d-none" id="tip-row"><span>Tip</span><strong id="tip-view">0.00</strong></div>
                                {{-- DELIVERY-CHARGE display (client 2026-08-11): visible on screen, in the
                                     bill preview and on the printed bill whenever it is charged. --}}
                                <div class="pos-total-line d-none" id="delivery-charge-row"><span>Delivery Charge</span><strong id="delivery-charge-view">0.00</strong></div>
                                <hr>
                                <div class="pos-total-line">
                                    <span class="pos-grand-total">Total</span>
                                    <strong class="pos-grand-total" id="grand-total-view">0.00</strong>
                                </div>
                                <div class="pos-total-line"><span>Change</span><strong id="change-view">0.00</strong></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Back</button>
                    {{-- Taking payment is gated on tenant.pos.store. A restricted operator (Kashif Floor
                         terminal) may open this modal to apply a discount/promo and Preview Bill, but the
                         Complete Sale button is hidden — they Hold the order (discount kept) and a counter
                         with the permission recalls & closes it. The server enforces the same on POST /pos. --}}
                    @can('tenant.pos.store')
                    <button type="button" class="btn btn-primary btn-lg flex-grow-1" id="complete-sale-btn">
                        {{ $tableSession ? 'Close & Pay Table Bill' : 'Complete Sale' }}
                    </button>
                    @else
                    <span class="text-muted small flex-grow-1 text-center px-2">
                        <i class="ti ti-info-circle me-1"></i>Apply the discount, then <strong>Hold</strong> — a counter will close the bill.
                    </span>
                    @endcan
                    {{-- Preview the FULL running bill (discount + tax + service charge + tip) exactly as
                         Close & Pay will charge — for showing / printing to the customer before paying.
                         Kept on the far right with a gap. --}}
                    <button type="button" class="btn btn-outline-primary btn-lg ms-2" id="payment-bill-preview-btn">
                        <i class="ti ti-file-invoice me-1"></i>Preview Bill
                    </button>
                </div>
            </div>
        </div>
    </div>
</form>

{{-- Open Table Modal --}}
<div class="modal fade" id="tableWorkspaceModal" tabindex="-1" aria-labelledby="tableWorkspaceModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl table-workspace-dialog modal-fullscreen-lg-down modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title h5 mb-0" id="tableWorkspaceModalLabel">Table Workspace</h2>
                    <p class="text-muted small mb-0">Open, continue and manage active table checks without leaving POS.</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body table-workspace-panel">
                <div class="table-workspace-toolbar d-flex align-items-center justify-content-between gap-2 pb-3">
                    <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="table-workspace-back">
                        <i class="ti ti-arrow-left me-1"></i>Tables
                    </button>
                    <div class="ms-auto d-flex gap-2">
                        @can('tenant.restaurant.floors.index')
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-management-url="{{ $posRuntime->route('manageFloors') . '?embed=1' }}"
                                    @disabled(! $posRuntime->can('manageFloorsTables')) @unless($posRuntime->can('manageFloorsTables')) title="{{ $posRuntime->capabilityHint('manageFloorsTables') }}" @endunless>
                                <i class="ti ti-layers me-1"></i>Manage Floors
                            </button>
                        @endcan
                        @can('tenant.restaurant.tables.index')
                            <button type="button" class="btn btn-sm btn-outline-secondary"
                                    data-management-url="{{ $posRuntime->route('manageTables') . '?branch_id=' . $selectedBranchId . '&embed=1' }}"
                                    @disabled(! $posRuntime->can('manageFloorsTables')) @unless($posRuntime->can('manageFloorsTables')) title="{{ $posRuntime->capabilityHint('manageFloorsTables') }}" @endunless>
                                <i class="ti ti-settings me-1"></i>Manage Tables
                            </button>
                        @endcan
                    </div>
                </div>

                <section class="table-workspace-view" id="table-workspace-board">
                    <div id="table-board-body" data-board-url="{{ $posRuntime->route('tableBoardHtml') }}">
                        @include('tenant.pos.partials.table-board')
                    </div>
                </section>

                <section class="table-workspace-view" id="table-workspace-open" hidden>
                    <form id="open-table-form" method="POST" action="#" class="row g-3 mx-auto" style="max-width:780px">
                        @csrf
                        {{-- SHIFT-POS-INTEGRATION-CLOSURE-1: the table binds to the POS-selected terminal's
                             open shift; synced from #terminal_id on submit. --}}
                        <input type="hidden" name="terminal_id" id="open-table-terminal-id">
                        <div class="col-12"><h3 class="h5 mb-0">Open Table <span id="open-table-no">-</span></h3></div>
                <div class="col-12">
                    <label for="restaurant_waiter_id" class="form-label">Waiter</label>
                    <select id="restaurant_waiter_id" name="restaurant_waiter_id" class="form-select visually-hidden">
                        <option value="">No Waiter</option>
                        @foreach($waiters as $waiter)
                            <option value="{{ $waiter->id }}">{{ $waiter->name }}</option>
                        @endforeach
                    </select>
                    @if($waiters->isNotEmpty())
                        <div class="waiter-roster" id="waiter-roster" role="listbox" aria-label="Waiter selection">
                            @foreach($waiters as $waiter)
                                @php $initials = collect(explode(' ', $waiter->name))->filter()->map(fn ($part) => strtoupper(substr($part, 0, 1)))->take(2)->implode(''); @endphp
                                <button type="button" class="waiter-choice" data-waiter-choice="{{ $waiter->id }}" role="option" aria-selected="false">
                                    <span class="waiter-initials">{{ $initials }}</span>
                                    <span class="fw-semibold small">{{ $waiter->name }}</span>
                                </button>
                            @endforeach
                        </div>
                    @else
                        <div class="alert alert-light border mb-0 small">No active waiters are assigned to this branch.</div>
                    @endif
                </div>
                <div class="col-12">
                    <label for="guest_count" class="form-label required">Guests</label>
                    <input id="guest_count" type="number" min="1" max="100" name="guest_count" value="1" class="form-control" required>
                </div>
                <div class="col-12">
                    <label for="table_notes" class="form-label">Notes</label>
                    <input id="table_notes" name="notes" class="form-control">
                </div>
                        <div class="col-12 d-flex justify-content-end gap-2">
                            <button class="btn btn-light" type="button" data-table-workspace-home>Cancel</button>
                            <button class="btn btn-success" type="submit" id="open-table-submit">Open Table</button>
                        </div>
                    </form>
                </section>

                <section class="table-workspace-view" id="table-workspace-held" hidden>
                    <div id="table-workspace-held-body"></div>
                </section>
                <section class="table-workspace-view" id="table-workspace-move" hidden>
                    <div id="table-workspace-move-body"></div>
                </section>
                <section class="table-workspace-view" id="table-workspace-split" hidden>
                    <div id="table-workspace-split-body"></div>
                </section>
                <section class="table-workspace-view" id="table-workspace-manage" hidden>
                    <iframe id="table-management-frame" title="Table management" class="w-100 border-0" style="min-height:620px"></iframe>
                </section>
            </div>
        </div>
    </div>
</div>

{{-- One preview shell; live cart and authoritative table session remain separate data sources. --}}
<div class="modal fade" id="billPreviewModal" tabindex="-1" aria-labelledby="billPreviewModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="billPreviewModalLabel">Bill Preview</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="bill-preview-modal-body"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-outline-primary" id="send-network-receipt-btn"
                        title="Send this order's receipt to the network printer (via the Print Agent).">
                    <i class="ti ti-broadcast me-1"></i>Send to network
                </button>
                <button type="button" class="btn btn-primary" id="print-bill-preview-btn"
                        title="Open your browser print dialog to print on the printer attached to this screen.">
                    <i class="ti ti-printer me-1"></i>Print here
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="splitBillModal" tabindex="-1" aria-labelledby="splitBillModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-fullscreen-lg-down modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="splitBillModalLabel">Split Bill</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0" id="split-bill-modal-body"></div>
        </div>
    </div>
</div>

{{-- Held Sales Modal --}}
<div class="modal fade" id="heldSalesModal" tabindex="-1" aria-labelledby="heldSalesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="heldSalesModalLabel">
                    <i class="ti ti-layout-list me-2"></i>Held Orders
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            {{-- ORDER-TYPE-SCOPE-1: quick filter, only the types THIS user may run --}}
            @if(count($allowedOrderTypes) > 1)
            <div class="px-3 pt-2 d-flex gap-1 flex-wrap" id="held-type-filters">
                <button type="button" class="btn btn-sm btn-dark" data-held-type="">All</button>
                @foreach(\App\Models\Tenant\User::ORDER_TYPES as $type => $label)
                    @if(in_array($type, $allowedOrderTypes, true))
                        <button type="button" class="btn btn-sm btn-outline-dark" data-held-type="{{ $type }}">{{ $label }}</button>
                    @endif
                @endforeach
            </div>
            @endif
            @if($medicalCounter ?? false)
                {{-- MEDICAL-COUNTER-1: find a held bill — scan its barcode (BL…) or type its number / customer / item. --}}
                <div class="px-3 pt-2">
                    <input type="text" class="form-control" id="med-held-search" autocomplete="off"
                           placeholder="Scan the bill's barcode, or type bill no / customer / item — ↑ ↓ choose, Enter brings it back"
                           aria-label="Find a held bill">
                </div>
            @endif
            <div class="modal-body p-0" id="held-sales-modal-body">
                <div class="text-center py-5">
                    <div class="spinner-border text-secondary" role="status"></div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Completed Orders Modal — recent paid sales, reprint receipt/KOT/view --}}
<div class="modal fade" id="completedOrdersModal" tabindex="-1" aria-labelledby="completedOrdersModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="completedOrdersModalLabel">
                    <i class="ti ti-receipt-2 me-2"></i>Recent Orders
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            @if(count($allowedOrderTypes) > 1)
            <div class="px-3 pt-2 d-flex gap-1 flex-wrap" id="recent-type-filters">
                <button type="button" class="btn btn-sm btn-dark" data-recent-type="">All</button>
                @foreach(\App\Models\Tenant\User::ORDER_TYPES as $type => $label)
                    @if(in_array($type, $allowedOrderTypes, true))
                        <button type="button" class="btn btn-sm btn-outline-dark" data-recent-type="{{ $type }}">{{ $label }}</button>
                    @endif
                @endforeach
            </div>
            @endif
            <div class="modal-body p-0" id="completed-orders-modal-body">
                <div class="text-center py-5">
                    <div class="spinner-border text-secondary" role="status"></div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- HELD-SALE-DEAD-SESSION-1 / P5 — anaath bill ka nikaas.
     Cashier ne aisa bill recall kiya jis ki table session band ho chuki hai. Pay ka raasta band
     session qabool nahi karta, is liye yahin faisla lena parta hai: wohi table dobara kholein, ya
     koi KHALI table chunein. Picker me sirf khali tables hain — occupied par bhejna do alag
     customers ka bill ek check me mila deta hai. --}}
@if (! empty($deadSession))
<div class="modal fade" id="deadSessionModal" tabindex="-1" data-bs-backdrop="static"
     aria-labelledby="deadSessionModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="deadSessionModalLabel">
                    <i class="ti ti-alert-triangle me-2 text-warning"></i>This table is closed
                </h5>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <div class="fw-semibold fs-5">
                        Table {{ $deadSession['table_no'] ?? '—' }}
                    </div>
                    <div class="text-muted small">
                        @if (! empty($deadSession['closed_by']))
                            Closed by <strong>{{ $deadSession['closed_by'] }}</strong>
                        @endif
                        @if (! empty($deadSession['closed_at']))
                            &middot; {{ $deadSession['closed_at'] }}
                        @endif
                    </div>
                </div>

                <div class="d-flex justify-content-between border-top border-bottom py-2 mb-3">
                    <span class="text-muted">{{ $deadSession['sale_no'] }}</span>
                    <span class="fw-bold">Rs {{ number_format($deadSession['total'], 2) }}</span>
                </div>

                <div class="alert alert-secondary py-2 px-3 small mb-3">
                    The kitchen ticket already printed with the old table
                    ({{ $deadSession['table_no'] ?? '—' }}). Moving this bill does <strong>not</strong>
                    reprint it — the food is already made.
                </div>

                <div class="d-grid gap-2">
                    @if (! empty($deadSession['can_reopen']) && ! empty($deadSession['table_id']))
                        <button type="button" class="btn btn-primary" id="dead-reopen"
                                data-table-id="{{ $deadSession['table_id'] }}">
                            <i class="ti ti-rotate me-1"></i>
                            Reopen table {{ $deadSession['table_no'] }}
                        </button>
                    @else
                        <div class="alert alert-warning py-2 px-3 small mb-0">
                            Table {{ $deadSession['table_no'] ?? '—' }} has new guests on it now, so this
                            bill cannot go back there. Pick a free table below.
                        </div>
                    @endif

                    <div class="input-group">
                        <select class="form-select" id="dead-table-pick">
                            <option value="" selected disabled hidden>— Pick a free table —</option>
                            @foreach ($floors as $floor)
                                @php $freeOnes = $floor->tables->filter(fn ($t) => ! $t->openSession); @endphp
                                @if ($freeOnes->isNotEmpty())
                                    <optgroup label="{{ $floor->name }}">
                                        @foreach ($freeOnes as $t)
                                            <option value="{{ $t->id }}">Table {{ $t->table_no }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            @endforeach
                        </select>
                        <button class="btn btn-outline-primary" type="button" id="dead-move">Move here</button>
                    </div>

                    <button type="button" class="btn btn-link text-muted" data-bs-dismiss="modal">Not now</button>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
    var info = @json($deadSession);
    var el   = document.getElementById('deadSessionModal');
    if (! info || ! el || ! window.bootstrap) { return; }

    bootstrap.Modal.getOrCreateInstance(el).show();

    function terminalId() {
        var sel = document.getElementById('terminal_id') || document.querySelector('[name="terminal_id"]');
        return sel ? sel.value : '';
    }

    function move(tableId, btn) {
        if (! tableId) { return; }
        if (btn) { btn.disabled = true; }

        fetch(POS.route('heldReattach', { sale: info.sale_id }), {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify({ restaurant_table_id: tableId, terminal_id: terminalId() }),
        })
        .then(function (r) { return r.json().then(function (b) { return { ok: r.ok, body: b }; }); })
        .then(function (res) {
            if (! res.ok) {
                // Server ka faisla hi aakhri hai: ho sakta hai is lamhe tak wo table le li gayi ho.
                var msg = (res.body && (res.body.message
                    || (res.body.errors && Object.values(res.body.errors).flat().join(' ')))) || 'Could not move the bill.';
                if (btn) { btn.disabled = false; }
                if (window.Swal) { Swal.fire({ icon: 'error', title: 'Cannot move', text: msg }); }
                else { alert(msg); }
                return;
            }
            // Us table par dobara load karo — ab bill zinda session par hai aur pay ho sakta hai.
            window.location = POS.route('posIndex') + '?held_sale_id=' + info.sale_id
                + '&table_session_id=' + res.body.restaurant_table_session_id
                + '&mode=dine_in&branch_id={{ $selectedBranchId }}';
        })
        .catch(function () {
            if (btn) { btn.disabled = false; }
            alert('Network error — could not move the bill.');
        });
    }

    var reopen = document.getElementById('dead-reopen');
    if (reopen) {
        reopen.addEventListener('click', function () { move(reopen.dataset.tableId, reopen); });
    }

    var moveBtn = document.getElementById('dead-move');
    if (moveBtn) {
        moveBtn.addEventListener('click', function () {
            move(document.getElementById('dead-table-pick').value, moveBtn);
        });
    }
})();
</script>
@endpush
@endif
{{-- Recent Prints Modal --}}
<div class="modal fade" id="lastPrintModal" tabindex="-1" aria-labelledby="lastPrintModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-fullscreen-lg-down modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 class="modal-title h5 mb-0" id="lastPrintModalLabel">
                        <i class="ti ti-printer me-2"></i>Recent Prints
                    </h2>
                    <p class="text-muted small mb-0 mt-1">Sale: <strong id="last-print-sale-no">—</strong></p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0" id="last-print-modal-body">
                <div class="text-center py-5">
                    <div class="spinner-border text-secondary" role="status"></div>
                </div>
            </div>
            <div class="modal-footer d-flex justify-content-between">
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-warning btn-sm" id="reprint-all-kot-btn">
                        <i class="ti ti-tool-kitchen-2 me-1"></i>Reprint All KOT
                    </button>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="reprint-receipt-btn">
                        <i class="ti ti-receipt me-1"></i>Reprint Receipt
                    </button>
                </div>
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- Change Order Details Modal --}}
<div class="modal fade" id="changeOrderModal" tabindex="-1" aria-labelledby="changeOrderModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="changeOrderModalLabel">
                    <i class="ti ti-settings me-2"></i>Edit Order Details
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body row g-3">
                {{-- Order Type --}}
                <div class="col-12">
                    <label class="form-label fw-semibold required">Order Type</label>
                    <div class="d-flex flex-wrap gap-2" id="co-type-btns">
                        @foreach(['quick_sale' => 'Quick Sale','takeaway' => 'Takeaway','dine_in' => 'Dine In','delivery' => 'Delivery'] as $val => $label)
                            @if(in_array($val, $allowedOrderTypes, true))
                                <button type="button" class="btn btn-outline-secondary px-3 py-2 co-type-btn" data-co-type="{{ $val }}">
                                    {{ $label }}
                                </button>
                            @endif
                        @endforeach
                    </div>
                    <input type="hidden" id="co-order-type" value="">
                </div>
                {{-- Table Session (Dine In only) --}}
                <div class="col-12" id="co-table-wrap" style="display:none">
                    <label class="form-label required">Table Session</label>
                    <select id="co-table-session" class="form-select">
                        <option value="">— Select Table —</option>
                    </select>
                    <div class="text-muted small mt-1">Only open/active sessions are shown.</div>
                </div>
                {{-- Terminal --}}
                <div class="col-12">
                    <label class="form-label">Terminal</label>
                    <select id="co-terminal" class="form-select">
                        <option value="">No Terminal</option>
                        @foreach($terminals as $terminal)
                            <option value="{{ $terminal->id }}">{{ $terminal->name }} &mdash; {{ $terminal->branch?->name }}</option>
                        @endforeach
                    </select>
                </div>
                {{-- Branch --}}
                <div class="col-12">
                    <label class="form-label">Branch</label>
                    <select id="co-branch" class="form-select">
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </select>
                    <div class="text-muted small mt-1">
                        <i class="ti ti-alert-triangle text-warning me-1"></i>Changing branch reloads the page and clears the cart.
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="co-apply-btn">
                    <i class="ti ti-check me-1"></i>Apply Changes
                </button>
            </div>
        </div>
    </div>
</div>

{{-- POS windows (Report / Return): a wide near-full-screen dialog. modal-fullscreen-lg-down still
     takes over on small screens; on large screens this is much bigger than modal-xl (~1140px). --}}
<style>.pos-window-modal { max-width: min(1680px, 96vw); }</style>

{{-- POS-REPORT-LINK: Sales Report Center in a same-screen window (lazy iframe) --}}
@can('tenant.reports.center.index')
<div class="modal fade" id="posReportModal" tabindex="-1" aria-labelledby="posReportModalLabel" aria-hidden="true">
    <div class="modal-dialog pos-window-modal modal-dialog-centered modal-fullscreen-lg-down">
        <div class="modal-content" style="height:96vh">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0" id="posReportModalLabel"><i class="ti ti-file-analytics me-1"></i>Sales Report Center</h2>
                <a href="#" id="pos-report-newtab" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary ms-auto me-2" title="Open in a full tab"><i class="ti ti-external-link"></i></a>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <iframe id="pos-report-frame" title="Sales Report Center" style="width:100%;height:100%;border:0" src="about:blank"></iframe>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var modalEl = document.getElementById('posReportModal');
    var btn     = document.getElementById('pos-report-btn');
    var frame   = document.getElementById('pos-report-frame');
    var newTab  = document.getElementById('pos-report-newtab');
    if (!modalEl || !btn || !frame) return;
    modalEl.addEventListener('show.bs.modal', function () {
        var url = btn.getAttribute('data-report-url');
        if (newTab) newTab.href = url;
        if (frame.getAttribute('src') === 'about:blank') frame.src = url;   // lazy-load once per open
    });
    modalEl.addEventListener('hidden.bs.modal', function () {
        frame.src = 'about:blank';   // free the report; refresh on next open
    });
})();
</script>
@endcan

{{-- POS-RETURN-LINK: Sales Returns in a same-screen window (lazy iframe), mirrors the Report window. --}}
@can('tenant.sales-returns.create')
<div class="modal fade" id="posReturnModal" tabindex="-1" aria-labelledby="posReturnModalLabel" aria-hidden="true">
    <div class="modal-dialog pos-window-modal modal-dialog-centered modal-fullscreen-lg-down">
        <div class="modal-content" style="height:96vh">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0" id="posReturnModalLabel"><i class="ti ti-arrow-back-up me-1"></i>Sales Return</h2>
                <a href="#" id="pos-return-newtab" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary ms-auto me-2" title="Open in a full tab"><i class="ti ti-external-link"></i></a>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <iframe id="pos-return-frame" title="Sales Return" style="width:100%;height:100%;border:0" src="about:blank"></iframe>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var modalEl = document.getElementById('posReturnModal');
    var btn     = document.getElementById('pos-return-btn');
    var frame   = document.getElementById('pos-return-frame');
    var newTab  = document.getElementById('pos-return-newtab');
    if (!modalEl || !btn || !frame) return;
    modalEl.addEventListener('show.bs.modal', function () {
        var url = btn.getAttribute('data-return-url');
        // REFUND-SHIFT-1: the refund comes out of THIS counter's drawer — its shift gets the refund
        var term = (document.getElementById('terminal_id') || {}).value;
        if (term) url += '&terminal_id=' + encodeURIComponent(term);
        if (newTab) newTab.href = url;
        if (frame.getAttribute('src') === 'about:blank') frame.src = url;   // lazy-load once per open
    });
    modalEl.addEventListener('hidden.bs.modal', function () {
        frame.src = 'about:blank';   // free the page; refresh on next open
    });
})();
</script>
@endcan

{{-- QUICK-REPORT-SEND-1: whole-tenant sales report — pick sections + categories/items/waiters/order-types,
     then Email (A4 PDF) / Print here (thermal) / Send to network. Gated by tenant.pos.quick-report-send. --}}
@can('tenant.pos.quick-report-send')
@php $quickReportDate = app(\App\Support\TenantClock::class)->currentBusinessDate(); @endphp
<div class="modal fade" id="quickReportModal" tabindex="-1" aria-labelledby="quickReportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0" id="quickReportModalLabel"><i class="ti ti-send me-1"></i>Quick Report</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="qr-toast" class="alert d-none py-2 small mb-3" role="alert"></div>

                <div class="row g-3 mb-3">
                    <div class="col-sm-4">
                        <label class="form-label small mb-1">Business date</label>
                        <input type="date" class="form-control form-control-sm" id="qr-date" value="{{ $quickReportDate }}">
                    </div>
                    {{-- QUICK-REPORT-BRANCH-SCOPE-1: sirf apni branchein. Ek hi ho to wohi chuni hui
                         hoti hai aur "All my branches" ka option hi nahi aata — us soorat me chunne
                         ko kuch nahi hai. Server phir bhi chunaav ko apni hadd se kaat-ta hai. --}}
                    <div class="col-sm-4">
                        <label class="form-label small mb-1" for="qr-branch">Branch</label>
                        <select id="qr-branch" class="form-select form-select-sm">
                            @if(($quickReportBranches ?? collect())->count() > 1)
                                <option value="">All my branches</option>
                            @endif
                            @foreach(($quickReportBranches ?? collect()) as $qrB)
                                <option value="{{ $qrB->id }}" @selected(($quickReportBranches ?? collect())->count() === 1)>{{ $qrB->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-4 d-flex align-items-end">
                        <div class="form-check form-switch ms-auto">
                            <input class="form-check-input" type="checkbox" id="qr-save">
                            <label class="form-check-label small" for="qr-save">Save my selection</label>
                        </div>
                    </div>
                </div>

                <label class="form-label small text-muted">Sections — tick what to include (whole tenant, all terminals &amp; order types)</label>
                @php
                    $qrSubFilterable = ['categories','items','waiters','order_types'];
                    // DEAL-CATEGORY-1: Deals sits beside Items — Items no longer carries them, so
                    // printing one without the other gives a total that does not reconcile.
                    $qrSections = [
                        'overview' => 'Overview', 'categories' => 'Categories', 'items' => 'Items',
                        'category_items' => 'Items by Category',
                        'deals' => 'Deals',
                        'waiters' => 'Waiters', 'order_types' => 'Order Types', 'order_type_combos' => 'Order-Type Combos',
                        'cancellations' => 'Cancellations', 'cash_bank' => 'Cash & Bank',
                    ];
                @endphp
                <div class="border rounded p-2">
                    @foreach($qrSections as $key => $label)
                    <div class="qr-section-row">
                        <div class="form-check">
                            <input class="form-check-input qr-section" type="checkbox" value="{{ $key }}" id="qr-sec-{{ $key }}" checked
                                   @if(in_array($key, $qrSubFilterable, true)) data-panel="qr-panel-{{ $key }}" @endif>
                            <label class="form-check-label" for="qr-sec-{{ $key }}">{{ $label }}</label>
                        </div>

                        @if($key === 'categories')
                        <div class="qr-panel ms-4 mt-1" id="qr-panel-categories">
                            <div class="small text-muted mb-1">Leave all unticked = every category. Picking a category also includes its sub-categories &amp; items; the whole report (items, waiters, order types, totals) then follows what you pick.</div>
                            @foreach($categories as $cat)
                                <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
                                    <div class="form-check form-check-inline me-0">
                                        <input class="form-check-input qr-category" type="checkbox" value="{{ $cat->id }}" id="qr-cat-{{ $cat->id }}">
                                        <label class="form-check-label small fw-semibold" for="qr-cat-{{ $cat->id }}">{{ $cat->name }}</label>
                                    </div>
                                    @foreach($cat->children as $child)
                                        <div class="form-check form-check-inline me-0 ms-3">
                                            <input class="form-check-input qr-category" type="checkbox" value="{{ $child->id }}" id="qr-cat-{{ $child->id }}">
                                            <label class="form-check-label small text-muted" for="qr-cat-{{ $child->id }}">↳ {{ $child->name }}</label>
                                        </div>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                        @elseif($key === 'items')
                        <div class="qr-panel ms-4 mt-1" id="qr-panel-items">
                            <div class="form-check form-switch mb-1">
                                <input class="form-check-input" type="checkbox" id="qr-all-items" checked>
                                <label class="form-check-label small" for="qr-all-items">All items</label>
                            </div>
                            <div id="qr-item-picker" class="d-none">
                                <input type="text" class="form-control form-control-sm" id="qr-item-search" placeholder="Search product name / SKU…" autocomplete="off">
                                <div id="qr-item-suggest" class="list-group position-absolute shadow-sm d-none" style="z-index:1080;max-height:220px;overflow:auto;min-width:260px"></div>
                                <div id="qr-item-chips" class="d-flex flex-wrap gap-1 mt-2"></div>
                            </div>
                        </div>
                        @elseif($key === 'waiters')
                        <div class="qr-panel ms-4 mt-1" id="qr-panel-waiters">
                            <div class="small text-muted mb-1">Leave all unticked = every waiter.</div>
                            {{-- QUICK-REPORT-WAITER-NULL-1: a waiter is attached on dine-in only, so
                                 picking waiters hides every counter order unless "No waiter" is ticked
                                 too. Saying it here is the difference between a choice and a trap. --}}
                            <div class="small text-warning mb-1">
                                <i class="ti ti-alert-triangle me-1"></i>Takeaway / Delivery orders carry no waiter — tick <strong>No waiter</strong> to keep them.
                            </div>
                            <div class="d-flex flex-wrap gap-2">
                                @foreach($waiters as $w)
                                    <div class="form-check form-check-inline me-0">
                                        <input class="form-check-input qr-waiter" type="checkbox" value="{{ $w->id }}" id="qr-w-{{ $w->id }}">
                                        <label class="form-check-label small" for="qr-w-{{ $w->id }}">{{ $w->name }}</label>
                                    </div>
                                @endforeach
                                <div class="form-check form-check-inline me-0">
                                    <input class="form-check-input qr-waiter" type="checkbox" value="{{ \App\Services\Reports\SalesReportEngine::WAITER_NONE }}" id="qr-w-none">
                                    <label class="form-check-label small fst-italic" for="qr-w-none">No waiter (counter)</label>
                                </div>
                            </div>
                        </div>
                        @elseif($key === 'order_types')
                        <div class="qr-panel ms-4 mt-1" id="qr-panel-order_types">
                            <div class="small text-muted mb-1">Leave all unticked = every order type.</div>
                            <div class="d-flex flex-wrap gap-2">
                                @foreach(\App\Models\Tenant\User::ORDER_TYPES as $val => $otLabel)
                                    <div class="form-check form-check-inline me-0">
                                        <input class="form-check-input qr-ordertype" type="checkbox" value="{{ $val }}" id="qr-ot-{{ $val }}">
                                        <label class="form-check-label small" for="qr-ot-{{ $val }}">{{ $otLabel }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        @endif
                    </div>
                    @endforeach
                </div>

                <div class="row g-2 mt-3">
                    <div class="col-sm-8">
                        <label class="form-label small mb-1">Network printer (for “Send to network”)</label>
                        <select class="form-select form-select-sm" id="qr-printer">
                            <option value="">— choose a network printer —</option>
                            @foreach($quickReportPrinters as $p)
                                <option value="{{ $p->id }}">{{ $p->name }} ({{ $p->paper_size }})</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="qr-print">
                    <i class="ti ti-printer me-1"></i>Print here
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="qr-network"
                        @disabled(! $posRuntime->can('quickReportNetwork')) @unless($posRuntime->can('quickReportNetwork')) title="{{ $posRuntime->capabilityHint('quickReportNetwork') }}" @endunless>
                    <i class="ti ti-wifi me-1"></i>Send to network
                </button>
                <button type="button" class="btn btn-sm btn-primary" id="qr-email"
                        @disabled(! $posRuntime->can('quickReportEmail')) @unless($posRuntime->can('quickReportEmail')) title="{{ $posRuntime->capabilityHint('quickReportEmail') }}" @endunless>
                    <i class="ti ti-send me-1"></i>Send to owner
                </button>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var modalEl = document.getElementById('quickReportModal');
    if (!modalEl) return;
    var csrf  = '{{ csrf_token() }}';
    var PRODUCTS = (typeof products !== 'undefined' && Array.isArray(products)) ? products : [];
    var chosenItems = {};   // id -> name

    var toast = function (msg, ok) {
        var el = document.getElementById('qr-toast');
        el.className = 'alert py-2 small mb-3 alert-' + (ok ? 'success' : 'danger');
        el.textContent = msg; el.classList.remove('d-none');
    };
    var checked = function (sel) { return Array.prototype.map.call(document.querySelectorAll(sel + ':checked'), function (c) { return c.value; }); };

    // QUICK-REPORT-WAITER-NULL-1 — ticking EVERY box means the same as ticking none.
    //
    // The panel promises "Leave all unticked = every waiter", so the two ways of saying
    // "everything" have to agree. They did not: a saved selection of all six waiters quietly cut a
    // counter's Quick Report in half every day for a month, because an order with no waiter matches
    // no waiter id. Sending nothing also keeps a SAVED selection honest over time — an order type
    // added next year is included, instead of being excluded by a list written before it existed.
    var checkedUnlessAll = function (sel) {
        var all = Array.prototype.slice.call(document.querySelectorAll(sel));
        var on = all.filter(function (c) { return c.checked; });
        return (all.length && on.length === all.length) ? [] : on.map(function (c) { return c.value; });
    };

    // Section checkbox → show/hide its sub-filter panel.
    document.querySelectorAll('.qr-section[data-panel]').forEach(function (cb) {
        var panel = document.getElementById(cb.getAttribute('data-panel'));
        var sync = function () { if (panel) panel.style.display = cb.checked ? '' : 'none'; };
        cb.addEventListener('change', sync); sync();
    });

    // All-items toggle ↔ item picker.
    var allItems = document.getElementById('qr-all-items');
    var picker   = document.getElementById('qr-item-picker');
    var syncItems = function () { picker.classList.toggle('d-none', allItems.checked); };
    allItems.addEventListener('change', syncItems); syncItems();

    // Item typeahead over the on-page products payload (no server call).
    var search  = document.getElementById('qr-item-search');
    var suggest = document.getElementById('qr-item-suggest');
    var chips   = document.getElementById('qr-item-chips');
    var renderChips = function () {
        chips.innerHTML = '';
        Object.keys(chosenItems).forEach(function (id) {
            var b = document.createElement('span');
            b.className = 'badge bg-light text-dark border';
            b.innerHTML = chosenItems[id] + ' <a href="#" class="text-danger ms-1" data-id="' + id + '">&times;</a>';
            chips.appendChild(b);
        });
        chips.querySelectorAll('a[data-id]').forEach(function (a) {
            a.addEventListener('click', function (e) { e.preventDefault(); delete chosenItems[a.getAttribute('data-id')]; renderChips(); });
        });
    };
    if (search) {
        search.addEventListener('input', function () {
            var q = search.value.trim().toLowerCase();
            if (q.length < 2) { suggest.classList.add('d-none'); return; }
            var hits = PRODUCTS.filter(function (p) {
                return String(p.name || '').toLowerCase().indexOf(q) !== -1 || String(p.sku || '').toLowerCase().indexOf(q) !== -1;
            }).slice(0, 12);
            suggest.innerHTML = '';
            hits.forEach(function (p) {
                var a = document.createElement('a');
                a.href = '#'; a.className = 'list-group-item list-group-item-action py-1 small';
                a.textContent = p.name + (p.sku ? ' · ' + p.sku : '');
                a.addEventListener('click', function (e) { e.preventDefault(); chosenItems[p.id] = p.name; renderChips(); suggest.classList.add('d-none'); search.value = ''; });
                suggest.appendChild(a);
            });
            suggest.classList.toggle('d-none', hits.length === 0);
        });
        document.addEventListener('click', function (e) { if (!suggest.contains(e.target) && e.target !== search) suggest.classList.add('d-none'); });
    }

    // Gather the current selection into a params object.
    var collect = function () {
        return {
            date: document.getElementById('qr-date').value,
            branch_ids: (function () { var v = (document.getElementById('qr-branch') || {}).value; return v ? [v] : []; })(),
            sections: checked('.qr-section'),
            category_ids: checked('.qr-category'),
            waiter_ids: checkedUnlessAll('.qr-waiter'),
            order_types: checkedUnlessAll('.qr-ordertype'),
            all_items: allItems.checked ? 1 : 0,
            product_ids: allItems.checked ? [] : Object.keys(chosenItems),
            printer_id: document.getElementById('qr-printer').value,
        };
    };
    var toForm = function (p) {
        var fd = new FormData();
        fd.append('date', p.date); fd.append('all_items', p.all_items); fd.append('printer_id', p.printer_id || '');
        ['sections','category_ids','waiter_ids','order_types','product_ids','branch_ids'].forEach(function (k) {
            (p[k] || []).forEach(function (v) { fd.append(k + '[]', v); });
        });
        return fd;
    };
    var toQuery = function (p) {
        var q = ['date=' + encodeURIComponent(p.date), 'all_items=' + p.all_items];
        ['sections','category_ids','waiter_ids','order_types','product_ids','branch_ids'].forEach(function (k) {
            (p[k] || []).forEach(function (v) { q.push(k + '[]=' + encodeURIComponent(v)); });
        });
        return q.join('&');
    };
    var qrSaveToggle = document.getElementById('qr-save');
    var saveNow = function () {
        fetch(POS.route('quickReportSave'), { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: toForm(collect()) }).catch(function () {});
    };
    var maybeSave = function () { if (qrSaveToggle.checked) saveNow(); };
    // Checking "Save my selection" persists the current picks straight away — not only when an action
    // (Email/Print/Network) is used — so a reload restores them.
    qrSaveToggle.addEventListener('change', function () { if (qrSaveToggle.checked) saveNow(); });

    document.getElementById('qr-email').addEventListener('click', function () {
        var p = collect(); if (!p.sections.length) { toast('Tick at least one section.', false); return; }
        maybeSave(p);
        fetch(POS.route('quickReportEmail'), { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: toForm(p) })
            .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
            .then(function (res) { toast(res.ok ? ('Emailed to: ' + (res.d.sent_to || []).join(', ')) : (res.d.message || 'Email failed.'), res.ok); })
            .catch(function () { toast('Email failed.', false); });
    });

    document.getElementById('qr-network').addEventListener('click', function () {
        var p = collect(); if (!p.sections.length) { toast('Tick at least one section.', false); return; }
        if (!p.printer_id) { toast('Choose a network printer first.', false); return; }
        maybeSave(p);
        fetch(POS.route('quickReportNetwork'), { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf, Accept: 'application/json' }, body: toForm(p) })
            .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
            .then(function (res) { toast(res.ok ? ('Queued to ' + res.d.printer + '.') : (res.d.message || 'Send failed.'), res.ok); })
            .catch(function () { toast('Send failed.', false); });
    });

    document.getElementById('qr-print').addEventListener('click', function () {
        var p = collect(); if (!p.sections.length) { toast('Tick at least one section.', false); return; }
        maybeSave(p);
        var w = window.open(POS.route('quickReportPrint') + '?' + toQuery(p), '_blank');
        if (w) { w.addEventListener('load', function () { try { w.print(); } catch (e) {} }); }
    });

    // Pre-fill from the user's saved selection on open.
    modalEl.addEventListener('show.bs.modal', function () {
        document.getElementById('qr-toast').classList.add('d-none');
        fetch(POS.route('quickReportSettings'), { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                var s = res && res.settings; if (!s) return;
                qrSaveToggle.checked = true;   // a saved selection exists → reflect the toggle as on
                document.querySelectorAll('.qr-section').forEach(function (c) { c.checked = (s.sections || []).indexOf(c.value) !== -1; c.dispatchEvent(new Event('change')); });
                document.querySelectorAll('.qr-category').forEach(function (c) { c.checked = (s.category_ids || []).map(String).indexOf(c.value) !== -1; });
                document.querySelectorAll('.qr-waiter').forEach(function (c) { c.checked = (s.waiter_ids || []).map(String).indexOf(c.value) !== -1; });
                document.querySelectorAll('.qr-ordertype').forEach(function (c) { c.checked = (s.order_types || []).map(String).indexOf(c.value) !== -1; });
                allItems.checked = s.all_items !== false; syncItems();
                chosenItems = {};
                (s.product_ids || []).forEach(function (id) {
                    var hit = PRODUCTS.filter(function (p) { return String(p.id) === String(id); })[0];
                    chosenItems[id] = hit ? hit.name : ('#' + id);
                });
                renderChips();
            }).catch(function () {});
    });

    // Persist any last changes when the modal closes (only while "Save my selection" is on).
    modalEl.addEventListener('hidden.bs.modal', function () { if (qrSaveToggle.checked) saveNow(); });
})();
</script>
@endcan

{{-- POS-PRINT-HERE: local/USB fallback print in a SAME-SCREEN window (no redirect / new tab).
     Reused by the failed-print Swal (auto-detect, Approach A) and the Recent Prints "Print Here"
     button (Approach B), for KOT / receipt / reminder alike. --}}
<style>
    /* PRINT-OFFLINE-HERE-1: printer ki batti + queue ki fehrist */
    .pos-ph-pill { display:inline-flex; align-items:center; gap:6px; border-radius:999px; padding:2px 10px; font-weight:600; border:1px solid transparent; white-space:nowrap; }
    .pos-ph-pill.ok { background:#e4f6e8; color:#1d7a33; border-color:#bfe6c8; }
    .pos-ph-pill.offline { background:#fbe5e5; color:#a52323; border-color:#f2c1c1; }
    .pos-ph-pill.unknown { background:#eceef3; color:#4a5266; border-color:#dde0e7; }
    .pos-ph-dot { width:9px; height:9px; border-radius:50%; background:currentColor; display:inline-block; }
    .pos-ph-pill.offline .pos-ph-dot { animation: posPhBlink 1.4s infinite; }
    @keyframes posPhBlink { 50% { opacity:.3; } }
    @media (prefers-reduced-motion: reduce) { .pos-ph-pill.offline .pos-ph-dot { animation:none; } }
    #print-here-queue-list li { display:flex; align-items:center; gap:8px; padding:3px 0; }
    #print-here-queue-list .ph-n { width:20px; height:20px; border-radius:50%; display:inline-grid; place-items:center; font-size:11px; font-weight:700; background:#eceef3; color:#4a5266; flex:0 0 auto; }
    #print-here-queue-list li.ph-now .ph-n { background:#206bc4; color:#fff; }
    #print-here-queue-list li.ph-done .ph-n { background:#2fb344; color:#fff; }
    #print-here-queue-list li.ph-skip .ph-n, #print-here-queue-list li.ph-err .ph-n { background:#f59f00; color:#fff; }
    #print-here-queue-list .ph-state { margin-left:auto; font-weight:600; white-space:nowrap; }
</style>
<div class="modal fade" id="printHereModal" tabindex="-1" aria-labelledby="printHereModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width:430px">
        <div class="modal-content" style="height:88vh">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0" id="printHereModalLabel"><i class="ti ti-printer me-1"></i>Print Here</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            {{-- PRINT-OFFLINE-HERE-1: agent chup ho to kai parchiyan baari baari — KOT pehle, phir bill. --}}
            <div id="print-here-queue" class="px-3 pt-2 pb-1 border-bottom d-none" style="border-top:4px solid #d63939">
                <div class="small fw-semibold text-danger mb-1" id="print-here-queue-title"></div>
                <ol class="list-unstyled mb-1 small" id="print-here-queue-list"></ol>
            </div>
            <div class="modal-body p-0" style="flex:1 1 auto;overflow:hidden">
                <iframe id="print-here-frame" title="Print document" style="width:100%;height:100%;border:0" src="about:blank"></iframe>
            </div>
            <div class="modal-footer py-2">
                <span class="small text-muted me-auto" id="print-here-queue-step"></span>
                <button type="button" class="btn btn-primary" id="print-here-print-btn"><i class="ti ti-printer me-1"></i>Print</button>
                <button type="button" class="btn btn-outline-primary d-none" id="print-here-next-btn">Agli parchi <i class="ti ti-arrow-right ms-1"></i></button>
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    var modalEl  = document.getElementById('printHereModal');
    var frame    = document.getElementById('print-here-frame');
    var printBtn = document.getElementById('print-here-print-btn');
    var nextBtn  = document.getElementById('print-here-next-btn');
    var queueEl  = document.getElementById('print-here-queue');
    var listEl   = document.getElementById('print-here-queue-list');
    var titleEl  = document.getElementById('print-here-queue-title');
    var stepEl   = document.getElementById('print-here-queue-step');
    if (!modalEl || !frame) return;
    var _promptedFailedJobs = {};
    var _afterPrint = null;

    function doPrint() {
        try { frame.contentWindow.focus(); frame.contentWindow.print(); }
        catch (e) { try { window.print(); } catch (e2) {} }
    }

    // Open the document in a same-screen window (NEVER a redirect / new tab) and auto-fire the print
    // dialog for one-click printing; the Print button reprints. jobId → the generic preview route,
    // which renders KOT / receipt / reminder by the job's own document_type.
    window.openPrintHere = function (jobId) {
        if (!jobId) return;
        frame.src = POS.route('printDocument', { job: Number(jobId) });
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    };

    if (printBtn) printBtn.addEventListener('click', doPrint);
    frame.addEventListener('load', function () {
        if (!frame.src || frame.src.indexOf('about:blank') !== -1) return;
        setTimeout(function () {
            // PRINT-OFFLINE-HERE-1: queue ki parchi ho to dialog band hote hi agli. `afterprint` dialog band
            // hone par chalta hai (print kiya ho ya cancel); jahan wo na ho wahan print() khud ruk jata hai.
            var cb = _afterPrint; _afterPrint = null;
            var fired = false;
            var finish = function () { if (fired) return; fired = true; if (cb) setTimeout(cb, 300); };
            var w = null;
            try { w = frame.contentWindow; if (cb && w && ('onafterprint' in w)) w.addEventListener('afterprint', finish); } catch (e) {}
            doPrint();
            try { if (cb && !(w && ('onafterprint' in w))) finish(); } catch (e) { finish(); }
        }, 300);
    });
    modalEl.addEventListener('hidden.bs.modal', function () {
        frame.src = 'about:blank';
        _afterPrint = null;
        // Jo parchi counter ne chhaape bina window band kar ke chhod di, wo dobara KHUD nahi khulti — laal
        // patti ke "Sab yahin print karo" par rehti hai. Warna har 3 s wohi window wapas aati.
        Q.items.forEach(function (it) { if (it.status !== 'done' && it.status !== 'skipped') Q.dismissed[it.job.id] = true; });
        Q.items = []; Q.idx = -1; Q.active = false;
        queueEl.classList.add('d-none'); nextBtn.classList.add('d-none'); stepEl.textContent = '';
        printBtn.innerHTML = '<i class="ti ti-printer me-1"></i>Print';
        if (window.posPrintHealthPoke) window.posPrintHealthPoke();
    });

    /* ── PRINT-OFFLINE-HERE-1: queue ───────────────────────────────────────────────────────
       Har parchi pehle server se "network ki line se utha lo" (print-here) — taake agent wapas aa kar
       dobara na chhaape — phir yahin chhapti hai. Agent ek lamha pehle chhaap chuka ho to server
       `already_printed` kehta hai aur ye parchi chhod di jati hai. */
    var Q = { items: [], idx: -1, active: false, done: {}, dismissed: {} };
    var LABEL = { kot: 'KOT', reminder: 'Reminder', receipt: 'Bill' };
    var STATE = {
        wait:     ['', 'Intezar'],
        taking:   ['ph-now', 'Utha rahe hain…'],
        printing: ['ph-now', 'Ab chhap rahi hai'],
        done:     ['ph-done', 'Chhap gayi'],
        skipped:  ['ph-skip', 'Printer se nikal chuki'],
        busy:     ['ph-err', 'Printer chhaap raha hai'],
        error:    ['ph-err', 'Nahi hui'],
    };
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]; }); }
    function renderQueue() {
        listEl.innerHTML = Q.items.map(function (it, i) {
            var st = STATE[it.status] || STATE.wait;
            var j = it.job;
            return '<li class="' + st[0] + '"><span class="ph-n">' + (it.status === 'done' ? '✓' : (i + 1)) + '</span>'
                + '<span>' + esc(LABEL[j.document_type] || j.document_type) + ' · ' + esc(j.printer_name || '')
                + (j.reference_no ? '<br><span class="text-muted">' + esc(j.reference_no) + '</span>' : '') + '</span>'
                + '<span class="ph-state"' + (it.msg ? ' title="' + esc(it.msg) + '"' : '') + '>' + esc(st[1]) + '</span></li>';
        }).join('');
        var left = Q.items.filter(function (it) { return it.status === 'wait'; }).length;
        var cur = Q.idx >= 0 ? Q.idx + 1 : Q.items.length;
        stepEl.textContent = Q.items.length ? (cur + ' / ' + Q.items.length + (left ? '' : ' · sab ho gayin')) : '';
        nextBtn.classList.toggle('d-none', !left);
    }
    function advance() {
        var next = -1;
        for (var i = 0; i < Q.items.length; i++) { if (Q.items[i].status === 'wait') { next = i; break; } }
        if (next === -1) {
            Q.idx = -1; renderQueue();
            // Sab chhap gayin (ya agent pehle chhaap chuka) → 2 s baad window khud band. Koi atki ho to khuli rahe.
            var allDone = Q.items.length && Q.items.every(function (x) { return x.status === 'done' || x.status === 'skipped'; });
            if (allDone) {
                setTimeout(function () {
                    var stillDone = Q.active && Q.idx === -1 && Q.items.every(function (x) { return x.status === 'done' || x.status === 'skipped'; });
                    if (stillDone) { var m = bootstrap.Modal.getInstance(modalEl); if (m) m.hide(); }
                }, 2000);
            }
            return;
        }
        Q.idx = next;
        var it = Q.items[next];
        it.status = 'taking'; renderQueue();
        fetch(POS.route('printHereTake', { job: Number(it.job.id) }), {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        }).then(function (r) {
            return r.json().catch(function () { return {}; });
        }).then(function (d) {
            var s = d && d.status;
            if (s === 'taken') {
                it.status = 'printing'; Q.done[it.job.id] = true; renderQueue();
                _afterPrint = function () { if (it.status === 'printing') { it.status = 'done'; } renderQueue(); advance(); };
                // ?here=1 — parchi darj ho chuki; preview ke apne "Print / Mark Printed" buttons nahi chahiyen.
                frame.src = POS.route('printDocument', { job: Number(it.job.id) }) + '?here=1';
                return;
            }
            it.status = s === 'already_printed' ? 'skipped' : (s === 'in_flight' ? 'busy' : 'error');
            it.msg = d && d.message;
            if (s === 'already_printed' || s === 'not_allowed') Q.done[it.job.id] = true;
            renderQueue();
            setTimeout(advance, 300);
        }).catch(function () {
            it.status = 'error'; it.msg = 'Server se rabta nahi'; renderQueue();
        });
    }
    if (nextBtn) nextBtn.addEventListener('click', function () {
        var it = Q.items[Q.idx];
        if (it && it.status === 'printing') it.status = 'done';
        _afterPrint = null;
        advance();
    });

    /** jobs: [{id, document_type, printer_name, reference_no}] — sab is screen ke printer par, baari baari. */
    window.printHereQueue = function (jobs, title) {
        (jobs || []).forEach(function (j) {
            if (!j || !j.id || Q.done[j.id]) return;
            if (Q.items.some(function (x) { return x.job.id === j.id; })) return;
            Q.items.push({ job: j, status: 'wait' });
        });
        if (!Q.items.length) return;
        titleEl.textContent = title || 'Printer se rabta nahi — ye parchiyan isi computer se niklengi';
        queueEl.classList.remove('d-none');
        printBtn.innerHTML = '<i class="ti ti-printer me-1"></i>Dobara print';
        renderQueue();
        if (!Q.active) {
            Q.active = true;
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
            advance();
        } else if (Q.idx === -1) {
            advance();
        }
    };
    window.printHereQueueHandled = function (jobId) { return !!Q.done[jobId] || Q.items.some(function (x) { return x.job.id === jobId; }); };
    window.printHereQueueDismissed = function (jobId) { return !!Q.dismissed[jobId]; };

    // Approach A: after a network print is fired, poll THIS sale's jobs across the agent's retry/
    // timeout window; a freshly FAILED job pops a Swal offering Print Here (same-screen). Covers
    // KOT, receipt and reminder. Each failed job is prompted once.
    function promptPrintHere(job) {
        var label = String(job.document_type || 'document').toUpperCase();
        if (typeof Swal === 'undefined') { window.openPrintHere(job.id); return; }
        Swal.fire({
            title: 'Print failed',
            html: label + ' could not print on <strong>' + (job.printer_name || 'the printer') + '</strong>.<br>Print it here instead?',
            icon: 'error', showCancelButton: true, reverseButtons: true,
            confirmButtonText: '<i class="ti ti-printer me-1"></i>Print Here', cancelButtonText: 'Dismiss',
            confirmButtonColor: '#0d6efd',
        }).then(function (r) { if (r.isConfirmed) window.openPrintHere(job.id); });
    }
    window.watchPrintFailure = function (saleId) {
        if (!saleId) return;
        // PRINT-OFFLINE-HERE-1: parchi abhi bani — batti foran dobara poochhe, taake agent chup ho to
        // window 3 s ke intezar ke bajaye isi lamhe khule.
        if (window.posPrintHealthPoke) window.posPrintHealthPoke();
        [4000, 9000, 15000].forEach(function (delay) {
            setTimeout(function () {
                fetch(POS.route('printJobsForSale', { sale: Number(saleId) }), { headers: { 'Accept': 'application/json' } })
                    .then(function (r) { return r.ok ? r.json() : null; })
                    .then(function (d) {
                        if (!d || !d.jobs) return;
                        d.jobs.forEach(function (j) {
                            if (j.print_status === 'failed' && !_promptedFailedJobs[j.id]) {
                                _promptedFailedJobs[j.id] = true;
                                promptPrintHere(j);
                            }
                        });
                    }).catch(function () {});
            }, delay);
        });
    };
})();
</script>
<script>
/* ── PRINT-OFFLINE-HERE-1: printer ki batti ───────────────────────────────────────────────────
   Har 10 s (laal par har 3 s, aur har parchi bante hi foran) server se poochho: is counter ki
   parchi uthane wala print agent zinda hai? Nahi to batti laal, aur is counter ki line mein ruki
   parchiyan isi computer se:
     - jo abhi abhi bani (2 minute ke andar) → window khud khulti hai (force),
     - purani (agent girne se pehle ki / page khulne se pehle ki) → patti par ek button.
   Koi doosri window (payment, Swal) khuli ho to us ke band hone ka intezar. */
(function () {
    var URL = POS.route('printHealth');   // null on the Branch Server (no print agent) → this poller never starts
    var wrap  = document.getElementById('pos-print-health');
    var pill  = document.getElementById('pos-print-health-pill');
    var text  = document.getElementById('pos-print-health-text');
    var stuck = document.getElementById('pos-print-stuck');
    var stuckTitle  = document.getElementById('pos-print-stuck-title');
    var stuckDetail = document.getElementById('pos-print-stuck-detail');
    var stuckBtn    = document.getElementById('pos-print-stuck-btn');
    if (!URL || !wrap || !pill) return;

    var FRESH_SECONDS = 120;
    var cur = { state: null, waiting: [] };
    var timer = null, busy = false;

    function terminalId() { return (document.getElementById('terminal_id') || {}).value || ''; }
    function branchId() { return (document.getElementById('branch_id') || {}).value || ''; }
    function schedule(ms) { clearTimeout(timer); timer = setTimeout(poll, ms); }
    function otherWindowOpen() {
        if (window.Swal && Swal.isVisible && Swal.isVisible()) return true;
        return !!document.querySelector('.modal.show:not(#printHereModal)');
    }
    function pending(list) {
        return (list || []).filter(function (j) { return !(window.printHereQueueHandled && window.printHereQueueHandled(j.id)); });
    }

    function render(d) {
        cur = d || { state: 'unknown', waiting: [] };
        if (!d || d.state === 'none') { wrap.style.display = 'none'; stuck.classList.add('d-none'); return; }
        wrap.style.display = '';
        var a = d.agent || {};
        if (d.state === 'ok') {
            pill.className = 'pos-ph-pill ok';
            text.textContent = 'Printer chal rahe hain';
            pill.title = 'Print agent ' + (a.name || '') + (a.device ? ' (' + a.device + ')' : '') + ' — ' + (d.silent_seconds != null ? d.silent_seconds + ' sec pehle bola' : '');
            stuck.classList.add('d-none');
            return;
        }
        if (d.state === 'offline') {
            pill.className = 'pos-ph-pill offline';
            text.textContent = 'Printer se rabta nahi · parchi yahin niklegi';
            pill.title = a.name
                ? 'Print agent ' + a.name + (a.device ? ' (' + a.device + ')' : '') + ' aakhri baar ' + a.last_seen + ' par bola'
                : 'Is counter ke liye koi print agent nahi laga';
            var left = pending(d.waiting);
            if (left.length) {
                stuckTitle.textContent = left.length + ' parchi' + (left.length === 1 ? '' : 'yan') + ' printer tak nahi pahunchi';
                stuckDetail.textContent = 'Network printer ka agent ' + (a.last_seen ? a.last_seen + ' se ' : '') + 'chup hai. Abhi yahin print kar lein, warna 60 minute baad ye khud band ho jayengi.';
                stuck.classList.remove('d-none');
            } else {
                stuck.classList.add('d-none');
            }
            autoOpen(d, left);
            return;
        }
        pill.className = 'pos-ph-pill unknown';
        text.textContent = 'Server se rabta nahi';
        pill.title = 'Is computer ka internet dekhein';
        stuck.classList.add('d-none');
    }

    // Abhi abhi bani parchiyan (is order ki) khud khul jati hain; purani sirf patti par.
    function autoOpen(d, left) {
        if (!left.length || !window.printHereQueue) return;
        var now = Date.parse(d.checked_at || '') || Date.now();
        var fresh = left.filter(function (j) {
            var made = Date.parse(j.created_at || '');
            if (window.printHereQueueDismissed && window.printHereQueueDismissed(j.id)) return false;
            return made && (now - made) / 1000 <= FRESH_SECONDS;
        });
        if (!fresh.length) return;
        if (otherWindowOpen()) { schedule(1500); return; }
        window.printHereQueue(fresh);
    }

    function poll() {
        var tid = terminalId();
        if (!tid) { render({ state: 'none' }); schedule(10000); return; }
        if (busy) { schedule(1000); return; }
        busy = true;
        fetch(URL + '?terminal_id=' + encodeURIComponent(tid) + '&branch_id=' + encodeURIComponent(branchId()), {
            headers: { 'Accept': 'application/json' },
        }).then(function (r) { return r.ok ? r.json() : null; })
          .then(function (d) {
              busy = false;
              if (!d) { schedule(10000); return; }
              render(d);
              schedule(d.state === 'offline' ? 3000 : 10000);
          })
          .catch(function () { busy = false; render({ state: 'unknown' }); schedule(5000); });
    }

    window.posPrintHealthPoke = function () { schedule(250); };
    window.posPrintOffline = function () { return cur && cur.state === 'offline'; };

    if (stuckBtn) stuckBtn.addEventListener('click', function () {
        if (window.printHereQueue) window.printHereQueue(pending(cur.waiting));
    });
    var tsel = document.getElementById('terminal_id');
    if (tsel) tsel.addEventListener('change', function () { schedule(200); });

    schedule(800);
})();
</script>

{{-- Quick Customer Modal --}}
{{-- CUSTOMER-UX-1: single Add/Search Customer modal (search by name/phone, address book, quick create) --}}
{{-- CUSTOMER-UX-2 (2026-08-11): ONE box. Type a phone (or name) — matches appear as you type;
     click one to attach instantly. No match? The same box becomes the quick-add: it already holds
     the phone, you type the name, press Enter and the customer is created AND attached. --}}
{{-- TABLE-RESERVATION-1: Reserve a free table (attach a customer or type a walk-in) + time + note. --}}
<div class="modal fade" id="reserveTableModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0"><i class="ti ti-calendar-plus me-1"></i>Reserve Table <span id="reserve-table-no"></span></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="reserve-table-id">
                <input type="hidden" id="reserve-customer-id">
                <div id="reserve-toast" class="alert d-none py-2 small mb-3" role="alert"></div>
                <label class="form-label small mb-1">Customer <span class="text-muted">(search the book, or just type a name below)</span></label>
                <input type="text" class="form-control form-control-sm mb-1" id="reserve-customer-search" placeholder="Search phone or name…" autocomplete="off">
                <div id="reserve-customer-suggest" class="list-group mb-2 d-none" style="max-height:180px;overflow:auto"></div>
                <div id="reserve-customer-chip" class="mb-2 d-none">
                    <span class="badge bg-primary-subtle text-primary-emphasis border">Attached: <span id="reserve-customer-name"></span> <a href="#" class="text-danger ms-1" id="reserve-customer-clear">&times;</a></span>
                </div>
                <div class="row g-2">
                    <div class="col-6"><label class="form-label small mb-1">Name</label><input type="text" class="form-control form-control-sm" id="reserve-name"></div>
                    <div class="col-6"><label class="form-label small mb-1">Phone</label><input type="text" class="form-control form-control-sm" id="reserve-phone"></div>
                </div>
                <label class="form-label small mb-1 mt-2">Reserved for (date &amp; time)</label>
                <input type="datetime-local" class="form-control form-control-sm" id="reserve-for">
                <label class="form-label small mb-1 mt-2">Note</label>
                <textarea class="form-control form-control-sm" id="reserve-note" rows="2" placeholder="e.g. 6 guests, window table"></textarea>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-primary" id="reserve-save-btn"><i class="ti ti-calendar-check me-1"></i>Reserve Table</button>
            </div>
        </div>
    </div>
</div>
<div class="modal fade" id="reservationDetailsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0"><i class="ti ti-calendar me-1"></i>Reservation</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="reservation-details-body"></div>
        </div>
    </div>
</div>

<div class="modal fade" id="customerModal" tabindex="-1" aria-labelledby="customerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h2 class="modal-title h6 mb-0" id="customerModalLabel">Customer</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="input-group input-group-lg mb-2">
                    <span class="input-group-text"><i class="ti ti-search"></i></span>
                    <input id="cust-search-input" class="form-control" autocomplete="off"
                           placeholder="Phone number or name…" aria-label="Search customer by phone or name">
                </div>

                <div id="cust-search-results" class="list-group mb-2" style="max-height:230px;overflow-y:auto"></div>

                {{-- Quick add: appears the moment the typed phone/name has no exact match --}}
                <div id="cust-quick-add" class="border rounded p-3 bg-light d-none">
                    <div class="fw-semibold mb-2"><i class="ti ti-user-plus me-1"></i>New customer</div>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-4">
                            <label for="qa-phone" class="form-label small mb-1">Phone</label>
                            <input id="qa-phone" class="form-control form-control-sm" autocomplete="off">
                        </div>
                        <div class="col-md-4">
                            <label for="qa-name" class="form-label small mb-1">Name</label>
                            <input id="qa-name" class="form-control form-control-sm" autocomplete="off" placeholder="Customer name">
                        </div>
                        <div class="col-md-4" id="qa-address-wrap">
                            <label for="qa-address" class="form-label small mb-1">Delivery address</label>
                            <input id="qa-address" class="form-control form-control-sm" maxlength="500" autocomplete="off">
                        </div>
                        <div class="col-12">
                            <button type="button" class="btn btn-primary btn-sm" id="qa-save"
                                    @disabled(! $posRuntime->can('customerCreate')) @unless($posRuntime->can('customerCreate')) title="{{ $posRuntime->capabilityHint('customerCreate') }}" @endunless>
                                <i class="ti ti-check me-1"></i>Add &amp; Attach <span class="opacity-75 small">(Enter)</span>
                            </button>
                            <span id="qa-error" class="text-danger small ms-2"></span>
                        </div>
                    </div>
                </div>

                {{-- Address chooser: only shown when the chosen customer has more than one --}}
                <div id="cust-selected-panel" class="border rounded p-3 d-none">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <div><strong id="sel-cust-name"></strong> <span id="sel-cust-phone" class="text-muted small ms-1"></span></div>
                        <button type="button" class="btn btn-sm btn-primary" id="cust-attach-btn">
                            <i class="ti ti-user-check me-1"></i>Attach to Order
                        </button>
                    </div>
                    <label class="form-label small fw-bold mb-1">Delivery address</label>
                    <div id="cust-address-list" class="mb-2"></div>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-4"><input id="new-addr-label" class="form-control form-control-sm" placeholder="Label (Home…)" maxlength="50"></div>
                        <div class="col-md-6"><input id="new-addr-text" class="form-control form-control-sm" placeholder="Add another address" maxlength="500"></div>
                        <div class="col-md-2"><button type="button" class="btn btn-sm btn-outline-primary w-100" id="new-addr-save"
                                    @disabled(! $posRuntime->can('customerAddressCreate')) @unless($posRuntime->can('customerAddressCreate')) title="{{ $posRuntime->capabilityHint('customerAddressCreate') }}" @endunless>Save</button></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
{{-- Quantity Entry Modal (measurable/weighted items) --}}
<div class="modal fade" id="qtyEntryModal" tabindex="-1" aria-labelledby="qtyEntryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="qtyEntryModalLabel">Enter Quantity</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-light border small mb-3 py-2">
                    <strong id="qty-modal-product-name"></strong>
                    <div class="text-muted" id="qty-modal-price-hint"></div>
                </div>
                {{-- UNITS-PACKS F2: a kg item may be typed in grams (250 g); the line still keeps 0.250 kg. --}}
                <div class="mb-2" id="qty-modal-units-wrap" hidden>
                    <div class="small text-muted mb-1">Type it in</div>
                    <div class="btn-group" role="group" aria-label="Unit" id="qty-modal-units"></div>
                </div>
                <div class="mb-3">
                    <label for="qty-modal-input" class="form-label">
                        Quantity <span id="qty-modal-unit" class="text-muted fw-normal"></span>
                    </label>
                    <input type="number" id="qty-modal-input"
                           class="form-control form-control-lg text-end"
                           step="0.001" min="0.001" placeholder="0.000">
                    <div class="text-danger small mt-1" id="qty-modal-error" role="alert" hidden></div>
                </div>
                <div class="mb-0">
                    <label for="qty-modal-amount-input" class="form-label small text-muted">Or enter amount</label>
                    <input type="number" id="qty-modal-amount-input"
                           class="form-control text-end"
                           step="0.01" min="0" placeholder="Amount (Rs)">
                    <div class="form-text">Amount ÷ price/unit = quantity</div>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-light" type="button" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary" type="button" id="qty-modal-confirm">Add to Cart</button>
            </div>
        </div>
    </div>
</div>

{{-- Modifier Entry Modal (MOD-2) --}}
<div class="modal fade" id="modifierEntryModal" tabindex="-1" aria-labelledby="modifierEntryModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="modifierEntryModalLabel">Choose Modifiers</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-light border small mb-3 py-2">
                    <strong id="modifier-modal-product-name"></strong>
                    <div class="text-muted" id="modifier-modal-price-hint"></div>
                </div>
                <div id="modifier-modal-groups"></div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-light" type="button" data-bs-dismiss="modal">Cancel</button>
                <button class="btn btn-primary" type="button" id="modifier-modal-confirm">Add to Cart</button>
            </div>
        </div>
    </div>
</div>

@php
    $heldSaleJson = $heldSale ? [
        'id'      => $heldSale->id,
        'sale_no' => $heldSale->sale_no,
        'lines'   => $heldSale->lines->map(fn ($l) => [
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
            'kot_sent'           => (bool) $l->kot_sent,
            'product_name'       => $l->product_name,
            'unit_code'          => $l->unit_code,
            'modifiers'          => $l->modifiers ?? [],
            'kitchen_note'       => $l->kitchen_note,   // ITEM-NOTE-1
            'pack_unit_id'       => $l->pack_unit_id ? (int) $l->pack_unit_id : null,
            'inventory_batch_id' => $l->inventory_batch_id ? (int) $l->inventory_batch_id : null,
        ])->values()->toArray(),
    ] : null;
@endphp

<script>
document.body.classList.remove('mini-sidebar', 'expand-menu');
document.body.classList.add('nosidebar');

/*
 * Double-submit guards live at SCRIPT TOP LEVEL, deliberately.
 * The POS is split across two script blocks — this one (a DOMContentLoaded callback) and the
 * customer-modal IIFE further down. Anything declared inside the callback below is invisible to
 * that second block, and a handler whose FIRST line calls a missing helper dies on a
 * ReferenceError with no visible symptom at all: the button simply does nothing. That is exactly
 * how Add & Attach / Save address broke. Declared here, both blocks share one implementation.
 * Keep them here; do not move them inside the callback.
 */
function buttonIsBusy(button) {
    return !!(button && button.dataset.posBusy === '1');
}

function setButtonBusy(button, busy, label) {
    if (!button) return;
    if (busy) {
        if (buttonIsBusy(button)) return;
        button.dataset.posBusy = '1';
        button.dataset.posOriginalHtml = button.innerHTML;
        button.dataset.posWasDisabled = button.disabled ? '1' : '0';
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        button.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>'
            + '<span>' + (label || 'Please wait') + '</span>';
        return;
    }

    if (!buttonIsBusy(button)) return;
    button.innerHTML = button.dataset.posOriginalHtml || '';
    button.disabled = button.dataset.posWasDisabled === '1';
    button.removeAttribute('aria-busy');
    delete button.dataset.posBusy;
    delete button.dataset.posOriginalHtml;
    delete button.dataset.posWasDisabled;
}

document.addEventListener('DOMContentLoaded', function () {
    const products   = @json($productsPayload);
    // RECALL-HIDDEN-ITEM-1: items hidden from the POS. ONLY the recall of a saved bill reads this list (a
    // website order can carry one), so the grid, search and barcode scan never offer them.
    const recallProducts = @json($recallProductsPayload ?? []);
    const combos     = @json($combosPayload);
    const categories = @json($categories);
    const heldSale   = @json($heldSaleJson);
    // MEDICAL-COUNTER-1: the medical-store counter (Master switch). Off = this page works exactly as before.
    const medicalCounter = @json((bool) ($medicalCounter ?? false));
    // UNITS-PACKS F3: "Packs at the normal counter" — a scanned carton sells as 1 Carton; the screen is the normal one.
    const counterPacks = @json((bool) ($counterPacks ?? false));
    // RX-BRANCH-SETTING-1: per branch — does the counter ask for the prescription? (medical counter only)
    const medAskRx = @json(($medicalCounter ?? false) ? $branches->mapWithKeys(fn ($b) => [(string) $b->id => (bool) ($b->ask_prescription ?? true)]) : (object) []);
    const branchCancellationModes = @json($branches->mapWithKeys(fn ($branch) => [(string) $branch->id => $branch->held_kot_cancellation_approval_mode ?? 'manager_required']));
    const branchLineCancellationModes = @json($branches->mapWithKeys(fn ($branch) => [(string) $branch->id => $branch->held_kot_line_cancellation_approval_mode ?: ($branch->held_kot_cancellation_approval_mode ?? 'manager_required')]));
    const branchManualDiscountModes = @json($branches->mapWithKeys(fn ($branch) => [(string) $branch->id => $branch->manual_discount_approval_mode ?? 'manager_required']));
    // ITEM-NOTE-1: per branch — is "Item instruction" on in that branch's KOT layout? Off = no Instruction button.
    const itemNoteBranches = @json($branches->mapWithKeys(fn ($branch) => [(string) $branch->id => \App\Models\Tenant\ReceiptLayoutSetting::itemNoteOn((int) $branch->id)]));

    // buttonIsBusy / setButtonBusy are declared at script top level (above) so BOTH script
    // blocks can reach them — see the note there before moving them.

    function buildPosUrl(params) {
        params = params || {};
        var url = new URL(POS.route('posIndex'), window.location.origin);
        Object.keys(params).forEach(function (key) {
            var val = params[key];
            if (val !== null && val !== undefined && val !== '') {
                url.searchParams.set(key, val);
            }
        });
        return url.toString();
    }

    function clearTableStateInputs() {
        var heldInput        = document.querySelector('input[name="held_sale_id"]');
        var tableSessionInput = document.getElementById('restaurant_table_session_id');
        var tableIdInput     = document.getElementById('restaurant_table_id');
        var separateInput    = document.getElementById('create_separate_order');
        if (heldInput)        heldInput.value        = '';
        if (tableSessionInput) tableSessionInput.value = '';
        if (tableIdInput)     tableIdInput.value     = '';
        if (separateInput)    separateInput.value    = '0';
        _currentHeldSaleId = null;
        _currentHeldSaleNo = null;
        _currentHeldSaleIsDraft = false;
    }

    /* ── No-reload dine-in session state ──────────────────────────────────
       Drive the POS into / out of "table session active" mode entirely on the
       client — mirrors what a fresh /pos?table_session_id= render would show,
       so opening / continuing / selecting a table never reloads the page. */

    function setHidden(name, value) {
        var el = document.getElementById(name) || document.querySelector('input[name="' + name + '"]');
        if (el) el.value = (value === null || value === undefined) ? '' : value;
    }

    function setCompleteSaleLabel(isTableSession) {
        var btn = document.getElementById('complete-sale-btn');
        if (btn) btn.textContent = isTableSession ? 'Close & Pay Table Bill' : 'Complete Sale';
    }

    function forceDineInMode() {
        if (orderTypeEl) orderTypeEl.value = 'dine_in';
        document.querySelectorAll('[data-mode-tab]').forEach(function (b) {
            b.classList.toggle('active', b.dataset.modeTab === 'dine_in');
        });
        var bar = document.getElementById('pos-session-bar');
        if (bar) { bar.classList.remove('d-none'); bar.style.display = ''; }
    }

    function applyTableSession(session) {
        if (!session) return;
        var bar = document.getElementById('pos-session-bar');
        if (bar) {
            var base = POS.route('tableBillRequested');
            var put  = function (id, val) { var e = document.getElementById(id); if (e) e.textContent = (val == null ? '' : val); };
            put('pos-session-table-no', session.table_no);
            put('pos-session-no',       session.session_no);
            put('pos-session-waiter',   session.waiter_name || 'No waiter');
            put('pos-session-guests',   session.guest_count);
            put('pos-session-open-check', money(session.open_check || 0));
            var bp = document.getElementById('pos-session-bill-preview');
            if (bp) bp.dataset.sessionId = session.id;
            var rb = document.getElementById('pos-session-request-bill-form');
            if (rb && base) {
                rb.action = POS.route('tableBillRequested', { session: session.id });
                rb.style.display = (!session.status || session.status === 'open') ? '' : 'none';
            }
            bar.classList.remove('d-none');
            bar.style.display = '';
            var details = document.getElementById('pos-session-details');
            var actions = document.getElementById('pos-session-actions');
            if (details) details.classList.remove('d-none');
            if (actions) actions.classList.remove('d-none');
        }
        forceDineInMode();
        setHidden('restaurant_table_session_id', session.id);
        setHidden('restaurant_table_id', session.table_id || '');
        // TABLE-RESERVATION-2b: a freshly opened reserved table carries its customer — pre-attach it.
        // Guarded so a normal (non-reserved) open never clobbers an already-typed customer.
        if (session.customer_id || session.customer_name) {
            setHidden('customer_id', session.customer_id || '');
            setHidden('customer_name', session.customer_name || '');
            setHidden('customer_phone', session.customer_phone || '');
            if (window.posRenderCustomerChip) window.posRenderCustomerChip();
        }
        setCompleteSaleLabel(true);
        updateStartFreshLabel();
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, '', buildPosUrl({
                table_session_id: session.id,
                mode:             'dine_in',
                branch_id:        session.branch_id || (branchEl ? branchEl.value : ''),
            }));
        }
    }

    function refreshTableBoard(selectedSessionId) {
        var body = document.getElementById('table-board-body');
        if (!body || !body.dataset.boardUrl) return;
        var bid = branchEl ? branchEl.value : '{{ $selectedBranchId }}';
        var qs  = '?branch_id=' + encodeURIComponent(bid);
        if (selectedSessionId) qs += '&selected_session_id=' + encodeURIComponent(selectedSessionId);
        fetch(body.dataset.boardUrl + qs, { headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (data) { if (data && data.ok) body.innerHTML = data.html; })
        .catch(function () { /* leave the board as-is on failure */ });
    }

    function continueTableSession(sessionId, branchId, fallbackHref) {
        fetch(POS.route('tableSessionOpenOrders', { session: sessionId }), {
            headers: { 'Accept': 'application/json' },
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (!data.ok) { if (fallbackHref) window.location.href = fallbackHref; return; }
            var session = data.session || { id: sessionId, branch_id: branchId };
            if (!data.orders || !data.orders.length) {
                clearCart();                 // table is open but has no held order yet
                applyTableSession(session);
                refreshTableBoard(session.id);
                closeTableWorkspace();
                return;
            }
            showOpenOrdersChoice(data.orders, session);
        })
        .catch(function () { if (fallbackHref) window.location.href = fallbackHref; });
    }

    function continueExistingOrder(order, session) {
        applyTableSession(session);
        recallHeldSale(order);               // rebuilds cart + sets held id, in place
        refreshTableBoard(session.id);
        closeTableWorkspace();
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, '', buildPosUrl({
                held_sale_id:     order.id,
                table_session_id: session.id,
                mode:             'dine_in',
                branch_id:        session.branch_id || (branchEl ? branchEl.value : ''),
            }));
        }
    }

    const form             = document.getElementById('pos-sale-form');
    const productGrid      = document.getElementById('product-grid');
    const cartItemsEl      = document.getElementById('cart-items');
    const branchEl         = document.getElementById('branch_id');
    const searchEl         = document.getElementById('pos_search');
    const dynamicInputs    = document.getElementById('dynamic-pos-inputs');
    const paymentMethodEl  = document.getElementById('payment_method_id');
    const tenderedEl       = document.getElementById('tendered_amount');
    const transactionRefEl = document.getElementById('transaction_ref');
    const calculatorPanel  = document.getElementById('calculator-panel');
    const calcDisplay      = document.getElementById('calc-display');
    const orderTypeEl      = document.getElementById('order_type');
    const terminalEl       = document.getElementById('terminal_id');
    const customerEl       = document.getElementById('customer_id');

    /* ── DELIVERY-CHANNELS-1: channel + rider panel ─────────────────── */

    const deliveryPanelEl   = document.getElementById('delivery-panel');
    const deliveryChannelEl = document.getElementById('delivery_channel_id');
    const deliveryRiderWrap = document.getElementById('delivery-rider-wrap');
    const deliveryRiderEl   = document.getElementById('delivery_rider_id');
    const deliveryAddressEl = document.getElementById('delivery_address');

    function updateDeliveryPanel() {
        if (!deliveryPanelEl || !orderTypeEl) return;
        const isDelivery = orderTypeEl.value === 'delivery';
        deliveryPanelEl.style.display = isDelivery ? '' : 'none';
        if (deliveryChannelEl) deliveryChannelEl.required = isDelivery;

        // VEHICLE + WAITER: QUICK SALE only. Both fields show for quick-sale (and are required at
        // submit), and hide + clear for every other type so no stale value posts. Takeaway no longer
        // captures a vehicle. Restored on recall (recallHeldSale). TDZ-safe scoped lookup.
        {
            const isQuickSale = orderTypeEl.value === 'quick_sale';
            const vWrap = document.getElementById('vehicle-wrap');
            const vEl = document.getElementById('vehicle_number');
            if (vWrap) vWrap.style.display = isQuickSale ? 'inline-flex' : 'none';
            if (!isQuickSale && vEl) vEl.value = '';

            const wWrap = document.getElementById('qs-waiter-wrap');
            const wEl = document.getElementById('qs-waiter-select');
            if (wWrap) wWrap.style.display = isQuickSale ? 'inline-flex' : 'none';
            if (!isQuickSale && wEl) wEl.value = '';
        }

        // POS-UX-2: for delivery orders the phone stops being "optional" in spirit —
        // the rider needs a contact number. Label reflects that.
        const phoneLabel = document.getElementById('phone-label-text');
        if (phoneLabel) phoneLabel.textContent = isDelivery ? 'Customer Phone (needed for delivery)' : 'Customer Phone';

        if (!isDelivery) {
            // Never post stale channel/rider/address on a non-delivery sale.
            if (deliveryChannelEl) deliveryChannelEl.value = '';
            if (deliveryRiderEl)   deliveryRiderEl.value = '';
            if (deliveryRiderEl)   deliveryRiderEl.required = false;
            if (deliveryRiderWrap) deliveryRiderWrap.style.display = 'none';
            if (deliveryAddressEl) deliveryAddressEl.value = '';
            // TDZ-safe: this runs before the later script block declares `const deliveryChargeEl`.
            { const dcEl = document.getElementById('delivery_charge_amount'); if (dcEl) dcEl.value = ''; }
            return;
        }

        // Rider applies to own-delivery channels only.
        const opt = deliveryChannelEl ? deliveryChannelEl.selectedOptions[0] : null;
        const isOwn = !!(opt && opt.dataset.type === 'own');
        if (deliveryRiderWrap) deliveryRiderWrap.style.display = isOwn ? '' : 'none';
        if (deliveryRiderEl) deliveryRiderEl.required = isOwn;
        if (!isOwn && deliveryRiderEl) deliveryRiderEl.value = '';

        // Riders are branch-scoped: hide riders belonging to OTHER branches.
        if (deliveryRiderEl) {
            const branchId = (document.getElementById('branch_id') || {}).value || '';
            Array.prototype.forEach.call(deliveryRiderEl.options, function (o) {
                if (!o.value) return;
                const riderBranch = o.dataset.branch || '';
                o.hidden = !!(riderBranch && branchId && riderBranch !== branchId);
            });
            const sel = deliveryRiderEl.selectedOptions[0];
            if (sel && sel.hidden) deliveryRiderEl.value = '';
        }
    }

    if (orderTypeEl)      orderTypeEl.addEventListener('change', updateDeliveryPanel);
    if (branchEl)         branchEl.addEventListener('change', updateDeliveryPanel);
    if (deliveryChannelEl) deliveryChannelEl.addEventListener('change', updateDeliveryPanel);
    updateDeliveryPanel();

    /* ── POS-UX-2: terminal auto-select + remember ─────────────────────────
       Auto receipt/KOT printing is terminal-driven; a forgotten "No Terminal"
       silently disables printing. Remember the cashier's choice per branch and
       pre-select the branch's terminal when nothing is chosen. */

    const noTerminalWarning = document.getElementById('no-terminal-warning');

    function updateTerminalWarning() {
        if (noTerminalWarning) {
            noTerminalWarning.style.display = (terminalEl && terminalEl.value) ? 'none' : '';
        }
    }

    // POS-REMINDER-PAUSE-1: the Reminder switch for the selected terminal. OFF lasts until this
    // terminal's shift closes; the server decides, this only shows the state and asks for changes.
    var reminderWrap = document.getElementById('pos-reminder-status');
    var reminderBtn  = document.getElementById('pos-reminder-toggle');
    function renderReminderStatus(r, shiftOpen) {
        if (!reminderWrap || !reminderBtn) return;
        if (!r || !r.available) { reminderWrap.style.display = 'none'; return; }
        reminderWrap.style.display = '';
        reminderBtn.dataset.paused = r.paused ? '1' : '0';
        if (r.paused) {
            reminderBtn.className = 'btn btn-sm btn-warning py-0 fw-semibold';
            reminderBtn.innerHTML = '<i class="ti ti-bell-off me-1"></i>Reminder OFF';
            reminderBtn.title = 'Reminder slips paused' + (r.paused_by ? ' by ' + r.paused_by : '') +
                (r.paused_at ? ' at ' + r.paused_at : '') + ' until this shift closes. KOT and receipts still print.';
        } else {
            reminderBtn.className = 'btn btn-sm btn-outline-secondary py-0';
            reminderBtn.innerHTML = '<i class="ti ti-bell me-1"></i>Reminder ON';
            reminderBtn.title = 'Reminder slips print on this terminal.';
        }
        // The state is always visible; only a permitted user on an open shift can change it.
        // POS-RUNTIME: a runtime without the endpoint (capability reminderPause off) keeps the control disabled whatever the badge says.
        reminderBtn.disabled = !r.can_toggle || !shiftOpen || !POS.route('reminderPause');
    }

    function sendReminderPause(paused) {
        if (!terminalEl || !terminalEl.value) return;
        // POS-RUNTIME: the endpoint comes from the runtime (Cloud: its tenant.api.pos.reminder-pause route; Branch Server: the D2
        // twin on the local shift row; null = capability off). No literal path lives in this shared view.
        if (!POS.route('reminderPause')) { toast('error', POS.hintText('reminderPause')); return; }
        reminderBtn.disabled = true;
        fetch(POS.route('reminderPause'), {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept': 'application/json',
                'Content-Type': 'application/json',
            },
            credentials: 'same-origin',
            body: JSON.stringify({ terminal_id: terminalEl.value, paused: paused }),
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok) throw new Error(data.message || 'Reminder setting could not be changed.');
                return data;
            });
        }).then(function (data) {
            renderReminderStatus(data.reminder, true);
            toast('success', paused ? 'Reminder paused until this shift closes' : 'Reminder is ON');
        }).catch(function (e) {
            toast('error', e.message);
            refreshShiftStatus();
        });
    }

    if (reminderBtn) {
        reminderBtn.addEventListener('click', function () {
            var pausing = reminderBtn.dataset.paused !== '1';
            if (!pausing) { sendReminderPause(false); return; }
            var text = 'KOT and receipts still print. Reminder comes back ON by itself when this shift closes.';
            if (typeof Swal === 'undefined') {
                if (window.confirm('Pause Reminder slips on this terminal?\n\n' + text)) sendReminderPause(true);
                return;
            }
            Swal.fire({
                icon: 'question',
                title: 'Pause Reminder slips on this terminal?',
                text: text,
                showCancelButton: true,
                confirmButtonText: 'Pause',
                cancelButtonText: 'Keep ON',
                reverseButtons: true,
            }).then(function (result) {
                if (result.isConfirmed) sendReminderPause(true);
            });
        });
    }

    // SHIFT-TIMEZONE-BUSINESS-DATE-1 (R/S): reflect the selected terminal's open-shift status so
    // the cashier knows before ringing anything whether POS operations are allowed here.
    var _shiftStatusSeq = 0;
    function refreshShiftStatus() {
        var wrap = document.getElementById('pos-shift-status');
        if (!wrap || !terminalEl) return;
        var badge  = document.getElementById('pos-shift-badge');
        var detail = document.getElementById('pos-shift-detail');
        var link   = document.getElementById('pos-shift-open-link');
        var tid    = terminalEl.value || '';

        if (!tid) { wrap.style.display = 'none'; renderReminderStatus(null); return; }

        var seq = ++_shiftStatusSeq;
        fetch(POS.route('shiftStatus') + '?terminal_id=' + encodeURIComponent(tid), {
            headers: { 'Accept': 'application/json' }, credentials: 'same-origin'
        })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || seq !== _shiftStatusSeq) return; // ignore stale responses
                wrap.style.display = '';
                if (d.open) {
                    badge.className = 'badge bg-success';
                    badge.textContent = 'Shift open';
                    detail.textContent = 'Business date ' + (d.business_date || '') +
                        (d.opened_at ? ' · opened ' + d.opened_at : '');
                    if (link) link.style.display = 'none';
                } else {
                    badge.className = 'badge bg-danger';
                    badge.textContent = 'No open shift';
                    detail.textContent = 'POS operations are blocked on this terminal.';
                    if (link) link.style.display = '';
                }
                renderReminderStatus(d.reminder, !!d.open);
                // EDGE 0.9 CONTINUITY — shown only when the answer carries it (the Cloud never does): continuation or refusal reason.
                var cont = document.getElementById('pos-continuity-banner');
                if (cont) {
                    var text = (d.continuity && d.continuity.banner) ? String(d.continuity.banner) : '';
                    cont.textContent = text;
                    cont.className = 'badge ms-1 text-wrap text-start ' + (d.open ? 'bg-info text-dark' : 'bg-warning text-dark');
                    cont.style.display = text ? '' : 'none';
                }
                // One source of truth: retune the shop clock to THIS terminal's shift timezone +
                // business date + server epoch. Falls back to the branch business tz when closed.
                if (window.__setPosClock) {
                    window.__setPosClock({ tz: d.timezone, businessDate: d.business_date, serverEpochMs: d.server_epoch_ms });
                }
            })
            .catch(function () { /* status is advisory; never block the POS on a fetch error */ });
    }

    // Terminal-aware periodic resync: refresh shift status (tz + business date + server epoch) so a
    // long POS session stays aligned to the server for the currently selected terminal.
    setInterval(function () { refreshShiftStatus(); }, 300000);

    function autoSelectTerminal() {
        if (!terminalEl) return;
        if (terminalEl.value) { updateTerminalWarning(); return; }

        var branchId = branchEl ? branchEl.value : '';
        var saved = null;
        try { saved = localStorage.getItem('pos_terminal_' + branchId); } catch (e) {}

        // POS-DEFAULT-TERMINAL-1: a cashier with an ASSIGNED terminal (default_terminal_id) always
        // lands on THAT terminal, so their orders bind to it and print at its own printer — e.g. the
        // DTQ 2 cashier lands on T3, never T2 — regardless of what a shared/previous browser left in
        // localStorage. Falls back to the remembered terminal, then the first bound one.
        var userDefault = String(@json((int) (auth('tenant')->user()->default_terminal_id ?? 0)) || '');

        var inBranch = {}, first = '';
        for (var i = 0; i < terminalEl.options.length; i++) {
            var o = terminalEl.options[i];
            if (!o.value) continue;
            if (o.dataset.branch && o.dataset.branch !== branchId) continue;
            inBranch[o.value] = true;
            if (!first) first = o.value;   // first terminal of this branch
        }

        var candidate = (userDefault && inBranch[userDefault]) ? userDefault
                      : (saved && inBranch[saved]) ? saved
                      : first;

        if (candidate) terminalEl.value = candidate;
        updateTerminalWarning();
        // The header ("Branch · Terminal") was written before this pick and said "No terminal".
        if (window.__posUpdateContext) window.__posUpdateContext();
    }

    if (terminalEl) {
        terminalEl.addEventListener('change', function () {
            var branchId = branchEl ? branchEl.value : '';
            if (terminalEl.value) {
                try { localStorage.setItem('pos_terminal_' + branchId, terminalEl.value); } catch (e) {}
            }
            updateTerminalWarning();
            refreshShiftStatus();
        });
    }
    autoSelectTerminal();
    refreshShiftStatus();

    const posSidebarToggle = document.getElementById('pos-sidebar-toggle');
    if (posSidebarToggle) {
        posSidebarToggle.addEventListener('click', function () {
            const hidden = document.body.classList.toggle('nosidebar');
            posSidebarToggle.title = hidden ? 'Show navigation' : 'Hide navigation';
            posSidebarToggle.setAttribute('aria-label', posSidebarToggle.title);
            posSidebarToggle.querySelector('i').className = hidden
                ? 'ti ti-layout-sidebar-left-expand'
                : 'ti ti-layout-sidebar-left-collapse';
        });
    }

    let selectedParentCategory = '';
    let selectedChildCategory  = '';
    let selectedParentChildIds = [];   // KHATRI-MENU-2: child category ids of the selected parent
    // EMPTY-DEAL-PILL-1: category ids that hold a grid-visible product or an ACTIVE combo. The child
    // strip renders only these, so an emptied deal sub-category stops leaving a dead tab behind.
    const CATEGORY_HAS_CONTENT = @json($contentCategoryIds ?? []);
    let cart = [];

    /* helpers */

    function money(value) {
        return Number(value || 0).toFixed(2);
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, function (char) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[char];
        });
    }

    function isMeasurableProduct(product) {
        return !!(product && (product.allow_decimal_qty || ['weight', 'volume', 'length'].indexOf(product.unit_type) !== -1));
    }

    function qtyStep(product) {
        return isMeasurableProduct(product) ? 0.001 : 1;
    }

    function formatQty(qty, product) {
        return isMeasurableProduct(product)
            ? Number(qty || 0).toFixed(3)
            : String(Math.round(Number(qty || 0)));
    }

    function lineUnitLabel(item) {
        return item.unit_code || (item.product && item.product.unit_code) || '';
    }

    function selectedBranchId() {
        return Number(branchEl.value || 0);
    }

    function productPrice(product, variant) {
        const branchId = selectedBranchId();

        if (variant) {
            const exact = (product.branch_prices || []).find(function (p) {
                return Number(p.branch_id) === branchId && Number(p.product_variant_id || 0) === Number(variant.id);
            });
            if (exact) return Number(exact.selling_price || 0);
        }

        const base = (product.branch_prices || []).find(function (p) {
            return Number(p.branch_id) === branchId && !p.product_variant_id;
        });
        if (base) return Number(base.selling_price || 0);

        if (variant) return Number(variant.selling_price || product.price || 0);

        return Number(product.price || 0);
    }

    function activeModifierGroups(product) {
        var branchId = selectedBranchId();
        return (product.modifier_groups || [])
            .filter(function (group) {
                return !group.branch_id || Number(group.branch_id) === branchId;
            })
            .filter(function (group) {
                return (group.modifiers || []).length > 0;
            })
            .sort(function (a, b) {
                return Number(a.sort_order || 0) - Number(b.sort_order || 0);
            });
    }

    // PRODUCT-TILE-SKU-1: the SKU line earns its place only when it says something the name does not.
    //
    // Serves BOTH tiles: a product carries a `sku`, a deal carries a `code`, and both print in
    // the same slot under the name. Measured before wiring the deal tile: 272 of 1,557 products
    // repeat their own name, but 0 of 90 deals do — every deal code is a real one
    // (KF-PLAT-ALFAHAM-H, TK-D1). So today this changes no deal tile at all; it is wired so the
    // rule cannot disagree with itself the day someone files a deal whose code is just its name.
    //
    // A SKU exists to TELL THINGS APART. On some tenants every SKU is just the name in capitals, so
    // each tile printed the same words twice; on others it is a real code (KF-001, RM-BEEF) or a
    // scannable barcode, and hiding it would take away something the counter actually reads. So the
    // decision is per PRODUCT - not per tenant, and not a setting anyone has to keep true: rename a
    // product tomorrow and the tile re-decides by itself.
    //
    // Letters and digits only, because a name like "Biryani (1/2 kg)" is stored as BIRYANI-12-KG and
    // comparing punctuation would make two identical things look different.
    //
    // Search and barcode scanning still read product.sku and are deliberately untouched - a hidden
    // SKU is still findable, it is only not written on the tile.
    function labelSaysSomethingNew(label, name) {
        var flat = function (v) { return String(v || '').toUpperCase().replace(/[^A-Z0-9]/g, ''); };
        var code = flat(label);

        return code === '' || code !== flat(name);
    }

    function hasModifierGroups(product) {
        return activeModifierGroups(product).length > 0;
    }

    function normalizeModifiers(modifiers) {
        return (modifiers || []).map(function (modifier) {
            return {
                modifier_group_id: Number(modifier.modifier_group_id || 0),
                modifier_group_name: modifier.modifier_group_name || '',
                modifier_id: Number(modifier.modifier_id || 0),
                name: modifier.name || '',
                price_delta: Number(modifier.price_delta || 0),
            };
        }).filter(function (modifier) {
            return modifier.modifier_id > 0 && modifier.name;
        });
    }

    function modifierSignature(modifiers) {
        return normalizeModifiers(modifiers)
            .map(function (modifier) { return modifier.modifier_group_id + ':' + modifier.modifier_id; })
            .sort()
            .join('|');
    }

    function modifierPriceDelta(modifiers) {
        return normalizeModifiers(modifiers).reduce(function (sum, modifier) {
            return sum + Number(modifier.price_delta || 0);
        }, 0);
    }

    function cartKey(product, variant, modifiers, packUnitId) {
        // MEDICAL-COUNTER-1: a Strip and a Tablet of the same medicine are two cart lines.
        return product.id + ':' + (variant ? variant.id : 0) + ':' + modifierSignature(modifiers)
            + (packUnitId ? ':p' + packUnitId : '');
    }

    // ITEM-NOTE-1: a line with a typed instruction is its own cart line — "2 Biryani" and
    // "1 Biryani · less spicy" never fold together. The key carries a short hash of the note,
    // never the note itself, so it stays inside the server's 120-character line key.
    function noteHash(note) {
        var h = 5381;
        for (var i = 0; i < note.length; i++) { h = ((h << 5) + h + note.charCodeAt(i)) | 0; }
        return (h >>> 0).toString(36);
    }
    function noteKey(key, note) { return note ? key + ':n' + noteHash(note) : key; }
    function cleanItemNote(value) { return String(value || '').replace(/\s+/g, ' ').trim().slice(0, 190); }
    function itemNoteOnHere() { return !!itemNoteBranches[String(selectedBranchId())]; }
    var _addNote = null;   // the instruction a line keeps when "Edit options" takes it out and adds it back

    function openItemNote(item) {
        if (!window.Swal) return;
        Swal.fire({
            title: 'Instruction for the kitchen',
            text: item.name + (item.variant_name ? ' (' + item.variant_name + ')' : ''),
            input: 'text',
            inputValue: item.kitchen_note || '',
            inputPlaceholder: 'e.g. less spicy, no onion',
            inputAttributes: { maxlength: 190, autocomplete: 'off' },
            showCancelButton: true,
            showDenyButton: !!item.kitchen_note,
            confirmButtonText: 'Save',
            denyButtonText: 'Remove',
            cancelButtonText: 'Cancel',
        }).then(function (res) {
            if (res.isDismissed || cart.indexOf(item) === -1) return;
            var note = res.isDenied ? '' : cleanItemNote(res.value);
            var base = item.kitchen_note ? String(item.key).replace(/:n[0-9a-z]+$/, '') : String(item.key);
            item.kitchen_note = note || null;
            item.key = noteKey(base, item.kitchen_note);
            if (item.client_line_key) item.client_line_key = item.key;
            renderCart();
        });
    }

    function availableQty(product, variant) {
        const branchId = selectedBranchId();
        if (product.is_stock_tracked) {
            if (variant && variant.stock_by_branch) return Number(variant.stock_by_branch[branchId] || 0);
            return Number((product.stock_by_branch || {})[branchId] || 0);
        }
        // Recipe/service product: availability = how many can be MADE from ingredient stock.
        if (product.is_recipe && product.makeable_by_branch) {
            return Number(product.makeable_by_branch[branchId] || 0);
        }
        return null; // plain service (no ingredients) — unlimited
    }

    // NEGATIVE-STOCK-SETTING-1B: does the currently selected branch allow
    // selling stock-out items (official stock may go negative)? Read live from
    // the branch option so it always matches the selected branch.
    function branchAllowsNegative() {
        var sel = document.getElementById('branch_id');
        var opt = sel && sel.selectedOptions ? sel.selectedOptions[0] : null;
        return !!(opt && opt.dataset.allowNegative === '1');
    }

    function backorderToast(name) {
        toast('warning', 'Backorder — ' + name + ' stock will go negative');
    }

    // How many of a combo can be made right now = the lowest of its components'
    // availability ÷ the qty each combo needs. Returns { makeable, limiting }:
    //   makeable = null → unlimited (all components are plain services)
    //   makeable = 0    → unavailable; `limiting` names the blocking component.
    function comboAvailability(combo) {
        var makeable = Infinity;
        var limiting = null;
        (combo.components || []).forEach(function (component) {
            var product = products.find(function (p) { return Number(p.id) === Number(component.product_id); });
            if (!product) { makeable = 0; limiting = component.product_name || 'a component'; return; }
            var variant = (product.variants || []).find(function (v) {
                return Number(v.id) === Number(component.product_variant_id);
            }) || null;
            var avail = availableQty(product, variant);   // null = unlimited service
            if (avail === null) return;
            var perCombo = Number(component.quantity || 1) || 1;
            var canMake  = Math.floor(avail / perCombo);
            if (canMake < makeable) { makeable = canMake; limiting = product.name; }
        });
        if (makeable === Infinity) return { makeable: null, limiting: null };
        return { makeable: Math.max(0, makeable), limiting: limiting };
    }

    // Name of the ingredient limiting a recipe product at the current branch (for messages).
    function limitingIngredient(product) {
        if (product && product.is_recipe && product.limiting_ingredient_by_branch) {
            return product.limiting_ingredient_by_branch[selectedBranchId()] || null;
        }
        return null;
    }

    // Blocking message when a product can't be added / increased beyond availability.
    function unavailableMessage(product, available) {
        if (product.is_recipe) {
            var ing = limitingIngredient(product);
            if (available <= 0) {
                return product.name + ' cannot be added. ' + (ing ? ing + ' stock is insufficient.' : 'Ingredients are insufficient.');
            }
            return 'Only ' + available + ' of ' + product.name + ' can be made. ' + (ing ? ing + ' stock is insufficient.' : '');
        }
        if (available <= 0) {
            return product.name + ' is out of stock.';
        }
        return 'Insufficient stock for ' + product.name + '. Available: ' + available;
    }

    // Prominent blocking message (SweetAlert when present, else a toast — never a native alert).
    function blockAlert(message) {
        if (typeof Swal !== 'undefined') {
            Swal.fire({ icon: 'warning', title: 'Not available', text: message, confirmButtonColor: '#caa23f' });
        } else {
            toast('warning', message);
        }
    }

    function lineTax(product, qty, price, discount) {
        if (!product.is_taxable || Number(product.tax_rate_percent || 0) <= 0) return 0;
        return (Math.max((qty * price) - discount, 0) * Number(product.tax_rate_percent || 0)) / 100;
    }

    function initials(name) {
        return String(name || '?').split(' ').map(function (p) { return p[0]; }).join('').substring(0, 2).toUpperCase();
    }

    /* product grid */

    function renderProducts() {
        const query = searchEl.value.toLowerCase().trim();
        const dealsOnly = selectedParentCategory === '__deals__';

        const filtered = dealsOnly ? [] : products.filter(function (product) {
            // COMBO-COMPONENT-VISIBILITY: combo-only fillers ride in the payload (so a combo isn't
            // falsely "out of stock") but must never render as a sellable grid tile.
            if (product.pos_grid_visible === false) return false;
            // KHATRI-MENU-2: a parent pill matches its OWN products AND its children's products
            // (menu items now live in child categories like "Saada"/"Non-Saada").
            const matchParent = !selectedParentCategory
                || Number(product.category_id) === Number(selectedParentCategory)
                || selectedParentChildIds.includes(Number(product.category_id));
            const matchChild  = !selectedChildCategory  || Number(product.category_id) === Number(selectedChildCategory);

            const barcodeMatch = (product.barcodes || []).some(function (barcode) {
                return String(barcode).toLowerCase().includes(query);
            });

            const textMatch = !query
                || String(product.name).toLowerCase().includes(query)
                || String(product.sku || '').toLowerCase().includes(query)
                || String(product.generic || '').toLowerCase().includes(query)
                || barcodeMatch;

            return textMatch && (selectedChildCategory ? matchChild : matchParent);
        });

        // MEDICAL-COUNTER-1: a list (stock, the batch sold first, price per pack) instead of tiles.
        if (medicalCounter) { medRenderList(filtered, query); return; }

        productGrid.innerHTML = '';

        // POS-COMBO-CATEGORY-1 combo visibility:
        //   • "All" and "Deals" → every combo (Deals stays the catch-all of all deals).
        //   • a category tab → the combos filed to that category (parent, its child, or a child match)
        //     — so a deal filed to its MAIN product's category also shows alongside that product.
        const allOrDeals = dealsOnly || (!selectedParentCategory && !selectedChildCategory);
        const filteredCombos = combos.filter(function (combo) {
            const catId = Number(combo.category_id || 0);
            // Mirror the product filter: a selected CHILD narrows to THAT child only; otherwise a
            // selected parent matches its own combos + all of its children's.
            const matchCat = selectedChildCategory
                ? (catId === Number(selectedChildCategory))
                : (catId && (Number(catId) === Number(selectedParentCategory) || selectedParentChildIds.includes(catId)));
            if (!(allOrDeals || matchCat)) return false;
            return !query
                || String(combo.name).toLowerCase().includes(query)
                || String(combo.code || '').toLowerCase().includes(query);
        });

        filteredCombos.forEach(function (combo) {
            const avail      = comboAvailability(combo);
            const isOut      = avail.makeable !== null && avail.makeable <= 0;
            const isLow      = !isOut && avail.makeable !== null && avail.makeable <= 5;
            const negOk      = branchAllowsNegative();
            const badgeClass = isOut ? (negOk ? 'stock-backorder' : 'stock-out') : (isLow ? 'stock-low' : '');
            const badgeText  = isOut ? (negOk ? 'Backorder' : 'Unavailable') : 'Combo';
            const note       = isOut
                ? '<div class="small ' + (negOk ? 'text-warning' : 'text-danger') + ' mt-2">' + escapeHtml(avail.limiting || 'A component') + ' out of stock</div>'
                : '<div class="small text-muted mt-2">' + combo.components.length + ' items' + (isLow ? ' &middot; makes ' + avail.makeable : '') + '</div>';

            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'product-tile' + (isOut && !negOk ? ' stock-out' : '');
            button.innerHTML =
                '<div class="product-avatar"><i class="ti ti-package"></i></div>' +
                '<div class="fw-bold mb-1 product-name">' + escapeHtml(combo.name) + '</div>' +
                (labelSaysSomethingNew(combo.code, combo.name)
                    ? '<div class="text-muted small mb-2">' + escapeHtml(combo.code || 'Combo') + '</div>'
                    : '') +
                '<div class="tile-footer">' +
                    '<span class="fw-bold product-price">' + money(combo.price) + '</span>' +
                    '<span class="stock-badge ' + badgeClass + '">' + badgeText + '</span>' +
                '</div>' +
                note;

            button.addEventListener('click', function () { addComboToCart(combo); });
            productGrid.appendChild(button);
        });

        filtered.forEach(function (product) {
            const variant    = product.variants && product.variants.length ? product.variants[0] : null;
            const qty        = availableQty(product, variant);
            const price      = productPrice(product, variant);
            const isRecipe   = !product.is_stock_tracked && product.is_recipe;
            const negAllowed = branchAllowsNegative();
            const stockClass = qty === null ? 'stock-svc' : qty <= 0 ? (negAllowed ? 'stock-backorder' : 'stock-out') : qty <= 5 ? 'stock-low' : 'stock-ok';
            const stockText  = qty === null
                ? 'Service'
                : (qty <= 0 ? (negAllowed ? 'Backorder' : 'Out') : (isRecipe ? 'Makes ' + qty : 'Stock ' + qty));

            // POS-UX-1: real product image on the tile when available.
            const avatarHtml = product.image_url
                ? '<div class="product-avatar has-img"><img src="' + escapeHtml(product.image_url) + '" alt="" loading="lazy"></div>'
                : '<div class="product-avatar">' + escapeHtml(initials(product.name)) + '</div>';

            const button     = document.createElement('button');
            button.type      = 'button';
            button.className = 'product-tile';
            button.innerHTML =
                avatarHtml +
                '<div class="fw-bold mb-1 product-name">' + escapeHtml(product.name) + '</div>' +
                (labelSaysSomethingNew(product.sku, product.name)
                    ? '<div class="text-muted small mb-2">' + escapeHtml(product.sku || 'No SKU') + '</div>'
                    : '') +
                '<div class="tile-footer">' +
                    '<span class="fw-bold product-price">' + money(price) + '</span>' +
                    '<span class="stock-badge ' + stockClass + '">' + stockText + '</span>' +
                '</div>' +
                (product.is_taxable ? '<div class="small text-muted mt-2">Tax ' + product.tax_rate_percent + '%</div>' : '') +
                (hasModifierGroups(product) ? '<div class="small text-primary mt-1"><i class="ti ti-adjustments-horizontal me-1"></i>Customizable</div>' : '');

            button.addEventListener('click', function () { addToCart(product, variant); });
            productGrid.appendChild(button);
        });

        if (!filtered.length && !filteredCombos.length) {
            productGrid.innerHTML = '<div class="alert alert-info" role="status">No products found.</div>';
        }
    }

    /* cart */

    var _qtyModal = null;
    var _qtyModalProduct = null;
    var _qtyModalVariant = null;
    var _modifierModal = null;
    var _modifierModalProduct = null;
    var _modifierModalVariant = null;
    var _modifierModalQty = 1;
    var _modifierModalEditKey = null;   // when set, confirm edits this cart line instead of adding

    function openQtyModal(product, variant) {
        _qtyModalProduct = product;
        _qtyModalVariant = variant || null;

        var price = productPrice(product, variant);
        var unit  = product.unit_code || 'unit';

        document.getElementById('qty-modal-product-name').textContent = product.name;
        document.getElementById('qty-modal-unit').textContent = unit ? '(' + unit + ')' : '';
        document.getElementById('qty-modal-price-hint').textContent = money(price) + ' per ' + unit;

        var qtyInput    = document.getElementById('qty-modal-input');
        var amountInput = document.getElementById('qty-modal-amount-input');
        qtyInput.step   = product.quantity_step || 0.001;
        qtyInput.min    = product.quantity_step || 0.001;
        qtyInput.value  = '';
        amountInput.value = '';
        document.getElementById('qty-modal-error').hidden = true;
        buildQtyModalUnits(product);

        if (!_qtyModal) {
            _qtyModal = new bootstrap.Modal(document.getElementById('qtyEntryModal'));
        }
        _qtyModal.show();
        setTimeout(function () { qtyInput.focus(); }, 250);
    }

    document.getElementById('qty-modal-amount-input').addEventListener('input', function () {
        if (!_qtyModalProduct) return;
        var amount = parseFloat(this.value) || 0;
        var price  = productPrice(_qtyModalProduct, _qtyModalVariant);
        if (price > 0 && amount > 0) {
            var to = _qtyModalUnit ? _qtyModalUnit.to_stock : 1;
            document.getElementById('qty-modal-input').value = (amount / price / to).toFixed(to < 1 ? Math.max(0, 3 - Math.round(-Math.log10(to))) : 3);
        }
    });

    document.getElementById('qty-modal-confirm').addEventListener('click', function () {
        var qty = parseFloat(document.getElementById('qty-modal-input').value) || 0;
        if (qty <= 0) { document.getElementById('qty-modal-input').focus(); return; }
        var u = _qtyModalUnit;
        if (u && Math.abs(u.to_stock - 1) > 1e-9) {
            var raw = qty * u.to_stock, stockQty = Math.round(raw * 1000) / 1000;
            if (stockQty <= 0 || Math.abs(raw - stockQty) > 1e-7) {
                var err = document.getElementById('qty-modal-error');
                err.textContent = 'That is finer than the stock keeps — the smallest step is ' + qtyModalStep(u) + ' ' + u.label + '.';
                err.hidden = false;
                document.getElementById('qty-modal-input').focus();
                return;
            }
            if (_qtyModal) _qtyModal.hide();
            addToCart(_qtyModalProduct, _qtyModalVariant, stockQty, undefined, undefined, { quantity: qty, unit_code: u.code, label: u.label });
            return;
        }
        if (_qtyModal) _qtyModal.hide();
        addToCart(_qtyModalProduct, _qtyModalVariant, qty);
    });

    document.getElementById('qty-modal-input').addEventListener('keydown', function (event) {
        if (event.key === 'Enter') { event.preventDefault(); document.getElementById('qty-modal-confirm').click(); }
    });

    // UNITS-PACKS F2: the units the weight popup offers for this item (g / kg), the stock unit picked first.
    var _qtyModalUnit = null;
    function qtyModalStep(u) { return Math.round(0.001 / (u ? u.to_stock : 1) * 1000000) / 1000000; }
    function buildQtyModalUnits(product) {
        var units = product.entry_units || [], wrap = document.getElementById('qty-modal-units-wrap'), group = document.getElementById('qty-modal-units');
        group.innerHTML = '';
        _qtyModalUnit = null;
        if (units.length < 2) { wrap.hidden = true; return; }
        units.forEach(function (u) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = 'btn btn-outline-primary'; b.textContent = u.label; b.dataset.code = u.code;
            b.addEventListener('click', function () { pickQtyModalUnit(u); document.getElementById('qty-modal-input').focus(); });
            group.appendChild(b);
        });
        wrap.hidden = false;
        pickQtyModalUnit(units.find(function (u) { return Math.abs(u.to_stock - 1) < 1e-9; }) || units[units.length - 1]);
    }
    function pickQtyModalUnit(u) {
        _qtyModalUnit = u;
        document.querySelectorAll('#qty-modal-units button').forEach(function (b) {
            var on = b.dataset.code === u.code;
            b.classList.toggle('btn-primary', on); b.classList.toggle('btn-outline-primary', !on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        var input = document.getElementById('qty-modal-input');
        input.step = qtyModalStep(u); input.min = qtyModalStep(u); input.value = '';
        document.getElementById('qty-modal-unit').textContent = '(' + u.label + ')';
        document.getElementById('qty-modal-error').hidden = true;
    }
    function enteredLabel(product, code) {
        var u = ((product && product.entry_units) || []).find(function (x) { return x.code === code; });
        return u ? u.label : String(code || '').toLowerCase();
    }

    function openModifierModal(product, variant, qty, preselectedIds, editKey) {
        _modifierModalProduct = product;
        _modifierModalVariant = variant || null;
        _modifierModalQty = qty || 1;
        _modifierModalEditKey = editKey || null;
        var preselect = Array.isArray(preselectedIds) ? preselectedIds.map(Number) : null;

        var groups = activeModifierGroups(product);
        var basePrice = productPrice(product, variant);
        var body = document.getElementById('modifier-modal-groups');
        document.getElementById('modifier-modal-product-name').textContent = product.name;
        document.getElementById('modifier-modal-price-hint').textContent = money(basePrice) + ' base price';

        body.innerHTML = groups.map(function (group) {
            var maxText = group.max_select ? group.max_select : 'Any';
            var rules = (group.is_required ? 'Required' : 'Optional') + ' · ' + Number(group.min_select || 0) + ' min / ' + maxText + ' max';
            var inputType = Number(group.max_select || 0) === 1 ? 'radio' : 'checkbox';
            var options = (group.modifiers || []).map(function (modifier) {
                var inputName = inputType === 'radio'
                    ? 'modifier_group_' + group.id
                    : 'modifier_group_' + group.id + '[]';
                var checked = (preselect ? preselect.indexOf(Number(modifier.id)) !== -1 : modifier.is_default) ? ' checked' : '';
                var price = Number(modifier.price_delta || 0);
                var priceText = price === 0 ? '' : ' <span class="text-muted">(' + (price > 0 ? '+' : '') + money(price) + ')</span>';

                return '<label class="list-group-item d-flex align-items-center justify-content-between gap-3">' +
                    '<span><input class="form-check-input me-2" type="' + inputType + '" name="' + inputName + '" value="' + modifier.id + '"' +
                        ' data-modifier-input data-group-id="' + group.id + '"' +
                        ' data-group-name="' + escapeHtml(group.name) + '"' +
                        ' data-modifier-name="' + escapeHtml(modifier.name) + '"' +
                        ' data-price-delta="' + price + '"' + checked + '> ' +
                        escapeHtml(modifier.name) + priceText + '</span>' +
                    '</label>';
            }).join('');

            return '<div class="mb-3" data-modifier-group="' + group.id + '" data-min="' + Number(group.min_select || 0) + '" data-max="' + (group.max_select || '') + '">' +
                '<div class="d-flex align-items-center justify-content-between mb-1">' +
                    '<strong>' + escapeHtml(group.name) + '</strong>' +
                    '<span class="small text-muted">' + rules + '</span>' +
                '</div>' +
                '<div class="list-group">' + options + '</div>' +
                '<div class="small text-danger mt-1 d-none" data-modifier-error></div>' +
            '</div>';
        }).join('');

        if (!_modifierModal) {
            _modifierModal = new bootstrap.Modal(document.getElementById('modifierEntryModal'));
        }
        _modifierModal.show();
    }

    function selectedModifiersFromModal() {
        var selected = [];
        document.querySelectorAll('#modifier-modal-groups [data-modifier-input]:checked').forEach(function (input) {
            selected.push({
                modifier_group_id: Number(input.dataset.groupId || 0),
                modifier_group_name: input.dataset.groupName || '',
                modifier_id: Number(input.value || 0),
                name: input.dataset.modifierName || '',
                price_delta: Number(input.dataset.priceDelta || 0),
            });
        });
        return selected;
    }

    function validateModifierModal() {
        var ok = true;
        document.querySelectorAll('#modifier-modal-groups [data-modifier-group]').forEach(function (groupEl) {
            var min = Number(groupEl.dataset.min || 0);
            var max = groupEl.dataset.max === '' ? null : Number(groupEl.dataset.max || 0);
            var count = groupEl.querySelectorAll('[data-modifier-input]:checked').length;
            var error = groupEl.querySelector('[data-modifier-error]');
            error.classList.add('d-none');
            error.textContent = '';

            if (count < min) {
                ok = false;
                error.textContent = 'Select at least ' + min + ' option' + (min === 1 ? '' : 's') + '.';
                error.classList.remove('d-none');
            } else if (max !== null && count > max) {
                ok = false;
                error.textContent = 'Select no more than ' + max + ' option' + (max === 1 ? '' : 's') + '.';
                error.classList.remove('d-none');
            }
        });
        return ok;
    }

    document.getElementById('modifier-modal-confirm').addEventListener('click', function () {
        if (!validateModifierModal()) return;
        var modifiers = selectedModifiersFromModal();
        if (_modifierModal) _modifierModal.hide();
        if (_modifierModalEditKey) {
            // Editing an existing line: drop it, then re-add with the new modifiers.
            // addToCart re-keys by modifier signature and re-folds the price delta.
            var idx = cart.findIndex(function (row) { return row.key === _modifierModalEditKey; });
            if (idx !== -1) { _addNote = cart[idx].kitchen_note || null; cart.splice(idx, 1); }   // ITEM-NOTE-1: the instruction stays
            _modifierModalEditKey = null;
        }
        addToCart(_modifierModalProduct, _modifierModalVariant, _modifierModalQty, modifiers);
        _addNote = null;
    });

    function updateComboComponents(parentKey) {
        var header = cart.find(function (item) { return item.key === parentKey; });
        if (!header) return;

        cart.forEach(function (item) {
            if (item.parent_key === parentKey && item.line_kind === 'component') {
                item.quantity = Number(item.combo_component_qty || 0) * Number(header.quantity || 0);
            }
        });
    }

    function addComboToCart(combo) {
        // F-1 (15 Nov 2026, browser regression run 6): deals/combos bypassed the standby gate — same refusal as addToCart.
        if (window.POS && typeof POS.canMutate === 'function' && !POS.canMutate()) { POS.notifyNoMutate(); return; }
        var avail = comboAvailability(combo);
        if (avail.makeable !== null && avail.makeable <= 0) {
            if (!branchAllowsNegative()) {
                blockAlert(combo.name + ' is unavailable — '
                    + (avail.limiting ? avail.limiting + ' is out of stock' : 'a component is out of stock') + '.');
                return;
            }
            backorderToast(combo.name);
        }

        var key = 'combo:' + combo.id;
        var existing = cart.find(function (item) { return item.key === key; });

        if (existing) {
            var nextQty = Number(existing.quantity || 0) + 1;
            if (avail.makeable !== null && nextQty > avail.makeable) {
                if (!branchAllowsNegative()) {
                    blockAlert('Only ' + avail.makeable + ' × ' + combo.name + ' can be made right now'
                        + (avail.limiting ? ' (' + avail.limiting + ')' : '') + '.');
                    return;
                }
                backorderToast(combo.name);
            }
            existing.quantity = nextQty;
            updateComboComponents(key);
            renderCart();
            return;
        }

        var headerProduct = products.find(function (product) {
            return Number(product.id) === Number(combo.header_product_id);
        });

        if (!headerProduct) {
            blockAlert('Combo cannot be added because its header product is unavailable.');
            return;
        }

        cart.push({
            key: key,
            client_line_key: key,
            line_kind: 'combo_header',
            combo_id: combo.id,
            product_id: headerProduct.id,
            product_variant_id: null,
            name: combo.name,
            variant_name: null,
            unit_code: '',
            quantity: 1,
            unit_price: Number(combo.price || 0),
            base_unit_price: Number(combo.price || 0),
            modifiers: [],
            discount_amount: 0,
            tax_amount: 0,
            product: Object.assign({}, headerProduct, { is_taxable: false, tax_rate_percent: 0 }),
            variant: null,
            combo_components: combo.components || [],
        });

        (combo.components || []).forEach(function (component) {
            var product = products.find(function (item) {
                return Number(item.id) === Number(component.product_id);
            });
            if (!product) return;

            var variant = (product.variants || []).find(function (item) {
                return Number(item.id) === Number(component.product_variant_id);
            }) || null;

            cart.push({
                key: key + ':component:' + component.id,
                client_line_key: key + ':component:' + component.id,
                parent_key: key,
                parent_client_line_key: key,
                line_kind: 'component',
                combo_id: combo.id,
                combo_component_qty: Number(component.quantity || 1),
                product_id: product.id,
                product_variant_id: variant ? variant.id : null,
                name: product.name,
                variant_name: variant ? variant.name : null,
                unit_code: component.unit_code || product.unit_code || '',
                quantity: Number(component.quantity || 1),
                unit_price: 0,
                base_unit_price: 0,
                modifiers: [],
                discount_amount: 0,
                tax_amount: 0,
                product: product,
                variant: variant,
            });
        });

        renderCart();
    }

    function addToCart(product, variant, forceQty, selectedModifiers, pack, entered) {
        // F-1 (8 Nov 2026): a runtime that cannot write (Edge STANDBY / handback) refuses to grow the cart and says why —
        // the server would refuse the quote anyway (422) and the cashier must not build a bill nobody can take. Online:
        // POS.canMutate() is always true. An existing cart is left as it is.
        if (window.POS && typeof POS.canMutate === 'function' && !POS.canMutate()) { POS.notifyNoMutate(); return; }
        // MEDICAL-COUNTER-1: a medicine goes in by its pack (a scanned Box = 1 Box; a click = 1 Strip).
        if (medicalCounter && product && product.med && !hasModifierGroups(product) && !(selectedModifiers && selectedModifiers.length)) {
            medAdd(product, variant, forceQty, pack);
            return;
        }
        ensureSaleUuid();  // SALE-IDEMPOTENCY-1: a logical sale begins at first item
        var modifiers = normalizeModifiers(selectedModifiers || []);
        var keepNote  = _addNote; _addNote = null;   // ITEM-NOTE-1
        var key       = noteKey(cartKey(product, variant, modifiers), keepNote);
        var existing  = cart.find(function (item) { return item.key === key; });
        var stockQty  = availableQty(product, variant);
        var measurable = isMeasurableProduct(product);

        if (stockQty !== null && stockQty <= 0) {
            if (!branchAllowsNegative()) { blockAlert(unavailableMessage(product, 0)); return; }
            backorderToast(product.name);
        }

        if (forceQty === undefined && measurable) {
            openQtyModal(product, variant);
            return;
        }

        var addQty = forceQty !== undefined ? parseFloat(forceQty) : 1;
        if (!measurable) { addQty = Math.max(Math.round(addQty || 1), 1); }
        if (!addQty || addQty <= 0) return;

        if (!selectedModifiers && hasModifierGroups(product)) {
            openModifierModal(product, variant, addQty);
            return;
        }

        if (existing) {
            var newQty = measurable
                ? parseFloat((Number(existing.quantity || 0) + addQty).toFixed(3))
                : Number(existing.quantity || 0) + addQty;
            if (stockQty !== null && newQty > stockQty + 0.0001) {
                if (!branchAllowsNegative()) {
                    blockAlert(unavailableMessage(product, stockQty));
                    return;
                }
                backorderToast(product.name);
            }
            existing.quantity = newQty;
            existing.entered_quantity = null; existing.entered_unit_code = null; existing.entered_label = null;   // now a sum: said in the stock unit
        } else {
            if (stockQty !== null && addQty > stockQty + 0.0001) {
                if (!branchAllowsNegative()) {
                    blockAlert(unavailableMessage(product, stockQty));
                    return;
                }
                backorderToast(product.name);
            }
            var price = productPrice(product, variant) + modifierPriceDelta(modifiers);
            cart.push({
                key:                key,
                product_id:         product.id,
                product_variant_id: variant ? variant.id : null,
                name:               product.name,
                variant_name:       variant ? variant.name : null,
                unit_code:          product.unit_code || '',
                quantity:           measurable ? parseFloat(addQty.toFixed(3)) : addQty,
                unit_price:         price,
                base_unit_price:    productPrice(product, variant),
                modifiers:          modifiers,
                kitchen_note:       keepNote || null,   // ITEM-NOTE-1
                discount_amount:    0,
                tax_amount:         lineTax(product, addQty, price, 0),
                product:            product,
                variant:            variant || null,
                _dbLineId:          null,
                kot_sent:           false,
                kot_sent_quantity:  0,
                // UNITS-PACKS F2: what the cashier typed ("250 g"); the quantity above is in the stock unit.
                entered_quantity:   entered ? entered.quantity : null,
                entered_unit_code:  entered ? entered.unit_code : null,
                entered_label:      entered ? entered.label : null,
            });
        }

        renderCart();
    }

    // POS-UX-2: primary actions only make sense with items in the cart —
    // dim them on empty so the cashier's eye goes to scanning first.
    function updateCartActionStates() {
        var empty = !cart.length;
        ['complete-sale-btn', 'hold-sale-btn', 'bill-preview-btn'].forEach(function (id) {
            var b = document.getElementById(id);
            if (b) {
                b.disabled = empty || buttonIsBusy(b);
                // F-1: a gated button (data-pos-gate, STANDBY / handback) stays disabled whatever the cart does.
                if (b.getAttribute('data-pos-gate') === '1') { b.disabled = true; }
                b.classList.toggle('opacity-50', empty);
            }
        });
    }

    function upsertVoidItem(item, quantity, voidData) {
        window._voidItems = (window._voidItems || []).filter(function (entry) {
            return Number(entry.old_line_id) !== Number(item._dbLineId);
        });
        if (quantity > 0) {
            window._voidItems.push({
                old_line_id: item._dbLineId,
                quantity: quantity,
                reason_id: voidData.reason_id,
                manager_approval_id: voidData.manager_approval_id,
                product_name: item.product_name || item.product?.name || '',
            });
        }
    }

    function applyItemQuantity(index, newQuantity) {
        const item = cart[index];
        if (!item) return;
        if (newQuantity <= 0.0001) {
            if (item.line_kind === 'combo_header') {
                cart = cart.filter(function (row) { return row.key !== item.key && row.parent_key !== item.key; });
            } else {
                cart.splice(index, 1);
            }
        } else {
            item.quantity = item.pack_unit_id && !medicalCounter ? Math.max(1, Math.round(newQuantity)) : newQuantity;
            item.entered_quantity = null; item.entered_unit_code = null; item.entered_label = null;
            if (item.line_kind === 'combo_header') updateComboComponents(item.key);
        }
        renderCart();
    }

    function requestComboQuantity(index, newQuantity) {
        const header = cart[index];
        const components = cart.filter(function (row) {
            return row.line_kind === 'component' && row.parent_key === header.key;
        });
        const cancellations = components.map(function (component) {
            const sent = Number(component.kot_sent_quantity || (component.kot_sent ? component.quantity : 0) || 0);
            const target = Math.max(Number(component.combo_component_qty || 0) * Math.max(newQuantity, 0), 0);
            return {
                item: component,
                line_id: Number(component._dbLineId || 0),
                quantity: Math.max(sent - Math.min(target, sent), 0),
            };
        }).filter(function (entry) { return entry.quantity > 0.000001; });

        if (!cancellations.length) {
            applyItemQuantity(index, newQuantity);
            return;
        }
        if (!_currentHeldSaleId || cancellations.some(function (entry) { return !entry.line_id; })) {
            toast('error', 'Recall the held order before cancelling a deal already sent to kitchen.');
            return;
        }
        if (!voidReasons.length) {
            toast('error', 'Configure an active void reason before cancelling KOT items.');
            return;
        }

        const options = {};
        voidReasons.forEach(function (reason) { options[reason.id] = reason.name; });
        Swal.fire({
            title: 'Cancel Sent Deal Quantity',
            text: 'Select a reason. The kitchen will receive cancellation lines for every affected deal component.',
            input: 'select',
            inputOptions: options,
            inputPlaceholder: 'Select reason',
            showCancelButton: true,
            confirmButtonText: 'Continue',
            inputValidator: function (value) { return value ? undefined : 'Select a cancellation reason'; },
        }).then(function (result) {
            if (!result.isConfirmed) return;
            const reasonId = result.value;
            const finish = function (approvalId) {
                cancellations.forEach(function (entry) {
                    upsertVoidItem(entry.item, entry.quantity, {
                        reason_id: reasonId,
                        manager_approval_id: approvalId,
                    });
                });
                applyItemQuantity(index, newQuantity);
            };

            if (currentCancellationMode('line') === 'auto_approve') {
                finish(null);
                return;
            }

            const approvalLines = cancellations.map(function (entry) {
                return { line_id: entry.line_id, quantity: entry.quantity };
            }).sort(function (a, b) { return a.line_id - b.line_id; });
            showManagerPinModal('void_kot_items', {
                sales_order_id: _currentHeldSaleId,
                cancellations: approvalLines,
            }, finish);
        });
    }

    function requestItemQuantity(index, newQuantity) {
        const item = cart[index];
        if (!item) return;
        if (item.line_kind === 'combo_header') {
            requestComboQuantity(index, newQuantity);
            return;
        }
        const sentQuantity = Number(item.kot_sent_quantity || (item.kot_sent ? item.quantity : 0) || 0);
        const cancelQuantity = Math.max(sentQuantity - Math.min(Math.max(newQuantity, 0), sentQuantity), 0);

        if (cancelQuantity <= 0.000001) {
            if (item._dbLineId) upsertVoidItem(item, 0, {});
            applyItemQuantity(index, newQuantity);
            return;
        }
        if (!_currentHeldSaleId || !item._dbLineId) {
            toast('error', 'Recall the held order before cancelling an item already sent to kitchen.');
            return;
        }
        showVoidReasonModal(index, cancelQuantity, function (voidData) {
            upsertVoidItem(item, cancelQuantity, voidData);
            applyItemQuantity(index, newQuantity);
        });
    }

    function renderCart() {
        if (medicalCounter) { medRenderCart(); return; }   // MEDICAL-COUNTER-1
        cartItemsEl.innerHTML = '';
        updateCartActionStates();

        if (!cart.length) {
            cartItemsEl.innerHTML = '<p class="text-muted mb-0"><i class="ti ti-scan me-1"></i>No items yet. Scan a barcode or search for a product.</p>';
            updateTotals();
            return;
        }

        cart.forEach(function (item, index) {
            if (item.line_kind === 'component') return;

            item.tax_amount = lineTax(item.product, item.quantity, item.unit_price, item.discount_amount);

            const row     = document.createElement('div');
            row.className = 'cart-row';
            var modifierHtml = normalizeModifiers(item.modifiers).map(function (modifier) {
                var delta = Number(modifier.price_delta || 0);
                var deltaText = delta === 0 ? '' : ' <span>(' + (delta > 0 ? '+' : '') + money(delta) + ')</span>';
                return '<div class="small text-muted ps-2">+ ' + escapeHtml(modifier.name) + deltaText + '</div>';
            }).join('');
            // ITEM-NOTE-1: the typed instruction under the options, as the kitchen will read it. The button
            // shows only where the switch is on, on a plain item the kitchen has not had yet.
            var noteHtml = item.kitchen_note
                ? '<div class="small text-danger ps-2" data-item-note-text><i class="ti ti-message-2 me-1"></i>' + escapeHtml(item.kitchen_note) + '</div>'
                : '';
            var canNote = itemNoteOnHere() && (item.line_kind || 'standard') === 'standard'
                && !item.kot_sent && Number(item.kot_sent_quantity || 0) === 0;
            var noteBtnHtml = canNote
                ? '<button type="button" class="btn btn-sm ' + (item.kitchen_note ? 'btn-warning' : 'btn-outline-secondary') + '" data-item-note="' + index + '" title="Instruction for the kitchen"><i class="ti ti-message-2"></i></button>'
                : '';
            // COMBO-CART-NAME-ONLY: a deal shows its NAME only in the cart — the component
            // breakdown is not listed here (it still drives the KOT). Keeps the cart clean.
            var componentHtml = '';
            var canEditModifiers = item.line_kind !== 'combo_header' && item.line_kind !== 'component'
                && !item.kot_sent && item.product && hasModifierGroups(item.product);
            var editBtnHtml = canEditModifiers
                ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-edit-mod="' + index + '" title="Edit options"><i class="ti ti-adjustments-horizontal"></i></button>'
                : '';
            var sentToKitchen = Number(item.kot_sent_quantity || 0) > 0;
            if (item.line_kind === 'combo_header') {
                sentToKitchen = cart.some(function (child) {
                    return child.parent_key === item.key
                        && child.line_kind === 'component'
                        && Number(child.kot_sent_quantity || 0) > 0;
                });
            }
            var removeBtnHtml = sentToKitchen
                ? '<button type="button" class="btn btn-sm btn-outline-warning" data-remove="' + index + '" title="Cancel kitchen item"><i class="ti ti-receipt-off"></i></button>'
                : '<button type="button" class="btn btn-sm btn-outline-danger" data-remove="' + index + '" title="Remove item"><i class="ti ti-x"></i></button>';
            row.innerHTML =
                '<div class="d-flex justify-content-between gap-2 mb-2">' +
                    '<div>' +
                        '<div class="fw-bold">' + escapeHtml(item.name) + '</div>' +
                        (item.entered_unit_code ? '<div class="small text-primary" data-entered>' + escapeHtml(String(Number(item.entered_quantity)) + ' ' + (item.entered_label || enteredLabel(item.product, item.entered_unit_code))) + '</div>' : '') +
                        '<div class="small text-muted">' + escapeHtml(item.variant_name || 'Default') + ' &middot; ' + money(item.unit_price) + (lineUnitLabel(item) ? ' / ' + escapeHtml(lineUnitLabel(item)) : '') + '</div>' +
                        modifierHtml +
                        noteHtml +
                        componentHtml +
                    '</div>' +
                    '<div class="d-flex gap-1">' + noteBtnHtml + editBtnHtml + removeBtnHtml +
                    '</div>' +
                '</div>' +
                '<div class="d-flex align-items-center justify-content-between gap-2">' +
                    '<div class="d-flex align-items-center gap-2">' +
                        '<button type="button" class="qty-btn" data-minus="' + index + '">-</button>' +
                        '<input type="number" class="form-control form-control-sm text-end" style="width:80px" ' +
                            'data-qty-input="' + index + '" ' +
                            'step="' + lineStep(item) + '" ' +
                            'min="' + lineStep(item) + '" ' +
                            'value="' + formatQty(item.quantity, item.product) + '">' +
                        (lineUnitLabel(item) ? '<span class="small text-muted">' + lineUnitLabel(item) + '</span>' : '') +
                        '<button type="button" class="qty-btn" data-plus="' + index + '">+</button>' +
                    '</div>' +
                    '<strong>' + money((item.quantity * item.unit_price) - item.discount_amount + item.tax_amount) + '</strong>' +
                '</div>';

            cartItemsEl.appendChild(row);
        });

        requestAnimationFrame(function () {
            cartItemsEl.scrollTo({ top: cartItemsEl.scrollHeight, behavior: 'smooth' });
        });

        cartItemsEl.querySelectorAll('[data-qty-input]').forEach(function (input) {
            input.addEventListener('change', function () {
                var i    = Number(input.dataset.qtyInput);
                var item = cart[i];
                if (!item) return;
                var newQty = parseFloat(input.value) || 0;
                if (!isMeasurableProduct(item.product)) {
                    newQty = Math.round(newQty);
                } else {
                    newQty = parseFloat(newQty.toFixed(3));
                }
                if (newQty <= 0.0001) { requestItemQuantity(i, 0); return; }
                var stockQty = availableQty(item.product, item.variant);
                // UNITS-PACKS F3: a pack line is counted in its pieces, with the item's other lines beside it.
                var wanted = item.pack_unit_id && !medicalCounter
                    ? baseInCart(item.product_id) + (newQty - Number(item.quantity || 0)) * Number(item.pack_factor || 1)
                    : newQty;
                if (stockQty !== null && wanted > stockQty + 0.0001) {
                    blockAlert(unavailableMessage(item.product, stockQty));
                    input.value = formatQty(item.quantity, item.product);
                    return;
                }
                requestItemQuantity(i, newQty);
            });
        });

        cartItemsEl.querySelectorAll('[data-plus]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var i    = Number(btn.dataset.plus);
                var item = cart[i];
                var step = lineStep(item);
                item.quantity = isMeasurableProduct(item.product)
                    ? parseFloat((Number(item.quantity || 0) + step).toFixed(3))
                    : Number(item.quantity || 0) + 1;
                item.entered_quantity = null; item.entered_unit_code = null; item.entered_label = null;
                if (item.line_kind === 'combo_header') updateComboComponents(item.key);
                renderCart();
            });
        });
        cartItemsEl.querySelectorAll('[data-minus]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var i    = Number(btn.dataset.minus);
                var item = cart[i];
                var step = lineStep(item);
                const newQuantity = isMeasurableProduct(item.product)
                    ? parseFloat((Number(item.quantity || 0) - step).toFixed(3))
                    : Number(item.quantity || 0) - 1;
                requestItemQuantity(i, newQuantity);
            });
        });
        cartItemsEl.querySelectorAll('[data-edit-mod]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var item = cart[Number(btn.dataset.editMod)];
                if (!item || !item.product) return;
                var preselected = normalizeModifiers(item.modifiers).map(function (m) { return Number(m.modifier_id); });
                openModifierModal(item.product, item.variant, item.quantity, preselected, item.key);
            });
        });
        cartItemsEl.querySelectorAll('[data-item-note]').forEach(function (btn) {   // ITEM-NOTE-1
            btn.addEventListener('click', function () {
                var item = cart[Number(btn.dataset.itemNote)];
                if (item) openItemNote(item);
            });
        });
        cartItemsEl.querySelectorAll('[data-remove]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const idx = Number(btn.dataset.remove);
                const item = cart[idx];
                const hasSentComboComponent = item && item.line_kind === 'combo_header' && cart.some(function (child) {
                    return child.parent_key === item.key
                        && child.line_kind === 'component'
                        && Number(child.kot_sent_quantity || 0) > 0;
                });
                if (item && (Number(item.kot_sent_quantity || 0) > 0 || hasSentComboComponent)) {
                    requestItemQuantity(idx, 0);
                } else {
                    if (item.line_kind === 'combo_header') {
                        cart = cart.filter(function (row) { return row.key !== item.key && row.parent_key !== item.key; });
                    } else {
                        cart.splice(idx, 1);
                    }
                    renderCart();
                }
            });
        });

        updateTotals();
    }

    /* ── MEDICAL-COUNTER-1: the medical-store counter ───────────────────────────────────────────────
       Same POS — same save, hold, draft, recall, Review & Pay window, promotions, discount, printing.
       Only two things change while the Master switch is on: the middle is a LIST (stock that is not
       expired, the batch sold first, the price of each pack) instead of picture tiles, and a cart line
       shows Box | Strip | Tablet boxes for one medicine. Each box is its OWN cart item (pack_unit_id,
       price of one pack, quantity in packs), so totals, hold, recall, split and the server read it
       exactly like any line; the server turns packs into tablets for stock (CounterPacks). */

    var medRows = [];          // the list as drawn (for ↑ ↓ Enter)
    var medHi = 0;             // highlighted row while a search is typed
    var medPick = null;        // group whose batch picker is open
    var medFocus = null;       // cart item key whose box gets the cursor after a re-draw
    var medLastScan = 0;       // a scanner's Enter right after a matched code is not "open Review & Pay"
    var medAlertAt = 0;        // when the last "Not available" popup opened / closed
    var medLastBox = null;     // the cart box the cashier was last in (the cursor comes back to it)
    var medPickOpened = false; // the batch picker takes the cursor only at the moment it opens
    var medRx = { doctor: '', patient: '', seen: false, okFor: [] };   // okFor: the Rx medicines "seen" covers
    var medRxThen = null;      // 'pay' = the Review & Pay window opens after the prescription is saved
    var medRxBack = null;      // where the cursor was when the prescription popup opened
    var medRxSaved = false;

    function medGroupKey(productId, variantId) { return productId + ':' + (variantId || 0); }

    function medPacks(product, variant) {
        var med = product.med || {};
        var base = productPrice(product, variant);
        var list = (med.packs || []).map(function (p) {
            var factor = Number(p.factor) || 1;
            return { id: p.id, name: p.name, factor: factor, price: p.own ? Number(p.price) : Math.round(factor * base * 100) / 100, barcode: p.barcode };
        });
        // The loose unit (Tablet / Bottle) sells too, unless a pack row already is that unit.
        if (!list.some(function (p) { return p.factor === 1; })) {
            list.push({ id: null, name: med.base_name || product.unit_name || 'Unit', factor: 1, price: base, barcode: null });
        }
        return list.sort(function (a, b) { return b.factor - a.factor; });
    }

    function medDefaultPack(product, variant) {
        var packs = medPacks(product, variant).slice().sort(function (a, b) { return a.factor - b.factor; });
        return packs.find(function (p) { return p.factor > 1; }) || packs[0];
    }

    function medItemsOf(gk) {
        return cart.filter(function (it) {
            return it.line_kind !== 'component' && it.line_kind !== 'combo_header'
                && !normalizeModifiers(it.modifiers).length
                && medGroupKey(it.product_id, it.product_variant_id) === gk;
        });
    }

    function medBase(items) {
        return items.reduce(function (t, it) { return t + Number(it.quantity || 0) * Number(it.pack_factor || 1); }, 0);
    }

    function medBatches(product, variant) {
        var branchId = selectedBranchId();
        var vid = variant ? Number(variant.id) : null;
        return ((product.med || {}).batches || []).filter(function (b) {
            return Number(b.branch_id) === branchId && (b.variant_id === null || vid === null || Number(b.variant_id) === vid);
        });
    }

    function medExpiredQty(product, variant) {
        return medBatches(product, variant).filter(function (b) { return b.expired; })
            .reduce(function (t, b) { return t + Number(b.qty || 0); }, 0);
    }

    // What can be sold: all stock minus the expired batches (the server refuses those too).
    function medAvailable(product, variant) {
        var all = availableQty(product, variant);
        if (all === null) return null;
        return Math.max(0, all - medExpiredQty(product, variant));
    }

    // Which batches a quantity leaves from: the picked one first, then the oldest expiry — as the server does.
    function medPlan(product, variant, chosenId, need) {
        var ok = medBatches(product, variant).filter(function (b) { return !b.expired && Number(b.qty) > 0; });
        var first = chosenId ? ok.find(function (b) { return Number(b.id) === Number(chosenId); }) : null;
        var order = first ? [first].concat(ok.filter(function (b) { return b !== first; })) : ok;
        var left = need, parts = [];
        order.forEach(function (b) {
            if (left <= 0.0001) return;
            var take = Math.min(left, Number(b.qty));
            parts.push({ id: b.id, no: b.no, exp: b.exp, take: take });
            left -= take;
        });
        return { parts: parts, first: order[0] || null };
    }

    function medQtyText(q) { return String(Math.round(Number(q || 0) * 1000) / 1000); }

    function medWords(product, variant, qty) {
        var left = Math.round(Number(qty || 0) * 1000) / 1000;
        var out = [];
        medPacks(product, variant).forEach(function (p) {
            if (p.factor <= 1) return;
            var k = Math.floor(left / p.factor + 1e-9);
            if (k > 0) { out.push(k + ' ' + p.name); left = Math.round((left - k * p.factor) * 1000) / 1000; }
        });
        if (left > 0.0005 || !out.length) out.push(medQtyText(left) + ' ' + ((product.med || {}).base_name || 'Unit'));
        return out.join(' ');
    }

    function medExpState(b) {
        if (!b || !b.exp_date) return 'ok';
        if (b.expired) return 'expired';
        var soon = new Date(); soon.setDate(soon.getDate() + 90);
        return new Date(b.exp_date + 'T00:00:00') <= soon ? 'near' : 'ok';
    }

    function medChip(state) { return 'med-chip ' + (state === 'expired' ? 'med-exp' : (state === 'near' ? 'med-near' : 'med-ok')); }

    function medShortText(product, variant, avail) {
        var ex = medExpiredQty(product, variant);
        return product.name + ': only ' + medWords(product, variant, avail) + ' left that is not expired'
            + (ex > 0 ? ' (' + medWords(product, variant, ex) + ' more has expired — it cannot be sold)' : '') + '.';
    }

    /* the list */

    function medRenderList(filtered, query) {
        productGrid.classList.add('med-list');
        var rows = filtered.filter(function (p) { return p.pos_grid_visible !== false; });
        if (medHi >= rows.length) medHi = Math.max(0, rows.length - 1);
        var html = '<div class="med-list-h"><span>Item</span><span>In stock (not expired)</span><span>Sold first</span><span>Price</span></div>';
        rows.forEach(function (p, k) {
            var v = p.variants && p.variants.length ? p.variants[0] : null;
            var avail = p.med ? medAvailable(p, v) : availableQty(p, v);
            var first = p.med ? medPlan(p, v, null, 1).first : null;
            var stockTxt = avail === null ? 'Service' : (avail <= 0 ? 'Out of stock' : (p.med ? medWords(p, v, avail) : String(avail)));
            var prices = p.med
                ? medPacks(p, v).slice().reverse().map(function (x) { return escapeHtml(x.name) + ' ' + money(x.price); }).join(' · ')
                : money(productPrice(p, v));
            var sub = [p.generic, p.med && p.med.strength].filter(Boolean).join(' · ');
            html += '<button type="button" class="med-row' + (query && k === medHi ? ' on' : '') + '" data-med-add="' + k + '" role="option" aria-selected="' + (query && k === medHi ? 'true' : 'false') + '">'
                + '<span><b>' + escapeHtml(p.name) + '</b>' + (p.med && p.med.rx ? ' <span class="med-chip med-rx">Rx</span>' : '')
                + (sub ? '<small>' + escapeHtml(sub) + '</small>' : '') + '</span>'
                + '<span class="' + (avail !== null && avail <= 0 ? 'text-danger fw-bold' : '') + '">' + escapeHtml(stockTxt) + '</span>'
                + '<span>' + (first
                    ? '<span class="' + medChip(medExpState(first)) + '">' + escapeHtml(first.no + (first.exp ? ' · exp ' + first.exp : '')) + '</span>'
                    : '<small>' + ((p.med && (p.med.batches || []).length) ? '—' : 'No batch') + '</small>') + '</span>'
                + '<span class="med-price">' + prices + '</span>'
                + '</button>';
        });
        if (!rows.length) {
            html += '<div class="alert alert-info m-2" role="status">No products found' + (query ? ' — try the salt, e.g. paracetamol.' : '.') + '</div>';
        }
        productGrid.innerHTML = html;
        medRows = rows;
        productGrid.querySelectorAll('[data-med-add]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var p = medRows[Number(btn.dataset.medAdd)];
                if (p) addToCart(p, p.variants && p.variants.length ? p.variants[0] : null);
                searchEl.value = '';
                medHi = 0;
                renderProducts();
            });
        });
        medRenderSubs(query ? rows[medHi] : null);
    }

    // Same salt, other brands in stock — under the list while a search is typed.
    function medRenderSubs(cur) {
        var box = document.getElementById('med-subs');
        if (!box) return;
        box.innerHTML = '';
        if (!cur || !cur.generic) return;
        var salt = String(cur.generic).trim().toLowerCase();
        var curV = cur.variants && cur.variants.length ? cur.variants[0] : null;
        var subs = products.filter(function (x) {
            if (x.id === cur.id || x.pos_grid_visible === false || String(x.generic || '').trim().toLowerCase() !== salt) return false;
            var v = x.variants && x.variants.length ? x.variants[0] : null;
            var a = x.med ? medAvailable(x, v) : availableQty(x, v);
            return a === null || a > 0;
        });
        if (!subs.length) return;
        var curAvail = cur.med ? medAvailable(cur, curV) : availableQty(cur, curV);
        var title = document.createElement('strong');
        title.textContent = (curAvail !== null && curAvail <= 0 ? cur.name + ' is out of stock — same salt in stock:' : 'Same salt, other brands:');
        box.appendChild(title);
        subs.slice(0, 6).forEach(function (x) {
            var v = x.variants && x.variants.length ? x.variants[0] : null;
            var pk = x.med ? medDefaultPack(x, v) : null;
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm btn-outline-dark';
            b.textContent = x.name + ' · ' + (pk ? pk.name + ' ' + money(pk.price) : money(productPrice(x, v)));
            b.addEventListener('click', function () { addToCart(x, v); searchEl.value = ''; medHi = 0; renderProducts(); });
            box.appendChild(b);
        });
    }

    // A pack's own barcode (Box / Strip) → 1 of that pack.
    function medScanPack(query) {
        for (var i = 0; i < products.length; i++) {
            var p = products[i];
            var hit = ((p.med || {}).packs || []).find(function (pk) { return pk.barcode && String(pk.barcode).toLowerCase() === query; });
            if (hit) {
                var v = p.variants && p.variants.length ? p.variants[0] : null;
                var pk = medPacks(p, v).find(function (x) { return Number(x.id) === Number(hit.id); });
                if (pk) { medAdd(p, v, 1, pk, true); return true; }
            }
        }
        return false;
    }

    /* the cart */

    function medAdd(product, variant, forceQty, pack, fromScan) {
        var pk = pack || medDefaultPack(product, variant);
        var key = cartKey(product, variant, [], pk.id);
        var existing = cart.find(function (it) { return it.key === key; });
        var add = forceQty !== undefined && forceQty !== null ? Number(forceQty) : 1;
        // A click on an item already in the cart only puts the cursor in its box; a scan always adds one.
        if (existing && !fromScan && forceQty === undefined) {
            medFocus = key;
            renderCart();
            return;
        }
        medSet(product, variant, pk, Number(existing ? existing.quantity : 0) + add, true);
    }

    function medSet(product, variant, pk, qty, focusAfter) {
        ensureSaleUuid();   // SALE-IDEMPOTENCY-1: a logical sale begins at first item
        var gk = medGroupKey(product.id, variant ? variant.id : null);
        var key = cartKey(product, variant, [], pk.id);
        var items = medItemsOf(gk);
        var item = items.find(function (it) { return it.key === key; });
        var loose = pk.factor === 1 && isMeasurableProduct(product);
        qty = loose ? Math.round(Number(qty || 0) * 1000) / 1000 : Math.round(Number(qty || 0));
        if (!(qty > 0)) qty = 0;
        var need = medBase(items.filter(function (it) { return it.key !== key; })) + qty * pk.factor;
        var avail = medAvailable(product, variant);
        if (avail !== null && qty > 0 && need > avail + 0.0001) {
            // A medicine with an expiry never goes below what is not expired (the server refuses it too).
            if ((product.med && product.med.has_expiry) || !branchAllowsNegative()) {
                // The cursor waits on the popup (Enter = OK) and comes back to this box after it. The guard
                // goes up BEFORE the redraw: removing the box fires its "change", which must not try again.
                medAlertAt = Date.now();
                medFocus = null;
                renderCart();
                medAlert(medShortText(product, variant, avail), key);
                return false;
            }
            backorderToast(product.name);
        }
        var firstOfMedicine = !items.length && qty > 0;   // this medicine just came into the cart
        if (item) {
            if (qty <= 0) cart.splice(cart.indexOf(item), 1);
            else { item.quantity = qty; item.tax_amount = lineTax(product, qty, item.unit_price, item.discount_amount || 0); }
        } else if (qty > 0) {
            cart.push({
                key:                key,
                product_id:         product.id,
                product_variant_id: variant ? variant.id : null,
                name:               product.name,
                variant_name:       variant ? variant.name : null,
                unit_code:          pk.id ? pk.name : (product.unit_code || ''),
                quantity:           qty,
                unit_price:         pk.price,
                base_unit_price:    pk.price,
                modifiers:          [],
                discount_amount:    0,
                tax_amount:         lineTax(product, qty, pk.price, 0),
                product:            product,
                variant:            variant || null,
                _dbLineId:          null,
                kot_sent:           false,
                kot_sent_quantity:  0,
                pack_unit_id:       pk.id,
                pack_factor:        pk.factor,
                pack_name:          pk.name,
                // the whole medicine leaves from the same picked batch
                inventory_batch_id: items.length ? (items[0].inventory_batch_id || null) : null,
            });
        }
        if (focusAfter) medFocus = key;
        renderCart();
        if (firstOfMedicine) medAskRxFor(product);
        return true;
    }

    // A recalled / pre-loaded line becomes the same pack again.
    function medAdoptLine(item, product, variant, line) {
        if (!item || !product || !product.med) return;
        var pk = line.pack_unit_id
            ? medPacks(product, variant).find(function (p) { return Number(p.id) === Number(line.pack_unit_id); })
            : medPacks(product, variant).find(function (p) { return p.id === null; });
        item.pack_unit_id = line.pack_unit_id ? Number(line.pack_unit_id) : null;
        item.pack_factor = pk ? pk.factor : (Number(line.pack_size || line.pack_factor) || 1);   // UNITS-PACKS: a 2.5 kg Bag keeps its size
        item.pack_name = pk ? pk.name : (line.unit_code || '');
        item.inventory_batch_id = line.inventory_batch_id ? Number(line.inventory_batch_id) : null;
    }

    function medBatchNote(item) {
        if (!item.product || !item.product.med) return null;
        var items = medItemsOf(medGroupKey(item.product_id, item.product_variant_id));
        var plan = medPlan(item.product, item.variant, items.length ? items[0].inventory_batch_id : null, medBase(items));
        return plan.parts.length ? plan.parts.map(function (p) { return p.no + (p.exp ? ' EXP:' + p.exp : ''); }).join(', ') : null;
    }

    function medPreviewFields(item) {
        var out = {};
        if (item.pack_unit_id) out.pack_unit_id = item.pack_unit_id;
        var note = medBatchNote(item);
        if (note) out.batch_note = note.substring(0, 160);
        return out;
    }

    function medGroupRow(g) {
        var p = g.product, v = g.variant, gk = g.gk;
        var packs = medPacks(p, v);
        var need = medBase(g.items);
        var chosen = g.items[0].inventory_batch_id || null;
        var plan = medPlan(p, v, chosen, need);
        var first = plan.first;
        var amount = g.items.reduce(function (t, it) {
            return t + Number(it.quantity) * Number(it.unit_price) - Number(it.discount_amount || 0) + Number(it.tax_amount || 0);
        }, 0);
        // Notes about the batches are small chips (full text on hover); only "not enough" is a red line.
        var chips = [];
        var expired = medBatches(p, v).filter(function (b) { return b.expired; });
        if (expired.length) {
            chips.push('<span class="med-chip med-exp" title="' + escapeHtml(expired.map(function (b) { return b.no + ' (expired ' + (b.exp || '') + ', ' + medWords(p, v, b.qty) + ')'; }).join(', ') + ' — expired stock is never sold') + '">'
                + expired.length + (expired.length === 1 ? ' expired batch skipped' : ' expired batches skipped') + '</span>');
        }
        if (plan.parts.length > 1) {
            chips.push('<span class="med-chip med-near" title="' + escapeHtml('Takes ' + plan.parts.map(function (x) { return medQtyText(x.take) + ' ' + ((p.med || {}).base_name || '') + ' from ' + x.no; }).join(', then ')) + '">from ' + plan.parts.length + ' batches</span>');
        }
        var avail = medAvailable(p, v);
        var shortHtml = (avail !== null && need > avail + 0.0001) ? '<div class="med-msg text-danger fw-bold">' + escapeHtml(medShortText(p, v, avail)) + '</div>' : '';

        // one box per pack, plus any recalled pack that is no longer set up on the item
        var boxes = packs.map(function (pk) {
            var it = g.items.find(function (x) { return (x.pack_unit_id || null) === (pk.id || null); });
            return { pk: pk, item: it };
        });
        g.items.forEach(function (it) {
            if (!boxes.some(function (b) { return b.item === it; })) {
                boxes.push({ pk: { id: it.pack_unit_id, name: it.pack_name || it.unit_code || 'Pack', factor: Number(it.pack_factor || 1), price: Number(it.unit_price) }, item: it });
            }
        });

        var row = document.createElement('div');
        row.className = 'cart-row med-line-wrap';
        var batchHtml = '';
        if (medBatches(p, v).length) {
            var st = first ? medExpState(first) : 'expired';
            batchHtml = '<button type="button" class="' + medChip(st) + '" data-med-batch="' + gk + '" aria-expanded="' + (medPick === gk ? 'true' : 'false') + '" title="Change batch (Ctrl+E)">'
                + (first ? escapeHtml(first.no) + (first.exp ? ' · ' + escapeHtml(first.exp) : '') + (st === 'near' ? ' · sell first' : '') + (chosen ? ' · picked' : '') : 'No batch that can be sold')
                + ' ▾</button>';
        }
        var sub = [p.generic, p.med && p.med.strength].filter(Boolean).join(' · ');
        row.innerHTML =
            '<div class="med-line">'
                + '<div class="med-l-main">'
                    + '<div class="med-l-name" title="' + escapeHtml(p.name + (sub ? ' — ' + sub : '')) + '">' + escapeHtml(p.name) + (p.med && p.med.rx ? ' <span class="med-chip med-rx">Rx</span>' : '') + '</div>'
                    + '<div class="med-l-sub">' + batchHtml + chips.join('') + '</div>'
                + '</div>'
                + '<div class="med-l-boxes">' + boxes.map(function (b) {
                    var k = b.item ? b.item.key : cartKey(p, v, [], b.pk.id);
                    // numbers only; a point only where the item is sold loose by weight / volume (owner, 20 Oct)
                    var dec = b.pk.factor === 1 && isMeasurableProduct(p);
                    return '<label class="med-box"><span title="' + escapeHtml(b.pk.name + ' ' + money(b.pk.price)) + '">' + escapeHtml(b.pk.name.toUpperCase() + ' ' + money(b.pk.price)) + '</span>'
                        + '<input type="text" inputmode="' + (dec ? 'decimal' : 'numeric') + '" class="form-control form-control-sm" placeholder="0" autocomplete="off"'
                        + ' data-med-box="' + escapeHtml(k) + '" data-med-group="' + gk + '" data-med-pack="' + (b.pk.id || '') + '" data-med-dec="' + (dec ? '1' : '0') + '"'
                        + ' aria-label="' + escapeHtml(p.name + ', how many ' + b.pk.name) + '"'
                        + ' value="' + (b.item ? medQtyText(b.item.quantity) : '') + '"></label>';
                }).join('') + '</div>'
                + '<strong class="med-l-amt">' + money(amount) + '</strong>'
                + '<button type="button" class="btn btn-sm btn-link text-danger p-0 med-l-x" data-med-remove="' + gk + '" title="Remove (Ctrl+Del)" aria-label="Remove ' + escapeHtml(p.name) + '"><i class="ti ti-x"></i></button>'
            + '</div>'
            + shortHtml;

        if (medPick === gk) {
            var pick = document.createElement('div');
            pick.className = 'med-pick';
            pick.innerHTML = medBatches(p, v).map(function (b) {
                var bs = medExpState(b);
                var on = first && Number(first.id) === Number(b.id) && chosen;
                return '<button type="button" class="' + (on ? 'on' : '') + (bs === 'expired' ? ' off' : '') + '" data-med-choose="' + gk + '|' + b.id + '">'
                    + '<b>' + escapeHtml(b.no) + '</b> · exp ' + escapeHtml(b.exp || '—') + '<br><span class="' + medChip(bs) + '">'
                    + (bs === 'expired' ? 'Expired — cannot sell' : (bs === 'near' ? 'Expires soon — sell first' : 'Fine')) + '</span> '
                    + escapeHtml(medWords(p, v, b.qty)) + '</button>';
            }).join('') + '<button type="button" data-med-choose="' + gk + '|">Automatic — oldest expiry first</button>';
            row.appendChild(pick);
        }
        return row;
    }

    function medPlainRow(item, index) {
        var row = document.createElement('div');
        row.className = 'cart-row';
        row.innerHTML = '<div class="d-flex justify-content-between gap-2"><div><div class="fw-bold">' + escapeHtml(item.name) + '</div>'
            + '<div class="small text-muted">' + escapeHtml(formatQty(item.quantity, item.product)) + ' × ' + money(item.unit_price) + '</div></div>'
            + '<div class="d-flex gap-1 align-items-start"><strong>' + money(Number(item.quantity) * Number(item.unit_price) - Number(item.discount_amount || 0) + Number(item.tax_amount || 0)) + '</strong>'
            + '<button type="button" class="btn btn-sm btn-outline-danger" data-med-remove-line="' + index + '" title="Remove item"><i class="ti ti-x"></i></button></div></div>';
        return row;
    }

    function medRenderCart() {
        cartItemsEl.innerHTML = '';
        updateCartActionStates();
        medSyncRx();
        if (!cart.length) {
            cartItemsEl.innerHTML = '<p class="text-muted mb-0"><i class="ti ti-scan me-1"></i>No items yet. Scan a barcode or search for a medicine.</p>';
            updateTotals();
            return;
        }
        var groups = [], seen = {};
        cart.forEach(function (it, idx) {
            if (it.line_kind === 'component') return;
            it.tax_amount = lineTax(it.product, it.quantity, it.unit_price, it.discount_amount);
            var plain = it.line_kind === 'combo_header' || normalizeModifiers(it.modifiers).length || !it.product || !it.product.med;
            var gk = plain ? 'line:' + idx : medGroupKey(it.product_id, it.product_variant_id);
            if (!seen[gk]) { seen[gk] = { gk: gk, plain: plain, index: idx, items: [], product: it.product, variant: it.variant }; groups.push(seen[gk]); }
            seen[gk].items.push(it);
        });
        groups.forEach(function (g) { cartItemsEl.appendChild(g.plain ? medPlainRow(g.items[0], g.index) : medGroupRow(g)); });

        var groupOf = function (gk) { return groups.find(function (g) { return g.gk === gk; }); };
        // Apply what is typed in a box. false = refused (a popup is up and owns the cursor until it closes).
        var apply = function (input, forceVal) {
            if (Date.now() - medAlertAt < 600) return false;   // the popup's own blur is not a second try
            var g = groupOf(input.dataset.medGroup);
            if (!g) return true;
            var packId = input.dataset.medPack ? Number(input.dataset.medPack) : null;
            var pk = medPacks(g.product, g.variant).find(function (x) { return (x.id || null) === packId; });
            var it = g.items.find(function (x) { return x.key === input.dataset.medBox; });
            if (!pk && it) pk = { id: it.pack_unit_id, name: it.pack_name, factor: Number(it.pack_factor || 1), price: Number(it.unit_price) };
            if (!pk) return true;
            var val = forceVal !== undefined ? forceVal : (parseFloat(String(input.value).replace(/[^0-9.]/g, '')) || 0);
            if (it && Math.abs(Number(it.quantity) - val) < 0.0005) return true;
            if (!it && val <= 0) return true;
            return medSet(g.product, g.variant, pk, Math.max(0, val), false) !== false;
        };
        var focusBox = function (key) {
            var el = key ? cartItemsEl.querySelector('[data-med-box="' + String(key).replace(/"/g, '\\"') + '"]') : null;
            if (el) { el.focus(); el.select(); el.scrollIntoView({ block: 'nearest' }); return true; }
            return false;
        };
        var allBoxes = function () { return Array.prototype.slice.call(cartItemsEl.querySelectorAll('[data-med-box]')); };
        cartItemsEl.querySelectorAll('[data-med-box]').forEach(function (input) {
            input.addEventListener('change', function () { apply(input); });
            // Numbers only (a pasted "2 strips" keeps its 2); one point only where the item is sold loose by weight.
            input.addEventListener('input', function () {
                var dec = input.dataset.medDec === '1';
                var was = input.value;
                var clean = was.replace(dec ? /[^0-9.]/g : /[^0-9]/g, '');
                var dot = clean.indexOf('.');
                if (dot !== -1) clean = clean.slice(0, dot + 1) + clean.slice(dot + 1).replace(/\./g, '');
                if (clean === was) return;
                var at = Math.max(0, (input.selectionStart || clean.length) - (was.length - clean.length));
                input.value = clean;
                try { input.setSelectionRange(at, at); } catch (err) { /* not every input type allows it */ }
            });
            input.addEventListener('keydown', function (e) {
                var k = e.key;
                // A letter or a sign never gets in (the keys below — + − Enter Tab arrows — still work).
                if (k.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey && k !== '+' && k !== '-'
                    && !/[0-9]/.test(k) && !(k === '.' && input.dataset.medDec === '1')) {
                    e.preventDefault();
                    return;
                }
                var boxes = allBoxes();
                var at = boxes.indexOf(input);
                var keyOf = function (el) { return el ? el.dataset.medBox : null; };
                // Enter: keep this number, go to the next box of this medicine (then back to the scan box).
                if (k === 'Enter' && !e.ctrlKey && !e.metaKey) {
                    e.preventDefault();
                    var row = boxes.filter(function (b) { return b.dataset.medGroup === input.dataset.medGroup; });
                    var nextKey = keyOf(row[row.indexOf(input) + 1]);
                    if (!apply(input)) return;
                    if (!focusBox(nextKey)) { searchEl.focus(); searchEl.select(); }
                    return;
                }
                // Tab / Shift+Tab: only the scan box and the cart boxes, round and round.
                if (k === 'Tab') {
                    e.preventDefault();
                    var target = keyOf(boxes[at + (e.shiftKey ? -1 : 1)]);
                    if (!apply(input)) return;
                    if (!focusBox(target)) { searchEl.focus(); searchEl.select(); }
                    return;
                }
                // ↑ ↓: the same kind of box on the row above / below.
                if ((k === 'ArrowUp' || k === 'ArrowDown') && !e.ctrlKey) {
                    var rows = [];
                    boxes.forEach(function (b) { if (rows.indexOf(b.dataset.medGroup) === -1) rows.push(b.dataset.medGroup); });
                    var r = rows.indexOf(input.dataset.medGroup) + (k === 'ArrowDown' ? 1 : -1);
                    if (r < 0 || r >= rows.length) return;
                    e.preventDefault();
                    var mine = boxes.filter(function (b) { return b.dataset.medGroup === input.dataset.medGroup; });
                    var theirs = boxes.filter(function (b) { return b.dataset.medGroup === rows[r]; });
                    var key = keyOf(theirs[Math.min(mine.indexOf(input), theirs.length - 1)]);
                    if (!apply(input)) return;
                    focusBox(key);
                    return;
                }
                // + / −: one more / one less of this pack (numpad too).
                if ((k === '+' || k === '-') && !e.ctrlKey && !e.altKey) {
                    e.preventDefault();
                    var now = parseFloat(String(input.value).replace(/[^0-9.]/g, '')) || 0;
                    var me = input.dataset.medBox;
                    if (apply(input, Math.max(0, now + (k === '+' ? 1 : -1))) && !focusBox(me)) { searchEl.focus(); }
                    return;
                }
                // Ctrl+Delete: this medicine leaves the cart.
                if (k === 'Delete' && (e.ctrlKey || e.altKey)) {
                    e.preventDefault();
                    medRemoveGroup(input.dataset.medGroup);
                    return;
                }
                // Esc: back to the scan box.
                if (k === 'Escape') { e.preventDefault(); input.value = input.defaultValue; searchEl.focus(); searchEl.select(); }
            });
        });
        cartItemsEl.querySelectorAll('[data-med-remove]').forEach(function (btn) {
            btn.addEventListener('click', function () { medRemoveGroup(btn.dataset.medRemove); });
        });
        cartItemsEl.querySelectorAll('[data-med-remove-line]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var item = cart[Number(btn.dataset.medRemoveLine)];
                if (!item) return;
                cart = item.line_kind === 'combo_header'
                    ? cart.filter(function (row) { return row.key !== item.key && row.parent_key !== item.key; })
                    : cart.filter(function (row) { return row !== item; });
                renderCart();
            });
        });
        cartItemsEl.querySelectorAll('[data-med-batch]').forEach(function (btn) {
            btn.addEventListener('click', function () { medPick = medPick === btn.dataset.medBatch ? null : btn.dataset.medBatch; medPickOpened = !!medPick; renderCart(); });
        });
        cartItemsEl.querySelectorAll('[data-med-choose]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var parts = btn.dataset.medChoose.split('|');
                var g = groupOf(parts[0]);
                if (!g) return;
                var batchId = parts[1] ? Number(parts[1]) : null;
                var b = batchId ? medBatches(g.product, g.variant).find(function (x) { return Number(x.id) === batchId; }) : null;
                if (b && b.expired) { toast('warning', b.no + ' has expired — it cannot be sold. Send it back on a purchase return.'); return; }
                g.items.forEach(function (it) { it.inventory_batch_id = batchId; });
                medPick = null;
                medFocus = (g.items[0] || {}).key || null;   // back to this medicine's box
                renderCart();
                if (b) toast('info', g.product.name + ': sells from ' + b.no + ' first, then the oldest expiry.');
            });
        });

        // Batch picker by keyboard: ← → (↑ ↓) to choose, Enter takes it, Esc closes it.
        var pickBtns = Array.prototype.slice.call(cartItemsEl.querySelectorAll('.med-pick button'));
        pickBtns.forEach(function (btn, i) {
            btn.addEventListener('keydown', function (e) {
                if (['ArrowRight', 'ArrowDown', 'ArrowLeft', 'ArrowUp'].indexOf(e.key) !== -1) {
                    e.preventDefault();
                    var step = (e.key === 'ArrowRight' || e.key === 'ArrowDown') ? 1 : -1;
                    pickBtns[(i + step + pickBtns.length) % pickBtns.length].focus();
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    var gk = medPick;
                    medPick = null;
                    medFocus = (medItemsOf(gk)[0] || {}).key || null;
                    renderCart();
                }
            });
        });
        if (pickBtns.length && medPickOpened && !medFocus) {
            medPickOpened = false;
            (cartItemsEl.querySelector('.med-pick button.on') || cartItemsEl.querySelector('.med-pick button:not(.off)') || pickBtns[0]).focus();
        }
        medPickOpened = false;

        if (medFocus) {
            var el = cartItemsEl.querySelector('[data-med-box="' + String(medFocus).replace(/"/g, '\\"') + '"]');
            medFocus = null;
            if (el) { el.focus(); el.select(); el.scrollIntoView({ block: 'nearest' }); }
        }
        updateTotals();
    }

    /* prescription */

    function medRxItems() {
        if (medAskRx[String(selectedBranchId())] === false) return [];   // this branch does not ask
        return cart.filter(function (it) { return it.product && it.product.med && it.product.med.rx && it.line_kind !== 'component'; })
            .map(function (it) { return it.product; })
            .filter(function (p, i, all) { return all.indexOf(p) === i; });
    }

    function medNotes() {
        if (!medRxItems().length || (!medRx.doctor && !medRx.patient)) return '';
        var doctor = String(medRx.doctor || '').replace(/^dr\.?\s+/i, '');   // "Dr Saad" is not "Dr Dr Saad"
        return 'Rx: Dr ' + (doctor || '—') + ' · Patient ' + (medRx.patient || '—');
    }

    function medSyncRx() {
        var box = document.getElementById('med-rx-box');
        if (!box) return;
        var rx = medRxItems();
        box.style.display = rx.length ? '' : 'none';
        var names = rx.map(function (p) { return p.name; }).join(', ');
        document.getElementById('med-rx-title').title = 'Prescription needed — ' + names;
        var doctor = String(medRx.doctor || '').replace(/^dr\.?\s+/i, '');
        var who = [doctor ? 'Dr ' + doctor : '', medRx.patient ? 'Patient ' + medRx.patient : ''].filter(Boolean).join(' · ');
        var summary = document.getElementById('med-rx-summary');
        if (summary) {
            summary.textContent = (medRx.seen ? '✓ Seen' : 'Not seen yet') + (who ? ' — ' + who : '');
            summary.title = summary.textContent;
        }
        var open = document.getElementById('med-rx-open');
        if (open) {
            open.innerHTML = (medRx.seen ? 'Change' : 'Seen?') + ' <kbd class="ms-1">Ctrl+Q</kbd>';
            open.setAttribute('aria-pressed', medRx.seen ? 'true' : 'false');
            open.className = 'btn btn-sm text-nowrap ' + (medRx.seen ? 'btn-outline-success' : 'btn-outline-danger');
        }
        var list = document.getElementById('med-rx-list');
        if (list) list.textContent = 'Needs a prescription: ' + names;
        var notes = document.getElementById('med-notes');
        if (notes) notes.value = medNotes();
    }

    // Paying waits for "seen": the popup asks, and the Review & Pay window opens after it is saved.
    function medRxReady() {
        if (!medRxItems().length || medRx.seen) return true;
        var payEl = document.getElementById('paymentModal');
        if (payEl && payEl.classList.contains('show')) {
            payEl.addEventListener('hidden.bs.modal', function () { medOpenRx('pay'); }, { once: true });
            bootstrap.Modal.getOrCreateInstance(payEl).hide();
        } else {
            medOpenRx('pay');
        }
        return false;
    }

    // A medicine marked Rx came into the cart: ask now, unless "seen" already covers it.
    function medAskRxFor(product) {
        if (!(product && product.med && product.med.rx) || !medRxItems().length) return;   // not Rx, or the branch does not ask
        if (medRx.seen && medRx.okFor.indexOf(Number(product.id)) !== -1) return;
        medRx.seen = false;
        medSyncRx();
        medOpenRx(null);
    }

    function medOpenRx(then) {
        var m = document.getElementById('medRxModal');
        if (!m) return;
        if (!medRxItems().length) { toast('info', 'No medicine in the cart needs a prescription.'); return; }
        if (m.classList.contains('show')) return;
        var a = document.activeElement;
        medRxBack = a && a.dataset && a.dataset.medBox ? { box: a.dataset.medBox, id: null }
            : { box: null, id: a && a !== document.body && a.id ? a.id : null };
        medRxThen = then || null;
        medRxSaved = false;
        document.getElementById('med-rx-doctor').value = medRx.doctor || '';
        document.getElementById('med-rx-patient').value = medRx.patient || '';
        medSyncRx();
        bootstrap.Modal.getOrCreateInstance(m).show();
    }

    function medRxSave() {
        medRx.doctor = document.getElementById('med-rx-doctor').value.trim();
        medRx.patient = document.getElementById('med-rx-patient').value.trim();
        medRx.seen = true;
        medRx.okFor = medRxItems().map(function (p) { return Number(p.id); });
        medRxSaved = true;
        medSyncRx();
        bootstrap.Modal.getOrCreateInstance(document.getElementById('medRxModal')).hide();
    }

    /* popups and the cursor — a popup owns the cursor (Enter = OK); after it, the cursor is back where it was */

    function medAlert(message, boxKey, elementId) {
        medAlertAt = Date.now();
        var back = function () { medRestoreFocus(boxKey, elementId); };
        if (typeof Swal === 'undefined') { toast('warning', message); back(); return; }
        Swal.fire({ icon: 'warning', title: 'Not available', text: message, confirmButtonText: 'OK (Enter)', confirmButtonColor: '#caa23f', returnFocus: false })
            .then(function () {
                // replaced by another popup → that one owns the cursor; come back only when none is open
                setTimeout(function () { if (!(Swal.isVisible && Swal.isVisible())) back(); }, 0);
            });
    }

    function medRestoreFocus(boxKey, elementId) {
        var el = elementId ? document.getElementById(elementId) : null;
        var key = boxKey || medLastBox;
        if (!el && key) el = cartItemsEl.querySelector('[data-med-box="' + String(key).replace(/"/g, '\\"') + '"]');
        el = el || searchEl;
        el.focus();
        if (el.select) el.select();
    }

    function medRemoveGroup(gk) {
        var name = (medItemsOf(gk)[0] || {}).name || 'Item';
        cart = cart.filter(function (it) { return medItemsOf(gk).indexOf(it) === -1; });
        if (medPick === gk) medPick = null;
        medLastBox = null;
        renderCart();
        searchEl.focus();
        toast('info', name + ' removed.');
    }

    function medLastGroup() {
        var keys = [];
        cart.forEach(function (it) { if (it.product && it.product.med && it.line_kind !== 'component') { var gk = medGroupKey(it.product_id, it.product_variant_id); if (keys.indexOf(gk) === -1) keys.push(gk); } });
        if (medLastBox) {
            var item = cart.find(function (it) { return it.key === medLastBox; });
            if (item) return medGroupKey(item.product_id, item.product_variant_id);
        }
        return keys.length ? keys[keys.length - 1] : null;
    }

    // the box to come back to: the one last typed in, else the first box of the last medicine
    function medBoxToReturn() {
        var key = medLastBox && cartItemsEl.querySelector('[data-med-box="' + String(medLastBox).replace(/"/g, '\\"') + '"]') ? medLastBox : null;
        if (key) return key;
        var gk = medLastGroup();
        var first = gk ? cartItemsEl.querySelector('[data-med-group="' + gk + '"]') : null;
        return first ? first.dataset.medBox : null;
    }

    function medOpenKeys() {
        var m = document.getElementById('medKeysModal');
        if (m) bootstrap.Modal.getOrCreateInstance(m).show();
    }

    function medRxFromNotes(notes) {
        var m = String(notes || '').match(/^Rx: Dr (.*?) · Patient (.*)$/);
        medRx = { doctor: m && m[1] !== '—' ? m[1] : '', patient: m && m[2] !== '—' ? m[2] : '', seen: false, okFor: [] };
    }

    function medResetBill() {
        medRx = { doctor: '', patient: '', seen: false, okFor: [] };
        medPick = null;
        medFocus = null;
    }

    if (medicalCounter) {
        // Prescription popup: Doctor → Enter → Patient → Enter = seen and saved; Ctrl+Enter saves; Esc = later.
        // The cursor opens on the first empty box (on "seen" when both are filled), and goes back after.
        var rxModal = document.getElementById('medRxModal');
        document.getElementById('med-rx-open')?.addEventListener('click', function () { medOpenRx(null); });
        document.getElementById('med-rx-seen')?.addEventListener('click', medRxSave);
        rxModal?.addEventListener('shown.bs.modal', function () {
            var d = document.getElementById('med-rx-doctor'), pt = document.getElementById('med-rx-patient');
            var target = !d.value.trim() ? d : (!pt.value.trim() ? pt : document.getElementById('med-rx-seen'));
            target.focus();
            if (target.select) target.select();
        });
        rxModal?.addEventListener('hidden.bs.modal', function () {
            var then = medRxThen, back = medRxBack || {};
            medRxThen = null;
            medRxBack = null;
            if (then === 'pay' && medRxSaved) { setTimeout(function () { document.getElementById('review-pay-btn')?.click(); }, 30); return; }
            medRestoreFocus(back.box || null, back.id || null);
        });
        rxModal?.addEventListener('keydown', function (e) {
            var c = e.ctrlKey || e.metaKey;
            if (c && e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); medRxSave(); return; }
            // the counter's own Ctrl keys wait while this is open (copy / paste still work)
            if (c) { e.stopPropagation(); if (/^[sdphbeulfmq\/]$/i.test(e.key)) e.preventDefault(); return; }
            if (e.key !== 'Enter') return;
            if (e.target.id === 'med-rx-doctor') { e.preventDefault(); document.getElementById('med-rx-patient').focus(); }
            else if (e.target.id === 'med-rx-patient') { e.preventDefault(); medRxSave(); }
        });
        // Review & Pay (button, Ctrl+P, F10) asks for the prescription first when it is not seen yet.
        document.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('#review-pay-btn') : null;
            if (!btn || medRx.seen || !medRxItems().length) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            medOpenRx('pay');
        }, true);

        // ↑ ↓ choose in the list, Enter adds it; an empty search + Enter opens Review & Pay.
        searchEl.addEventListener('keydown', function (e) {
            var q = searchEl.value.trim();
            // Tab / Shift+Tab: into the cart's boxes (the last one typed in), not through the page's buttons.
            if (e.key === 'Tab' && !e.ctrlKey && !e.altKey) {
                var boxes = cartItemsEl.querySelectorAll('[data-med-box]');
                if (!boxes.length) return;
                e.preventDefault();
                var key = e.shiftKey ? boxes[boxes.length - 1].dataset.medBox : medBoxToReturn();
                medRestoreFocus(key);
                return;
            }
            // Ctrl+Delete in the scan box: the last medicine leaves the cart (a wrong scan).
            if (e.key === 'Delete' && (e.ctrlKey || e.altKey)) {
                e.preventDefault();
                var gk = medLastGroup();
                if (gk) medRemoveGroup(gk);
                return;
            }
            // + / − with an empty scan box: one more / one less of the last thing scanned or typed.
            if ((e.key === '+' || e.key === '-') && !q && !e.ctrlKey && !e.altKey) {
                var last = medBoxToReturn();
                var el = last ? cartItemsEl.querySelector('[data-med-box="' + String(last).replace(/"/g, '\\"') + '"]') : null;
                if (!el) return;
                e.preventDefault();
                var now = parseFloat(el.value) || 0;
                el.value = String(Math.max(0, now + (e.key === '+' ? 1 : -1)));
                el.dispatchEvent(new Event('change'));
                searchEl.focus();
                return;
            }
            // Esc: empty the scan box.
            if (e.key === 'Escape' && q) { e.preventDefault(); searchEl.value = ''; medHi = 0; renderProducts(); return; }
            if (e.ctrlKey || e.metaKey || e.altKey) return;
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (!q || !medRows.length) return;
                e.preventDefault();
                medHi = Math.max(0, Math.min(medRows.length - 1, medHi + (e.key === 'ArrowDown' ? 1 : -1)));
                renderProducts();
                productGrid.querySelector('.med-row.on')?.scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter') {
                // A matched scan empties the box as the code arrives; its Enter must not open Review & Pay.
                if (Date.now() - medLastScan < 600) return;
                if (!q) { if (cart.length) document.getElementById('review-pay-btn')?.click(); return; }
                // A bill held at another counter: its barcode (BL20339) or number brings it here to be paid.
                if (medIsBillCode(q)) { searchEl.value = ''; medHi = 0; renderProducts(); medRecallByCode(q); return; }
                if (handlePosBarcodeScan(q)) return;
                var p = medRows[medHi];
                if (p) { addToCart(p, p.variants && p.variants.length ? p.variants[0] : null); searchEl.value = ''; medHi = 0; renderProducts(); }
            }
        });
        searchEl.addEventListener('input', function () { medHi = 0; });

        // Enter in Tendered Amount completes the sale (Ctrl+Enter still does too).
        tenderedEl?.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.ctrlKey && !e.metaKey) { e.preventDefault(); document.getElementById('complete-sale-btn')?.click(); }
        });

        // The cart box the cashier was last in — the cursor comes back to it after a popup or a window.
        document.addEventListener('focusin', function (e) {
            if (e.target && e.target.dataset && e.target.dataset.medBox) medLastBox = e.target.dataset.medBox;
        });
        // Any popup (a question, not a toast) or window that closes and leaves the cursor nowhere → back to work.
        var medFocusLost = function () { var a = document.activeElement; return !a || a === document.body || !document.body.contains(a); };
        var medSwalWasOpen = false;
        new MutationObserver(function () {
            var open = document.body.classList.contains('swal2-shown') && !document.body.classList.contains('swal2-toast-shown');
            if (medSwalWasOpen && !open) setTimeout(function () { if (medFocusLost() && !document.querySelector('.modal.show')) medRestoreFocus(); }, 40);
            medSwalWasOpen = open;
        }).observe(document.body, { attributes: true, attributeFilter: ['class'] });
        document.addEventListener('hidden.bs.modal', function () {
            setTimeout(function () { if (medFocusLost() && !document.querySelector('.modal.show')) medRestoreFocus(); }, 40);
        });

        // The keys. Easy ones sit under the left hand (Ctrl + a letter); the F-keys still work too.
        //   Ctrl+Enter pay now · Ctrl+P pay window · Ctrl+S hold · Ctrl+Shift+S draft · Ctrl+H held orders
        //   Ctrl+D discount · Ctrl+B bill preview · Ctrl+E batch · Ctrl+U customer · Alt+N new sale
        //   Ctrl+/ or F1 this list. Ctrl+R stays the browser's refresh (owner, 20 Oct). Today's Ctrl+F / L / M /
        //   Enter are left as they were; Ctrl+H means "held orders" here (Ctrl+S holds).
        var medKeyOf = function (e) {
            var k = e.key, c = e.ctrlKey || e.metaKey, lower = String(k).toLowerCase();
            if (/^F([1-9]|10)$/.test(k) && !c && !e.altKey) return k;
            if (e.altKey && !c && lower === 'n') return 'new';
            if (!c || e.altKey) return null;
            if (lower === 's') return e.shiftKey ? 'draft' : 'hold';
            if (lower === 'q' && e.ctrlKey && !e.shiftKey) return 'rx';   // Ctrl only (Cmd+Q closes the browser on a Mac)
            return { p: 'pay', h: 'held', d: 'discount', b: 'preview', e: 'batch', u: 'customer', '/': 'keys' }[lower] || null;
        };
        var medAction = { F1: 'keys', F2: 'search', F3: 'customer', F4: 'hold', F5: 'held', F6: 'batch', F7: 'draft', F8: 'discount', F9: 'preview', F10: 'pay' };
        document.addEventListener('keydown', function (e) {
            // Ctrl+Enter is today's "pay now": a number just typed in a cart box counts first; refused = stop.
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                var box = document.activeElement;
                if (box && box.dataset && box.dataset.medBox) {
                    box.dispatchEvent(new Event('change'));
                    if (Date.now() - medAlertAt < 600) { e.preventDefault(); e.stopImmediatePropagation(); }
                }
                return;
            }
            var key = medKeyOf(e);
            if (!key) return;
            var act = medAction[key] || key;
            e.preventDefault();   // never the browser's own Ctrl+S / Ctrl+D / F5 on the counter
            // today's Ctrl+H handler (further down) would HOLD the sale; here Ctrl+H opens the held orders
            if (act === 'held' && (e.ctrlKey || e.metaKey)) e.stopImmediatePropagation();
            var pay = document.getElementById('paymentModal');
            var payOpen = pay && pay.classList.contains('show');
            var popup = document.querySelector('.swal2-container .swal2-popup');
            if (popup && !popup.classList.contains('swal2-toast')) return;   // a question on screen answers first
            if (!payOpen && document.querySelector('.modal.show')) return;   // another window is open
            var medClick = function (id) { var b = document.getElementById(id); if (b && !b.disabled) b.click(); };
            // a number typed in a cart box counts before any action (a refused one stops it)
            var a = document.activeElement;
            if (a && a.dataset && a.dataset.medBox) { a.dispatchEvent(new Event('change')); if (Date.now() - medAlertAt < 600) return; }
            if (payOpen) {
                if (key === 'F10') medClick('complete-sale-btn');
                else if (act === 'pay') { /* Ctrl+P here: today's handler puts the cursor on the payment method */ }
                else if (act === 'preview') medClick('payment-bill-preview-btn');
                else if (act === 'discount') document.getElementById('manual-discount-value')?.focus();
                else if (act === 'keys') medOpenKeys();
                return;
            }
            if (act === 'search') { searchEl.focus(); searchEl.select(); }
            else if (act === 'customer') medClick('pos-customer-btn');
            else if (act === 'hold') medClick('hold-sale-btn');
            else if (act === 'draft') medClick('save-draft-btn');
            else if (act === 'held') medClick('held-orders-btn');
            else if (act === 'batch') { var gk = medLastGroup(); if (gk) { medPick = medPick ? null : gk; medPickOpened = !!medPick; renderCart(); } }
            else if (act === 'discount') {
                // the pay window puts the cursor on Tendered when it opens; Ctrl+D moves it to the discount after that
                pay.addEventListener('shown.bs.modal', function () {
                    setTimeout(function () { var d = document.getElementById('manual-discount-value'); if (d) { d.focus(); d.select(); } }, 60);
                }, { once: true });
                medClick('review-pay-btn');
            }
            else if (act === 'preview') medClick('bill-preview-btn');
            else if (act === 'pay') medClick('review-pay-btn');
            else if (act === 'new') medClick('new-sale-btn');
            else if (act === 'keys') medOpenKeys();
            else if (act === 'rx') medOpenRx(null);
        });
        document.querySelectorAll('[data-med-keys]').forEach(function (b) { b.addEventListener('click', medOpenKeys); });

        // After the customer window (a customer added or chosen) the cursor is back in the scan box.
        document.getElementById('customerModal')?.addEventListener('hidden.bs.modal', function () {
            setTimeout(function () { if (!document.querySelector('.modal.show')) { searchEl.focus(); searchEl.select(); } }, 60);
        });
        // Held Orders: the cursor goes to its search / scan box.
        // (by id: the page's own heldSalesModalEl is declared further down and is not ready yet here)
        document.getElementById('heldSalesModal')?.addEventListener('shown.bs.modal', function () {
            var hs = document.getElementById('med-held-search');
            if (hs) { hs.value = ''; hs.focus(); }
        });
        // The counter fills the screen: the panels end just above the bottom edge (no empty strip below).
        var medFit = function () {
            var shell = document.querySelector('.pos-shell');
            if (!shell || window.innerWidth < 1200) return;
            var h = Math.max(480, window.innerHeight - shell.getBoundingClientRect().top - 12);
            shell.style.height = h + 'px';
            var panel = document.querySelector('.cart-panel');
            if (panel) { panel.style.height = h + 'px'; panel.style.top = '0px'; }
        };
        medFit();
        window.addEventListener('resize', medFit);
        window.addEventListener('load', medFit);

        // When the counter opens (or is refreshed) the cursor is in the scan box.
        var medFocusScan = function () { if (!document.querySelector('.modal.show') && medFocusLost() || document.activeElement === document.body) { searchEl.focus(); } };
        if (document.readyState === 'complete') setTimeout(medFocusScan, 250);
        else window.addEventListener('load', function () { setTimeout(medFocusScan, 250); });
    }

    /* held bills: scan the bill's barcode (BL20339) or type its number / customer — at the counter or in Held Orders */

    function medIsBillCode(q) { return /^BL\d+$/i.test(q) || /^HS-\d{8,}/i.test(q); }

    function medHeldMatch(s, q) {
        q = String(q || '').trim().toUpperCase();
        if (!q) return true;
        var m = q.match(/^BL(\d+)$/);
        if (m) return Number(s.id) === Number(m[1]);
        var hay = [s.sale_no, s.customer, s.customer_phone, s.total, (s.lines || []).map(function (l) { return l.product_name; }).join(' ')]
            .join(' ').toUpperCase();
        return hay.indexOf(q) !== -1;
    }

    function medRecallByCode(code) {
        if (cart.length && !_currentHeldSaleId) {
            medAlert('This sale is not saved yet. Hold it (Ctrl+S) or clear it, then scan the bill.', null);
            return;
        }
        // CANONICAL MERGE (D8): the held list comes from the runtime (Cloud /api/pos/held-sales; Edge its own twin) — never a Cloud literal.
        fetch(POS.route('heldList') + '?branch_id=' + encodeURIComponent(selectedBranchId()), {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            var q = String(code).trim().toUpperCase();
            var hit = (data.sales || []).find(function (s) {
                return /^BL\d+$/.test(q) ? medHeldMatch(s, q) : String(s.sale_no).toUpperCase() === q;
            });
            if (!hit) { medAlert('No held bill ' + code + ' on this branch — it may already be paid or cancelled.', null); return; }
            recallHeldSale(hit);
            setTimeout(function () { searchEl.focus(); }, 50);
        })
        .catch(function () { toast('error', 'Could not load the held bills. Please try again.'); });
    }

    // Held Orders window: type or scan to narrow the list, ↑ ↓ to choose, Enter brings it back.
    function medHeldReady(sales, salesMap) {
        var input = document.getElementById('med-held-search');
        var body = document.getElementById('held-sales-modal-body');
        if (!input || !body) return;
        var rows = Array.prototype.slice.call(body.querySelectorAll('tbody tr'));
        var hi = 0;
        var visible = function () { return rows.filter(function (r) { return r.style.display !== 'none'; }); };
        var paint = function () {
            var vis = visible();
            if (hi >= vis.length) hi = Math.max(0, vis.length - 1);
            rows.forEach(function (r) { r.classList.remove('table-warning'); });
            if (vis[hi]) { vis[hi].classList.add('table-warning'); vis[hi].scrollIntoView({ block: 'nearest' }); }
        };
        var filter = function () {
            rows.forEach(function (r, i) { r.style.display = medHeldMatch(sales[i], input.value) ? '' : 'none'; });
            hi = 0;
            paint();
        };
        input.oninput = filter;
        input.onkeydown = function (e) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                hi = Math.max(0, Math.min(visible().length - 1, hi + (e.key === 'ArrowDown' ? 1 : -1)));
                paint();
            } else if (e.key === 'Enter') {
                e.preventDefault();
                var row = visible()[hi];
                var btn = row ? row.querySelector('[data-recall-id]') : null;
                if (btn) btn.click();
                else toast('warning', 'No held bill matches “' + input.value + '”.');
            }
        };
        filter();
    }

    /* totals */

    let _promoDiscountAmount = 0;
    let _promoCode = '';
    let _promoName = '';
    let _manualDiscountType = 'none';
    let _manualDiscountValue = 0;
    let _manualDiscountAmount = 0;
    let _tipAmount = 0;
    const deliveryChargeEl = document.getElementById('delivery_charge_amount');
    function deliveryChargeValue() {
        return (orderTypeEl && orderTypeEl.value === 'delivery') ? Math.max(Number(deliveryChargeEl?.value || 0), 0) : 0;
    }
    let _serviceChargeAmount = 0;

    function totals() {
        let subtotal = 0, discount = 0, tax = 0;
        cart.forEach(function (item) {
            subtotal += item.quantity * item.unit_price;
            discount += Number(item.discount_amount || 0);
            tax      += Number(item.tax_amount || 0);
        });
        const manualDiscount = _manualDiscountType === 'fixed'
            ? Math.min(Math.max(_manualDiscountValue, 0), Math.max(subtotal - discount, 0))
            : (_manualDiscountType === 'percent'
                ? Math.min(Math.min(Math.max(_manualDiscountValue, 0), 100) * subtotal / 100, Math.max(subtotal - discount, 0))
                : 0);
        _manualDiscountAmount = manualDiscount;
        const promoDiscount = _promoDiscountAmount;
        const totalDiscount = discount + manualDiscount + promoDiscount;
        const deliveryCharge = deliveryChargeValue();
        const total = Math.max(subtotal - totalDiscount + tax + _serviceChargeAmount + _tipAmount, 0) + deliveryCharge;
        return {
            subtotal:       subtotal,
            discount:       discount + manualDiscount,
            lineDiscount:   discount,
            manualDiscount: manualDiscount,
            promoDiscount:  promoDiscount,
            tax:            tax,
            serviceCharge:  _serviceChargeAmount,
            deliveryCharge: deliveryCharge,
            tip:            _tipAmount,
            total:          total,
        };
    }

    function updateQuickCash(total) {
        const container = document.getElementById('quick-cash-buttons');
        if (!container) return;
        container.innerHTML = '';

        const amounts = [total];
        const roundings = [10, 50, 100, 500, 1000, 2000, 5000, 10000];

        for (const r of roundings) {
            const rounded = Math.ceil(total / r) * r;
            if (rounded > total && !amounts.includes(rounded)) {
                amounts.push(rounded);
                if (amounts.length >= 5) break;
            }
        }

        amounts.forEach(function (amount) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm btn-outline-secondary';
            b.textContent = money(amount);
            b.addEventListener('click', function () {
                tenderedEl.value = money(amount);
                tenderedEl.dataset.manual = '1';
                updateTotals();
            });
            container.appendChild(b);
        });

        // MEDICAL-COUNTER-1: add the notes the customer hands over, one by one (+500, +100, +20 …).
        if (medicalCounter && total > 0) {
            var notesRow = document.createElement('div');
            notesRow.className = 'd-flex gap-1 flex-wrap w-100 mt-1 align-items-center';
            notesRow.innerHTML = '<span class="small text-muted me-1">Notes:</span>';
            [10, 20, 50, 100, 500, 1000, 5000].forEach(function (note) {
                var nb = document.createElement('button');
                nb.type = 'button';
                nb.className = 'btn btn-sm btn-outline-success';
                nb.textContent = '+' + note.toLocaleString('en-PK');
                nb.setAttribute('aria-label', 'Add a ' + note + ' rupee note');
                nb.addEventListener('click', function () {
                    var start = tenderedEl.dataset.manual ? Number(tenderedEl.value || 0) : 0;
                    tenderedEl.value = money(start + note);
                    tenderedEl.dataset.manual = '1';
                    updateTotals(false);
                });
                notesRow.appendChild(nb);
            });
            var clr = document.createElement('button');
            clr.type = 'button';
            clr.className = 'btn btn-sm btn-link text-muted';
            clr.textContent = 'Clear';
            clr.addEventListener('click', function () { tenderedEl.value = '0.00'; tenderedEl.dataset.manual = '1'; updateTotals(false); tenderedEl.focus(); });
            notesRow.appendChild(clr);
            container.appendChild(notesRow);
        }
    }

    function updateTotals(quoteServer) {
        if (quoteServer === undefined) quoteServer = true;
        const t = totals();
        document.getElementById('subtotal-view').textContent    = money(t.subtotal);
        document.getElementById('discount-view').textContent    = money(t.discount);
        document.getElementById('tax-view').textContent         = money(t.tax);
        document.getElementById('grand-total-view').textContent = money(t.total);
        var chargeTotalEl = document.getElementById('pos-charge-total');
        if (chargeTotalEl) { chargeTotalEl.textContent = money(t.total); }

        // Promo discount row
        const promoRow = document.getElementById('promo-discount-row');
        if (t.promoDiscount > 0) {
            document.getElementById('promo-discount-view').textContent = '−' + money(t.promoDiscount);
            document.getElementById('promo-discount-label').textContent = _promoName || 'Promo';
            promoRow.classList.remove('d-none');
        } else {
            promoRow.classList.add('d-none');
        }

        // Service charge row
        const scRow = document.getElementById('service-charge-row');
        if (t.serviceCharge > 0) {
            document.getElementById('service-charge-view').textContent = money(t.serviceCharge);
            scRow.classList.remove('d-none');
        } else {
            scRow.classList.add('d-none');
        }

        // Delivery charge row
        const dcRow = document.getElementById('delivery-charge-row');
        if (dcRow) {
            if (t.deliveryCharge > 0) {
                document.getElementById('delivery-charge-view').textContent = money(t.deliveryCharge);
                dcRow.classList.remove('d-none');
            } else {
                dcRow.classList.add('d-none');
            }
        }

        // Tip row
        const tipRow = document.getElementById('tip-row');
        if (t.tip > 0) {
            document.getElementById('tip-view').textContent = money(t.tip);
            tipRow.classList.remove('d-none');
        } else {
            tipRow.classList.add('d-none');
        }

        // Sync hidden inputs
        document.getElementById('pos-promo-code').value = _promoCode;
        document.getElementById('pos-tip-amount').value = _tipAmount.toFixed(2);
        document.getElementById('pos-discount-type').value = _manualDiscountType;
        document.getElementById('pos-discount-value').value = _manualDiscountValue.toFixed(2);

        if (!tenderedEl.dataset.manual) tenderedEl.value = money(t.total);
        document.getElementById('change-view').textContent =
            money(Math.max(Number(tenderedEl.value || 0) - t.total, 0));
        updateShortTenderState(t);
        updateQuickCash(t.total);

        if (quoteServer) {
            scheduleServerTotalsQuote();
        }
    }

    /* server totals quote — fetches service charge from backend */

    var _totalsQuoteTimer = null;

    function collectQuoteLines() {
        return cart.map(function (item) {
            return {
                product_id:       item.product_id || 0,
                category_id:      item.product?.category_id || 0,
                quantity:        item.quantity || 0,
                unit_price:      item.unit_price || 0,
                discount_amount: item.discount_amount || 0,
                tax_amount:      item.tax_amount || 0,
                // PHASE 3 (B): the line's identity, so a runtime that prices on the server (Edge) quotes the SAME
                // option-inclusive line Online reads off unit_price. Online's quote ignores these keys.
                product_variant_id: item.product_variant_id || null,
                combo_id:         item.combo_id || null,
                line_kind:        item.line_kind || 'standard',
                modifiers:        normalizeModifiers(item.modifiers || []),
            };
        });
    }

    function refreshServerTotals() {
        if (!cart.length || !branchEl || !orderTypeEl) {
            _serviceChargeAmount = 0;
            return Promise.resolve();
        }

        return fetch(POS.route('totalsQuote'), {
            method:  'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
                'Accept':       'application/json',
            },
            body: JSON.stringify({
                branch_id:      branchEl.value,
                order_type:     orderTypeEl.value,
                discount_type:  document.querySelector('input[name="discount_type"]')?.value || 'none',
                discount_value: document.querySelector('input[name="discount_value"]')?.value || 0,
                promo_code:     _promoCode || '',
                tip_amount:     _tipAmount || 0,
                delivery_charge_amount: deliveryChargeValue(),
                lines:          collectQuoteLines(),
            }),
        })
        .then(function (res) { return res.json().then(function (d) { d.__status = res.status; return d; }); })
        .then(function (data) {
            if (!data.ok) {
                // F-1: a Branch Server that is not the active writer answers 422 — tell the cashier instead of pricing silently.
                if (data.__status === 422 && window.POS && POS.isAuthorityRefusal && POS.isAuthorityRefusal(data)) { POS.notifyNoMutate(data.message); }
                return;
            }

            _serviceChargeAmount = Number(data.service_charge_amount || 0);

            if (_promoCode && !data.promo_code) {
                _promoDiscountAmount = 0;
                _promoCode           = '';
                _promoName           = '';
                var promoInput    = document.getElementById('promo-code-input');
                var promoFeedback = document.getElementById('promo-feedback');
                if (promoInput)    promoInput.value = '';
                if (promoFeedback) promoFeedback.innerHTML = '<span class="text-warning">Promo no longer applies.</span>';
                document.getElementById('remove-promo-btn')?.classList.add('d-none');
                document.getElementById('apply-promo-btn')?.classList.remove('d-none');
            } else if (_promoCode) {
                _promoDiscountAmount = Number(data.promotion_discount_amount || 0);
            }

            updateTotals(false);
        })
        .catch(function () { /* keep POS usable if quote fails */ });
    }

    function scheduleServerTotalsQuote() {
        clearTimeout(_totalsQuoteTimer);
        _totalsQuoteTimer = setTimeout(refreshServerTotals, 250);
    }

    /* form build + submit */

    /* ── SALE-IDEMPOTENCY-1: one logical sale = one client_uuid ─────────────
       Generated when a sale begins, persisted so a refresh/retry/timeout reuses
       the SAME uuid, rotated only after a successful/replayed sale or a clear. */
    /* HARDEN-1: the mid-sale uuid lives in sessionStorage (per-TAB, so two tabs never
       share one), under a key scoped to origin + branch + terminal (so two branches /
       terminals never collide). Two registers open in two tabs each get their own
       logical sale; a refresh in the SAME tab reuses the same uuid (no double-post). */
    function saleUuidKey() {
        var b = (document.getElementById('branch_id')   || {}).value || '0';
        var t = (document.getElementById('terminal_id') || {}).value || '0';
        return 'pos_sale_uuid:' + (location.host || '') + ':' + b + ':' + t;
    }

    function genUuid() {
        if (window.crypto && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0, v = c === 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }

    function ensureSaleUuid() {
        var el = document.getElementById('client_uuid');
        if (!el) return '';
        var key = saleUuidKey();
        var u = el.value;
        if (!u) { try { u = sessionStorage.getItem(key) || ''; } catch (e) {} }
        if (!u) { u = genUuid(); try { sessionStorage.setItem(key, u); } catch (e) {} }
        el.value = u;
        return u;
    }

    function rotateSaleUuid() {
        var el = document.getElementById('client_uuid');
        if (el) el.value = '';
        try { sessionStorage.removeItem(saleUuidKey()); } catch (e) {}
    }

    // Restore a mid-sale uuid on page load (refresh in this tab must not rotate it).
    (function () {
        try {
            var u = sessionStorage.getItem(saleUuidKey());
            var el = document.getElementById('client_uuid');
            if (u && el) el.value = u;
        } catch (e) {}
    })();

    function buildInputs(includePayment) {
        dynamicInputs.innerHTML = '';

        cart.forEach(function (item, index) {
            var fields = {
                sales_order_line_id: item._dbLineId || '',
                product_id:         item.product_id,
                product_variant_id: item.product_variant_id || '',
                client_line_key:    item.client_line_key || item.key || '',
                parent_client_line_key: item.parent_client_line_key || '',
                line_kind:          item.line_kind || 'standard',
                combo_id:           item.combo_id || '',
                line_name:          item.name || '',
                quantity:           item.quantity,
                unit_price:         item.unit_price,
                discount_amount:    item.discount_amount || 0,
                tax_amount:         item.tax_amount || 0,
                modifiers:          JSON.stringify(normalizeModifiers(item.modifiers)),
            };
            // MEDICAL-COUNTER-1: the pack and the batch picked — only when there is one, so every other
            // counter posts exactly what it posted before.
            if (item.pack_unit_id) fields.pack_unit_id = item.pack_unit_id;
            if (item.inventory_batch_id) fields.inventory_batch_id = item.inventory_batch_id;
            if (item.kitchen_note) fields.kitchen_note = item.kitchen_note;   // ITEM-NOTE-1
            // UNITS-PACKS F2: typed in another unit ("250 g"); the server works the quantity out again from this.
            if (item.entered_unit_code && item.entered_quantity) { fields.entered_quantity = item.entered_quantity; fields.entered_unit_code = item.entered_unit_code; }
            Object.keys(fields).forEach(function (field) {
                var inp  = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'lines[' + index + '][' + field + ']';
                inp.value = fields[field];
                dynamicInputs.appendChild(inp);
            });
        });

        if (includePayment) {
            const t = totals();
            var payFields = {
                payment_method_id: paymentMethodEl.value,
                amount:            money(t.total),
                tendered_amount:   tenderedEl.value || money(t.total),
                transaction_ref:   transactionRefEl.value || '',
            };
            Object.keys(payFields).forEach(function (field) {
                var inp  = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'payments[0][' + field + ']';
                inp.value = payFields[field];
                dynamicInputs.appendChild(inp);
            });

            var printIntents = {
                kot_print_intent: _directPayKotIntent || 'skip',
                receipt_print_intent: _directPayReceiptIntent || 'skip',
            };
            Object.keys(printIntents).forEach(function (field) {
                var inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = field;
                inp.value = printIntents[field];
                dynamicInputs.appendChild(inp);
            });
        }

        // Append void_items collected during this session
        const voidItems = window._voidItems || [];
        voidItems.forEach(function (vi, i) {
            ['old_line_id', 'quantity', 'reason_id', 'manager_approval_id', 'product_name'].forEach(function (f) {
                if (vi[f] !== null && vi[f] !== undefined) {
                    var inp  = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = 'void_items[' + i + '][' + f + ']';
                    inp.value = vi[f];
                    dynamicInputs.appendChild(inp);
                }
            });
        });
    }

    /* ── SweetAlert2 toast helper ─────────────────────────────────────── */

    const Toast = (typeof Swal !== 'undefined') ? Swal.mixin({
        toast:             true,
        position:          'top-end',
        showConfirmButton: false,
        timer:             3000,
        timerProgressBar:  true,
    }) : null;

    function toast(icon, title) {
        if (Toast) { Toast.fire({ icon: icon, title: title }); }
    }

    /* ── Promo Code ────────────────────────────────────────────────── */

    document.getElementById('apply-promo-btn').addEventListener('click', function () {
        const applyBtn = this;
        if (buttonIsBusy(applyBtn)) return;
        const code = document.getElementById('promo-code-input').value.trim().toUpperCase();
        if (!code) return;
        setButtonBusy(applyBtn, true, 'Applying');
        const t = totals();
        const branchId = document.getElementById('branch_id')?.value || '';
        const orderType = document.getElementById('order_type')?.value || 'quick_sale';
        fetch(POS.route('promoQuote'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
            body: JSON.stringify({
                promo_code: code,
                branch_id: branchId,
                order_type: orderType,
                subtotal: t.subtotal,
                lines: collectQuoteLines(),
            }),
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            const fb = document.getElementById('promo-feedback');
            if (data.valid) {
                _promoDiscountAmount = data.discount_amount;
                _promoCode = data.promo_code;
                _promoName = data.promotion_name || 'Promo';
                fb.innerHTML = '<span class="text-success"><i class="ti ti-check me-1"></i>' + escapeHtml(data.promotion_name || 'Promo') + ' applied</span>';
                document.getElementById('remove-promo-btn').classList.remove('d-none');
                document.getElementById('apply-promo-btn').classList.add('d-none');
            } else {
                fb.innerHTML = '<span class="text-danger">' + escapeHtml(data.message || 'Invalid promo code') + '</span>';
            }
            updateTotals();
        })
        .catch(function () {
            document.getElementById('promo-feedback').innerHTML = '<span class="text-danger">Failed to validate promo code.</span>';
        })
        .finally(function () { setButtonBusy(applyBtn, false); });
    });

    document.getElementById('remove-promo-btn').addEventListener('click', function () {
        _promoDiscountAmount = 0;
        _promoCode = '';
        _promoName = '';
        document.getElementById('promo-code-input').value = '';
        document.getElementById('promo-feedback').innerHTML = '';
        document.getElementById('remove-promo-btn').classList.add('d-none');
        document.getElementById('apply-promo-btn').classList.remove('d-none');
        updateTotals();
    });

    /* ── Tip Buttons ────────────────────────────────────────────────── */

    document.querySelectorAll('.tip-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.tip-btn').forEach(function (b) { b.classList.remove('active', 'btn-primary'); b.classList.add('btn-outline-secondary'); });
            btn.classList.add('active', 'btn-primary');
            btn.classList.remove('btn-outline-secondary');

            if (btn.dataset.tipType === 'custom') {
                const custom = parseFloat(prompt('Enter tip amount:') || '0');
                _tipAmount = isNaN(custom) ? 0 : Math.max(custom, 0);
            } else if (btn.dataset.tipType === 'percent') {
                const pct = parseFloat(btn.dataset.tipValue || '0');
                const t = totals();
                _tipAmount = pct > 0 ? Math.round(t.subtotal * pct / 100 * 100) / 100 : 0;
            }
            updateTotals();
        });
    });

    /* ── Delivery Charge input → live total refresh (delivery orders only) ── */
    if (deliveryChargeEl) {
        deliveryChargeEl.addEventListener('input', function () { updateTotals(); });
    }

    /* Manual discount: explicit, manager-approved, and bound to this exact sale total. */
    const manualDiscountTypeEl = document.getElementById('manual-discount-type');
    const manualDiscountValueEl = document.getElementById('manual-discount-value');
    const manualDiscountFeedbackEl = document.getElementById('manual-discount-feedback');
    const manualDiscountPrefixEl = document.getElementById('manual-discount-prefix');
    const manualDiscountSuffixEl = document.getElementById('manual-discount-suffix');
    const discountApprovalEl = document.getElementById('pos-manager-approval-id');

    function isCashPayment() {
        return paymentMethodEl?.selectedOptions?.[0]?.dataset?.type === 'cash';
    }

    function updateShortTenderState(currentTotals) {
        const row = document.getElementById('short-tender-row');
        const message = document.getElementById('short-tender-message');
        if (!row || !message) return;
        const shortfall = currentTotals.total - Number(tenderedEl?.value || 0);
        if (isCashPayment() && cart.length && shortfall > 0.009) {
            message.textContent = 'Short by ' + money(shortfall) + '. Apply a discount or collect the balance.';
            row.classList.remove('d-none');
        } else {
            row.classList.add('d-none');
        }
    }

    function proposedManualDiscount(type, value) {
        const current = totals();
        const remainingSubtotal = Math.max(current.subtotal - current.lineDiscount, 0);
        if (type === 'percent') {
            return Math.min(current.subtotal * Math.min(Math.max(value, 0), 100) / 100, remainingSubtotal);
        }
        return Math.min(Math.max(value, 0), remainingSubtotal);
    }

    function applyManualDiscount(type, value) {
        value = Math.round(Number(value || 0) * 100) / 100;
        if (!(value > 0) || (type === 'percent' && value > 100)) {
            manualDiscountFeedbackEl.innerHTML = '<span class="text-danger">Enter a valid discount' + (type === 'percent' ? ' from 0.01% to 100%' : ' amount') + '.</span>';
            return;
        }

        const amount = Math.round(proposedManualDiscount(type, value) * 100) / 100;
        if (!(amount > 0)) {
            manualDiscountFeedbackEl.innerHTML = '<span class="text-danger">This order has no remaining amount available to discount.</span>';
            return;
        }

        const approvalPayload = {
            sales_order_id: Number(_currentHeldSaleId || 0),
            branch_id: Number(branchEl?.value || 0),
            client_uuid: ensureSaleUuid(),
            discount_type: type,
            discount_value: value,
            discount_amount: amount,
        };
        const commitDiscount = function (approvalId) {
            _manualDiscountType = type;
            _manualDiscountValue = value;
            discountApprovalEl.value = approvalId || '';
            document.getElementById('remove-discount-btn').classList.remove('d-none');
            manualDiscountFeedbackEl.innerHTML = '<span class="text-success"><i class="ti ti-check me-1"></i>Discount applied: ' + money(amount) + '</span>';
            updateTotals();
        };
        const mode = branchManualDiscountModes[String(branchEl?.value || '')] || 'manager_required';
        if (mode === 'auto_approve') {
            commitDiscount(null);
        } else {
            showManagerPinModal('manual_discount', approvalPayload, commitDiscount);
        }
    }

    manualDiscountTypeEl?.addEventListener('change', function () {
        const percent = manualDiscountTypeEl.value === 'percent';
        manualDiscountPrefixEl.classList.toggle('d-none', percent);
        manualDiscountSuffixEl.classList.toggle('d-none', !percent);
        manualDiscountValueEl.max = percent ? '100' : '';
    });
    document.getElementById('apply-discount-btn')?.addEventListener('click', function () {
        applyManualDiscount(manualDiscountTypeEl.value, manualDiscountValueEl.value);
    });
    document.getElementById('discount-shortfall-btn')?.addEventListener('click', function () {
        const current = totals();
        const shortfall = Math.max(current.total - Number(tenderedEl?.value || 0), 0);
        if (!(shortfall > 0.009)) return;
        manualDiscountTypeEl.value = 'fixed';
        manualDiscountTypeEl.dispatchEvent(new Event('change'));
        const fixedValue = Math.round((_manualDiscountAmount + shortfall) * 100) / 100;
        manualDiscountValueEl.value = fixedValue.toFixed(2);
        applyManualDiscount('fixed', fixedValue);
    });
    document.getElementById('remove-discount-btn')?.addEventListener('click', function () {
        _manualDiscountType = 'none';
        _manualDiscountValue = 0;
        _manualDiscountAmount = 0;
        discountApprovalEl.value = '';
        manualDiscountValueEl.value = '';
        manualDiscountFeedbackEl.innerHTML = '';
        document.getElementById('remove-discount-btn').classList.add('d-none');
        updateTotals();
    });
    paymentMethodEl?.addEventListener('change', function () { updateTotals(); });

    /* ── Void Reason Modal (for KOT-sent items) ─────────────────────── */

    @php $voidReasons = \App\Models\Tenant\VoidReason::where('is_active', true)->get(['id','name','requires_manager_approval']); @endphp
    const voidReasons = @json($voidReasons->values());

    function currentCancellationMode(scope) {
        const branchId = document.getElementById('branch_id')?.value || '';
        const modes = scope === 'line' ? branchLineCancellationModes : branchCancellationModes;
        return modes[String(branchId)] || 'manager_required';
    }

    function showVoidReasonModal(lineIndex, cancelQuantity, callback) {
        const line = cart[lineIndex];
        const lineRequiresPin = currentCancellationMode('line') !== 'auto_approve';
        let html = '<div class="mb-3"><strong>' + (line.product_name || line.product?.name || 'Item') + '</strong><br><small class="text-muted">This item was already sent to kitchen (KOT). Please select a void reason.</small></div>';
        if (!voidReasons.length) {
            toast('error', 'Configure an active void reason before cancelling KOT items.');
            return;
        }
        html += '<div class="list-group">';
        voidReasons.forEach(function (r) {
            html += '<button type="button" class="list-group-item list-group-item-action void-reason-item" data-reason-id="' + r.id + '">' +
                r.name + (lineRequiresPin ? ' <span class="badge bg-warning text-dark ms-1">Manager code required</span>' : '') +
                '</button>';
        });
        html += '</div>';

        Swal.fire({
            title: 'Void Reason',
            html: html,
            showConfirmButton: false,
            showCancelButton: true,
            cancelButtonText: 'Cancel',
            didOpen: function (popup) {
                popup.querySelectorAll('.void-reason-item').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        const reasonId = btn.dataset.reasonId;
                        const requiresPin = lineRequiresPin;
                        Swal.close();
                        if (requiresPin) {
                            showManagerPinModal('void_kot_item', {
                                sales_order_id: _currentHeldSaleId,
                                sales_order_line_id: line._dbLineId,
                                quantity: cancelQuantity,
                            }, function (approvalId) {
                                callback({ reason_id: reasonId, manager_approval_id: approvalId });
                            }, function () { /* cancelled — do not remove */ });
                        } else {
                            callback({ reason_id: reasonId, manager_approval_id: null });
                        }
                    });
                });
            },
        });
    }

    /* ── Manager PIN Modal ──────────────────────────────────────────── */

    // POS-PIN-FOCUS-1 (10 Nov): a SweetAlert box opened from inside a Bootstrap window (the pay window's discount →
    // Manager Approval) could not be clicked or typed in. Bootstrap's focus trap pulls the cursor back into its own
    // window the moment it lands anywhere else, so the code went into Tendered Amount instead. The box sits on top
    // and is the one being answered: a focus that lands inside it stays there. Every other focus is left to Bootstrap.
    window.addEventListener('focusin', function (e) {
        if (e.target && e.target.closest && e.target.closest('.swal2-container')) { e.stopPropagation(); }
    }, true);

    function showManagerPinModal(actionType, payload, onSuccess, onCancel) {
        Swal.fire({
            title: 'Manager Approval',
            html: '<p class="text-muted small mb-3">Enter the manager approval code for this action.</p>' +
                  POS.managerCredentialFieldsHtml(),   // PIN (Cloud) or employee code + credential on one row (Edge)
            confirmButtonText: 'Verify',
            cancelButtonText: 'Cancel',
            showCancelButton: true,
            // MANAGER-PIN-ENTER-1 (owner, 2 Nov): the cursor waits in the code box and Enter verifies — no click on Verify.
            focusConfirm: false,
            // REHEARSAL chunk 9 (15 Nov): the SHARED prompt — the first field is the employee code on Edge, the PIN on the Cloud
            // (POS.managerCredentialFocus); Enter verifies from either field.
            didOpen: function (popup) {
                POS.managerCredentialFocus();
                popup.querySelectorAll('input.swal2-input').forEach(function (box) { box.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); Swal.clickConfirm(); } }); });
            },
            preConfirm: function () {
                const credential = POS.managerCredentialFromPrompt();   // {pin} | {manager_employee_code, manager_credential}
                if (!credential) { Swal.showValidationMessage('Enter PIN'); return false; }
                return fetch(POS.route('managerVerify'), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                    body: JSON.stringify(Object.assign(credential, { action_type: actionType, payload: payload || {} })),
                })
                .then(function (res) {
                    return res.json().then(function (data) {
                        if (!res.ok) throw new Error(data.message || 'Approval failed');
                        return data;
                    });
                })
                .then(function (data) {
                    if (!data.ok) { Swal.showValidationMessage(data.message || 'Invalid PIN'); return false; }
                    return data;
                })
                // The server's own words (Invalid manager PIN / not authorized for the order branch), not a blanket line.
                .catch(function (e) { Swal.showValidationMessage((e && e.message) || 'Verification failed'); return false; });
            },
        }).then(function (result) {
            if (result.isConfirmed && result.value) {
                onSuccess(result.value.approval_id);
            } else if (result.isDismissed) {
                if (onCancel) onCancel();
            }
        });
    }

    /* ── State ────────────────────────────────────────────────────────── */

    let _currentHeldSaleId = null;   // held sale ID currently loaded in cart
    let _currentHeldSaleNo = null;
    let _currentHeldSaleIsDraft = false;   // POS-DRAFT-1: current order parked as a draft (KOT not sent)
    // Recent-print pointer persists across reloads so the Recent Prints / reprint
    // modal still works after the POS page is refreshed (the jobs themselves live
    // server-side; only the "which sale" pointer was being lost in memory).
    let _lastSaleId        = localStorage.getItem('pos_last_sale_id') || null;
    let _lastSaleNo        = localStorage.getItem('pos_last_sale_no') || null;
    let _lastPrintModal    = null;

    function rememberLastSale(id, no) {
        _lastSaleId = id || null;
        _lastSaleNo = no || null;
        try {
            if (id) { localStorage.setItem('pos_last_sale_id', id); }
            localStorage.setItem('pos_last_sale_no', no || '');
        } catch (e) { /* localStorage unavailable — in-memory still works this session */ }
    }

    /* WRONG-BILL FIX — which SAVED sale the reprint / "send to network" buttons act on.
       The current order is a recalled/held sale, OR (only when the cart is EMPTY) the last
       completed sale (so "reprint the receipt I just made" still works after a refresh).
       A NON-EMPTY cart with no held id is a NEW, UNSAVED order — these buttons must NOT
       fall back to the sticky _lastSaleId (persisted in localStorage) and reprint the
       PREVIOUS customer's bill. Return null so the caller refuses and asks to pay/hold first. */
    function currentReprintSaleId() {
        if (_currentHeldSaleId) return _currentHeldSaleId;
        if (cart.length === 0) return _lastSaleId;
        return null;
    }
    function warnNoReprintable(action) {
        toast('warning', cart.length > 0
            ? 'Hold or pay this order first — ' + (action || 'printing') + ' needs a saved order (this cart is not saved yet).'
            : 'No saved order yet — pay or hold an order first.');
    }

    /* ── Cart clear helper ────────────────────────────────────────────── */

    function clearCart(options) {
        options = options || {};
        _directPayKotIntent = null;
        _directPayReceiptIntent = null;
        const preservedSessionId = options.preserveTable ? (document.getElementById('restaurant_table_session_id')?.value || '') : '';
        const preservedTableId = options.preserveTable ? (document.getElementById('restaurant_table_id')?.value || '') : '';
        rotateSaleUuid();          // SALE-IDEMPOTENCY-1: next sale gets a fresh uuid
        cart = [];
        _currentHeldSaleId = null;
        _currentHeldSaleNo = null;
        _currentHeldSaleIsDraft = false;
        window._voidItems  = [];
        _promoDiscountAmount = 0;
        _promoCode = '';
        _promoName = '';
        _manualDiscountType = 'none';
        _manualDiscountValue = 0;
        _manualDiscountAmount = 0;
        _tipAmount = 0;
        document.getElementById('promo-code-input').value = '';
        document.getElementById('promo-feedback').innerHTML = '';
        document.getElementById('remove-promo-btn').classList.add('d-none');
        document.getElementById('apply-promo-btn').classList.remove('d-none');
        document.getElementById('pos-discount-type').value = 'none';
        document.getElementById('pos-discount-value').value = '0';
        document.getElementById('pos-manager-approval-id').value = '';
        document.getElementById('manual-discount-value').value = '';
        document.getElementById('manual-discount-feedback').innerHTML = '';
        document.getElementById('remove-discount-btn').classList.add('d-none');
        if (tenderedEl) {
            delete tenderedEl.dataset.manual;
            tenderedEl.value = '0.00';
        }
        document.querySelectorAll('.tip-btn').forEach(function (b) { b.classList.remove('active','btn-primary'); b.classList.add('btn-outline-secondary'); });
        const heldInput = document.querySelector('input[name="held_sale_id"]');
        if (heldInput) heldInput.value = '';
        const tblSessionInput = document.getElementById('restaurant_table_session_id');
        if (tblSessionInput) tblSessionInput.value = '';
        const tblIdInput = document.getElementById('restaurant_table_id');
        if (tblIdInput) tblIdInput.value = '';
        if (options.preserveTable) {
            if (tblSessionInput) tblSessionInput.value = preservedSessionId;
            if (tblIdInput) tblIdInput.value = preservedTableId;
        }
        // A finished/abandoned order must not leave its CUSTOMER (or delivery details) attached to
        // the next one — Review & Pay, New Order, Cancel and mode switches all land here. Add Round
        // (preserveTable) is the one case that continues the same party's order, so it keeps them.
        if (!options.preserveTable) {
            ['customer_id', 'customer_name', 'customer_phone', 'delivery_address', 'vehicle_number', 'qs-waiter-select']
                .forEach(function (id) { const el = document.getElementById(id); if (el) el.value = ''; });
            const dch = document.getElementById('delivery_channel_id'); if (dch) dch.value = '';
            const drd = document.getElementById('delivery_rider_id');   if (drd) drd.value = '';
            const dcAmt = document.getElementById('delivery_charge_amount');
            if (dcAmt && !dcAmt.readOnly) { dcAmt.value = ''; }   // locked branches keep their default
            if (window.posRenderCustomerChip) window.posRenderCustomerChip();
            if (typeof updateDeliveryPanel === 'function') updateDeliveryPanel();
        }
        if (medicalCounter) medResetBill();   // MEDICAL-COUNTER-1: prescription + picked batch belong to one bill
        renderCart();
        updateSplitBillBtn();
        updateRecalledBar();
        unlockOrderControls();
        updateStartFreshLabel();
    }

    function updateStartFreshLabel() {
        const label = document.getElementById('start-fresh-label');
        const btn = document.getElementById('start-fresh-btn');
        const sessionId = document.getElementById('restaurant_table_session_id')?.value || '';
        if (label) label.textContent = sessionId ? 'Add Round' : 'New Order';
        // #7: make the button's meaning obvious in each state.
        if (btn) btn.title = sessionId
            ? 'Add Round — start another order for THIS table without closing it. Previously sent items stay; the new items become a fresh round on the same table.'
            : 'New Order — clear the screen and start a brand-new sale.';
    }

    function updateSplitBillBtn() {
        const wrap = document.getElementById('split-bill-wrap');
        const link = document.getElementById('split-bill-link');
        if (!wrap || !link) return;
        if (_currentHeldSaleId) {
            link.dataset.saleId = _currentHeldSaleId;
            wrap.style.display = '';
        } else {
            delete link.dataset.saleId;
            wrap.style.display = 'none';
        }
    }

    function updateRecalledBar() {
        const bar        = document.getElementById('recalled-order-bar');
        const noEl       = document.getElementById('recalled-order-no');
        const editBtn    = document.getElementById('edit-order-btn');
        const draftBadge = document.getElementById('pos-draft-badge');
        if (!bar) return;
        if (_currentHeldSaleId) {
            if (noEl) noEl.textContent = _currentHeldSaleNo || ('#' + _currentHeldSaleId);
            bar.style.display = '';
            if (editBtn) editBtn.disabled = false;
        } else {
            bar.style.display = 'none';
            if (editBtn) editBtn.disabled = true;
        }
        // POS-DRAFT-1: show the DRAFT badge whenever the loaded order is a draft (recalled or just saved).
        if (draftBadge) draftBadge.style.display = (_currentHeldSaleId && _currentHeldSaleIsDraft) ? '' : 'none';
    }

    function lockOrderControls() {
        const modeTabs = document.getElementById('mode-tabs-wrapper');
        const ctrlRow  = document.getElementById('order-controls-row');
        if (modeTabs) modeTabs.classList.add('pos-controls-locked');
        if (ctrlRow)  ctrlRow.classList.add('pos-controls-locked');
    }

    function unlockOrderControls() {
        const modeTabs = document.getElementById('mode-tabs-wrapper');
        const ctrlRow  = document.getElementById('order-controls-row');
        if (modeTabs) modeTabs.classList.remove('pos-controls-locked');
        if (ctrlRow)  ctrlRow.classList.remove('pos-controls-locked');
    }

    /* ── Terminal auto-print config ───────────────────────────────────── */

    const terminalPrintConfig = @json($terminalPrintConfig);
    const receiptLayouts = @json($receiptLayouts);
    // PHARMACY-DEMO-1: false only where the plan has no kitchen and no printer takes KOTs.
    const KITCHEN_TICKETS = @json($kitchenTickets ?? true);

    // Session-only print overrides (this device): '1' force on, '0' force off, null = follow terminal.
    const PRINT_OVERRIDE_KEY = { kot: 'pos_auto_kot', receipt: 'pos_auto_receipt' };

    function currentTerminalId() {
        return (document.getElementById('terminal_id') || {}).value || '';
    }

    function terminalAuto(kind, terminalId) {
        if (!terminalId) return false;            // No terminal → ask / manual fallback
        const cfg = terminalPrintConfig[terminalId];
        if (!cfg) return false;
        return kind === 'kot' ? !!cfg.auto_print_kot : !!cfg.auto_print_receipt;
    }

    // Effective auto-print: a session override wins, else the terminal's saved setting.
    function autoPrintEnabled(kind) {
        const ov = localStorage.getItem(PRINT_OVERRIDE_KEY[kind]);
        if (ov === '1') return true;
        if (ov === '0') return false;
        return terminalAuto(kind, currentTerminalId());
    }

    // Back-compat alias used by handleKotAfterSale (now honours session override too).
    function terminalAutoKot() { return autoPrintEnabled('kot'); }

    // Units already sent to the kitchen vs not-yet-sent, from the current cart (delta guard).
    function kotPending() {
        let sent = 0, pending = 0;
        cart.forEach(function (it) {
            // Combo headers are receipt/display rows. Their component rows are the kitchen work;
            // counting both would double the quantity and leave the header permanently pending.
            if (it.line_kind === 'combo_header') return;
            const q = Number(it.quantity) || 0;
            const s = Number(it.kot_sent_quantity || 0);
            sent    += Math.min(s, q);
            pending += Math.max(q - s, 0);
        });
        return { sent: sent, pending: pending };
    }

    function fireKotSilently(saleId, terminalId) {
        const query = terminalId ? '?terminal_id=' + encodeURIComponent(terminalId) : '';
        return fetch(POS.route('kotQueue', { sale: saleId }) + query, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        })
        .then(function (res) {
            return res.json().then(function (data) {
                if (!res.ok) throw new Error(data.message || 'KOT could not be queued.');
                return data;
            });
        })
        .then(function (data) {
            (data.jobs || []).forEach(function (job) {
                if (job.fallback || job.printer_type === 'browser') {
                    toast('warning', 'No printer found — opening KOT for manual print');
                    openPreviewTab(job.preview_url);
                    return;
                }
                Object.keys(job.line_quantities || {}).forEach(function (lineId) {
                    const item = cart.find(function (candidate) {
                        return Number(candidate._dbLineId) === Number(lineId);
                    });
                    if (item) {
                        item.kot_sent = true;
                        item.kot_sent_quantity = Math.min(
                            Number(item.quantity) || 0,
                            Number(item.kot_sent_quantity || 0) + Number(job.line_quantities[lineId] || 0)
                        );
                    }
                });
            });
            renderCart();
            handleReminderPlan(saleId, data.reminder || {});
            if (window.watchPrintFailure) window.watchPrintFailure(saleId);   // POS-PRINT-HERE
            return data;
        })
        .catch(function (error) {
            toast('error', error.message || 'KOT could not be queued.');
            return null;
        });
    }

    function handleReminderPlan(saleId, reminder) {
        if (reminder.warning) toast('warning', reminder.warning);
        const printers = reminder.ask_printers || [];
        if (!printers.length || !reminder.confirmation_token || typeof Swal === 'undefined') return Promise.resolve();

        return Swal.fire({
            title: 'Resend updated Reminder?',
            html: 'Send the complete updated order to:<br><strong>'
                + printers.map(function (printer) { return escapeHtml(printer.name); }).join('<br>')
                + '</strong>',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, Send',
            cancelButtonText: 'No',
            reverseButtons: true,
        }).then(function (result) {
            var decision = result.isConfirmed ? 'confirm' : 'decline';
            return fetch(POS.route('reminderConfirm', { sale: saleId }), {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({
                    confirmation_token: reminder.confirmation_token,
                    decision: decision,
                }),
            }).then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok) throw new Error(data.message || 'Reminder could not be queued.');
                    return data;
                });
            }).then(function (data) {
                if (result.isConfirmed) {
                    toast('success', (data.jobs || []).length + ' updated Reminder job(s) queued');
                }
            }).catch(function (error) {
                toast('error', error.message || 'Reminder could not be queued.');
            });
        });
    }

    // PRINT-OFFLINE-HERE-1: batti laal ho to "KOT sent to kitchen" jhoot hai — parchi isi computer se nikal rahi hai.
    function kotSentToast(kind) {
        if (window.posPrintOffline && window.posPrintOffline()) {
            toast('warning', '<i class="ti ti-printer-off me-1"></i> Printer se rabta nahi — KOT isi computer se print ho rahi hai');
            return;
        }
        toast(kind, kind === 'info' ? '<i class="ti ti-printer me-1"></i> KOT sent to kitchen' : 'KOT sent to kitchen');
    }

    function handleKotAfterSale(saleId, saleNo, terminalId) {
        if (terminalAutoKot(terminalId)) {
            fireKotSilently(saleId, terminalId);
            kotSentToast('info');
        } else if (typeof Swal !== 'undefined') {
            Swal.fire({
                title:              'Print Kitchen Order?',
                html:               'Sale <strong>' + saleNo + '</strong> saved.',
                icon:               'question',
                showCancelButton:   true,
                confirmButtonText:  'Print KOT',
                cancelButtonText:   'Skip',
                confirmButtonColor: '#0d6efd',
                reverseButtons:     true,
            }).then(function (result) {
                if (result.isConfirmed) {
                    fireKotSilently(saleId, terminalId);
                    kotSentToast('success');
                }
            });
        }
    }

    // Print the receipt on complete, honouring the Auto-Receipt toggle + no-printer fallback.
    function maybePrintReceipt(saleId, terminalId) {
        if (!autoPrintEnabled('receipt')) { return; }   // "No receipt" (toggle off)
        const query = terminalId ? '?terminal_id=' + encodeURIComponent(terminalId) : '';
        fetch(POS.route('receiptQueue', { sale: saleId }) + query, {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (data && (data.fallback || data.printer_type === 'browser') && data.preview_url) {
                toast('warning', 'No printer found — opening receipt for manual print');
                openPreviewTab(data.preview_url);
            } else if (window.watchPrintFailure) {
                window.watchPrintFailure(saleId);   // POS-PRINT-HERE: async network failure → offer Print Here
            }
        })
        .catch(function () {});
    }

    // Live "Printing" panel in the payment modal: status chips + session toggles.
    function refreshPrintPanel() {
        const tid     = currentTerminalId();
        const cfg     = tid ? terminalPrintConfig[tid] : null;
        const labelEl = document.getElementById('print-terminal-label');
        const kotTog  = document.getElementById('auto-kot-toggle');
        const rcpTog  = document.getElementById('auto-receipt-toggle');
        const kotHint = document.getElementById('kot-status-hint');
        const rcpHint = document.getElementById('receipt-status-hint');
        if (!kotTog || !rcpTog) { return; }

        if (labelEl) {
            const tName = tid && document.getElementById('terminal_id')
                ? document.getElementById('terminal_id').selectedOptions[0].textContent.trim()
                : 'No terminal';
            labelEl.textContent = tName;
        }

        const kotAuto = autoPrintEnabled('kot');
        const rcpAuto = autoPrintEnabled('receipt');
        kotTog.checked = kotAuto;
        rcpTog.checked = rcpAuto;

        const pend = kotPending().pending;
        if (kotHint) {
            if (pend <= 0) {
                kotHint.textContent = 'Kitchen: all items already sent ✓';
            } else if (!tid) {
                kotHint.textContent = pend + ' new item(s) — no terminal → opens KOT for manual print';
            } else if (kotAuto) {
                kotHint.textContent = pend + ' new item(s) → auto-send to kitchen';
            } else {
                kotHint.textContent = pend + ' new item(s) → will ask before sending';
            }
        }
        if (rcpHint) {
            if (!rcpAuto) {
                rcpHint.textContent = 'Off — no receipt will print';
            } else if (!tid) {
                rcpHint.textContent = 'No terminal → opens receipt for manual print';
            } else {
                rcpHint.textContent = 'Prints to receipt printer on complete';
            }
        }
    }

    /* ── Complete sale ────────────────────────────────────────────────── */

    var _backorderConfirmed = false;
    var _directPayKotIntent = null;
    var _completeSaleFlowActive = false;
    var _directPayReceiptIntent = null;

    function requireDeliveryCustomer() {
        const isDeliveryOrder = orderTypeEl && orderTypeEl.value === 'delivery';
        const customerId = String((document.getElementById('customer_id') || {}).value || '').trim();
        if (!isDeliveryOrder || customerId) return true;

        // AGGREGATOR-CUSTOMER-OPTIONAL: an aggregator channel (Foodpanda etc.) owns the customer on its
        // platform — no attach required. Own delivery still needs one. Server enforces the same.
        const chSel = document.getElementById('delivery_channel_id');
        const chOpt = chSel && chSel.options[chSel.selectedIndex];
        if (chOpt && chOpt.getAttribute('data-type') === 'aggregator') return true;

        const openCustomerModal = function () {
            const modalEl = document.getElementById('customerModal');
            if (modalEl && window.bootstrap) bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };

        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'warning',
                title: 'Customer required',
                text: 'Attach a customer before saving a delivery order.',
                confirmButtonText: 'Attach Customer',
                confirmButtonColor: '#d4a72c',
            }).then(openCustomerModal);
        } else {
            toast('error', 'Attach a customer before saving a delivery order.');
            openCustomerModal();
        }

        return false;
    }

    // QUICK-SALE-WAITER-1: a quick sale cannot be held or paid without BOTH a vehicle number and a
    // waiter (the server enforces the same via required_if). Mirrors requireDeliveryCustomer.
    function requireQuickSaleFields() {
        if (!orderTypeEl || orderTypeEl.value !== 'quick_sale') return true;
        const vehicle = String((document.getElementById('vehicle_number') || {}).value || '').trim();
        const waiter  = String((document.getElementById('qs-waiter-select') || {}).value || '').trim();
        if (vehicle && waiter) return true;

        const msg = (!vehicle && !waiter) ? 'Enter the vehicle number and select a waiter for a quick sale.'
            : (!vehicle ? 'Enter the vehicle number for a quick sale.' : 'Select a waiter for a quick sale.');
        if (typeof Swal !== 'undefined') {
            Swal.fire({ icon: 'warning', title: 'Quick Sale details required', text: msg, confirmButtonColor: '#d4a72c' });
        } else {
            toast('error', msg);
        }
        const focusEl = document.getElementById(!vehicle ? 'vehicle_number' : 'qs-waiter-select');
        if (focusEl) focusEl.focus();
        return false;
    }

    function resolveDirectPayKotIntent() {
        if (_directPayKotIntent !== null) return Promise.resolve(true);
        if (!KITCHEN_TICKETS || kotPending().pending <= 0) {
            _directPayKotIntent = 'skip';
            return Promise.resolve(true);
        }
        if (terminalAutoKot()) {
            _directPayKotIntent = 'print';
            return Promise.resolve(true);
        }
        if (typeof Swal === 'undefined') {
            _directPayKotIntent = 'skip';
            return Promise.resolve(true);
        }

        return Swal.fire({
            title: 'Print Kitchen Order?',
            html: 'Choose before payment is completed. Reminder follows an accepted KOT round.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Print KOT',
            cancelButtonText: 'Skip',
            confirmButtonColor: '#0d6efd',
            reverseButtons: true,
            allowOutsideClick: false,
            allowEscapeKey: false,
        }).then(function (result) {
            _directPayKotIntent = result.isConfirmed ? 'print' : 'skip';
            return true;
        });
    }

    function processDirectPayPrinting(saleId, printing) {
        printing = printing || {};
        (printing.kot_jobs || []).forEach(function (job) {
            if ((job.fallback || job.printer_type === 'browser') && job.preview_url) {
                toast('warning', 'No printer found - opening KOT for manual print');
                openPreviewTab(job.preview_url);
            }
        });
        if (printing.receipt && (printing.receipt.fallback || printing.receipt.printer_type === 'browser')) {
            toast('warning', 'No printer found - opening receipt for manual print');
            openPreviewTab(printing.receipt.preview_url);
        }

        return handleReminderPlan(saleId, printing.reminder || {}).then(function () {
            if (!printing.retry_available) return printing;
            if (typeof Swal === 'undefined') {
                toast('warning', 'Sale paid. Printing is pending and can be retried from Recent Prints.');
                return printing;
            }

            return Swal.fire({
                icon: 'warning',
                title: 'Payment Successful',
                html: 'The sale is paid, but one or more print instructions are pending.',
                showCancelButton: true,
                confirmButtonText: 'Retry Printing',
                cancelButtonText: 'Continue',
                confirmButtonColor: '#d4a72c',
            }).then(function (choice) {
                if (!choice.isConfirmed) return printing;
                return fetch(POS.route('printingRetry', { sale: saleId }), {
                    method: 'POST',
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                }).then(function (response) {
                    return response.json().then(function (data) {
                        if (!response.ok) throw new Error(data.message || 'Printing retry failed.');
                        return data.printing || {};
                    });
                }).then(function (retried) {
                    return processDirectPayPrinting(saleId, retried);
                }).catch(function (error) {
                    toast('error', error.message || 'Printing retry failed.');
                    return printing;
                });
            });
        });
    }

    function submitPaidSale(continuingFlow) {
        const submitBtn = document.getElementById('complete-sale-btn');
        // F-1: defence in depth behind the disabled button (keyboard Enter / F10 paths call this directly).
        if (window.POS && typeof POS.canMutate === 'function' && !POS.canMutate()) { POS.notifyNoMutate(); return; }
        if (!continuingFlow && (_completeSaleFlowActive || buttonIsBusy(submitBtn))) return;
        if (!cart.length) { toast('warning', 'Add at least one item'); return; }
        if (!requireDeliveryCustomer()) return;
        if (!requireQuickSaleFields()) return;
        if (medicalCounter && !medRxReady()) return;   // MEDICAL-COUNTER-1: a prescription medicine waits for "seen"
        _completeSaleFlowActive = true;

        if (_directPayKotIntent === null) {
            resolveDirectPayKotIntent()
                .then(function () { submitPaidSale(true); })
                .catch(function () { _completeSaleFlowActive = false; });
            return;
        }

        // NEGATIVE-STOCK-SETTING-1B: warn once when the cart will push official
        // stock negative on a branch that allows it. Backend remains authoritative.
        if (!_backorderConfirmed && branchAllowsNegative() && typeof Swal !== 'undefined') {
            var shortfall = cart.filter(function (item) {
                if (!item.product) return false;
                var avail = availableQty(item.product, item.variant);
                return avail !== null && Number(item.quantity || 0) > avail + 0.0001;
            });

            if (shortfall.length) {
                var listHtml = shortfall.map(function (item) {
                    return '<li>' + escapeHtml(item.name || '') + ' — qty ' + item.quantity + '</li>';
                }).join('');
                Swal.fire({
                    icon: 'warning',
                    title: 'Backorder sale',
                    html: 'This sale includes items with insufficient stock. Official inventory for this branch may go negative and COGS will use the last known cost. Continue?'
                        + '<ul class="text-start small mt-2 mb-0">' + listHtml + '</ul>',
                    showCancelButton: true,
                    confirmButtonText: 'Continue',
                    confirmButtonColor: '#d97706',
                }).then(function (res) {
                    if (res.isConfirmed) {
                        _backorderConfirmed = true;
                        submitPaidSale(true);
                    } else {
                        _directPayKotIntent = null;
                        _completeSaleFlowActive = false;
                    }
                });
                return;
            }
        }
        _backorderConfirmed = false;
        _directPayReceiptIntent = autoPrintEnabled('receipt') ? 'print' : 'skip';

        setButtonBusy(submitBtn, true, 'Completing sale');

        ensureSaleUuid();  // SALE-IDEMPOTENCY-1: stamp the sale's uuid before submit

        refreshServerTotals().finally(function () {
            const currentTotals = totals();
            if (isCashPayment() && Number(tenderedEl.value || 0) + 0.009 < currentTotals.total) {
                setButtonBusy(submitBtn, false);
                _completeSaleFlowActive = false;
                updateShortTenderState(currentTotals);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        icon: 'warning',
                        title: 'Payment is short',
                        text: 'Collect the remaining ' + money(currentTotals.total - Number(tenderedEl.value || 0)) + ' or use Discount balance' +
                            ((branchManualDiscountModes[String(branchEl?.value || '')] || 'manager_required') === 'auto_approve' ? '.' : ' with manager approval.'),
                        confirmButtonColor: '#d4a72c',
                    });
                } else {
                    toast('warning', 'Tendered amount is below the bill total.');
                }
                return;
            }
            buildInputs(true);

            const terminalId = (document.getElementById('terminal_id') || {}).value || '';
            const printQuery = terminalId ? '?terminal_id=' + encodeURIComponent(terminalId) : '';

            // A recalled held sale settles through the runtime's settle route (Online: the same POST /pos + held_sale_id).
            fetch((function () { var h = form.querySelector('input[name="held_sale_id"]'); return h && h.value ? POS.route('saleHeldSettle', { sale: h.value }) : POS.route('saleStore'); })(), {
                method:  'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body:    new FormData(form),
            })
            .then(function (res) { return res.json().then(function (d) { return { ok: res.ok, data: d }; }); })
            .then(function (result) {
                if (!result.ok) {
                    setButtonBusy(submitBtn, false);
                    _completeSaleFlowActive = false;
                    var failMsg = result.data.message || 'Sale failed. Please try again.';
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'error', title: 'Cannot complete sale', text: failMsg, confirmButtonColor: '#dc3545' });
                    } else {
                        toast('error', failMsg);
                    }
                    return;
                }

                const saleId = result.data.sale_id;
                const saleNo = result.data.sale_no;

                rememberLastSale(saleId, saleNo);

                // SALE-IDEMPOTENCY-HARDEN-1: a replay means this sale already POSTED on
                // an earlier attempt (retry / network timeout). The accounting is NOT
                // repeated, but we still ENSURE the receipt/KOT print — the earlier
                // attempt may have died before printing. Both print endpoints are
                // idempotent (receipt = ensure-once, KOT = un-sent delta), so this
                // recovers a missed copy without ever duplicating one.
                var isReplay = !!result.data.idempotent_replay;

                return processDirectPayPrinting(saleId, result.data.printing || {}).then(function () {
                    clearCart();
                    _directPayKotIntent = null;
                    _directPayReceiptIntent = null;
                    toast(isReplay ? 'info' : 'success',
                          isReplay ? ('Sale ' + saleNo + ' already completed - printing re-checked.')
                                   : ('Sale complete! ' + saleNo));
                    var pmEl = document.getElementById('paymentModal');
                    if (pmEl && window.bootstrap) {
                        var pmInst = bootstrap.Modal.getInstance(pmEl);
                        if (pmInst) pmInst.hide();
                    }
                }).finally(function () {
                    setButtonBusy(submitBtn, false);
                    // clearCart() recalculates these controls while Complete is still busy.
                    // Re-apply the empty-cart state after restoring the button's original markup.
                    updateCartActionStates();
                    _completeSaleFlowActive = false;
                });
            })
            .catch(function () {
                setButtonBusy(submitBtn, false);
                _completeSaleFlowActive = false;
                toast('error', 'Network error. Please try again.');
            });
        });
    }

    /* ── Hold sale ────────────────────────────────────────────────────── */

    function submitHeldSale(asDraft, srcBtn) {
        asDraft = !!asDraft;   // POS-DRAFT-1: a draft saves identically but never sends the KOT
        const holdBtn = srcBtn || document.getElementById('hold-sale-btn');
        if (buttonIsBusy(holdBtn)) return;
        if (!cart.length) { toast('warning', 'Add at least one item'); return; }
        if (!requireDeliveryCustomer()) return;
        if (!requireQuickSaleFields()) return;
        if (_manualDiscountType !== 'none') {
            _manualDiscountType = 'none';
            _manualDiscountValue = 0;
            _manualDiscountAmount = 0;
            discountApprovalEl.value = '';
            manualDiscountValueEl.value = '';
            manualDiscountFeedbackEl.innerHTML = '';
            document.getElementById('remove-discount-btn').classList.add('d-none');
            updateTotals();
            toast('info', 'Manual discount removed. Apply it when taking payment.');
        }
        setButtonBusy(holdBtn, true, 'Saving order');

        refreshServerTotals().finally(function () {
            // Sync any current held sale ID into the form
            const heldInput = document.querySelector('input[name="held_sale_id"]');
            if (heldInput && _currentHeldSaleId) heldInput.value = _currentHeldSaleId;

            buildInputs(false);

            const terminalId = (document.getElementById('terminal_id') || {}).value || '';

            const heldFormData = new FormData(form);
            heldFormData.set('save_as_draft', asDraft ? '1' : '0');   // POS-DRAFT-1
            fetch(POS.route('heldStore'), {
                method:  'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body:    heldFormData,
            })
            .then(function (res) { return res.json().then(function (d) { return { ok: res.ok, data: d }; }); })
            .then(function (result) {
                setButtonBusy(holdBtn, false);

                if (!result.ok) {
                    if (result.data && result.data.code === 'TABLE_HAS_OPEN_ORDERS') {
                        showOpenOrdersChoice(result.data.orders || [], result.data.session || {
                            id: result.data.table_session_id, branch_id: result.data.branch_id,
                        });
                        return;
                    }
                    toast('error', result.data.message || 'Failed to hold sale.');
                    return;
                }

                const saleId = result.data.sale_id;
                const saleNo = result.data.sale_no;

                _currentHeldSaleId = saleId;
                _currentHeldSaleNo = saleNo;
                _currentHeldSaleIsDraft = !!(result.data && result.data.is_draft);   // POS-DRAFT-1
                rememberLastSale(saleId, saleNo);
                if (heldInput) heldInput.value = saleId;

                (result.data.lines || []).forEach(function (savedLine) {
                    const item = cart.find(function (candidate) {
                        return (candidate.client_line_key || candidate.key || '') === (savedLine.client_line_key || '');
                    });
                    if (!item) return;
                    item._dbLineId = Number(savedLine.id);
                    item.kot_sent = !!savedLine.kot_sent;
                    item.kot_sent_quantity = Number(savedLine.kot_sent_quantity || 0);
                });

                if (result.data.restaurant_table_session_id) {
                    const tblSessInput = document.getElementById('restaurant_table_session_id');
                    if (tblSessInput) tblSessInput.value = result.data.restaurant_table_session_id;
                    const openCheck = document.getElementById('pos-session-open-check');
                    if (openCheck) openCheck.textContent = money(totals().total);
                }

                updateSplitBillBtn();
                updateRecalledBar();
                lockOrderControls();
                toast('success', (asDraft ? 'Draft saved: ' : 'Held: ') + saleNo);
                // POS-DRAFT-1: a draft NEVER sends the KOT to the kitchen. A normal Hold prints the
                // un-sent delta as before (re-holding without new items won't reprint).
                if (!asDraft && KITCHEN_TICKETS && kotPending().pending > 0) {
                    handleKotAfterSale(saleId, saleNo, terminalId);
                }
            })
            .catch(function () {
                setButtonBusy(holdBtn, false);
                toast('error', 'Network error. Please try again.');
            });
        });
    }

    /* ── Open orders choice modal ────────────────────────────────────── */

    function showOpenOrdersChoice(orders, session) {
        if (!orders || !orders.length) {
            clearCart();
            applyTableSession(session);
            refreshTableBoard(session.id);
            closeTableWorkspace();
            return;
        }

        var html = '<p class="text-muted mb-3">This table already has an open check. Continue it to add the next kitchen round.</p>';
        html += '<div class="list-group text-start mb-2">';
        orders.forEach(function (order, idx) {
            html += '<button type="button" class="list-group-item list-group-item-action open-order-choice" data-order-index="' + idx + '">' +
                '<strong>' + order.sale_no + '</strong>' + ((order.mirrored && order.mirrored.badge) ? ' <span class="badge bg-info text-dark" data-pos-mirrored-draft>' + escapeHtml(order.mirrored.badge) + '</span>' : '') +
                '<span class="float-end">Rs ' + order.grand_total_formatted + '</span>' +
                '<br><small class="text-muted">' + order.items_count + ' items &middot; ' + (order.updated_at || '') + '</small>' +
                '</button>';
        });
        html += '</div>';

        Swal.fire({
            title:             'Open Orders Found',
            html:              html,
            icon:              'info',
            showCancelButton:  true,
            confirmButtonText: 'Continue Latest Order',
            cancelButtonText:  'Cancel',
            didOpen: function (popup) {
                popup.querySelectorAll('.open-order-choice').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        Swal.close();
                        continueExistingOrder(orders[Number(btn.dataset.orderIndex)], session);
                    });
                });
            },
        }).then(function (result) {
            if (result.isConfirmed && orders[0]) {
                continueExistingOrder(orders[0], session);
            }
        });
    }

    /* ── Cancel order button ──────────────────────────────────────────── */

    function requestOrderCancellationDetails(saleId, callback) {
        if (!voidReasons.length) {
            toast('error', 'Configure an active void reason before cancelling held orders.');
            return;
        }
        const options = {};
        voidReasons.forEach(function (reason) { options[reason.id] = reason.name; });
        Swal.fire({
            title: 'Cancel Held Order',
            text: 'Select the reason. Sent quantities will produce a Cancel KOT.',
            input: 'select',
            inputOptions: options,
            inputPlaceholder: 'Select reason',
            showCancelButton: true,
            confirmButtonText: 'Continue',
            confirmButtonColor: '#dc3545',
            inputValidator: function (value) { return value ? undefined : 'Select a cancellation reason'; },
        }).then(function (result) {
            if (!result.isConfirmed) return;
            const reasonId = result.value;
            if (currentCancellationMode() === 'auto_approve') {
                callback({ reason_id: reasonId, manager_approval_id: null });
                return;
            }
            showManagerPinModal('cancel_held_order', { sales_order_id: saleId }, function (approvalId) {
                callback({ reason_id: reasonId, manager_approval_id: approvalId });
            });
        });
    }

    function submitHeldOrderCancellation(saleId, details) {
        // RECALL-REPRINT-TERMINAL-2: send the counter the operator is standing at, so a cancellation
        // of a RECALLED order prints here and not at the counter that created it. The server still
        // validates it against this operator's own terminals and falls back to the sale's own.
        var cancelTerminal = (document.getElementById('terminal_id') || {}).value || '';
        return fetch(POS.route('heldCancel', { sale: saleId }), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
            body: JSON.stringify(Object.assign({ terminal_id: cancelTerminal }, details)),
        }).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok) throw new Error(data.message || Object.values(data.errors || {})[0] || 'Cancellation failed');
                (data.cancel_kot_jobs || []).forEach(function (job) {
                    if (job.fallback && job.preview_url) openPreviewTab(job.preview_url);
                });
                return data;
            });
        });
    }

    document.getElementById('cancel-order-btn').addEventListener('click', function () {
        const cancelBtn = this;
        if (buttonIsBusy(cancelBtn)) return;
        if (!cart.length && !_currentHeldSaleId) {
            toast('warning', 'Nothing to cancel');
            return;
        }
        if (_currentHeldSaleId && typeof Swal !== 'undefined') {
            requestOrderCancellationDetails(_currentHeldSaleId, function (details) {
                setButtonBusy(cancelBtn, true, 'Cancelling order');
                submitHeldOrderCancellation(_currentHeldSaleId, details).then(function () {
                    clearCart();
                    toast('success', 'Order cancelled and kitchen notified');
                }).catch(function (error) {
                    toast('error', error.message || 'Failed to cancel. Try again.');
                }).finally(function () { setButtonBusy(cancelBtn, false); });
            });
        } else if (_currentHeldSaleId) {
            alert('Cancellation controls are unavailable. Reload the POS and try again.');
        } else if (typeof Swal !== 'undefined') {
            Swal.fire({
                title:              'Clear Cart?',
                text:               'Clear the current unsaved cart?',
                icon:               'warning',
                showCancelButton:   true,
                confirmButtonText:  'Yes, Cancel',
                cancelButtonText:   'No',
                confirmButtonColor: '#dc3545',
                reverseButtons:     true,
            }).then(function (res) {
                if (!res.isConfirmed) return;
                clearCart();
                toast('info', 'Cart cleared');
            });
        } else {
            if (!confirm('Clear the current unsaved cart?')) return;
            clearCart();
        }
    });

    /* ── Held orders modal ────────────────────────────────────────────── */

    const heldSalesModalEl = document.getElementById('heldSalesModal');

    heldSalesModalEl.addEventListener('show.bs.modal', loadHeldSales);

    let _heldTypeFilter = '';
    document.querySelectorAll('[data-held-type]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            _heldTypeFilter = btn.dataset.heldType || '';
            document.querySelectorAll('[data-held-type]').forEach(function (b) {
                b.classList.toggle('btn-dark', b === btn);
                b.classList.toggle('btn-outline-dark', b !== btn);
            });
            loadHeldSales();
        });
    });

    // Compact sub-line for the Held/Recent lists: whichever of table / waiter / vehicle applies,
    // plus — on a delivery order — the channel that took it and the rider carrying it. An
    // aggregator (Foodpanda) sends its own rider, so no rider is expected or shown there;
    // an own-delivery order with nobody attached yet says so, because the counter needs to know.
    function posOrderMeta(s) {
        var bits = [];
        if (s.table) bits.push('<i class="ti ti-armchair-2 me-1"></i>Table ' + escapeHtml(s.table));
        if (s.waiter) bits.push('<i class="ti ti-user me-1"></i>' + escapeHtml(s.waiter));
        if (s.vehicle_number) bits.push('<i class="ti ti-car me-1"></i>' + escapeHtml(s.vehicle_number));
        if (s.delivery_channel) {
            bits.push('<i class="ti ti-truck-delivery me-1"></i>' + escapeHtml(s.delivery_channel));
        }
        if (s.order_type === 'delivery' && s.delivery_channel_type !== 'aggregator') {
            bits.push(s.delivery_rider
                ? '<i class="ti ti-motorbike me-1"></i>' + escapeHtml(s.delivery_rider)
                : '<i class="ti ti-motorbike me-1"></i><span class="text-warning-emphasis">Unassigned</span>');
        } else if (s.delivery_rider) {
            bits.push('<i class="ti ti-motorbike me-1"></i>' + escapeHtml(s.delivery_rider));
        }
        return bits.length ? '<div class="text-muted small">' + bits.join(' · ') + '</div>' : '';
    }

    function loadHeldSales() {
        const body     = document.getElementById('held-sales-modal-body');
        const branchId = document.getElementById('branch_id').value;
        body.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-secondary" role="status"></div></div>';

        fetch(POS.route('heldList') + '?branch_id=' + encodeURIComponent(branchId)
            + (_heldTypeFilter ? '&order_type=' + encodeURIComponent(_heldTypeFilter) : ''), {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.sales || !data.sales.length) {
                body.innerHTML = '<p class="text-muted text-center py-5 mb-0">No held orders for this branch.</p>';
                return;
            }
            let html = '<div class="table-responsive"><table class="table table-hover align-middle mb-0">' +
                '<thead class="table-light"><tr>' +
                '<th>Sale No</th><th>Type</th><th>Customer</th><th class="text-end">Items</th>' +
                '<th class="text-end">Total</th><th>Time</th><th></th>' +
                '</tr></thead><tbody>';

            data.sales.forEach(function (s) {
                html += '<tr>' +
                    '<td><strong>' + escapeHtml(s.sale_no) + '</strong></td>' +
                    '<td><span class="badge bg-secondary text-capitalize">' + escapeHtml(String(s.order_type || '').replace('_', ' ')) + '</span>' +
                        (s.is_draft ? ' <span class="badge bg-warning text-dark">DRAFT</span>' : '') + ((s.mirrored && s.mirrored.badge) ? ' <span class="badge bg-info text-dark" data-pos-mirrored-draft>' + escapeHtml(s.mirrored.badge) + '</span>' : '') + '</td>' +
                    '<td>' + escapeHtml(s.customer || 'Walk-in') + posOrderMeta(s) + '</td>' +
                    '<td class="text-end">' + escapeHtml(s.items) + '</td>' +
                    '<td class="text-end fw-bold">' + escapeHtml(s.total) + '</td>' +
                    '<td class="text-muted small">' + escapeHtml(s.time) + '</td>' +
                    '<td class="text-end">' +
                        '<button class="btn btn-sm btn-primary me-1" data-recall-id="' + Number(s.id) + '">Recall</button>' +
                        '<button class="btn btn-sm btn-outline-danger" data-cancel-id="' + Number(s.id) + '" data-cancel-no="' + escapeHtml(s.sale_no) + '">Cancel</button>' +
                    '</td>' +
                    '</tr>';
            });
            html += '</tbody></table></div>';
            body.innerHTML = html;

            // Store full sales data for recall
            const salesMap = {};
            data.sales.forEach(function (s) { salesMap[s.id] = s; });

            body.querySelectorAll('[data-recall-id]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    recallHeldSale(salesMap[Number(btn.dataset.recallId)]);
                });
            });
            body.querySelectorAll('[data-cancel-id]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    cancelHeldSaleFromModal(Number(btn.dataset.cancelId), btn.dataset.cancelNo, btn);
                });
            });
            if (medicalCounter) medHeldReady(data.sales, salesMap);   // MEDICAL-COUNTER-1: search / scan the list
        })
        .catch(function () {
            body.innerHTML = '<div class="alert alert-danger m-3">Failed to load held orders.</div>';
        });
    }

    // RECALL-HIDDEN-ITEM-1 — a saved bill's item: the POS list first, then the hidden-items list.
    function productForHeldLine(line) {
        var id = Number(line && line.product_id);
        if (!id) return null;
        return products.find(function (p) { return Number(p.id) === id; })
            || recallProducts.find(function (p) { return Number(p.id) === id; })
            || null;
    }

    // The bill's items the POS cannot load at all (switched off, no longer for sale, or removed). Before this,
    // recall left them out of the cart without a word. A line that never had a product keeps today's behaviour.
    function heldBillMissingItems(lines) {
        var names = [];
        (lines || []).forEach(function (line) {
            if (!line || !line.product_id || productForHeldLine(line)) return;
            var name = line.product_name || ('Item #' + line.product_id);
            if (names.indexOf(name) === -1) names.push(name);
        });
        return names;
    }

    // Never open half a bill: without these items the total would be wrong on screen, on the printed bill and
    // at Pay. The bill stays saved exactly as it is.
    function showHeldBillNotOpened(saleNo, names, after) {
        var list = names.map(function (n) { return '<b>' + escapeHtml(n) + '</b>'; }).join('<br>');
        Swal.fire({
            icon: 'error',
            titleText: 'Bill ' + (saleNo || '') + ' was not opened',
            html: 'These items on the bill are switched off in Products, so the POS cannot load them:<br>' + list
                + '<br><br>Without them the total would be wrong, so the bill was not opened. The bill is still saved and nothing was changed.'
                + ' Ask the manager to switch the item on in Products, then press Recall again.'
                + '<hr class="my-2"><div class="small">Is bill ke yeh items Products mein band hain, is liye POS inhein nahi khol sakta.'
                + ' Inke baghair total ghalat banta, is liye bill nahi khola. Bill mehfooz hai. Manager item ko Active kare, phir dobara Recall karein.</div>',
            confirmButtonText: 'OK',
            allowOutsideClick: false,
        }).then(function () { if (after) after(); });
    }

    function recallHeldSale(sale) {
        var _hsModal = bootstrap.Modal.getInstance(heldSalesModalEl);
        if (_hsModal) _hsModal.hide();

        // RECALL-HIDDEN-ITEM-1: every item or nothing — the cart is left exactly as it was.
        var missingItems = heldBillMissingItems(sale.lines);
        if (missingItems.length) {
            showHeldBillNotOpened(sale.sale_no, missingItems);
            return;
        }

        // Rebuild cart from recalled sale
        cart = [];
        var recalledLineKeys = {};
        sale.lines.forEach(function (line) {
            const product = productForHeldLine(line);
            if (!product) return;
            const variant = (product.variants || []).find(function (v) {
                return Number(v.id) === Number(line.product_variant_id);
            });
            const modifiers = normalizeModifiers(line.modifiers || []);
            const lineKind = line.line_kind || 'standard';
            const key = (lineKind === 'combo_header' || lineKind === 'component')
                ? 'held-line:' + line.id
                : noteKey(cartKey(product, variant, modifiers, (medicalCounter || counterPacks) ? line.pack_unit_id : null), line.kitchen_note || null);
            const parentKey = line.parent_sales_order_line_id ? recalledLineKeys[line.parent_sales_order_line_id] : '';
            // Honour the STORED price exactly — combo components are 0, and a falsy-OR
            // would wrongly re-price them to full catalog price (inflating the total).
            const unitPrice = (line.unit_price !== undefined && line.unit_price !== null)
                ? Number(line.unit_price)
                : productPrice(product, variant);
            // The combo header carries the bundle price and must never be taxed.
            const lineProduct = (lineKind === 'combo_header')
                ? Object.assign({}, product, { is_taxable: false, tax_rate_percent: 0 })
                : product;
            // Per-unit component qty so changing the combo qty after recall rescales components.
            const parentHeader = parentKey ? cart.find(function (i) { return i.key === parentKey; }) : null;
            const comboCompQty = (lineKind === 'component' && parentHeader && Number(parentHeader.quantity) > 0)
                ? Number(line.quantity) / Number(parentHeader.quantity)
                : undefined;
            cart.push({
                key:                key,
                client_line_key:    key,
                parent_key:         parentKey,
                parent_client_line_key: parentKey,
                line_kind:          lineKind,
                combo_id:           line.combo_id || '',
                combo_component_qty: comboCompQty,
                product_id:         product.id,
                product_variant_id: variant ? variant.id : null,
                name:               line.product_name || product.name,
                variant_name:       line.variant_name || (variant ? variant.name : null),
                unit_code:          line.unit_code || product.unit_code || '',
                quantity:           Number(line.quantity || 1),
                unit_price:         unitPrice,
                base_unit_price:    Math.max(unitPrice - modifierPriceDelta(modifiers), 0),
                modifiers:          modifiers,
                kitchen_note:       line.kitchen_note || null,   // ITEM-NOTE-1
                discount_amount:    Number(line.discount_amount || 0),
                tax_amount:         Number(line.tax_amount || 0),
                product:            lineProduct,
                variant:            variant || null,
                _dbLineId:          line.id || null,
                kot_sent:           !!line.kot_sent,
                kot_sent_quantity:  Number(line.kot_sent_quantity || 0),
                // UNITS-PACKS F2: a line typed as "250 g" comes back saying 250 g.
                entered_quantity:   line.entered_unit_code ? Number(line.entered_quantity) : null,
                entered_unit_code:  line.entered_unit_code || null,
                entered_label:      line.entered_unit_code ? enteredLabel(product, line.entered_unit_code) : null,
            });
            if (medicalCounter) medAdoptLine(cart[cart.length - 1], product, variant, line);   // MEDICAL-COUNTER-1
            else if (counterPacks && line.pack_unit_id) packAdoptLine(cart[cart.length - 1], product, line);   // UNITS-PACKS F3
            recalledLineKeys[line.id] = key;
        });

        _currentHeldSaleId = sale.id;
        _currentHeldSaleNo = sale.sale_no;
        _currentHeldSaleIsDraft = !!sale.is_draft;   // POS-DRAFT-1: recalled draft keeps its badge
        rememberLastSale(sale.id, sale.sale_no);
        if (medicalCounter) medRxFromNotes(sale.notes);   // MEDICAL-COUNTER-1: doctor / patient come back
        const heldInput = document.querySelector('input[name="held_sale_id"]');
        if (heldInput) heldInput.value = sale.id;

        // Sync order type from the recalled sale
        if (sale.order_type && orderTypeEl) {
            orderTypeEl.value = sale.order_type;
            document.querySelectorAll('[data-mode-tab]').forEach(function (b) {
                b.classList.toggle('active', b.dataset.modeTab === sale.order_type);
            });
            const sessionBar = document.getElementById('pos-session-bar');
            if (sessionBar) sessionBar.style.display = sale.order_type === 'dine_in' ? '' : 'none';
        }
        updateDeliveryPanel();
        if (sale.delivery_channel_id && deliveryChannelEl) {
            deliveryChannelEl.value = String(sale.delivery_channel_id);
            updateDeliveryPanel();
            if (sale.delivery_rider_id && deliveryRiderEl) {
                deliveryRiderEl.value = String(sale.delivery_rider_id);
                updateDeliveryPanel();
            }
        }

        // POS-RECALL-TERMINAL-1: DO NOT sync the terminal from the recalled order. The operator's
        // active terminal must NEVER change on recall — a programmatic overwrite here does not fire
        // the change listener, so it silently leaks into the operator's NEXT new order (clearCart
        // never resets #terminal_id). The recalled order instead adopts the operator's OWN active
        // terminal when they Hold (HeldSaleController::store) or Review & Pay (SalesOrderController::
        // store) — both stamp the posted terminal — so KOT, receipt and the sale's attribution all
        // follow the operator's station. See docs/plans/pos-multi-terminal-recall-terminal-2026-08-24.md.

        // CUSTOMER-UX-1: restore the attached customer + address + vehicle and show the chip.
        { const el = document.getElementById('customer_id'); if (el) el.value = sale.customer_id || ''; }
        { const el = document.getElementById('customer_name'); if (el) el.value = sale.customer_name || ''; }
        { const el = document.getElementById('customer_phone'); if (el) el.value = sale.customer_phone || ''; }
        { const el = document.getElementById('delivery_address'); if (el) el.value = sale.delivery_address || ''; }
        { const el = document.getElementById('vehicle_number'); if (el && sale.vehicle_number) el.value = sale.vehicle_number; }
        // QUICK-SALE-WAITER-1: restore the attached waiter (updateDeliveryPanel above already showed
        // the picker for a recalled quick sale).
        { const el = document.getElementById('qs-waiter-select'); if (el) el.value = sale.restaurant_waiter_id || ''; }
        // DELIVERY-CHARGE recall: restore the charge to its input (updateDeliveryPanel above kept the
        // delivery panel visible) so a recalled delivery order's Bill/Preview shows the charge again.
        { const el = document.getElementById('delivery_charge_amount'); if (el) el.value = (Number(sale.delivery_charge_amount) > 0 ? sale.delivery_charge_amount : ''); }
        // DISCOUNT recall: a manual discount is stored on the held sale header (type+value). Restore the
        // module state so the recomputed total (renderCart → updateTotals below) re-applies it and the
        // Bill/Preview + Review & Pay recompute WITH the discount, not without. Mirrors delivery charge.
        if (sale.discount_type && sale.discount_type !== 'none' && Number(sale.discount_value) > 0) {
            _manualDiscountType = sale.discount_type;
            _manualDiscountValue = Number(sale.discount_value);
            document.getElementById('remove-discount-btn')?.classList.remove('d-none');
        } else {
            _manualDiscountType = 'none';
            _manualDiscountValue = 0;
            document.getElementById('remove-discount-btn')?.classList.add('d-none');
        }
        if (window.posRenderCustomerChip) window.posRenderCustomerChip();

        // Sync table session and table for dine-in
        const tableSessionInput = document.querySelector('input[name="restaurant_table_session_id"]');
        if (tableSessionInput) tableSessionInput.value = sale.restaurant_table_session_id || '';
        const tableIdInput = document.querySelector('input[name="restaurant_table_id"]');
        if (tableIdInput) tableIdInput.value = sale.restaurant_table_id || '';

        renderCart();
        updateSplitBillBtn();
        updateRecalledBar();
        lockOrderControls();
        toast('info', 'Recalled: ' + sale.sale_no);
    }

    function cancelHeldSaleFromModal(saleId, saleNo, btn) {
        if (buttonIsBusy(btn)) return;
        requestOrderCancellationDetails(saleId, function (details) {
            setButtonBusy(btn, true, 'Cancelling');
            submitHeldOrderCancellation(saleId, details).then(function () {
                const row = btn.closest('tr');
                if (row) row.remove();
                if (Number(_currentHeldSaleId) === Number(saleId)) clearCart();
                toast('success', saleNo + ' cancelled and kitchen notified');
            }).catch(function (error) {
                toast('error', error.message || 'Cancellation failed');
            }).finally(function () { setButtonBusy(btn, false); });
        });
    }

    document.getElementById('held-orders-btn').addEventListener('click', function () {
        new bootstrap.Modal(heldSalesModalEl).show();
    });

    // #8: an always-available escape to a brand-new sale, even mid-table, so the cashier
    // is never stuck. Any open table check stays HELD on its table and can be recalled.
    document.getElementById('new-sale-btn')?.addEventListener('click', function () {
        const hasContext = (cart && cart.length > 0)
            || !!(document.getElementById('restaurant_table_session_id')?.value)
            || _currentHeldSaleId;
        if (hasContext && !confirm('Start a completely new sale?\n\nAny open table check stays on its table and can be recalled later. Unsaved cart items will be discarded.')) {
            return;
        }
        window.location.href = POS.route('posIndex');
    });

    document.getElementById('start-fresh-btn').addEventListener('click', function () {
        const preserveTable = !!(document.getElementById('restaurant_table_session_id')?.value);
        if (preserveTable) {
            searchEl.focus();
            toast('info', 'Add the next round; only new quantities will print on the next KOT.');
            return;
        }
        Swal.fire({
            title: 'Start Fresh Order?',
            html: 'This unloads the recalled order. The held sale remains saved.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'New Order',
            cancelButtonText: 'Cancel',
            confirmButtonColor: '#dc3545',
            reverseButtons: true,
        }).then(function (r) {
            if (!r.isConfirmed) return;
            clearCart();
            setHidden('create_separate_order', '0');
        });
    });

    /* ── Change Order Details modal ──────────────────────────────────── */

    const changeOrderModalEl = document.getElementById('changeOrderModal');
    const coOrderTypeEl      = document.getElementById('co-order-type');
    const coTableWrapEl      = document.getElementById('co-table-wrap');
    const coTableSessionEl   = document.getElementById('co-table-session');
    const coTerminalEl       = document.getElementById('co-terminal');
    const coBranchEl         = document.getElementById('co-branch');

    function coSetActiveType(type) {
        coOrderTypeEl.value = type;
        document.querySelectorAll('.co-type-btn').forEach(function (b) {
            b.classList.toggle('btn-primary',   b.dataset.coType === type);
            b.classList.toggle('btn-outline-secondary', b.dataset.coType !== type);
        });
        const isDine = type === 'dine_in';
        coTableWrapEl.style.display = isDine ? '' : 'none';
        if (isDine) coLoadTableSessions();
    }

    function coLoadTableSessions() {
        const branchId = coBranchEl.value;
        coTableSessionEl.innerHTML = '<option value="">Loading…</option>';
        fetch(POS.route('tableSessions') + '?branch_id=' + encodeURIComponent(branchId), {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            const currentTableId = (document.getElementById('restaurant_table_id') || {}).value || '';
            if (!data.sessions || !data.sessions.length) {
                coTableSessionEl.innerHTML = '<option value="">No tables found for this branch</option>';
                return;
            }
            coTableSessionEl.innerHTML = '<option value="">— Select Table —</option>' +
                (data.sessions || []).map(function (s) {
                    const waiter  = s.waiter ? ' (' + escapeHtml(s.waiter) + ')' : '';
                    const status  = s.has_session ? '' : ' ✦ New';
                    const sel     = s.table_id == currentTableId ? ' selected' : '';
                    return '<option value="' + escapeHtml(s.table_id) + '"' +
                           ' data-session-id="' + escapeHtml(s.session_id || '') + '"' +
                           sel + '>' + escapeHtml(s.label) + waiter + status + '</option>';
                }).join('');
        })
        .catch(function () {
            coTableSessionEl.innerHTML = '<option value="">Failed to load tables</option>';
        });
    }

    // Populate modal when it opens
    changeOrderModalEl.addEventListener('show.bs.modal', function () {
        coTerminalEl.value = terminalEl ? terminalEl.value : '';
        coBranchEl.value   = branchEl  ? branchEl.value  : '';

        const currentType = orderTypeEl ? orderTypeEl.value : 'quick_sale';
        coSetActiveType(currentType);
    });

    // Order type button clicks
    document.querySelectorAll('.co-type-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            coSetActiveType(btn.dataset.coType);
        });
    });

    // Branch change inside modal triggers table session reload when dine_in
    coBranchEl.addEventListener('change', function () {
        if (coOrderTypeEl.value === 'dine_in') coLoadTableSessions();
    });

    // Apply Changes
    document.getElementById('co-apply-btn').addEventListener('click', function () {
        const newType     = coOrderTypeEl.value;
        const newTerminal = coTerminalEl.value;
        const newBranch   = coBranchEl.value;

        // For dine_in: table_id is the option value; session_id is in the data attribute
        const isDineIn    = newType === 'dine_in';
        const newTableId  = isDineIn ? coTableSessionEl.value : '';
        const selectedOpt = isDineIn ? coTableSessionEl.options[coTableSessionEl.selectedIndex] : null;
        const newSessionId = (selectedOpt && selectedOpt.dataset.sessionId) ? selectedOpt.dataset.sessionId : '';

        if (!newType) { toast('warning', 'Please select an order type'); return; }
        if (isDineIn && !newTableId) { toast('warning', 'Please select a table'); return; }

        const branchChanged = branchEl && newBranch && newBranch !== branchEl.value;

        if (branchChanged) {
            bootstrap.Modal.getInstance(changeOrderModalEl).hide();
            Swal.fire({
                title: 'Change Branch?',
                html: 'Changing branch will reload the POS page.<br>The current cart will be cleared.',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, change branch',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#dc3545',
                reverseButtons: true,
            }).then(function (r) {
                if (r.isConfirmed) {
                    window.location.href = POS.route('posIndex') + '?branch_id=' + newBranch + '&mode=' + newType;
                }
            });
            return;
        }

        if (orderTypeEl && newType !== orderTypeEl.value) {
            bootstrap.Modal.getInstance(changeOrderModalEl).hide();
            const targetTab = document.querySelector('[data-mode-tab="' + newType + '"]');
            if (targetTab) applyModeTab(targetTab);
            return;
        }

        // Apply order type
        if (orderTypeEl) orderTypeEl.value = newType;

        // Sync mode tabs visual state
        document.querySelectorAll('[data-mode-tab]').forEach(function (b) {
            b.classList.toggle('active', b.dataset.modeTab === newType);
        });

        // Show/hide dine-in board
        const sessionBar = document.getElementById('pos-session-bar');
        if (sessionBar) sessionBar.style.display = newType === 'dine_in' ? '' : 'none';

        // Apply terminal
        if (terminalEl) terminalEl.value = newTerminal;

        // Apply table + session; clear both for non-dine-in modes
        const tableSessionInput = document.getElementById('restaurant_table_session_id');
        if (tableSessionInput) tableSessionInput.value = isDineIn ? newSessionId : '';
        const tableIdInput = document.getElementById('restaurant_table_id');
        if (tableIdInput) tableIdInput.value = isDineIn ? newTableId : '';
        const separateInput = document.getElementById('create_separate_order');
        if (separateInput) separateInput.value = '0';

        // Re-lock controls (they should already be locked, but ensure)
        lockOrderControls();

        bootstrap.Modal.getInstance(changeOrderModalEl).hide();
        toast('success', 'Order details updated');
    });

    /* ── Recent Prints modal ─────────────────────────────────────────── */

    const lastPrintModalEl = document.getElementById('lastPrintModal');

    function openRecentPrints() {
        if (!_lastSaleId) { toast('warning', 'No recent sale to reprint'); return; }
        document.getElementById('last-print-sale-no').textContent = _lastSaleNo || _lastSaleId;
        if (!_lastPrintModal) _lastPrintModal = new bootstrap.Modal(lastPrintModalEl);
        loadRecentPrintJobs();
        _lastPrintModal.show();
    }

    function loadRecentPrintJobs() {
        const body = document.getElementById('last-print-modal-body');
        body.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-secondary" role="status"></div></div>';

        fetch(POS.route('printJobsForSale', { sale: _lastSaleId }), {
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.jobs || !data.jobs.length) {
                body.innerHTML = '<p class="text-muted text-center py-5 mb-0">No print jobs found for this order.</p>';
                return;
            }

            const statusBadge = function (s) {
                const map = { printed: 'success', queued: 'secondary', claimed: 'info', failed: 'danger', cancelled: 'warning' };
                return '<span class="badge bg-' + (map[s] || 'secondary') + '">' + escapeHtml(s) + '</span>';
            };
            const typeBadge = function (t) {
                if (t === 'kot') return '<span class="badge bg-warning text-dark"><i class="ti ti-tool-kitchen-2 me-1"></i>KOT</span>';
                if (t === 'reminder') return '<span class="badge bg-info text-dark"><i class="ti ti-bell me-1"></i>Reminder</span>';
                return '<span class="badge bg-primary"><i class="ti ti-receipt me-1"></i>Receipt</span>';
            };

            let html = '<div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">' +
                '<thead class="table-light"><tr>' +
                '<th class="ps-3">Job No</th><th>Type</th><th>Status</th><th>Printer</th>' +
                '<th>Items</th><th>Time</th><th class="pe-3 text-end">Action</th>' +
                '</tr></thead><tbody>';

            let hasFailed = false;

            data.jobs.forEach(function (j) {
                if (j.print_status === 'failed') hasFailed = true;

                let itemsCell = ['kot', 'reminder'].includes(j.document_type)
                    ? (j.line_count > 0 ? j.line_count + ' item' + (j.line_count !== 1 ? 's' : '') : 'All items')
                    : '—';
                if (j.document_type === 'reminder') {
                    itemsCell += ' · Rev ' + Number(j.revision || 1);
                    if (Number(j.copy_no || 0) > 0) itemsCell += ' · Duplicate ' + Number(j.copy_no);
                }

                const viewBtn = j.fallback
                    ? '<a href="' + escapeHtml(j.preview_url) + '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-info py-0 me-1"><i class="ti ti-eye me-1"></i>View</a>'
                    : '';

                const retryBtn = j.print_status === 'failed'
                    ? '<button class="btn btn-sm btn-danger py-0 me-1" data-retry-job="' + Number(j.id) + '"><i class="ti ti-refresh me-1"></i>Retry</button>'
                    : '';

                // POS-PRINT-HERE (Approach B): a FAILED job can be printed locally (browser/USB) in a
                // same-screen window — the primary recovery when the network printer is offline.
                // PRINT-OFFLINE-HERE-1: agent chup ho to QUEUED parchi bhi kabhi failed nahi banti — us par
                // bhi "Print Here", magar network ki line se utha kar (taake agent baad mein dobara na chhaape).
                const offlineQueued = j.print_status === 'queued' && !j.fallback
                    && window.posPrintOffline && window.posPrintOffline();
                const printHereBtn = j.print_status === 'failed'
                    ? '<button class="btn btn-sm btn-primary py-0 me-1" data-print-here="' + Number(j.id) + '" title="Print here — local / USB printer"><i class="ti ti-printer me-1"></i>Print Here</button>'
                    : (offlineQueued
                        ? '<button class="btn btn-sm btn-danger py-0 me-1" data-print-here-queue="' + Number(j.id) + '" data-doc="' + escapeHtml(j.document_type) + '" data-printer="' + escapeHtml(j.printer_name) + '" title="Printer se rabta nahi — isi computer se print karein"><i class="ti ti-printer me-1"></i>Print Here</button>'
                        : '');

                html += '<tr' + (j.print_status === 'failed' ? ' class="table-danger"' : '') + '>' +
                    '<td class="ps-3 fw-semibold small">' + escapeHtml(j.job_no) + '</td>' +
                    '<td>' + typeBadge(j.document_type) + '</td>' +
                    '<td>' + (j.printed_here
                        ? '<span class="badge bg-success" title="Printer se rabta nahi tha — counter se chhapi">printed here</span>'
                        : statusBadge(j.print_status)) + '</td>' +
                    '<td class="text-muted small">' + escapeHtml(j.printer_name) + '</td>' +
                    '<td class="text-muted small">' + escapeHtml(itemsCell) + '</td>' +
                    '<td class="text-muted small">' + escapeHtml(j.created_at) + '</td>' +
                    '<td class="pe-3 text-end">' +
                        printHereBtn +
                        viewBtn +
                        retryBtn +
                        '<button class="btn btn-sm btn-outline-secondary py-0" data-requeue-job="' + Number(j.id) + '" data-job-type="' + escapeHtml(j.document_type) + '" title="Reprint ' + escapeHtml(j.printer_name) + (j.document_type === 'reminder' ? ', revision ' + Number(j.revision || 1) : '') + '">' +
                            '<i class="ti ti-printer me-1"></i>Reprint' +
                        '</button>' +
                    '</td>' +
                '</tr>';
            });

            html += '</tbody></table></div>';
            body.innerHTML = html;

            // Printer button turns red if any failed jobs exist for this sale
            const printerBtn = document.getElementById('last-print-btn');
            if (printerBtn) {
                printerBtn.classList.toggle('btn-outline-danger', hasFailed);
                printerBtn.classList.toggle('btn-outline-secondary', !hasFailed);
                printerBtn.title = hasFailed ? 'Failed print jobs — click to retry' : 'Reprint Last KOT';
            }

            // Wire per-row reprint buttons
            body.querySelectorAll('[data-requeue-job]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    requeueSingleJob(Number(btn.dataset.requeueJob), btn.dataset.jobType, btn);
                });
            });

            // POS-PRINT-HERE (Approach B): wire per-row "Print Here" (same-screen local/USB print).
            body.querySelectorAll('[data-print-here]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    if (window.openPrintHere) window.openPrintHere(Number(btn.dataset.printHere));
                });
            });
            // PRINT-OFFLINE-HERE-1: queued parchi — network ki line se utha kar yahin.
            body.querySelectorAll('[data-print-here-queue]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const job = {
                        id: Number(btn.dataset.printHereQueue),
                        document_type: btn.dataset.doc,
                        printer_name: btn.dataset.printer,
                    };
                    const go = function () {
                        if (window.printHereQueue) window.printHereQueue([job], 'Printer se rabta nahi — ye parchi isi computer se niklegi');
                    };
                    // Ek window band ho jaye, phir doosri — do Bootstrap modals ek saath focus khinchte hain.
                    if (_lastPrintModal && lastPrintModalEl.classList.contains('show')) {
                        lastPrintModalEl.addEventListener('hidden.bs.modal', go, { once: true });
                        _lastPrintModal.hide();
                    } else {
                        go();
                    }
                });
            });

            // Wire per-row retry buttons
            body.querySelectorAll('[data-retry-job]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    retryPrintJob(Number(btn.dataset.retryJob), btn);
                });
            });
        })
        .catch(function () {
            body.innerHTML = '<div class="alert alert-danger m-3">Failed to load print jobs.</div>';
        });
    }

    /* Open browser preview tabs for any fallback jobs in a server response.
       KOT responses: { jobs: [{fallback, preview_url, ...}] }
       Receipt responses: { fallback, preview_url, ... } */
    // Open print-preview tab(s) even when the browser pop-up blocker fires. Auto-print
    // runs from the async "sale complete" response, so window.open isn't tied to the
    // click → Chrome may block it silently. We collect any blocked previews and show one
    // "Open prints" prompt (that click IS a user gesture, so the browser allows it).
    var _blockedPreviews = [];
    var _blockedPreviewTimer = null;
    function openPreviewTab(url) {
        if (!url) return;
        var w = window.open(url, '_blank');
        if (!w || w.closed || typeof w.closed === 'undefined') {
            _blockedPreviews.push(url);
            clearTimeout(_blockedPreviewTimer);
            _blockedPreviewTimer = setTimeout(flushBlockedPreviews, 200);
        }
    }
    function flushBlockedPreviews() {
        if (!_blockedPreviews.length) return;
        var urls = _blockedPreviews.slice();
        _blockedPreviews = [];
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'info',
                title: 'Allow pop-ups to print',
                html: 'Your browser blocked the print tab' + (urls.length > 1 ? 's' : '') + '. Click to open '
                    + urls.length + ' print preview' + (urls.length > 1 ? 's' : '')
                    + ', or allow pop-ups for this site so prints open automatically.',
                confirmButtonText: 'Open print' + (urls.length > 1 ? 's' : ''),
                confirmButtonColor: '#0d6efd',
            }).then(function (r) {
                if (r.isConfirmed) { urls.forEach(function (u) { window.open(u, '_blank'); }); }
            });
        } else {
            toast('warning', 'Pop-up blocked — allow pop-ups for this site to print.');
        }
    }

    function openFallbackPreviews(data) {
        (data.jobs || []).forEach(function (job) {
            if (job.fallback || job.printer_type === 'browser') {
                toast('warning', 'No printer found — opening for manual print');
                openPreviewTab(job.preview_url);
            }
        });
        if ((data.fallback || data.printer_type === 'browser') && data.preview_url) {
            toast('warning', 'No printer found — opening for manual print');
            openPreviewTab(data.preview_url);
        }
    }

    function requeueSingleJob(jobId, jobType, btn) {
        const terminalId = (document.getElementById('terminal_id') || {}).value || '';
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

        if (jobType === 'reminder') {
            fetch(POS.route('reminderReprint', { job: jobId }), {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
            }).then(function (res) {
                return res.json().then(function (data) {
                    if (!res.ok) throw new Error(data.message || 'Reminder could not be reprinted.');
                    return data;
                });
            }).then(function (data) {
                btn.disabled = false; btn.innerHTML = orig;
                toast('success', 'Reminder Duplicate ' + data.copy_no + ' queued');
                loadRecentPrintJobs();
            }).catch(function (error) { btn.disabled = false; btn.innerHTML = orig; toast('error', error.message || 'Failed'); });
        } else if (jobType === 'kot') {
            const base  = POS.route('kotQueue', { sale: _lastSaleId });
            const query = '?reprint=1' + (terminalId ? '&terminal_id=' + encodeURIComponent(terminalId) : '');
            fetch(base + query, { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btn.disabled = false; btn.innerHTML = orig;
                openFallbackPreviews(data);
                toast('success', 'KOT re-queued');
                loadRecentPrintJobs();
            }).catch(function () { btn.disabled = false; btn.innerHTML = orig; toast('error', 'Failed'); });
        } else {
            const q = '?reprint=1' + (terminalId ? '&terminal_id=' + encodeURIComponent(terminalId) : '');
            fetch(POS.route('receiptQueue', { sale: _lastSaleId }) + q, { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                btn.disabled = false; btn.innerHTML = orig;
                openFallbackPreviews(data);
                toast('success', 'Receipt re-queued');
                loadRecentPrintJobs();
            }).catch(function () { btn.disabled = false; btn.innerHTML = orig; toast('error', 'Failed'); });
        }
    }

    function retryPrintJob(jobId, btn) {
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        fetch(POS.route('printRetry', { job: jobId }), {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            btn.disabled = false;
            btn.innerHTML = orig;
            if (data.status === 'queued') {
                toast('success', 'Re-queued: ' + data.job_no);
                loadRecentPrintJobs();
            } else {
                toast('warning', data.message || 'Could not retry job');
            }
        })
        .catch(function () {
            btn.disabled = false;
            btn.innerHTML = orig;
            toast('error', 'Retry failed');
        });
    }

    /* ── Completed Orders (recent paid sales) — reprint receipt/KOT / view ── */
    const completedOrdersModalEl = document.getElementById('completedOrdersModal');
    const completedOrdersBtn     = document.getElementById('completed-orders-btn');
    if (completedOrdersModalEl) {
        completedOrdersModalEl.addEventListener('show.bs.modal', loadRecentSales);
    }
    if (completedOrdersBtn && completedOrdersModalEl && window.bootstrap) {
        completedOrdersBtn.addEventListener('click', function () {
            bootstrap.Modal.getOrCreateInstance(completedOrdersModalEl).show();
        });
    }

    /* ORDER-TYPE-SCOPE-1: the list is already limited server-side to the types this user may
       run; these buttons only narrow it further (the server ignores a type he isn't allowed). */
    let _recentTypeFilter = '';
    document.querySelectorAll('[data-recent-type]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            _recentTypeFilter = btn.dataset.recentType || '';
            document.querySelectorAll('[data-recent-type]').forEach(function (b) {
                b.classList.toggle('btn-dark', b === btn);
                b.classList.toggle('btn-outline-dark', b !== btn);
            });
            loadRecentSales();
        });
    });

    function loadRecentSales() {
        const body = document.getElementById('completed-orders-modal-body');
        const branchId = (branchEl ? branchEl.value : '') || '';
        body.innerHTML = '<div class="text-center py-5"><div class="spinner-border text-secondary" role="status"></div></div>';
        fetch(POS.route('recentSales') + '?branch_id=' + encodeURIComponent(branchId)
            + (_recentTypeFilter ? '&order_type=' + encodeURIComponent(_recentTypeFilter) : ''), { headers: { 'Accept': 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            const sales = data.sales || [];
            if (!sales.length) {
                body.innerHTML = '<div class="alert alert-light border m-3 mb-0 text-center">No completed orders yet for this branch.</div>';
                return;
            }
            const rows = sales.map(function (s) {
                var printStatus = '';
                // The rider now rides in posOrderMeta() alongside the channel, so it is not
                // rendered twice here — one helper, one truth, for both lists.
                var orderAction = s.order_type === 'delivery'
                    ? (POS.can('changeRider') && POS.route('salesOrderShow')
                        ? '<a href="' + POS.route('salesOrderShow', { sale: Number(s.id) }) + '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="View or change rider"><i class="ti ti-motorbike me-1"></i>Rider</a>'
                        : '<a class="btn btn-sm btn-outline-secondary disabled" aria-disabled="true" tabindex="-1" title="' + POS.hint('changeRider') + '"><i class="ti ti-motorbike me-1"></i>Rider</a>')
                    : (POS.route('salesOrderShow')
                        ? '<a href="' + POS.route('salesOrderShow', { sale: Number(s.id) }) + '" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary" title="View order"><i class="ti ti-eye"></i></a>'
                        : '<a class="btn btn-sm btn-outline-secondary disabled" aria-disabled="true" tabindex="-1" title="' + POS.hint('salesOrderShow') + '"><i class="ti ti-eye"></i></a>');
                if (s.printing && s.printing.resume_available) {
                    printStatus = '<div class="small text-warning mt-1"><i class="ti ti-alert-circle me-1"></i>Printing needs attention</div>';
                }
                return '<tr>' +
                    '<td><strong>' + escapeHtml(s.sale_no) + '</strong><div class="text-muted small">' + escapeHtml(s.time || s.ago || '') + '</div>' + printStatus + '</td>' +
                    '<td>' + escapeHtml(s.customer || 'Walk-in') + '<div class="text-muted small text-capitalize">' + escapeHtml(String(s.order_type || '').replace(/_/g, ' ')) + '</div>' + posOrderMeta(s) + '</td>' +
                    '<td class="text-end fw-semibold">' + escapeHtml(s.total) + '</td>' +
                    '<td class="text-end text-nowrap">' +
                        '<button type="button" class="btn btn-sm btn-outline-primary me-1" data-reprint-receipt="' + Number(s.id) + '"><i class="ti ti-printer me-1"></i>Receipt</button>' +
                        '<button type="button" class="btn btn-sm btn-outline-warning me-1" data-reprint-kot="' + Number(s.id) + '"><i class="ti ti-tool-kitchen-2 me-1"></i>KOT</button>' +
                        (s.printing && s.printing.resume_available
                            ? '<button type="button" class="btn btn-sm btn-warning me-1" data-resume-printing="' + Number(s.id) + '"><i class="ti ti-refresh me-1"></i>Resume</button>'
                            : '') +
                        orderAction +
                    '</td>' +
                '</tr>';
            }).join('');
            body.innerHTML = '<div class="table-responsive"><table class="table table-hover mb-0 align-middle">' +
                '<thead class="thead-light"><tr><th>Order</th><th>Customer</th><th class="text-end">Total</th><th class="text-end">Reprint</th></tr></thead>' +
                '<tbody>' + rows + '</tbody></table></div>';
            body.querySelectorAll('[data-reprint-receipt]').forEach(function (b) {
                b.addEventListener('click', function () { reprintSale(Number(b.dataset.reprintReceipt), 'receipt', b); });
            });
            body.querySelectorAll('[data-reprint-kot]').forEach(function (b) {
                b.addEventListener('click', function () { reprintSale(Number(b.dataset.reprintKot), 'kot', b); });
            });
            body.querySelectorAll('[data-resume-printing]').forEach(function (b) {
                b.addEventListener('click', function () { resumeDirectPayPrinting(Number(b.dataset.resumePrinting), b); });
            });
        })
        .catch(function () { body.innerHTML = '<div class="alert alert-danger m-3 mb-0">Failed to load completed orders.</div>'; });
    }

    function resumeDirectPayPrinting(saleId, btn) {
        var orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        fetch(POS.route('printingRetry', { sale: saleId }), {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
        }).then(function (response) {
            return response.json().then(function (data) {
                if (!response.ok) throw new Error(data.message || 'Printing could not be resumed.');
                return data.printing || {};
            });
        }).then(function (printing) {
            return processDirectPayPrinting(saleId, printing);
        }).then(function () {
            toast('success', 'Printing state re-checked');
            loadRecentSales();
        }).catch(function (error) {
            btn.disabled = false;
            btn.innerHTML = orig;
            toast('error', error.message || 'Printing could not be resumed.');
        });
    }

    // Reprint receipt/KOT for a chosen completed sale (reuses print endpoints + fallback).
    function reprintSale(saleId, type, btn) {
        const terminalId = (document.getElementById('terminal_id') || {}).value || '';
        const orig = btn.innerHTML;
        btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';
        let url, q;
        if (type === 'kot') {
            url = POS.route('kotQueue', { sale: saleId });
            q   = '?reprint=1' + (terminalId ? '&terminal_id=' + encodeURIComponent(terminalId) : '');
        } else {
            url = POS.route('receiptQueue', { sale: saleId });
            q   = '?reprint=1' + (terminalId ? '&terminal_id=' + encodeURIComponent(terminalId) : '');
        }
        fetch(url + q, { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            btn.disabled = false; btn.innerHTML = orig;
            openFallbackPreviews(data);
            toast('success', (type === 'kot' ? 'KOT' : 'Receipt') + ' re-queued');
        })
        .catch(function () { btn.disabled = false; btn.innerHTML = orig; toast('error', 'Reprint failed'); });
    }

    /* ── Bill / Preview — client-side proforma of the current cart (no save) ── */
    /* ── Bill / Preview — BILL-PREVIEW-PARITY-1: rendered server-side from the SAME receipt
       template + saved layout as the printed bill, so preview and paper can never drift.
       Nothing is saved: the sale is built in memory and thrown away. ── */
    function billPreview() {
        const previewBtn = document.getElementById('bill-preview-btn');
        if (buttonIsBusy(previewBtn)) return;
        if (!cart.length) { toast('warning', 'Cart is empty'); return; }
        setButtonBusy(previewBtn, true, 'Building preview');
        const body = document.getElementById('bill-preview-modal-body');
        body.innerHTML = '<div class="text-center text-muted py-4">Building bill preview…</div>';
        document.getElementById('billPreviewModalLabel').textContent = 'Current Cart Preview';
        // ⚠️ Modal SANJHA hai. Ye satar us soorat ko rokti hai jahan pehle kisi table ka bill dekha
        // gaya ho aur wo nishan chipka reh jaye — phir cart ka preview khulta aur "Send to network"
        // us PURANI table ki parchi bhej deta. Yani wohi bug, ulti taraf se.
        markPreviewMode('cart');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('billPreviewModal')).show();

        const payload = {
            branch_id:              selectedBranchId(),
            terminal_id:            currentTerminalId() || null,
            order_type:             (orderTypeEl || {}).value,
            discount_type:          document.getElementById('pos-discount-type')?.value || 'none',
            discount_value:         Number(document.getElementById('pos-discount-value')?.value || 0),
            promo_code:             (document.getElementById('pos-promo-code') || {}).value || null,
            tip_amount:             _tipAmount || 0,
            delivery_charge_amount: deliveryChargeValue(),
            customer_name:          (document.getElementById('customer_name') || {}).value || null,
            customer_phone:         (document.getElementById('customer_phone') || {}).value || null,
            delivery_address:       (document.getElementById('delivery_address') || {}).value || null,
            vehicle_number:         (document.getElementById('vehicle_number') || {}).value || null,
            restaurant_waiter_id:   (document.getElementById('qs-waiter-select') || {}).value || null,
            // Dine-in table + session, so the preview shows the Table/Waiter line the receipt prints.
            restaurant_table_id:         (document.getElementById('restaurant_table_id') || {}).value || null,
            restaurant_table_session_id: (document.getElementById('restaurant_table_session_id') || {}).value || null,
            // BILL-BARCODE-1: a held order's preview carries its bill code (printed only where the layout switch is on)
            held_sale_id:           _currentHeldSaleId || null,
            lines: cart.map(function (it) {
                return Object.assign({
                    product_id:      it.product_id || it.id || null,
                    product_name:    it.name || it.product_name || 'Item',
                    category_id:     (it.product && it.product.category_id) || it.category_id || 0,
                    quantity:        Number(it.quantity) || 0,
                    unit_price:      Number(it.unit_price) || 0,
                    discount_amount: Number(it.discount_amount || 0),
                    tax_amount:      Number(it.tax_amount || 0),
                    // Combo + modifier structure so the preview reads like the printed bill:
                    // combo headers keep their price, components indent under them, modifiers show.
                    client_line_key: it.client_line_key || it.key || null,
                    parent_line_key: it.parent_client_line_key || it.parent_key || null,
                    line_kind:       it.line_kind || 'standard',
                    variant_name:    it.variant_name || null,
                    modifiers:       normalizeModifiers(it.modifiers || []),
                    kitchen_note:    it.kitchen_note || null,   // ITEM-NOTE-1
                    entered_quantity:  it.entered_unit_code ? it.entered_quantity : null,
                    entered_unit_code: it.entered_unit_code || null,
                }, medicalCounter ? medPreviewFields(it) : {});
            }),
        };

        fetch(POS.route('billPreview'), {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        })
        .then(function (res) { return res.json().then(function (d) { if (!res.ok || !d.ok) throw new Error(d.message || 'Unable to build the bill preview.'); return d; }); })
        .then(function (data) {
            body.innerHTML = '<iframe id="bill-preview-frame" title="Current cart bill preview" class="w-100 border-0" style="min-height:560px"></iframe>';
            body.querySelector('iframe').srcdoc = data.html;
        })
        .catch(function (error) {
            body.innerHTML = '<div class="alert alert-danger m-3">' + escapeHtml(error.message || 'Preview failed') + '</div>';
        })
        .finally(function () { setButtonBusy(previewBtn, false); });
    }
    /* BILL-PREVIEW-WRONG-PRINT-1 — modal SANJHA hai (table session ka bill bhi, cart ka preview
       bhi), is liye usay yaad rehna chahiye ke is waqt wo KIS CHEEZ ka bill dikha raha hai.

       Pehle yaad nahi rakhta tha — sirf HTML andar daal deta tha. Footer ka "Send to network"
       `currentReprintSaleId()` yani CART ka order bhej deta tha: screen par table 9 ka bill,
       printer par table 5 ki parchi. Owner ne isi wajah se 31 Aug (75dc5cf) ko wo button
       chhupwaya tha — magar wo bug ka ilaj nahi tha, sirf ek darwaza band karna tha.

       ⚠️ Cart wale raaste par bhi ye NISHAN lagana lazmi hai, warna pichli haalat chipak jayegi
       aur wohi bug ulta ho kar wapas aa jayega. */
    function markPreviewMode(mode, heldSaleIds) {
        var modal = document.getElementById('billPreviewModal');
        if (!modal) { return; }
        modal.dataset.mode        = mode;
        modal.dataset.heldSaleIds = mode === 'session' ? JSON.stringify(heldSaleIds || []) : '';
    }

    function showTableBillPreview(sessionId) {
        fetch(POS.route('tableBillPreview', { session: sessionId }), { headers: { 'Accept': 'application/json' } })
            .then(function (response) { return response.json().then(function (data) { if (!response.ok || !data.ok) throw new Error(data.message || 'Unable to load table bill.'); return data; }); })
            .then(function (data) {
                document.getElementById('billPreviewModalLabel').textContent = 'Table Bill Preview';
                /* TABLE-BILL-PREVIEW-PARITY-1 — ab server wohi receipt DOCUMENT bhejta hai jo cart
                   preview bhejta hai (poora <!DOCTYPE html> apne @page aur apni CSS ke sath), is
                   liye ise cart ki tarah IFRAME me daalna lazmi hai: seedha innerHTML karne par us
                   document ki CSS POS ke poore page par lag jati.

                   Frame ka id wohi `bill-preview-frame` hai jo cart use karta hai — is se "Print
                   here" bina kisi tabdeeli ke theek chal jata hai, kyunki wo pehle yehi id dhoondta
                   hai aur mil jane par usi frame ko print karta hai (neeche
                   #print-bill-preview-btn dekhein). */
                var previewBody = document.getElementById('bill-preview-modal-body');
                previewBody.innerHTML = '<iframe id="bill-preview-frame" title="Table bill preview" class="w-100 border-0" style="min-height:560px"></iframe>';
                previewBody.querySelector('iframe').srcdoc = data.html;
                markPreviewMode('session', data.held_sale_ids);
                showModalAfterWorkspace(document.getElementById('billPreviewModal'));
            }).catch(function (error) { toast('error', error.message); });
    }

    // #4/#12: "Send to network" prints this order's receipt on the network printer via the
    // Print Agent (reuses the hardened receipt queue). It needs a SAVED order (a recalled
    // held sale or a just-paid sale); on the unsaved current cart, ask to hold/pay first.
    // If no network printer is mapped, the endpoint returns fallback -> browser preview.
    document.getElementById('send-network-receipt-btn')?.addEventListener('click', function () {
        const btn = this;
        if (buttonIsBusy(btn)) return;

        const terminalId = (document.getElementById('terminal_id') || {}).value || '';
        const q = '?reprint=1' + (terminalId ? '&terminal_id=' + encodeURIComponent(terminalId) : '');
        const queueReceipt = function (id) {
            return fetch(POS.route('receiptQueue', { sale: id }) + q, {
                method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
            }).then(function (res) { return res.json(); });
        };

        /* BILL-PREVIEW-WRONG-PRINT-1 — jo SCREEN par hai wohi bhejo.
           Modal sanjha hai: table session ka bill bhi isi me khulta hai aur cart ka preview bhi.
           Pehle ye button dono surton me `currentReprintSaleId()` (cart ka order) bhejta tha, is
           liye table ka bill dekh kar bhejne par PICHLE customer ki parchi nikalti thi. */
        const modal = document.getElementById('billPreviewModal');

        if (modal && modal.dataset.mode === 'session') {
            let ids = [];
            try { ids = JSON.parse(modal.dataset.heldSaleIds || '[]'); } catch (e) { ids = []; }

            if (!ids.length) {
                toast('warning', 'This table has no unpaid order to send.');
                return;
            }

            // Har round apna asli sale hai, is liye har ek ki apni parchi jaati hai — ek jama
            // bill nahi. Kisi EK ko chun kar bhejna sab se bura hota: operator ko pata bhi na
            // chalta ke aadha bill chhapa hai.
            setButtonBusy(btn, true, 'Sending');
            Promise.all(ids.map(queueReceipt))
                .then(function (all) {
                    const fell = all.filter(function (d) { return d && d.fallback; });
                    if (fell.length) {
                        toast('warning', 'No network receipt printer is mapped — opening a browser preview instead.');
                        fell.forEach(openFallbackPreviews);
                        return;
                    }
                    toast('success', ids.length === 1
                        ? 'Receipt sent to the network printer.'
                        : ids.length + ' receipts sent to the network printer (one per round).');
                })
                .catch(function () { toast('error', 'Could not send to the network printer.'); })
                .finally(function () { setButtonBusy(btn, false); });
            return;
        }

        // WRONG-BILL FIX: never fall back to the sticky _lastSaleId while a new unsaved cart is
        // on screen — that reprinted the previous customer's saved order (e.g. #63) instead.
        const saleId = currentReprintSaleId();
        if (!saleId) {
            warnNoReprintable('sending to a network printer');
            return;
        }
        setButtonBusy(btn, true, 'Sending');
        queueReceipt(saleId)
        .then(function (data) {
            if (data.fallback) {
                toast('warning', 'No network receipt printer is mapped — opening a browser preview instead.');
                openFallbackPreviews(data);
            } else {
                toast('success', 'Receipt sent to the network printer.');
            }
        })
        .catch(function () { toast('error', 'Could not send to the network printer.'); })
        .finally(function () { setButtonBusy(btn, false); });
    });

    document.getElementById('pos-session-bill-preview')?.addEventListener('click', function () {
        if (this.dataset.sessionId) showTableBillPreview(this.dataset.sessionId);
    });

    document.getElementById('print-bill-preview-btn')?.addEventListener('click', function () {
        var frame = document.getElementById('bill-preview-frame');
        if (frame) { frame.contentWindow.focus(); frame.contentWindow.print(); return; }
        var printable = document.getElementById('bill-preview-modal-body').innerHTML;
        var printFrame = document.createElement('iframe');
        printFrame.hidden = true;
        document.body.appendChild(printFrame);
        printFrame.contentWindow.document.write('<html><head><title>Table Bill Preview</title><style>body{font-family:Arial,sans-serif;padding:16px}table{width:100%;border-collapse:collapse}th,td{padding:6px;border-bottom:1px solid #ddd}.text-end{text-align:right}.d-flex{display:flex}.justify-content-between{justify-content:space-between}</style></head><body>' + printable + '</body></html>');
        printFrame.contentWindow.document.close();
        setTimeout(function () { printFrame.contentWindow.focus(); printFrame.contentWindow.print(); setTimeout(function () { printFrame.remove(); }, 1000); }, 250);
    });
    const billPreviewBtn = document.getElementById('bill-preview-btn');
    if (billPreviewBtn) { billPreviewBtn.addEventListener('click', billPreview); }

    // Preview Bill FROM inside the Payment modal — reuses the same discount/tax/service-charge-aware
    // cart preview, stacked over the Payment modal so the operator lands back on payment on close.
    document.getElementById('payment-bill-preview-btn')?.addEventListener('click', billPreview);
    (function () {
        var previewModal = document.getElementById('billPreviewModal');
        var paymentOpen = function () {
            var p = document.getElementById('paymentModal');
            return p && p.classList.contains('show');
        };
        // Bump the preview modal + its backdrop above the Payment modal when stacked.
        previewModal?.addEventListener('shown.bs.modal', function () {
            if (!paymentOpen()) return;
            this.style.zIndex = '1075';
            var backdrops = document.querySelectorAll('.modal-backdrop');
            if (backdrops.length) backdrops[backdrops.length - 1].style.zIndex = '1070';
        });
        // Closing the top (preview) modal must not unlock the page while Payment is still open.
        previewModal?.addEventListener('hidden.bs.modal', function () {
            this.style.zIndex = '';
            if (paymentOpen()) document.body.classList.add('modal-open');
        });
    })();

    document.getElementById('last-print-btn').addEventListener('click', openRecentPrints);

    document.getElementById('reprint-all-kot-btn').addEventListener('click', function () {
        const btn = this;
        if (buttonIsBusy(btn)) return;
        const saleId = currentReprintSaleId();
        if (!saleId) { warnNoReprintable('reprinting KOT'); return; }
        setButtonBusy(btn, true, 'Reprinting KOT');
        const terminalId = (document.getElementById('terminal_id') || {}).value || '';
        const base  = POS.route('kotQueue', { sale: saleId });
        const query = '?reprint=1' + (terminalId ? '&terminal_id=' + encodeURIComponent(terminalId) : '');
        fetch(base + query, { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            openFallbackPreviews(data);
            toast('success', 'All KOT re-queued for ' + _lastSaleNo);
            loadRecentPrintJobs();
        })
        .catch(function () { toast('error', 'Failed to reprint KOT'); })
        .finally(function () { setButtonBusy(btn, false); });
    });

    document.getElementById('reprint-receipt-btn').addEventListener('click', function () {
        const saleId = currentReprintSaleId();
        if (!saleId) { warnNoReprintable('reprinting the receipt'); return; }
        const terminalId = (document.getElementById('terminal_id') || {}).value || '';
        const q = '?reprint=1' + (terminalId ? '&terminal_id=' + encodeURIComponent(terminalId) : '');
        fetch(POS.route('receiptQueue', { sale: saleId }) + q, { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' } })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            openFallbackPreviews(data);
            toast('success', 'Receipt re-queued for ' + _lastSaleNo);
            loadRecentPrintJobs();
        })
        .catch(function () { toast('error', 'Failed to reprint receipt'); });
    });

    /* Delegated Table Workspace actions remain live after board refreshes. */

    var tableWorkspaceEl = document.getElementById('tableWorkspaceModal');
    var tableBoardEl = document.getElementById('table-board-body');
    var tableWorkspaceBack = document.getElementById('table-workspace-back');

    function showTableWorkspaceView(viewId) {
        document.querySelectorAll('.table-workspace-view').forEach(function (view) { view.hidden = view.id !== viewId; });
        if (tableWorkspaceBack) tableWorkspaceBack.classList.toggle('d-none', viewId === 'table-workspace-board');
    }

    function openTableWorkspace() {
        showTableWorkspaceView('table-workspace-board');
        refreshTableBoard(document.getElementById('restaurant_table_session_id')?.value || '');
        bootstrap.Modal.getOrCreateInstance(tableWorkspaceEl).show();
    }

    function closeTableWorkspace() {
        var modal = bootstrap.Modal.getInstance(tableWorkspaceEl);
        if (modal) modal.hide();
    }

    function showModalAfterWorkspace(modalElement) {
        var workspace = bootstrap.Modal.getInstance(tableWorkspaceEl);
        if (workspace && tableWorkspaceEl.classList.contains('show')) {
            tableWorkspaceEl.addEventListener('hidden.bs.modal', function () {
                bootstrap.Modal.getOrCreateInstance(modalElement).show();
            }, { once: true });
            workspace.hide();
            return;
        }
        bootstrap.Modal.getOrCreateInstance(modalElement).show();
    }

    document.getElementById('view-tables-btn')?.addEventListener('click', openTableWorkspace);
    tableWorkspaceBack?.addEventListener('click', function () { showTableWorkspaceView('table-workspace-board'); });
    document.querySelectorAll('[data-table-workspace-home]').forEach(function (button) {
        button.addEventListener('click', function () { showTableWorkspaceView('table-workspace-board'); });
    });
    document.querySelectorAll('[data-management-url]').forEach(function (button) {
        button.addEventListener('click', function () {
            document.getElementById('table-management-frame').src = this.dataset.managementUrl;
            showTableWorkspaceView('table-workspace-manage');
        });
    });
    document.getElementById('pos-session-request-bill-form')?.addEventListener('submit', function (event) {
        event.preventDefault();
        var requestForm = this;
        var requestButton = requestForm.querySelector('button[type="submit"]');
        if (buttonIsBusy(requestButton)) return;
        setButtonBusy(requestButton, true, 'Requesting bill');
        fetch(requestForm.action, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }, body: new FormData(requestForm) })
            .then(function (response) { return response.json().then(function (data) { if (!response.ok) throw new Error(data.message || 'Unable to request bill.'); return data; }); })
            .then(function (data) { requestForm.style.display = 'none'; refreshTableBoard(document.getElementById('restaurant_table_session_id')?.value || ''); toast('success', data.message); })
            .catch(function (error) { toast('error', error.message); })
            .finally(function () { setButtonBusy(requestButton, false); });
    });

    function loadTableOrders(sessionId, callback) {
        fetch(POS.route('tableSessionOpenOrders', { session: sessionId }), { headers: { 'Accept': 'application/json' } })
            .then(function (response) { return response.json().then(function (data) { if (!response.ok || !data.ok) throw new Error(data.message || 'Unable to load table orders.'); return data; }); })
            .then(callback).catch(function (error) { toast('error', error.message); });
    }

    function showTableHeldOrders(sessionId) {
        showTableWorkspaceView('table-workspace-held');
        var body = document.getElementById('table-workspace-held-body');
        body.innerHTML = '<div class="text-center py-5"><span class="spinner-border"></span></div>';
        loadTableOrders(sessionId, function (data) {
            if (!data.orders.length) { body.innerHTML = '<div class="alert alert-light border">This table has no held orders.</div>'; return; }
            body.innerHTML = '<h3 class="h5 mb-3">Held Orders - Table ' + escapeHtml(data.session.table_no || '') + '</h3><div class="table-action-list">' + data.orders.map(function (order, index) {
                return '<article class="border rounded p-3"><div class="d-flex justify-content-between gap-2 mb-2"><strong>' + escapeHtml(order.sale_no) + ((order.mirrored && order.mirrored.badge) ? ' <span class="badge bg-info text-dark" data-pos-mirrored-draft>' + escapeHtml(order.mirrored.badge) + '</span>' : '') + '</strong><strong>' + escapeHtml(order.grand_total_formatted) + '</strong></div><div class="text-muted small mb-3">' + escapeHtml(order.items_count) + ' items &middot; ' + escapeHtml(order.updated_at || '') + '</div><button type="button" class="btn btn-primary w-100" data-workspace-recall="' + index + '">Recall / Continue</button></article>';
            }).join('') + '</div>';
            body.querySelectorAll('[data-workspace-recall]').forEach(function (button) {
                button.addEventListener('click', function () { continueExistingOrder(data.orders[Number(button.dataset.workspaceRecall)], data.session); });
            });
        });
    }

    function postTableOperation(url, fields, callback, button) {
        if (buttonIsBusy(button)) return;
        setButtonBusy(button, true, 'Updating');
        var data = new FormData();
        Object.keys(fields).forEach(function (key) { data.append(key, fields[key]); });
        fetch(url, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' }, body: data })
            .then(function (response) { return response.json().then(function (payload) { if (!response.ok) throw new Error(payload.message || 'Operation failed.'); return payload; }); })
            .then(function (payload) { toast('success', payload.message || 'Updated'); callback(payload); })
            .catch(function (error) { toast('error', error.message); })
            .finally(function () { setButtonBusy(button, false); });
    }

    // MOVE-TABLE-CART-1 (22 Oct, Kashif Food): after a move the POS steps into the moved table. If the
    // cart holds anything else (a quick sale that was just held, another table's bill) it is NOT this
    // table's order, so clear it first, the same as opening or continuing a table does. Without this
    // the next Hold saved a car's quick sale onto table 32.
    function enterMovedTableSession(session) {
        var current = (document.getElementById('restaurant_table_session_id') || {}).value || '';
        if (String(current) !== String(session.id)) clearCart();
        applyTableSession(session);
    }

    function showTableMove(sessionId, sourceTableId) {
        showTableWorkspaceView('table-workspace-move');
        var body = document.getElementById('table-workspace-move-body');
        var targets = Array.from(tableBoardEl.querySelectorAll('[data-open-table="1"]')).filter(function (button) { return String(button.dataset.tableId) !== String(sourceTableId); });
        body.innerHTML = '<h3 class="h5 mb-3">Move Table</h3>' + (targets.length ? '<div class="table-action-list">' + targets.map(function (button) { return '<button type="button" class="btn btn-outline-primary p-3" data-move-target="' + escapeHtml(button.dataset.tableId) + '">' + escapeHtml(button.dataset.tableNo) + '</button>'; }).join('') + '</div>' : '<div class="alert alert-light border">No eligible destination table is currently available.</div>');
        body.querySelectorAll('[data-move-target]').forEach(function (button) {
            {{-- MOVE-TABLE-CART-1 (canonical a4eec6f8, rehearsal 30 Oct 2026): runtime route (shared view, both runtimes) + canonical's enterMovedTableSession (a cart that is not the moved table's is cleared first). --}}
            button.addEventListener('click', function () { postTableOperation(POS.route('tableMove', { session: sessionId }), { target_table_id: button.dataset.moveTarget }, function (data) { enterMovedTableSession(data.session); refreshTableBoard(data.session.id); showTableWorkspaceView('table-workspace-board'); }, button); });
        });
    }

    function openSplitForSession(sessionId) {
        loadTableOrders(sessionId, function (data) {
            if (!data.orders.length) { toast('warning', 'No held order is available to split.'); return; }
            if (data.orders.length === 1) { openSplitSale(data.orders[0]); return; }
            showTableWorkspaceView('table-workspace-split');
            var body = document.getElementById('table-workspace-split-body');
            body.innerHTML = '<h3 class="h5 mb-3">Select the exact held order to split</h3><div class="table-action-list">' + data.orders.map(function (order, index) { return '<button type="button" class="btn btn-outline-primary p-3 text-start" data-split-order="' + index + '"><strong>' + escapeHtml(order.sale_no) + '</strong><br><span class="text-muted">' + escapeHtml(order.items_count) + ' items &middot; ' + escapeHtml(order.grand_total_formatted) + '</span></button>'; }).join('') + '</div>';
            body.querySelectorAll('[data-split-order]').forEach(function (button) { button.addEventListener('click', function () { openSplitSale(data.orders[Number(button.dataset.splitOrder)]); }); });
        });
    }

    function openSplitSale(order) {
        document.getElementById('split-bill-modal-body').innerHTML = '<iframe title="Split bill" class="w-100 border-0" style="min-height:720px" src="' + POS.route('splitBillPage', { sale: Number(order.id) }) + '"></iframe>';
        showModalAfterWorkspace(document.getElementById('splitBillModal'));
    }

    document.getElementById('split-bill-link')?.addEventListener('click', function () {
        if (this.dataset.saleId) openSplitSale({ id: Number(this.dataset.saleId) });
    });

    if (tableBoardEl) {
        tableBoardEl.addEventListener('click', function (event) {
            // Continue / select an active table — no page reload.
            var sel = event.target.closest('[data-table-session-select="1"]');
            if (sel && tableBoardEl.contains(sel)) {
                event.preventDefault();
                continueTableSession(sel.dataset.sessionId, sel.dataset.branchId, sel.dataset.fallbackHref);
                return;
            }
            var open = event.target.closest('[data-open-table="1"]');
            if (open) { document.getElementById('open-table-no').textContent = open.dataset.tableNo; document.getElementById('open-table-form').action = POS.route('tableOpen', { table: open.dataset.tableId }); selectWaiterChoice(''); showTableWorkspaceView('table-workspace-open'); return; }
            var held = event.target.closest('[data-table-held-orders]');
            if (held) { showTableHeldOrders(held.dataset.tableHeldOrders); return; }
            var preview = event.target.closest('[data-table-bill-preview]');
            if (preview) { showTableBillPreview(preview.dataset.tableBillPreview); return; }
            var split = event.target.closest('[data-table-split]');
            if (split) { openSplitForSession(split.dataset.tableSplit); return; }
            var move = event.target.closest('[data-table-move]');
            if (move) { showTableMove(move.dataset.tableMove, move.dataset.sourceTableId); return; }
            // TABLE-CLOSE-EMPTY-1
            var closeTable = event.target.closest('[data-table-close]');
            if (closeTable) { closeEmptyTable(closeTable.dataset.tableClose, closeTable.dataset.tableNo, closeTable.dataset.tablePaid === '1'); return; }
            // TABLE-RESERVATION-1
            var reserve = event.target.closest('[data-table-reserve]');
            if (reserve) { openReserveModal(reserve.dataset.tableReserve, reserve.dataset.tableNo); return; }
            var unreserve = event.target.closest('[data-table-unreserve]');
            if (unreserve) { cancelReservation(unreserve.dataset.tableUnreserve); return; }
            var rdetails = event.target.closest('[data-reservation-details]');
            if (rdetails) { showReservationDetails(rdetails.dataset.reservationDetails); return; }
            // Floor filter tabs.
            var tab = event.target.closest('[data-floor-tab]');
            if (tab && tableBoardEl.contains(tab)) {
                tableBoardEl.querySelectorAll('[data-floor-tab]').forEach(function (b) { b.classList.remove('active'); });
                tab.classList.add('active');
                var floorId = tab.dataset.floorTab;
                tableBoardEl.querySelectorAll('[data-floor-panel]').forEach(function (panel) {
                    panel.style.display = (!floorId || panel.dataset.floorPanel === floorId) ? '' : 'none';
                });
            }
        });
    }

    /* ── TABLE-RESERVATION-1 — reserve / cancel / details ─────────────────────────────────────── */
    var _reserveCustBase   = POS.route('customerSearch');
    function _rget(id) { return document.getElementById(id); }

    function openReserveModal(tableId, tableNo) {
        _rget('reserve-table-id').value = tableId;
        _rget('reserve-table-no').textContent = tableNo || '';
        ['reserve-customer-search', 'reserve-name', 'reserve-phone', 'reserve-for', 'reserve-note', 'reserve-customer-id'].forEach(function (id) { var el = _rget(id); if (el) el.value = ''; });
        _rget('reserve-customer-chip').classList.add('d-none');
        _rget('reserve-customer-suggest').classList.add('d-none');
        _rget('reserve-toast').classList.add('d-none');
        bootstrap.Modal.getOrCreateInstance(_rget('reserveTableModal')).show();
    }

    /**
     * TABLE-CLOSE-EMPTY-1 — free a table opened by mistake, from the board itself.
     * The button only renders on a session with no RUNNING order (none, or every bill paid —
     * CANCEL-PAID-FREES-TABLE-1), and the server refuses a close over an open order anyway, so this
     * can never discard someone's running check.
     */
    function closeEmptyTable(sessionId, tableNo, allPaid) {
        Swal.fire({
            title: 'Close table ' + (tableNo || '') + '?',
            text: allPaid
                ? 'Every bill on it is already paid. The table becomes available again — no payment changes.'
                : 'Nothing has been ordered on it. The table becomes available again.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Close table',
        }).then(function (res) {
            if (!res.isConfirmed) return;
            fetch(POS.route('tableClose', { session: sessionId }), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': '{{ csrf_token() }}',
                    Accept: 'application/json',
                },
                body: JSON.stringify({ status: 'closed' }),
            })
            .then(function (r) { return r.json().catch(function () { return { ok: r.ok }; }); })
            .then(function (res) {
                // A refusal (another counter punched an order since the board drew) used to read as
                // success: the board refreshed, the table stayed Occupied, and nobody saw why.
                if (res && res.ok === false) {
                    Swal.fire({ icon: 'warning', title: 'Table not closed', text: res.message || 'This table has an open order.' });
                }
                if (typeof refreshTableBoard === 'function') refreshTableBoard();
            })
            .catch(function () {
                Swal.fire({ icon: 'error', title: 'Could not close', text: 'Try again, or close it from Restaurant → Board.' });
            });
        });
    }

    function cancelReservation(tableId) {
        if (!confirm('Cancel this reservation? The table becomes available.')) return;
        fetch(POS.route('unreserve', { table: tableId }), { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', Accept: 'application/json' } })
            .then(function () { if (typeof refreshTableBoard === 'function') refreshTableBoard(); })
            .catch(function () {});
    }

    function showReservationDetails(tableId) {
        fetch(POS.route('reservation', { table: tableId }), { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (!res.ok) return;
                var v = res.reservation, rows = '';
                var add = function (l, x) { if (x) rows += '<div class="mb-1"><span class="text-muted small">' + l + ':</span> ' + escapeHtml(String(x)) + '</div>'; };
                add('Name', v.name); add('Phone', v.phone); add('Reserved for', v.reserved_for); add('Note', v.note); add('Reserved by', v.reserved_by); add('Marked at', v.reserved_at);
                _rget('reservation-details-body').innerHTML = rows || '<div class="text-muted small">No details.</div>';
                bootstrap.Modal.getOrCreateInstance(_rget('reservationDetailsModal')).show();
            }).catch(function () {});
    }

    (function () {
        var search = _rget('reserve-customer-search');
        var suggest = _rget('reserve-customer-suggest');
        if (!search) return;
        var t;
        search.addEventListener('input', function () {
            clearTimeout(t);
            var q = search.value.trim();
            if (q.length < 2) { suggest.classList.add('d-none'); return; }
            t = setTimeout(function () {
                fetch(_reserveCustBase + '?q=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        suggest.innerHTML = '';
                        (data.customers || []).slice(0, 8).forEach(function (c) {
                            var a = document.createElement('a');
                            a.href = '#'; a.className = 'list-group-item list-group-item-action py-1 small';
                            a.textContent = (c.name || '') + ' · ' + (c.phone || '');
                            a.addEventListener('click', function (e) {
                                e.preventDefault();
                                _rget('reserve-customer-id').value = c.id;
                                _rget('reserve-customer-name').textContent = (c.name || '') + ' · ' + (c.phone || '');
                                _rget('reserve-customer-chip').classList.remove('d-none');
                                if (!_rget('reserve-name').value) _rget('reserve-name').value = c.name || '';
                                if (!_rget('reserve-phone').value) _rget('reserve-phone').value = c.phone || '';
                                suggest.classList.add('d-none'); search.value = '';
                            });
                            suggest.appendChild(a);
                        });
                        suggest.classList.toggle('d-none', !suggest.children.length);
                    }).catch(function () {});
            }, 250);
        });
        _rget('reserve-customer-clear')?.addEventListener('click', function (e) { e.preventDefault(); _rget('reserve-customer-id').value = ''; _rget('reserve-customer-chip').classList.add('d-none'); });
        _rget('reserve-save-btn')?.addEventListener('click', function () {
            var fd = new FormData();
            fd.append('reserved_customer_id', _rget('reserve-customer-id').value || '');
            fd.append('reserved_name', _rget('reserve-name').value || '');
            fd.append('reserved_phone', _rget('reserve-phone').value || '');
            fd.append('reserved_for', _rget('reserve-for').value || '');
            fd.append('reservation_note', _rget('reserve-note').value || '');
            fetch(POS.route('reserve', { table: _rget('reserve-table-id').value }), { method: 'POST', headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', Accept: 'application/json' }, body: fd })
                .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
                .then(function (res) {
                    if (!res.ok) { var el = _rget('reserve-toast'); el.className = 'alert alert-danger py-2 small mb-3'; el.textContent = res.d.message || 'Could not reserve the table.'; el.classList.remove('d-none'); return; }
                    bootstrap.Modal.getOrCreateInstance(_rget('reserveTableModal')).hide();
                    if (typeof refreshTableBoard === 'function') refreshTableBoard();
                }).catch(function () {});
        });
    })();

    // Null-safe: the Complete Sale button is absent for operators without tenant.pos.store (e.g. the
    // Kashif Floor terminal). Without the guard this line would throw and break every listener wired
    // AFTER it — Hold Sale, Draft, Bill Preview — for that user. They stay fully functional.
    document.getElementById('complete-sale-btn')?.addEventListener('click', function () { submitPaidSale(false); });

    // "Review & Pay" opens the payment modal (guarded on empty cart); focus tendered when shown.
    var paymentModalEl = document.getElementById('paymentModal');
    var reviewPayBtn   = document.getElementById('review-pay-btn');
    if (reviewPayBtn && paymentModalEl && window.bootstrap) {
        reviewPayBtn.addEventListener('click', function () {
            // F-1: the button is disabled by the write gate while the runtime cannot write; this guards keyboard shortcuts too.
            if (window.POS && typeof POS.canMutate === 'function' && !POS.canMutate()) { POS.notifyNoMutate(); return; }
            if (!cart.length) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'info', title: 'Cart is empty', text: 'Add items before taking payment.', timer: 1600, showConfirmButton: false });
                }
                return;
            }
            if (!requireDeliveryCustomer()) return;
        if (!requireQuickSaleFields()) return;
            _directPayKotIntent = null;
            _directPayReceiptIntent = null;
            bootstrap.Modal.getOrCreateInstance(paymentModalEl).show();
        });
        paymentModalEl.addEventListener('shown.bs.modal', function () {
            refreshPrintPanel();
            (tenderedEl || paymentMethodEl).focus();
            if (tenderedEl && tenderedEl.select) { tenderedEl.select(); }
        });

        // Session (this-device) auto-print overrides — temporary fallback to manual.
        var kotTog = document.getElementById('auto-kot-toggle');
        var rcpTog = document.getElementById('auto-receipt-toggle');
        if (kotTog) { kotTog.addEventListener('change', function () {
            localStorage.setItem(PRINT_OVERRIDE_KEY.kot, kotTog.checked ? '1' : '0');
            refreshPrintPanel();
        }); }
        if (rcpTog) { rcpTog.addEventListener('change', function () {
            localStorage.setItem(PRINT_OVERRIDE_KEY.receipt, rcpTog.checked ? '1' : '0');
            refreshPrintPanel();
        }); }
        var termSel = document.getElementById('terminal_id');
        if (termSel) { termSel.addEventListener('change', refreshPrintPanel); }
    }
    document.getElementById('hold-sale-btn').addEventListener('click', function () { submitHeldSale(false, this); });
    // POS-DRAFT-1: Save as Draft runs the same save but flags the order a draft and skips the KOT.
    var _saveDraftBtn = document.getElementById('save-draft-btn');
    if (_saveDraftBtn) _saveDraftBtn.addEventListener('click', function () { submitHeldSale(true, this); });
    document.getElementById('clear-cart-btn').addEventListener('click', function () {
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                title: 'Clear Cart?', icon: 'question',
                showCancelButton: true, confirmButtonText: 'Clear', cancelButtonText: 'No',
                confirmButtonColor: '#dc3545', reverseButtons: true,
            }).then(function (r) { if (r.isConfirmed) clearCart(); });
        } else if (confirm('Clear cart?')) {
            clearCart();
        }
    });

    tenderedEl.addEventListener('input', function () {
        tenderedEl.dataset.manual = '1';
        updateTotals();
    });

    /* branch change → reload (controls are CSS-locked when recalled; no Swal needed here) */

    if (branchEl) {
        branchEl.addEventListener('change', function () {
            window.location.href = POS.route('posIndex') + '?branch_id=' + branchEl.value + '&mode=' + orderTypeEl.value;
        });
    }

    /* search / barcode scan */

    // UNITS-PACKS F3 — packs at the normal counter. A pack line is its own cart line (1 Carton, 2 Bag), counted in whole
    // packs; its price is the pack's own, else its size × the item's price; the server works both out again.
    function packPrice(product, pack, variant) {
        return pack.own_price != null ? Number(pack.own_price) : Math.round(Number(pack.factor) * productPrice(product, variant || null) * 100) / 100;
    }
    function baseInCart(productId) {
        return cart.filter(function (i) { return i.product_id === productId; }).reduce(function (t, i) {
            return t + Number(i.quantity || 0) * (i.pack_unit_id ? Number(i.pack_factor || 1) : 1);
        }, 0);
    }
    function lineStep(item) { return item.pack_unit_id ? 1 : qtyStep(item.product); }
    function packScanAdd(code) {
        for (var i = 0; i < products.length; i++) {
            var pk = (products[i].packs || []).find(function (k) { return k.barcode && String(k.barcode).toLowerCase() === code; });
            if (pk) { addPackLine(products[i], pk); return true; }
        }
        return false;
    }
    function addPackLine(product, pack) {
        ensureSaleUuid();
        // The item's own variant, as a tapped tile or a scan picks it: the stock is kept on it.
        var variant = product.variants && product.variants.length ? product.variants[0] : null;
        var key = cartKey(product, variant, [], pack.id);
        var existing = cart.find(function (item) { return item.key === key; });
        var stockQty = availableQty(product, variant);
        if (stockQty !== null && baseInCart(product.id) + Number(pack.factor) > stockQty + 0.0001) {
            if (!branchAllowsNegative()) { blockAlert(unavailableMessage(product, stockQty)); return; }
            backorderToast(product.name);
        }
        if (existing) {
            existing.quantity = Number(existing.quantity || 0) + 1;
            existing.tax_amount = lineTax(product, existing.quantity, existing.unit_price, existing.discount_amount || 0);
        } else {
            var price = packPrice(product, pack, variant);
            cart.push({
                key: key, product_id: product.id, product_variant_id: variant ? variant.id : null, name: product.name, variant_name: variant ? variant.name : null,
                unit_code: pack.name, quantity: 1, unit_price: price, base_unit_price: price, modifiers: [],
                discount_amount: 0, tax_amount: lineTax(product, 1, price, 0), product: product, variant: variant,
                _dbLineId: null, kot_sent: false, kot_sent_quantity: 0,
                pack_unit_id: pack.id, pack_factor: Number(pack.factor), pack_name: pack.name,
            });
        }
        renderCart();
    }
    // A recalled pack line keeps its pack (and the size it was held at).
    function packAdoptLine(item, product, line) {
        var pk = (product.packs || []).find(function (k) { return k.id === Number(line.pack_unit_id); });
        item.pack_unit_id = Number(line.pack_unit_id);
        item.pack_factor = Number(line.pack_size || line.pack_factor || (pk && pk.factor) || 1);
        item.pack_name = line.unit_code || (pk && pk.name) || 'Pack';
    }

    function handlePosBarcodeScan(rawQuery) {
        var query = (rawQuery || '').trim().toLowerCase();
        if (!query) return false;

        // MEDICAL-COUNTER-1: a pack's own barcode sells that pack (the Box barcode = 1 Box).
        if (medicalCounter && medScanPack(query)) {
            medLastScan = Date.now();
            searchEl.value = '';
            searchEl.focus();
            renderProducts();
            return true;
        }
        // UNITS-PACKS F3: the same at the normal counter — the Carton barcode = 1 Carton, its pieces leave stock.
        if (counterPacks && packScanAdd(query)) {
            searchEl.value = '';
            searchEl.focus();
            renderProducts();
            return true;
        }

        var matched = null;
        var matchedVariant = null;

        for (var _i = 0; _i < products.length; _i++) {
            var _p = products[_i];

            // 1. Product-level barcodes
            if ((_p.barcodes || []).some(function (b) { return String(b).toLowerCase() === query; })) {
                matched = _p;
                matchedVariant = _p.variants && _p.variants.length ? _p.variants[0] : null;
                break;
            }

            // 2. Variant-level barcodes (picks the exact matching variant)
            for (var _j = 0; _j < (_p.variants || []).length; _j++) {
                var _v = _p.variants[_j];
                if ((_v.barcodes || []).some(function (b) { return String(b).toLowerCase() === query; })) {
                    matched = _p;
                    matchedVariant = _v;
                    break;
                }
            }
            if (matched) break;
        }

        if (matched) {
            medLastScan = Date.now();   // MEDICAL-COUNTER-1 (unused elsewhere)
            addToCart(matched, matchedVariant);
            searchEl.value = '';
            searchEl.focus();
            renderProducts();
            return true;
        }

        return false;
    }

    searchEl.addEventListener('input', function () {
        handlePosBarcodeScan(searchEl.value);
        renderProducts();
    });

    // Enter key: explicit trigger for scanners that send Enter as terminator
    searchEl.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            handlePosBarcodeScan(searchEl.value);
        }
    });

    /* mode tabs — CSS-locked when recalled; click → apply directly when unlocked */

    function applyModeTab(button, confirmed) {
        var mode     = button.dataset.modeTab;
        var branchId = branchEl ? branchEl.value : '{{ $selectedBranchId }}';
        var isDineIn = mode === 'dine_in';
        var currentMode = orderTypeEl ? orderTypeEl.value : '';

        if (mode === currentMode) return;

        var hasOrderState = cart.length > 0 || !!_currentHeldSaleId
            || !!document.getElementById('restaurant_table_session_id')?.value;
        if (hasOrderState && !confirmed) {
            Swal.fire({
                icon: 'warning',
                title: 'Start a fresh ' + button.textContent.trim() + ' order?',
                text: 'The current cart, recalled order, table, customer and payment details will be cleared.',
                showCancelButton: true,
                confirmButtonText: 'Start Fresh',
                confirmButtonColor: '#d4a72c',
            }).then(function (result) {
                if (result.isConfirmed) applyModeTab(button, true);
            });
            return;
        }

        clearCart();
        clearTableStateInputs();

        if (customerEl) customerEl.value = '';
        var customerName = document.getElementById('customer_name');
        var customerPhone = document.getElementById('customer_phone');
        if (customerName) customerName.value = '';
        if (customerPhone) customerPhone.value = '';
        if (deliveryChannelEl) deliveryChannelEl.value = '';
        if (deliveryRiderEl) deliveryRiderEl.value = '';
        if (deliveryAddressEl) deliveryAddressEl.value = '';
        { const dcEl = document.getElementById('delivery_charge_amount'); if (dcEl) dcEl.value = ''; }
        { const vEl = document.getElementById('vehicle_number'); if (vEl) vEl.value = ''; }
        { const wEl = document.getElementById('qs-waiter-select'); if (wEl) wEl.value = ''; }
        if (transactionRefEl) transactionRefEl.value = '';
        if (tenderedEl) tenderedEl.value = '0.00';

        // Switching mode de-selects any active table → hide its bar + reset the pay button.
        var sessionBar = document.getElementById('pos-session-bar');
        if (sessionBar) {
            sessionBar.style.display = isDineIn ? '' : 'none';
            sessionBar.classList.toggle('d-none', !isDineIn);
        }
        document.getElementById('pos-session-details')?.classList.add('d-none');
        document.getElementById('pos-session-actions')?.classList.add('d-none');
        setCompleteSaleLabel(false);
        updateRecalledBar();
        updateStartFreshLabel();

        // Hidden order_type drives checkout + the totals/service-charge quote.
        if (orderTypeEl) orderTypeEl.value = mode;
        updateDeliveryPanel();

        // Active tab highlight.
        document.querySelectorAll('[data-mode-tab]').forEach(function (b) { b.classList.remove('active'); });
        button.classList.add('active');

        // Table board is only relevant for dine-in.
        // Recompute service charge / totals for the new order type.
        if (typeof refreshServerTotals === 'function') { refreshServerTotals(); }

        // Keep ?mode= in the URL without reloading (shareable / refresh-safe).
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, '', buildPosUrl({ branch_id: branchId, mode: mode }));
        }
    }

    document.querySelectorAll('[data-mode-tab]').forEach(function (button) {
        button.addEventListener('click', function () { applyModeTab(button); });
    });

    /* parent category filter */

    document.querySelectorAll('[data-parent-category]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('[data-parent-category]').forEach(function (b) { b.classList.remove('active'); });
            btn.classList.add('active');

            selectedParentCategory = btn.dataset.parentCategory;
            selectedChildCategory  = '';

            const wrap  = document.getElementById('child-category-wrap');
            const strip = document.getElementById('child-category-strip');
            strip.innerHTML = '';

            const parent = categories.find(function (c) { return Number(c.id) === Number(selectedParentCategory); });
            selectedParentChildIds = parent && parent.children
                ? parent.children.map(function (ch) { return Number(ch.id); })
                : [];

            // EMPTY-DEAL-PILL-1: only children that actually hold something get a pill. The parent
            // pills are filtered server-side already; this strip used to render every child, so a
            // deal sub-category whose combos were retired left a tab that opened on "No products
            // found". If nothing survives the filter the whole strip stays hidden — a lone "All"
            // button that filters nothing is worse than no strip.
            const childrenWithContent = (parent && parent.children ? parent.children : [])
                .filter(function (ch) { return CATEGORY_HAS_CONTENT.indexOf(Number(ch.id)) !== -1; });

            if (childrenWithContent.length) {
                wrap.style.display = '';

                const allBtn     = document.createElement('button');
                allBtn.type      = 'button';
                allBtn.className = 'category-pill active';
                allBtn.textContent = 'All';
                allBtn.addEventListener('click', function () {
                    selectedChildCategory = '';
                    strip.querySelectorAll('.category-pill').forEach(function (b) { b.classList.remove('active'); });
                    allBtn.classList.add('active');
                    renderProducts();
                });
                strip.appendChild(allBtn);

                childrenWithContent.forEach(function (child) {
                    const childBtn     = document.createElement('button');
                    childBtn.type      = 'button';
                    childBtn.className = 'category-pill';
                    childBtn.textContent = child.name;
                    childBtn.addEventListener('click', function () {
                        selectedChildCategory = child.id;
                        strip.querySelectorAll('.category-pill').forEach(function (b) { b.classList.remove('active'); });
                        childBtn.classList.add('active');
                        renderProducts();
                    });
                    strip.appendChild(childBtn);
                });
            } else {
                wrap.style.display = 'none';
            }

            renderProducts();
        });
    });

    /* Floor tabs are handled by Table Workspace delegation above. */

    /* open table modal — populate table info */

    function selectWaiterChoice(waiterId) {
        var value = String(waiterId || '');
        var waiterSelect = document.getElementById('restaurant_waiter_id');
        if (waiterSelect) waiterSelect.value = value;
        document.querySelectorAll('[data-waiter-choice]').forEach(function (choice) {
            var selected = String(choice.dataset.waiterChoice) === value;
            choice.classList.toggle('is-selected', selected);
            choice.setAttribute('aria-selected', selected ? 'true' : 'false');
        });
    }

    document.querySelectorAll('[data-waiter-choice]').forEach(function (choice) {
        choice.addEventListener('click', function () {
            selectWaiterChoice(choice.dataset.waiterChoice);
        });
    });

    /* open table modal — AJAX submit (stay on POS, land on session) */

    document.getElementById('open-table-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const form    = this;
        const openBtn = document.getElementById('open-table-submit');
        if (buttonIsBusy(openBtn)) return;
        const errEl   = document.getElementById('open-table-error');
        if (errEl) errEl.remove();

        // SHIFT-POS-INTEGRATION-CLOSURE-1: bind the table to the POS-selected terminal's shift.
        const termHidden = document.getElementById('open-table-terminal-id');
        const termSel    = document.getElementById('terminal_id');
        if (termHidden) termHidden.value = termSel ? (termSel.value || '') : '';
        if (termHidden && !termHidden.value) {
            openBtn.insertAdjacentHTML('beforebegin', '<div id="open-table-error" class="alert alert-warning w-100 mb-2">Select a terminal (with an open shift) before opening a table.</div>');
            return;
        }

        setButtonBusy(openBtn, true, 'Opening table');

        fetch(form.action, {
            method:  'POST',
            headers: {
                'Accept':       'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}',
            },
            body: new FormData(form),
        })
        .then(function (res) {
            return res.json().then(function (data) { return { ok: res.ok, data: data }; });
        })
        .then(function (result) {
            if (result.ok && result.data.session_id) {
                // Close the modal and drop straight into the fresh session — no reload.
                closeTableWorkspace();
                setButtonBusy(openBtn, false);
                form.reset();

                clearCart();                 // fresh table → empty cart
                applyTableSession(result.data.session || {
                    id: result.data.session_id, branch_id: result.data.branch_id,
                });
                refreshTableBoard(result.data.session_id);
                toast('success', 'Table opened');
            } else {
                const errors  = result.data.errors || {};
                const message = Object.values(errors).flat().join(' ') || result.data.message || 'Failed to open table.';
                const div     = document.createElement('div');
                div.id        = 'open-table-error';
                div.className = 'alert alert-danger mt-2 mb-0';
                div.textContent = message;
                form.appendChild(div);
                setButtonBusy(openBtn, false);
            }
        })
        .catch(function () {
            setButtonBusy(openBtn, false);
            toast('error', 'Network error. Please try again.');
        });
    });

    /* calculator */

    document.querySelectorAll('[data-key]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const key = btn.dataset.key;
            if (key === 'C') { calcDisplay.value = ''; return; }
            if (key === '=') {
                try {
                    calcDisplay.value = Function('"use strict"; return (' + calcDisplay.value + ')')();
                } catch (e) {
                    calcDisplay.value = 'Error';
                }
                return;
            }
            calcDisplay.value += key;
        });
    });

    /* keyboard shortcuts (Ctrl+key) */

    function toggleCalculator() {
        const isHidden = calculatorPanel.style.display === 'none';
        calculatorPanel.style.display = isHidden ? '' : 'none';
        if (isHidden) { calcDisplay.focus(); }
    }

    document.getElementById('toggle-calc-btn').addEventListener('click', toggleCalculator);

    document.addEventListener('keydown', function (event) {
        if (!event.ctrlKey) return;
        if (event.key === 'f')     { event.preventDefault(); searchEl.focus(); }
        if (event.key === 'h')     { event.preventDefault(); submitHeldSale(); }
        if (event.key === 'l')     { event.preventDefault(); new bootstrap.Modal(heldSalesModalEl).show(); }
        if (event.key === 'p')     { event.preventDefault(); paymentMethodEl.focus(); }
        if (event.key === 'Enter') { event.preventDefault(); submitPaidSale(); }
        if (event.key === 'm')     { event.preventDefault(); toggleCalculator(); }
    });

    /* preload held sale (page-load recall via ?held_sale_id=) */

    // RECALL-HIDDEN-ITEM-1: the same rule when a bill is opened by its address (?held_sale_id=, e.g. the
    // website window's fallback). The page would otherwise keep this bill's number with half its items, so
    // after the message the cashier lands on a fresh POS.
    var _preloadMissing = (heldSale && heldSale.lines) ? heldBillMissingItems(heldSale.lines) : [];
    if (_preloadMissing.length) {
        { const el = document.querySelector('input[name="held_sale_id"]'); if (el) el.value = ''; }
        // REHEARSAL chunk 11: the runtime's own address (POS.route), never an app-URL literal in the shared view.
        showHeldBillNotOpened(heldSale.sale_no, _preloadMissing, function () { window.location.href = POS.route('posIndex'); });
    } else if (heldSale && heldSale.lines) {
        _currentHeldSaleId = heldSale.id;
        _currentHeldSaleNo = heldSale.sale_no || '';
        _currentHeldSaleIsDraft = !!heldSale.is_draft;   // POS-DRAFT-1
        var preloadedLineKeys = {};

        heldSale.lines.forEach(function (line) {
            const product = productForHeldLine(line);
            if (!product) return;

            const variant = (product.variants || []).find(function (v) { return Number(v.id) === Number(line.product_variant_id); });
            const modifiers = normalizeModifiers(line.modifiers || []);
            const lineKind = line.line_kind || 'standard';
            const key = (lineKind === 'combo_header' || lineKind === 'component')
                ? 'held-line:' + line.id
                : noteKey(cartKey(product, variant, modifiers, (medicalCounter || counterPacks) ? line.pack_unit_id : null), line.kitchen_note || null);
            const parentKey = line.parent_sales_order_line_id ? preloadedLineKeys[line.parent_sales_order_line_id] : '';
            // Honour the STORED price exactly (combo components are 0; a falsy-OR re-prices them).
            const unitPrice = (line.unit_price !== undefined && line.unit_price !== null)
                ? Number(line.unit_price)
                : productPrice(product, variant);
            // Combo header carries the bundle price + the combo name, and is never taxed.
            const lineProduct = (lineKind === 'combo_header')
                ? Object.assign({}, product, { is_taxable: false, tax_rate_percent: 0 })
                : product;
            const displayName = line.product_name || product.name;
            const parentHeader = parentKey ? cart.find(function (i) { return i.key === parentKey; }) : null;
            const comboCompQty = (lineKind === 'component' && parentHeader && Number(parentHeader.quantity) > 0)
                ? Number(line.quantity) / Number(parentHeader.quantity)
                : undefined;

            cart.push({
                key:                key,
                client_line_key:    key,
                parent_key:         parentKey,
                parent_client_line_key: parentKey,
                line_kind:          lineKind,
                combo_id:           line.combo_id || '',
                combo_component_qty: comboCompQty,
                product_id:         product.id,
                product_variant_id: variant ? variant.id : null,
                name:               displayName,
                product_name:       displayName,
                variant_name:       variant ? variant.name : null,
                unit_code:          line.unit_code || product.unit_code || '',
                quantity:           Number(line.quantity || 1),
                unit_price:         unitPrice,
                base_unit_price:    Math.max(unitPrice - modifierPriceDelta(modifiers), 0),
                modifiers:          modifiers,
                kitchen_note:       line.kitchen_note || null,   // ITEM-NOTE-1
                discount_amount:    Number(line.discount_amount || 0),
                tax_amount:         Number(line.tax_amount || 0),
                product:            lineProduct,
                variant:            variant || null,
                _dbLineId:          line.id || null,
                kot_sent:           !!line.kot_sent,
                kot_sent_quantity:  Number(line.kot_sent_quantity || 0),
                // UNITS-PACKS F2: a line typed as "250 g" comes back saying 250 g.
                entered_quantity:   line.entered_unit_code ? Number(line.entered_quantity) : null,
                entered_unit_code:  line.entered_unit_code || null,
                entered_label:      line.entered_unit_code ? enteredLabel(product, line.entered_unit_code) : null,
            });
            if (medicalCounter) medAdoptLine(cart[cart.length - 1], product, variant, line);   // MEDICAL-COUNTER-1
            else if (counterPacks && line.pack_unit_id) packAdoptLine(cart[cart.length - 1], product, line);   // UNITS-PACKS F3
            preloadedLineKeys[line.id] = key;
        });
    }

    /* preload: also track last sale for reprint if page-loaded with held sale */
    if (heldSale) {
        rememberLastSale(heldSale.id, heldSale.sale_no || '');
    }

    /* initial render */
    renderProducts();
    renderCart();
    updateSplitBillBtn();
    updateRecalledBar();
    updateStartFreshLabel();
    if (_currentHeldSaleId) lockOrderControls();

    // ONLINE-ORDERING-1: the website-orders inbox (its own script block) reuses the POS's OWN KOT-after-Hold,
    // cancel and toast — so a website order is held, printed and cancelled exactly like a counter order.
    window.posWebBridge = { handleKotAfterSale: handleKotAfterSale, cancelHeldSaleFromModal: cancelHeldSaleFromModal, toast: toast, recallHeldSale: recallHeldSale };
});
</script>
{{-- CANONICAL MERGE (D8): same include rule as the bell slot (capability websiteOrders); the partial's own JS stops when the
     runtime offers no websiteOrders route, so the Branch Server never polls a Cloud endpoint. --}}
@if($websiteOrdersSlot ?? false)
    @include('tenant.pos.partials.website-orders')
@endif

{{-- CUSTOMER-UX-2: one-box customer flow (search → attach, or type-and-add) + chip + charge defaults --}}
<script>
(function () {
    'use strict';
    const $id = function (id) { return document.getElementById(id); };
    const esc = function (s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c];
        });
    };
    const CSRF = '{{ csrf_token() }}';
    /** Local notifier — toast() lives inside another script block scope and is unreachable here. */
    const notify = function (icon, title) {
        if (typeof Swal !== "undefined") { Swal.mixin({ toast: true, position: "top-end", showConfirmButton: false, timer: 2500 }).fire({ icon: icon, title: title }); }
    };

    let searchTimer = null;
    let selectedCustomer = null;
    let lastResults = [];

    const isPhoneLike = function (value) { return /^[0-9+\-\s()]{3,}$/.test(value.trim()); };
    const isDelivery = function () { return (($id('order_type') || {}).value === 'delivery'); };

    /* ── chip ─────────────────────────────────────────────────────────── */
    function renderChip() {
        const chip = $id('pos-customer-chip');
        if (!chip) return;
        const name = ($id('customer_name') || {}).value || '';
        const phone = ($id('customer_phone') || {}).value || '';
        const address = ($id('delivery_address') || {}).value || '';
        if (!name && !(($id('customer_id') || {}).value)) { chip.classList.add('d-none'); return; }
        $id('chip-cust-name').textContent = name || 'Customer';
        $id('chip-cust-phone').textContent = phone ? '· ' + phone : '';
        const addrEl = $id('chip-cust-address');
        if (address && isDelivery()) {
            addrEl.textContent = '· ' + address;
            addrEl.classList.remove('d-none');
        } else {
            addrEl.classList.add('d-none');
        }
        chip.classList.remove('d-none');
    }
    // TABLE-RESERVATION-2b: applyTableSession() lives outside this IIFE — let it repaint the chip
    // after pre-attaching a reserved table's carried-over customer on an in-page open.
    window.posRenderCustomerChip = renderChip;

    const clearBtn = $id('chip-cust-clear');
    if (clearBtn) clearBtn.addEventListener('click', function () {
        ['customer_id', 'customer_name', 'customer_phone', 'delivery_address'].forEach(function (id) { const el = $id(id); if (el) el.value = ''; });
        renderChip();
    });

    /* ── attach ───────────────────────────────────────────────────────── */
    function attach(customer, address) {
        if ($id('customer_id')) $id('customer_id').value = customer.id || '';
        if ($id('customer_name')) $id('customer_name').value = customer.name || '';
        if ($id('customer_phone')) $id('customer_phone').value = customer.phone || '';
        const addrEl = $id('delivery_address');
        if (addrEl) addrEl.value = address || '';
        renderChip();
        const modalEl = $id('customerModal');
        const modal = window.bootstrap && bootstrap.Modal.getInstance(modalEl);
        if (modal) modal.hide();
        notify('success', 'Customer attached: ' + (customer.name || customer.phone || ''));
    }

    /** Addresses of a customer, with the legacy single-address field as a fallback entry. */
    function addressesOf(customer) {
        const list = (customer.addresses || []).slice();
        if (!list.length && customer.legacy_address) {
            list.push({ id: 'legacy', label: null, address: customer.legacy_address, is_default: true });
        }
        return list;
    }

    /**
     * Non-delivery: one click attaches, the address is irrelevant.
     * Delivery: ALWAYS open the address panel — the rider needs an address, and the cashier must
     * be able to pick a saved one OR add a new one for an existing customer (a regular ordering
     * to a different place). The usual one is preselected, so it is still Enter-to-confirm.
     */
    function chooseCustomer(customer) {
        const addresses = addressesOf(customer);
        if (!isDelivery()) {
            attach(customer, addresses.length ? addresses[0].address : '');
            return;
        }
        selectedCustomer = customer;
        $id('sel-cust-name').textContent = customer.name || '';
        $id('sel-cust-phone').textContent = customer.phone || '';
        $id('cust-quick-add').classList.add('d-none');
        $id('cust-selected-panel').classList.remove('d-none');
        renderAddresses();
        // Saving a new address for an existing customer is the common case for a regular
        // ordering somewhere different — put the cursor where the cashier will type.
        const newAddr = $id('new-addr-text');
        if (newAddr && addressesOf(customer).length === 0) { newAddr.focus(); }
    }

    function renderAddresses() {
        const list = $id('cust-address-list');
        if (!list || !selectedCustomer) return;
        const addresses = addressesOf(selectedCustomer);
        list.innerHTML = addresses.length
            ? ''
            : '<div class="text-muted small mb-1">No saved address yet — add one below.</div>';
        addresses.forEach(function (a, idx) {
            const wrap = document.createElement('div');
            wrap.className = 'form-check';
            wrap.innerHTML = '<input class="form-check-input" type="radio" name="cust-addr-pick" id="addr-' + esc(String(a.id)) + '" value="' + esc(a.address) + '"' + (a.is_default || idx === 0 ? ' checked' : '') + '>'
                + '<label class="form-check-label small" for="addr-' + esc(String(a.id)) + '">'
                + (a.label ? '<strong>' + esc(a.label) + ':</strong> ' : '') + esc(a.address)
                + (a.is_default ? ' <span class="badge bg-secondary">default</span>' : '') + '</label>';
            list.appendChild(wrap);
        });
    }

    const attachBtn = $id('cust-attach-btn');
    if (attachBtn) attachBtn.addEventListener('click', function () {
        if (!selectedCustomer) return;
        const picked = document.querySelector('input[name="cust-addr-pick"]:checked');
        attach(selectedCustomer, picked ? picked.value : '');
    });

    const saveAddrBtn = $id('new-addr-save');
    if (saveAddrBtn) saveAddrBtn.addEventListener('click', function () {
        if (buttonIsBusy(saveAddrBtn)) return;
        if (!selectedCustomer || selectedCustomer.id == null) return;
        const address = ($id('new-addr-text') || {}).value || '';
        if (!address.trim()) return;
        const body = {
            label: ($id('new-addr-label') || {}).value || '',
            address: address.trim(),
        };
        setButtonBusy(saveAddrBtn, true, 'Saving address');
        POS.api('customerAddressStore', { customer: selectedCustomer.id }, { method: 'POST', body: body })
        // an HTTP refusal resolves to its body (no `ok`) exactly like before; only a network failure reaches .catch
        .catch(function (e) { if (e && (e.status || e.capabilityOff)) return e.body; throw e; })
        .then(function (data) {
            // W-G3 (E3): capability off (customerAddressCreate, Edge) → the disabled button's hint, not the generic failure.
            if (data && data.capabilityOff) { notify('error', POS.hintText('customerAddressCreate')); return; }
            if (!data || !data.ok) return;
            selectedCustomer.addresses = (selectedCustomer.addresses || []).concat([data.address]);
            ['new-addr-label', 'new-addr-text'].forEach(function (id) { const el = $id(id); if (el) el.value = ''; });
            renderAddresses();
            // the address just typed is the one this order goes to — select it straight away
            const justAdded = document.querySelector('#addr-' + CSS.escape(String(data.address.id)));
            if (justAdded) justAdded.checked = true;

            // ADDRESS-ATTACH-1: sirf select kar dena kaafi nahi tha — order ka apna khaana
            // (#delivery_address) khali reh jata tha, aur wo tab bharta tha jab cashier "Attach to
            // Order" bhi daba de. Screen teen taraf se keh rahi hoti thi ke kaam ho gaya ("Address
            // saved", tick, aur customer ka chip pehle se juda) — is liye kisi ko shak hi nahi
            // hota tha. Owner ke apne orders: address HOLD se 11 second pehle save hua, phir bhi
            // us held order par nahi tha; baad me attach dabate hi paid bill par aa gaya.
            //
            // Delivery ki shart lazmi hai: non-delivery order par address bharna un chaar hifazaton
            // ko tor deta hai jo naya order / recall / type-switch / chip-clear par ise saaf rakhti
            // hain. Modal band NAHI karte — cashier shayad rider ya kuch aur bhi chunna chahe.
            if (isDelivery()) {
                const orderAddr = $id('delivery_address');
                if (orderAddr) { orderAddr.value = data.address.address || ''; }
                renderChip();
            }
            notify('success', 'Address saved');
        })
        .catch(function () { notify('error', 'Could not save the address.'); })
        .finally(function () { setButtonBusy(saveAddrBtn, false); });
    });
    // Enter in the address box saves it (no reaching for the mouse)
    ['new-addr-text', 'new-addr-label'].forEach(function (id) {
        const el = $id(id);
        if (el) el.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); saveAddrBtn && saveAddrBtn.click(); }
        });
    });

    /* ── search (one box, phone or name) ──────────────────────────────── */
    function showQuickAdd(term) {
        const wrap = $id('cust-quick-add');
        if (!wrap) return;
        const phoneEl = $id('qa-phone');
        const nameEl = $id('qa-name');
        // Whatever was typed lands in the right field, so nothing is retyped.
        if (isPhoneLike(term)) {
            if (phoneEl) phoneEl.value = term.trim();
            if (nameEl && !nameEl.value) nameEl.value = '';
        } else {
            if (nameEl) nameEl.value = term.trim();
        }
        const addrWrap = $id('qa-address-wrap');
        if (addrWrap) addrWrap.classList.toggle('d-none', !isDelivery());
        wrap.classList.remove('d-none');
        $id('cust-selected-panel').classList.add('d-none');
    }

    function runSearch(q) {
        fetch(POS.route('customerSearch') + '?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                const box = $id('cust-search-results');
                if (!box) return;
                lastResults = (data && data.customers) || [];
                box.innerHTML = '';
                lastResults.forEach(function (c) {
                    const addresses = addressesOf(c);
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'list-group-item list-group-item-action py-2';
                    btn.innerHTML = '<strong>' + esc(c.name || '(no name)') + '</strong>'
                        + (c.phone ? ' <span class="text-muted">· ' + esc(c.phone) + '</span>' : '')
                        + (addresses.length ? '<div class="small text-muted text-truncate">' + esc(addresses[0].address) + (addresses.length > 1 ? ' (+' + (addresses.length - 1) + ' more)' : '') + '</div>' : '');
                    btn.addEventListener('click', function () { chooseCustomer(c); });
                    box.appendChild(btn);
                });

                const term = q.trim();
                if (!term) {
                    $id('cust-quick-add').classList.add('d-none');
                    if (!lastResults.length) {
                        box.innerHTML = '<div class="list-group-item text-muted small">Start typing a phone number or name…</div>';
                    }
                    return;
                }
                // An exact phone/name match means "this is the customer" — no quick-add prompt.
                const exact = lastResults.some(function (c) {
                    return (c.phone || '').replace(/\D/g, '') === term.replace(/\D/g, '')
                        || (c.name || '').toLowerCase() === term.toLowerCase();
                });
                if (exact) {
                    $id('cust-quick-add').classList.add('d-none');
                } else {
                    showQuickAdd(term);
                }
            })
            .catch(function () {});
    }

    const searchInput = $id('cust-search-input');
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            clearTimeout(searchTimer);
            const q = this.value.trim();
            searchTimer = setTimeout(function () { runSearch(q); }, 250);
        });
        // Enter: exactly one match → attach it; otherwise jump straight into the quick-add.
        searchInput.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter') return;
            e.preventDefault();
            if (lastResults.length === 1) { chooseCustomer(lastResults[0]); return; }
            const term = this.value.trim();
            if (!term) return;
            showQuickAdd(term);
            const nameEl = $id('qa-name');
            if (nameEl && !nameEl.value) { nameEl.focus(); } else { quickSave(); }
        });
    }

    /* ── quick add: create AND attach in one action ───────────────────── */
    function quickSave() {
        const btn = $id('qa-save');
        if (buttonIsBusy(btn)) return;
        const err = $id('qa-error');
        const name = ($id('qa-name') || {}).value.trim();
        const phone = ($id('qa-phone') || {}).value.trim();
        if (!name && !phone) { if (err) err.textContent = 'Enter a name or a phone number.'; return; }
        if (err) err.textContent = '';

        const body = {
            name: name || phone,          // a phone-only walk-in still gets a label
            phone: phone,
            address: ($id('qa-address') || {}).value || '',
        };
        setButtonBusy(btn, true, 'Saving customer');

        POS.api('customerQuickStore', {}, { method: 'POST', body: body })
            .then(function (j) { return { ok: true, json: j }; },
                  function (e) { if (e && (e.status || e.capabilityOff)) return { ok: false, json: e.body || {} }; throw e; })
            .then(function (res) {
                if (!res.ok || !res.json.ok) {
                    // W-G3 (E3): capability off (customerCreate, Edge) → the SAME hint the disabled button carries, not the
                    // generic failure text. Online never takes this branch (the route is always on).
                    if (res.json && res.json.capabilityOff) {
                        if (err) err.textContent = POS.hintText('customerCreate');
                        return;
                    }
                    if (err) err.textContent = (res.json && res.json.message) || 'Could not save the customer.';
                    return;
                }
                const c = res.json.customer;
                if (res.json.reused) notify('info', 'Existing customer matched on this phone number');
                const customer = {
                    id: c.id, name: c.name, phone: c.phone,
                    addresses: (c.addresses || []).map(function (a) { return { id: a.id, label: a.label, address: a.address, is_default: !!a.is_default }; }),
                    legacy_address: null,
                };
                const addresses = addressesOf(customer);
                attach(customer, addresses.length ? addresses[0].address : (($id('qa-address') || {}).value || ''));
                ['qa-name', 'qa-phone', 'qa-address'].forEach(function (id) { const el = $id(id); if (el) el.value = ''; });
            })
            .catch(function () {
                if (err) err.textContent = 'Could not save the customer.';
            })
            .finally(function () { setButtonBusy(btn, false); });
    }

    const qaSave = $id('qa-save');
    if (qaSave) qaSave.addEventListener('click', quickSave);
    ['qa-name', 'qa-phone', 'qa-address'].forEach(function (id) {
        const el = $id(id);
        if (el) el.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); quickSave(); } });
    });

    /* ── branch delivery-charge default + lock ────────────────────────── */
    function applyDeliveryChargeDefaults() {
        const branchSel = $id('branch_id');
        const dcEl = $id('delivery_charge_amount');
        if (!branchSel || !dcEl) return;
        const opt = branchSel.selectedOptions[0];
        if (!opt) return;
        const def = parseFloat(opt.dataset.deliveryCharge || '0') || 0;
        const locked = opt.dataset.chargeLocked === '1';
        const delivery = isDelivery();
        if (locked) {
            dcEl.value = delivery && def > 0 ? def : (delivery ? '0' : '');
            dcEl.readOnly = true;
            dcEl.title = 'Delivery charge is locked at the branch default (' + def.toFixed(2) + '). Change it in Branch settings.';
        } else {
            dcEl.readOnly = false;
            dcEl.title = '';
            if (delivery && !dcEl.value && def > 0) dcEl.value = def;
        }
        if (typeof dcEl.dispatchEvent === 'function') dcEl.dispatchEvent(new Event('input', { bubbles: true }));
    }

    const branchSel = $id('branch_id');
    if (branchSel) branchSel.addEventListener('change', applyDeliveryChargeDefaults);

    /* ── context bar summary (branch · terminal, Change modal) ────────── */
    function updateContextSummary() {
        const b = $id('branch_id');
        const t = $id('terminal_id');
        const bn = $id('ctx-branch-name');
        const tn = $id('ctx-terminal-name');
        if (bn && b) bn.textContent = b.selectedOptions[0] ? b.selectedOptions[0].textContent.trim() : '—';
        if (tn && t) tn.textContent = t.value && t.selectedOptions[0]
            ? t.selectedOptions[0].textContent.trim().split('—')[0].trim()
            : 'No terminal';
    }
    ['branch_id', 'terminal_id'].forEach(function (id) {
        const el = $id(id);
        if (el) el.addEventListener('change', updateContextSummary);
    });
    // Also called when the page picks the terminal by itself (autoSelectTerminal), whichever runs first.
    window.__posUpdateContext = updateContextSummary;
    updateContextSummary();
    // PHASE 3 (E) — root cause of "No terminal" beside a selected terminal on BOTH runtimes: this block runs while the
    // document is still parsing, but the terminal is auto-selected (autoSelectTerminal → terminalEl.value = …, no 'change'
    // event) inside the first block's DOMContentLoaded callback, which fires LATER. That callback was registered first, so
    // a DOMContentLoaded hook registered here runs after it and reads the selected terminal. Same element, text only.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', updateContextSummary);
    }

    /* modal opens: clean slate, focused on the one box */
    const modalEl = $id('customerModal');
    if (modalEl) modalEl.addEventListener('shown.bs.modal', function () {
        selectedCustomer = null;
        lastResults = [];
        $id('cust-quick-add').classList.add('d-none');
        $id('cust-selected-panel').classList.add('d-none');
        ['qa-name', 'qa-phone', 'qa-address', 'new-addr-label', 'new-addr-text'].forEach(function (id) { const el = $id(id); if (el) el.value = ''; });
        if (searchInput) { searchInput.value = ''; searchInput.focus(); }
        runSearch('');
    });

    renderChip();
    applyDeliveryChargeDefaults();
    window.posRenderCustomerChip = renderChip;
})();</script>

@endsection
