@extends('layouts.app')

@section('title', 'General Ledger')

{{-- GL-REVERSAL-COLOUR-1 (8 Dec): strong colours, a thick bar on the left and a badge,
     so the row still reads on a black and white print. --}}
@push('styles')
<style>
    .gl-table tr.gl-reversal > td { background-color: #fecaca !important; color: #7f1d1d !important; }
    .gl-table tr.gl-reversed > td { color: #78350f !important; }
    .gl-table tr.gl-reversal > td .text-muted { color: #991b1b !important; }
    .gl-table tr.gl-reversed > td .text-muted { color: #92400e !important; }
    .gl-table tr.gl-reversal > td:first-child { border-left: 6px solid #dc2626; }
    .gl-table tr.gl-reversal > td.gl-amt { color: #b91c1c !important; font-weight: 700; }
    .gl-table tr.gl-reversed > td { background-color: #fde68a !important; }
    .gl-table tr.gl-reversed > td:first-child { border-left: 6px solid #d97706; }
    .gl-table tr.gl-reversed > td.gl-amt { color: #92400e !important; font-weight: 700; }
    .gl-table tr.gl-reversal > td, .gl-table tr.gl-reversed > td,
    .gl-legend, .gl-swatch, .gl-badge-amber { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .gl-legend { background: #f9fafb; font-size: 13px; }
    .gl-swatch { display: inline-block; width: 28px; height: 18px; border-radius: 3px; flex: 0 0 auto; margin-top: 2px; }
    .gl-swatch-reversal { background: #fecaca; border-left: 6px solid #dc2626; }
    .gl-swatch-reversed { background: #fde68a; border-left: 6px solid #d97706; }
    .gl-text-amber { color: #92400e; }
    .gl-badge-amber { background-color: #d97706; color: #fff; }
</style>
@endpush

@section('content')

@if($eventNotFound ?? false)
    {{-- Said out loud, because an empty table looks exactly like a filter that worked. --}}
    <div class="alert alert-warning">No event matching <strong>{{ $filters['event_no'] }}</strong> found.</div>
@endif

        <div class="page-header">
            <div class="page-title">
                <h4>General Ledger</h4>
                <h6>{{ $account ? $account->code . ' — ' . $account->name : 'Posted journal lines' }}</h6>
            </div>
            <div class="page-btn">
                <form method="GET" class="d-inline">
                    @foreach($filters as $k => $val)
                        @if(is_array($val))
                            @foreach($val as $item)
                                @if($item !== null && $item !== '')<input type="hidden" name="{{ $k }}[]" value="{{ $item }}">@endif
                            @endforeach
                        @elseif($val !== null && $val !== '')
                            <input type="hidden" name="{{ $k }}" value="{{ $val }}">
                        @endif
                    @endforeach
                    <button type="submit" name="export_csv" value="1" class="btn btn-outline-success btn-sm"><i class="ti ti-download me-1"></i>CSV</button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-body">
                <form method="GET" class="row g-2 align-items-end">
                    <div class="col-sm-4">
                        <label class="form-label mb-1">Account</label>
                        <select name="account_id" class="form-select">
                            <option value="">All accounts</option>
                            @foreach($accounts as $a)
                                <option value="{{ $a->id }}" {{ (string)($filters['account_id'] ?? '') === (string)$a->id ? 'selected' : '' }}>{{ $a->code }} — {{ $a->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @include('tenant.finance.partials.branch-multiselect', ['branches' => $branches, 'selectedBranchIds' => $selectedBranchIds])
                    <div class="col-sm-2">
                        <label class="form-label mb-1">From</label>
                        <input type="date" name="date_from" class="form-control" value="{{ $filters['date_from'] ?? '' }}">
                    </div>
                    <div class="col-sm-2">
                        <label class="form-label mb-1">To</label>
                        <input type="date" name="date_to" class="form-control" value="{{ $filters['date_to'] ?? '' }}">
                    </div>
                    {{-- JOURNAL-EVENT-REF-1: full or partial event number (owner's call, 2026-10-04). --}}
                    <div class="col-sm-2">
                        <label class="form-label mb-1">Event #</label>
                        <input type="text" name="event_no" class="form-control"
                               placeholder="EV-…" value="{{ $filters['event_no'] ?? '' }}">
                        <div class="form-text">Full or part of the number.</div>
                    </div>
                    <div class="col-sm-1">
                        <button type="submit" class="btn btn-primary w-100">Go</button>
                    </div>
                </form>
                @unless($showRunning)
                    <small class="text-muted d-block mt-2"><i class="ti ti-info-circle me-1"></i>Select a single account to see a running balance.</small>
                @endunless
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-body p-0">
                {{-- BUG-055 FIX: show truncation warning when results exceed the 5,000 row limit --}}
                @if(!empty($lines->truncated) && $lines->truncated)
                <div class="alert alert-warning rounded-0 mb-0 border-0 border-bottom">
                    <i class="ti ti-alert-triangle me-1"></i>
                    <strong>Results truncated:</strong> showing {{ number_format($lines->returned_count) }} of
                    {{ number_format($lines->total_count) }} lines. Narrow the date range or filter by a specific
                    account to see all entries, or use the CSV export which includes all matching rows.
                </div>
                @endif
                {{-- GL-REVERSAL-COLOUR-1 (8 Dec) — malik: reversal ki satrein baqi satron jaisi
                     lagti thin. Ab laal = ulti (cancel karne wali) entry, peeli = asal entry jo
                     cancel ho chuki. Rangon ka matlab upar hi likha hai, aur ginti bhi. --}}
                @php
                    $reversalCount = 0;
                    $reversedCount = 0;
                    foreach ($lines as $glLine) {
                        if ($glLine->journalEntry?->is_reversal) {
                            $reversalCount++;
                        } elseif (isset($reversedIds[$glLine->journal_entry_id])) {
                            $reversedCount++;
                        }
                    }
                @endphp
                <div class="gl-legend d-flex flex-wrap align-items-start gap-3 px-3 py-2 border-bottom" id="gl-legend">
                    <div class="d-flex align-items-start gap-2">
                        <span class="gl-swatch gl-swatch-reversal" aria-hidden="true"></span>
                        <div>
                            <strong class="text-danger">Red row = Reversal</strong> — the entry that cancels a wrong entry.
                            <div class="fs-12 text-muted">Laal satar: ghalat entry ko cancel karne wali ulti entry.</div>
                        </div>
                    </div>
                    <div class="d-flex align-items-start gap-2">
                        <span class="gl-swatch gl-swatch-reversed" aria-hidden="true"></span>
                        <div>
                            <strong class="gl-text-amber">Amber row = Reversed</strong> — the original wrong entry, cancelled by a red row.
                            <div class="fs-12 text-muted">Peeli satar: asal ghalat entry, jo laal entry ne cancel kar di.</div>
                        </div>
                    </div>
                    <div>
                        A red row and its amber row together come to <strong>zero</strong>.
                        <div class="fs-12 text-muted">Laal aur peeli mil kar zero — hisaab par koi asar nahi.</div>
                    </div>
                    <div class="ms-auto text-nowrap fs-12" id="gl-legend-counts">
                        On this page: <span class="badge bg-danger">{{ $reversalCount }} red</span>
                        <span class="badge gl-badge-amber">{{ $reversedCount }} amber</span>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 gl-table">
                        <caption class="visually-hidden">General ledger lines</caption>
                        <thead class="table-light">
                            <tr>
                                <th scope="col">Date</th>
                                <th scope="col">Entry #</th>
                                <th scope="col">Account</th>
                                <th scope="col">Description</th>
                                <th scope="col">Branch</th>
                                <th scope="col" class="text-end">Debit</th>
                                <th scope="col" class="text-end">Credit</th>
                                @if($showRunning)<th scope="col" class="text-end">Balance</th>@endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($lines as $line)
                            @php
                                $glKind = $line->journalEntry?->is_reversal ? 'reversal'
                                    : (isset($reversedIds[$line->journal_entry_id]) ? 'reversed' : null);
                            @endphp
                            <tr @if($glKind) class="gl-{{ $glKind }}" @endif>
                                <td>{{ optional($line->journalEntry->entry_date)->format('Y-m-d') }}</td>
                                <td class="text-nowrap">
                                    <a href="{{ url('/finance/journal-entries/' . $line->journal_entry_id) }}">{{ $line->journalEntry->entry_no ?? '' }}</a>
                                    @if($glKind === 'reversal')
                                        <span class="badge bg-danger ms-1" title="This entry cancels a wrong entry.">Reversal</span>
                                    @elseif($glKind === 'reversed')
                                        <span class="badge gl-badge-amber ms-1" title="This entry was cancelled by a Reversal entry.">Reversed</span>
                                    @endif
                                </td>
                                <td class="text-muted">{{ $line->account->code ?? '' }} — {{ $line->account->name ?? '' }}</td>
                                <td class="text-muted">
                                    {{ $line->description }}
                                    {{-- JOURNAL-EVENT-REF-1: same event + customer the JE screens show, from the
                                         same resolver, so the two screens can never disagree. --}}
                                    @if($ev = ($eventFor[$line->journal_entry_id] ?? null))
                                        <div class="small">
                                            @can('tenant.catering.events.show')
                                                <a href="{{ url('/catering/events/' . $ev['event_id']) }}">{{ $ev['event_no'] }}</a>
                                            @else
                                                {{ $ev['event_no'] }}
                                            @endcan
                                            @if($ev['customer_name'])
                                                <span class="text-muted">· {{ $ev['customer_name'] }}</span>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td class="text-muted">{{ $line->branch->name ?? '—' }}</td>
                                <td class="text-end gl-amt">{{ (float) $line->debit > 0 ? number_format((float) $line->debit, 2) : '' }}</td>
                                <td class="text-end gl-amt">{{ (float) $line->credit > 0 ? number_format((float) $line->credit, 2) : '' }}</td>
                                @if($showRunning)<td class="text-end fw-semibold">{{ number_format((float) $line->running, 2) }}</td>@endif
                            </tr>
                            @empty
                            <tr><td colspan="{{ $showRunning ? 8 : 7 }}" class="text-center text-muted py-4">No ledger activity for these filters.</td></tr>
                            @endforelse
                        </tbody>
                        {{-- GL-TOTALS-1: what the filters add up to — all matching lines, even past the 5,000 shown. --}}
                        @if($lines->count())
                        <tfoot class="table-light fw-semibold">
                            <tr>
                                <td colspan="5" class="text-end">
                                    Total
                                    @if(!empty($lines->truncated))<span class="text-muted small fw-normal">(all {{ number_format($lines->total_count) }} lines)</span>@endif
                                </td>
                                <td class="text-end" id="gl-total-debit">{{ number_format((float) $lines->total_debit, 2) }}</td>
                                <td class="text-end" id="gl-total-credit">{{ number_format((float) $lines->total_credit, 2) }}</td>
                                @if($showRunning)<td class="text-end" id="gl-closing">{{ empty($lines->truncated) ? number_format((float) $lines->last()->running, 2) : '' }}</td>@endif
                            </tr>
                            @unless($showRunning)
                            <tr class="small">
                                <td colspan="5" class="text-end text-muted fw-normal">Difference (Debit − Credit)</td>
                                <td colspan="2" class="text-end" id="gl-difference">{{ number_format((float) $lines->total_debit - (float) $lines->total_credit, 2) }}</td>
                            </tr>
                            @endunless
                        </tfoot>
                        @endif
                    </table>
                </div>
            </div>
        </div>
@endsection
