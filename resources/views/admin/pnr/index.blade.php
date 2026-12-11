@extends('layouts.master')

@php
    use App\Services\Pnr\PnrTracker;
    use App\Models\DailySaleTicket;
    $isPaginated = $tickets instanceof \Illuminate\Contracts\Pagination\Paginator;
    $cards = [
        PnrTracker::PASSED   => ['⛔', 'TTL passed'],
        PnrTracker::URGENT   => ['🔴', 'Urgent'],
        PnrTracker::DUE      => ['🟠', 'Due soon'],
        PnrTracker::UPCOMING => ['🟡', 'Upcoming'],
        PnrTracker::ON_HOLD  => ['🟢', 'On hold'],
    ];
    $h = function ($v) { $v = (float) $v; return ($v == floor($v) ? (int) $v : $v) . 'h'; };
@endphp

@section('title', 'PNR Tracker')

@section('style')
<style>
    .pnr-page { --passed:#7f1d1d; --passed-bg:#fde2e2; --urgent:#b91c1c; --urgent-bg:#fef2f2; --due:#c2410c; --due-bg:#fff7ed;
        --upcoming:#a16207; --upcoming-bg:#fefce8; --on-hold:#15803d; --on-hold-bg:#f0fdf4; --ticketed:#047857; --ticketed-bg:#ecfdf5;
        --closed:#6b7280; --closed-bg:#f3f4f6; }
    .pnr-head h4 { font-weight: 700; }
    .pnr-help { color:#6b7280; font-size:13px; }
    .pnr-cards { display:grid; grid-template-columns:repeat(auto-fit, minmax(130px, 1fr)); gap:10px; margin-bottom:14px; }
    .pnr-card { background:#fff; border:2px solid #e5e7eb; border-radius:12px; padding:10px 14px; cursor:pointer; user-select:none; transition:border-color .15s, transform .15s; }
    .pnr-card:hover { transform:translateY(-1px); }
    .pnr-card .n { font-size:26px; font-weight:700; line-height:1.1; }
    .pnr-card .l { font-size:12.5px; font-weight:600; color:#4b5563; }
    .pnr-card.active { border-color:currentColor; box-shadow:0 0 0 3px rgba(37,99,235,.12); }
    .pnr-card[data-filter="passed"] { color:var(--passed); } .pnr-card[data-filter="urgent"] { color:var(--urgent); }
    .pnr-card[data-filter="due"] { color:var(--due); } .pnr-card[data-filter="upcoming"] { color:var(--upcoming); }
    .pnr-card[data-filter="on_hold"] { color:var(--on-hold); } .pnr-card.ticketed { color:var(--ticketed); }
    a.pnr-card, a.pnr-card:hover, a.pnr-card:focus { display:block; text-decoration:none; }
    /* the theme makes every link in an .alert white, unreadable on these light notes */
    .pnr-page .alert a:not(.btn) { color:inherit; font-weight:700; text-decoration:underline; }
    .pnr-page .alert a.btn { text-decoration:none; }
    .pnr-card.zero .n { opacity:.35; }

    .pnr-table { margin:0; }
    .pnr-table th { font-size:12px; text-transform:uppercase; letter-spacing:.3px; color:#6b7280; border-top:0; white-space:nowrap; }
    .pnr-table td { vertical-align:middle; }
    .pnr-table tr > td:first-child { border-left:5px solid transparent; }
    .pnr-pnr { font-family:ui-monospace, Menlo, Consolas, monospace; font-weight:700; font-size:15px; letter-spacing:.5px; }
    .pnr-sub { font-size:12px; color:#6b7280; }
    .lvl-badge { display:inline-block; padding:3px 9px; border-radius:999px; font-weight:700; font-size:12px; white-space:nowrap; }
    .countdown { display:block; font-weight:700; font-size:14px; margin-top:2px; white-space:nowrap; }
    @foreach(['passed','urgent','due','upcoming','on-hold','ticketed','closed'] as $c)
    tr.lvl-{{ $c }} > td { background:var(--{{ $c }}-bg); } tr.lvl-{{ $c }} > td:first-child { border-left-color:var(--{{ $c }}); }
    tr.lvl-{{ $c }} .lvl-badge { background:var(--{{ $c }}); color:#fff; } tr.lvl-{{ $c }} .countdown { color:var(--{{ $c }}); }
    @endforeach
    tr.lvl-upcoming .lvl-badge { color:#422006; background:#facc15; }
    .pnr-actions { white-space:nowrap; text-align:right; }
    .pnr-actions .btn { padding:4px 10px; font-size:13px; }
    .btn-ticketed { background:#059669; border-color:#059669; color:#fff; }
    .btn-ticketed:hover { background:#047857; color:#fff; }
    .pnr-empty { padding:40px 16px; text-align:center; color:#6b7280; }

    .ttl-group .ttl-native { position:absolute; width:1px; height:1px; opacity:0; pointer-events:none; }
    .ttl-preview { display:block; margin-top:4px; font-size:12.5px; font-weight:600; min-height:18px; }
    .ttl-preview.ok { color:#047857; } .ttl-preview.bad { color:#b91c1c; }
    .modal .form-group label { font-weight:600; font-size:13px; margin-bottom:3px; }
    .modal .req { color:#dc2626; }
    #f_pnr { text-transform:uppercase; font-family:ui-monospace, Menlo, Consolas, monospace; font-weight:700; letter-spacing:1px; }
    .more-toggle { font-size:13px; font-weight:600; }
    @media (max-width: 575.98px) {
        .pnr-cards { grid-template-columns:repeat(3, 1fr); gap:6px; }
        .pnr-card { padding:7px 9px; }
        .pnr-card .n { font-size:20px; }
        .pnr-card .l { font-size:11px; }
        .pnr-actions .btn { padding:4px 8px; }
        /* phones: each PNR is a small card — status + PNR, passenger, then the buttons */
        .pnr-table thead { display:none; }
        .pnr-table tbody tr { display:flex; flex-wrap:wrap; align-items:center; border-left:5px solid transparent; border-bottom:1px solid #e5e7eb; }
        .pnr-table tbody td { border:0 !important; padding:6px 10px; background:transparent !important; }
        .pnr-table tbody td:nth-child(1) { flex:1 1 55%; }
        .pnr-table tbody td:nth-child(3) { flex:1 1 45%; text-align:right; }
        .pnr-table tbody td:nth-child(4) { flex:1 1 100%; padding-top:0; }
        .pnr-table tbody td.pnr-actions { flex:1 1 100%; text-align:left; padding-top:0; padding-bottom:10px; }
        @foreach(['passed','urgent','due','upcoming','on-hold','ticketed','closed'] as $c)
        .pnr-table tbody tr.lvl-{{ $c }} { background:var(--{{ $c }}-bg); border-left-color:var(--{{ $c }}); }
        @endforeach
    }
</style>
@endsection

@section('content')
<div class="content-wrapper pnr-page">
    <div class="container-fluid pt-3 pb-4">

        {{-- ===== Header ===== --}}
        <div class="card mb-3">
            <div class="card-body d-flex flex-wrap justify-content-between align-items-center py-3 pnr-head" style="gap:12px;">
                <div>
                    <h4 class="mb-1">✈️ PNR Tracker</h4>
                    <div class="pnr-help">
                        Add every reservation with its ticketing time limit (Madrid time). When it is issued, click <b>✅ Ticketed</b>.
                        Alerts go out automatically at {{ $h($thresholds['due']) }}, {{ $h($thresholds['urgent']) }}@if($thresholds['last_call'] > 0) and {{ $h($thresholds['last_call']) }}@endif before the time limit.
                        @if($travel['hold_days'] > 0)Add the <b>travel date</b>: PNRs still on hold are also reminded from {{ $travel['hold_days'] }} days before travel, every {{ $travel['hold_every'] }} days.@endif
                        @unless($seesAll)<br>You see the PNRs you added.@endunless
                    </div>
                </div>
                <div class="d-flex" style="gap:8px;">
                    @if($canSettings)
                        <a href="{{ route('pnr.settings') }}" class="btn btn-outline-secondary"><i class="fa fa-cog"></i> Alert settings</a>
                    @endif
                    <button type="button" class="btn btn-primary" id="btnAddPnr"><i class="fa fa-plus"></i> Add PNR</button>
                </div>
            </div>
        </div>

        {{-- ===== Admins: the automatic alert check is not being run by the server ===== --}}
        @if($alertCheck && !$alertCheck['cron_ok'])
            <div class="alert alert-danger d-flex flex-wrap justify-content-between align-items-center" style="gap:8px;">
                <span>
                    ⛔ <b>Automatic WhatsApp / email alerts are not running on the server</b>
                    (server check: {{ $alertCheck['last_cron'] ? 'last run ' . $alertCheck['last_cron']->diffForHumans() : 'never ran' }}).
                    Until the cron job is fixed, alerts only go out while someone has the app open.
                </span>
                <a href="{{ route('pnr.settings') }}#alertCheck" class="btn btn-sm btn-danger">How to fix</a>
            </div>
        @endif

        {{-- ===== Summary cards (all open PNRs this user can see) ===== --}}
        <div class="pnr-cards">
            @foreach($cards as $level => [$emoji, $label])
                <div class="pnr-card {{ $counts[$level] ? '' : 'zero' }}" data-filter="{{ $level }}" title="Show only these">
                    <div class="n" data-count="{{ $level }}">{{ $counts[$level] }}</div>
                    <div class="l">{{ $emoji }} {{ $label }}</div>
                </div>
            @endforeach
            <a class="pnr-card ticketed {{ $ticketedThisMonth ? '' : 'zero' }} {{ $period === 'month' ? 'active' : '' }}"
               href="{{ route('pnr.index', ['tab' => 'ticketed', 'period' => 'month']) }}" title="Show the tickets issued this month">
                <div class="n">{{ $ticketedThisMonth }}</div>
                <div class="l">✅ Ticketed this month</div>
            </a>
        </div>

        <div class="card">
            {{-- ===== Tabs + search ===== --}}
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center" style="gap:10px;">
                <ul class="nav nav-pills">
                    @foreach(['open' => 'Open (' . $openTotal . ')', 'ticketed' => 'Ticketed', 'closed' => 'Closed', 'all' => 'All'] as $key => $label)
                        <li class="nav-item">
                            <a class="nav-link {{ $tab === $key ? 'active' : '' }}" href="{{ route('pnr.index', ['tab' => $key]) }}">{{ $label }}</a>
                        </li>
                    @endforeach
                </ul>
                <form method="GET" action="{{ route('pnr.index') }}" class="d-flex" style="gap:6px;">
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    @if($period)<input type="hidden" name="period" value="{{ $period }}">@endif
                    <input type="search" name="q" value="{{ $search }}" class="form-control" placeholder="Search PNR, passenger or ticket no." style="min-width:240px;">
                    <button class="btn btn-outline-primary"><i class="fa fa-search"></i></button>
                </form>
            </div>

            <div class="card-body p-0">
                <div id="filterNote" class="alert alert-info m-2 py-2" style="display:none;">
                    Showing only <b id="filterName"></b>. <a href="#" id="clearFilter">Show all</a>
                </div>
                @if($period === 'month')
                    <div class="alert alert-success m-2 py-2">
                        Showing only the tickets issued in <b>{{ $monthName }}</b> ({{ $tickets->total() }}).
                        <a href="{{ route('pnr.index', ['tab' => 'ticketed']) }}">Show all ticketed</a>
                    </div>
                @endif

                @if($tickets->count() === 0)
                    <div class="pnr-empty">
                        @if($search !== '')
                            Nothing found for “{{ $search }}”.
                        @elseif($tab === 'open')
                            🎉 No reserved PNRs waiting for ticketing. Add one with <b>Add PNR</b>.
                        @elseif($period === 'month')
                            No tickets issued in {{ $monthName }} yet.
                        @else
                            Nothing here yet.
                        @endif
                    </div>
                @else
                <div class="table-responsive">
                    <table class="table pnr-table">
                        <thead>
                            <tr>
                                <th>Status / time left</th>
                                <th class="d-none d-sm-table-cell">Time limit</th>
                                <th>PNR</th>
                                <th>Passenger</th>
                                <th class="d-none d-md-table-cell">Airline · route</th>
                                @if($seesAll)<th class="d-none d-lg-table-cell">Agent</th>@endif
                                <th class="d-none d-md-table-cell">Balance</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach($tickets as $t)
                            @php
                                $minutes = PnrTracker::minutesLeft($t, $now);
                                $level = PnrTracker::level($t, $now, $thresholds);
                                $meta = PnrTracker::LEVELS[$level];
                                $filterLevel = $level === PnrTracker::LAST_CALL ? PnrTracker::URGENT : $level;
                                $balance = $t->balanceDue();
                                $sale = (float) $t->sale_price;
                                $isOpen = $t->isOpen();
                            @endphp
                            <tr class="lvl-{{ $meta['css'] }}"
                                data-id="{{ $t->id }}" data-pnr="{{ $t->pnr }}" data-pax="{{ $t->pax_name }}"
                                data-open="{{ $isOpen ? 1 : 0 }}" data-level="{{ $filterLevel }}"
                                data-ttl="{{ $t->time_limit->getTimestamp() * 1000 }}"
                                data-ttl-text="{{ $t->time_limit->format('d/m/Y H:i') }}"
                                data-balance="{{ $balance > 0 ? PnrTracker::money($balance) : '' }}">
                                <td>
                                    @if($isOpen)
                                        <span class="lvl-badge">{{ $meta['emoji'] }} {{ $meta['label'] }}</span>
                                        <span class="countdown">{{ $minutes > 0 ? PnrTracker::formatTimeLeft($minutes) . ' left' : PnrTracker::formatTimeLeft($minutes) }}</span>
                                    @elseif($level === PnrTracker::TICKETED)
                                        <span class="lvl-badge">✅ {{ $t->statusLabel() }}</span>
                                        @if($t->ticketed_at)<span class="pnr-sub d-block mt-1">{{ $t->ticketed_at->timezone(PnrTracker::TIMEZONE)->format('d M Y H:i') }}</span>@endif
                                    @else
                                        <span class="lvl-badge">⚪ {{ $t->statusLabel() }}</span>
                                    @endif
                                    <span class="pnr-sub d-block d-sm-none">TTL {{ PnrTracker::formatTtl($t->time_limit) }}</span>
                                </td>
                                <td class="d-none d-sm-table-cell" style="white-space:nowrap;">{{ PnrTracker::formatTtl($t->time_limit) }}</td>
                                <td>
                                    <span class="pnr-pnr">{{ $t->pnr }}</span>
                                    @if($t->system)<div class="pnr-sub">{{ $t->system }}</div>@endif
                                    @if($t->ticket_number)<div class="pnr-sub">🎫 {{ $t->ticket_number }}</div>@endif
                                </td>
                                <td>
                                    {{ $t->pax_name }}
                                    @if($t->pax_count > 1)<span class="pnr-sub">({{ $t->pax_count }} pax)</span>@endif
                                    @if($t->remarks)<div class="pnr-sub" title="{{ $t->remarks }}">{{ \Illuminate\Support\Str::limit($t->remarks, 40) }}</div>@endif
                                </td>
                                <td class="d-none d-md-table-cell">
                                    {{ optional($t->airline)->name ?: '—' }}
                                    @if($t->route)<div class="pnr-sub">{{ $t->route }}@if($t->travel_date) · {{ $t->travel_date->format('d M') }}@endif</div>@endif
                                </td>
                                @if($seesAll)<td class="d-none d-lg-table-cell">{{ optional($t->user)->firstName ?: '—' }}</td>@endif
                                <td class="d-none d-md-table-cell" style="white-space:nowrap;">
                                    @if($sale > 0)
                                        @if($balance > 0)
                                            <span class="text-danger font-weight-bold">{{ PnrTracker::money($balance) }} due</span>
                                        @else
                                            <span class="text-success font-weight-bold">Paid</span>
                                        @endif
                                        <div class="pnr-sub">of {{ PnrTracker::money($sale) }}@if($seesFinance && (float) $t->issued_price > 0) · profit {{ PnrTracker::money($sale - (float) $t->issued_price) }}@endif</div>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="pnr-actions">
                                    @if($isOpen)
                                        <button type="button" class="btn btn-ticketed act-ticketed" title="Ticket issued"><i class="fa fa-check"></i> Ticketed</button>
                                        <button type="button" class="btn btn-outline-secondary act-ttl" title="Airline gave a new time limit"><i class="fa fa-clock"></i></button>
                                    @endif
                                    <div class="btn-group">
                                        <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-toggle="dropdown" title="More"><i class="fa fa-ellipsis-h"></i></button>
                                        <div class="dropdown-menu dropdown-menu-right">
                                            <a class="dropdown-item act-edit" href="#"><i class="fa fa-pen fa-fw"></i> Edit details</a>
                                            <a class="dropdown-item act-payment" href="#"><i class="fa fa-euro-sign fa-fw"></i> Add payment</a>
                                            <div class="dropdown-divider"></div>
                                            @if($isOpen)
                                                <a class="dropdown-item act-status" href="#" data-status="cancel" data-label="Cancelled">⚪ Cancelled</a>
                                                <a class="dropdown-item act-status" href="#" data-status="expired" data-label="Expired">⚪ Expired (TTL lost)</a>
                                                <a class="dropdown-item act-status" href="#" data-status="void" data-label="Void">⚪ Void</a>
                                            @elseif(in_array($t->status, DailySaleTicket::TICKETED_STATUSES, true))
                                                <a class="dropdown-item act-status" href="#" data-status="reissue" data-label="Reissued">🔁 Reissued</a>
                                                <a class="dropdown-item act-status" href="#" data-status="refunded" data-label="Refunded">⚪ Refunded</a>
                                                <a class="dropdown-item act-status" href="#" data-status="void" data-label="Void">⚪ Void</a>
                                                <a class="dropdown-item act-status" href="#" data-status="booked" data-label="Reserved">↩️ Back to Reserved</a>
                                            @else
                                                <a class="dropdown-item act-status" href="#" data-status="booked" data-label="Reserved">↩️ Back to Reserved</a>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($isPaginated)
                    <div class="px-3 pt-2">{{ $tickets->links('pagination::bootstrap-4') }}</div>
                @endif
                @endif
            </div>
        </div>
    </div>
</div>

{{-- ===== Add / edit PNR ===== --}}
<div class="modal fade" id="pnrModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <form class="modal-content" id="pnrForm" autocomplete="off">
            <div class="modal-header">
                <h5 class="modal-title" id="pnrModalTitle">Add PNR</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger form-errors" style="display:none;"></div>
                <div class="form-row">
                    <div class="form-group col-sm-4">
                        <label for="f_pnr">PNR <span class="req">*</span></label>
                        <input type="text" class="form-control" id="f_pnr" name="pnr" maxlength="20" placeholder="e.g. 8BQRPY" required>
                    </div>
                    <div class="form-group col-sm-8">
                        <label for="f_pax_name">Passenger name <span class="req">*</span></label>
                        <input type="text" class="form-control" id="f_pax_name" name="pax_name" maxlength="255" placeholder="e.g. KHAN/ALI MR" required>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-sm-7 ttl-group">
                        <label for="f_ttl">Ticketing time limit (Madrid time) <span class="req">*</span></label>
                        <div class="input-group">
                            <input type="text" class="form-control ttl-input" id="f_ttl" name="ttl" placeholder="25/11/2026 17:00 or 25NOV 1700" required>
                            <div class="input-group-append">
                                <button class="btn btn-outline-secondary ttl-pick" type="button" title="Pick date and time"><i class="fa fa-calendar-alt"></i></button>
                            </div>
                            <input type="datetime-local" class="ttl-native" tabindex="-1" aria-hidden="true">
                        </div>
                        <small class="ttl-preview"></small>
                    </div>
                    <div class="form-group col-sm-5">
                        <label for="f_airline_id">Airline</label>
                        <select class="form-control" id="f_airline_id" name="airline_id">
                            <option value="">—</option>
                            @foreach($airlines as $airline)
                                <option value="{{ $airline->id }}">{{ $airline->name }}@if($airline->country) — {{ $airline->country }}@endif</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-sm-4">
                        <label for="f_system">Booking system</label>
                        <select class="form-control" id="f_system" name="system">
                            <option value="">—</option>
                            @foreach($systems as $system)
                                <option value="{{ $system }}">{{ $system }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group col-sm-4">
                        <label for="f_route">Route <span class="req new-only">*</span></label>
                        <input type="text" class="form-control new-required" id="f_route" name="route" maxlength="100" placeholder="e.g. BCN ISB">
                    </div>
                    <div class="form-group col-sm-4">
                        <label for="f_travel_date">Travel date <span class="req new-only">*</span></label>
                        <input type="date" class="form-control new-required" id="f_travel_date" name="travel_date">
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group col-sm-4">
                        <label for="f_sale_price">Sale price (€)</label>
                        <input type="number" step="0.01" min="0" class="form-control" id="f_sale_price" name="sale_price" placeholder="0">
                    </div>
                    <div class="form-group col-sm-4">
                        <label for="f_issued_price">Issue price (€)</label>
                        <input type="number" step="0.01" min="0" class="form-control" id="f_issued_price" name="issued_price" placeholder="0">
                    </div>
                    <div class="form-group col-sm-4">
                        <label for="f_pax_count">Pax</label>
                        <input type="number" min="1" max="99" class="form-control" id="f_pax_count" name="pax_count" placeholder="1">
                    </div>
                </div>
                <div class="form-row only-add">
                    <div class="form-group col-sm-4">
                        <label for="f_received">Received now (€)</label>
                        <input type="number" step="0.01" min="0" class="form-control" id="f_received" name="received" placeholder="0">
                    </div>
                    <div class="form-group col-sm-4">
                        <label for="f_payment_type">Paid by</label>
                        <select class="form-control pay-type" id="f_payment_type" name="payment_type" data-bank="#f_bank_group">
                            <option value="cash">Cash</option>
                            <option value="card">Card</option>
                            <option value="bank">Bank transfer</option>
                        </select>
                    </div>
                    <div class="form-group col-sm-4" id="f_bank_group" style="display:none;">
                        <label for="f_card_name">Card / bank</label>
                        @include('admin.daily_report._bank_select', ['id' => 'f_card_name'])
                    </div>
                </div>

                <a class="more-toggle" data-toggle="collapse" href="#moreDetails" role="button" aria-expanded="false">More details ▾</a>
                <div class="collapse mt-2" id="moreDetails">
                    <div class="form-row">
                        <div class="form-group col-sm-5">
                            <label for="f_customer_phone">Customer phone</label>
                            <input type="text" class="form-control" id="f_customer_phone" name="customer_phone" maxlength="60">
                        </div>
                        <div class="form-group col-sm-7">
                            <label for="f_remarks">Remarks</label>
                            <textarea class="form-control" id="f_remarks" name="remarks" rows="2" maxlength="2000"></textarea>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

{{-- ===== Ticketed ===== --}}
<div class="modal fade" id="ticketedModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form class="modal-content" id="ticketedForm" autocomplete="off">
            <div class="modal-header">
                <h5 class="modal-title">✅ Mark <span class="m-pnr pnr-pnr"></span> as Ticketed</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger form-errors" style="display:none;"></div>
                <p class="mb-2 m-pax"></p>
                <div class="alert alert-warning py-2 m-balance" style="display:none;"></div>
                <div class="form-group mb-0">
                    <label for="t_ticket_number">Ticket number(s) <small class="text-muted">optional</small></label>
                    <textarea class="form-control" id="t_ticket_number" name="ticket_number" rows="2" placeholder="e.g. 157-2412345678 (one or more)"></textarea>
                </div>
                <input type="hidden" name="status" value="issue">
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-ticketed"><i class="fa fa-check"></i> Ticketed</button>
            </div>
        </form>
    </div>
</div>

{{-- ===== New time limit ===== --}}
<div class="modal fade" id="ttlModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form class="modal-content" id="ttlForm" autocomplete="off">
            <div class="modal-header">
                <h5 class="modal-title">⏱ New time limit for <span class="m-pnr pnr-pnr"></span></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger form-errors" style="display:none;"></div>
                <div class="form-group mb-0 ttl-group">
                    <label for="n_ttl">Ticketing time limit (Madrid time)</label>
                    <div class="input-group">
                        <input type="text" class="form-control ttl-input" id="n_ttl" name="ttl" placeholder="25/11/2026 17:00 or 25NOV 1700" required>
                        <div class="input-group-append">
                            <button class="btn btn-outline-secondary ttl-pick" type="button" title="Pick date and time"><i class="fa fa-calendar-alt"></i></button>
                        </div>
                        <input type="datetime-local" class="ttl-native" tabindex="-1" aria-hidden="true">
                    </div>
                    <small class="ttl-preview"></small>
                    <small class="text-muted d-block">Alerts start again for the new time limit.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

{{-- ===== Add payment ===== --}}
<div class="modal fade" id="paymentModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <form class="modal-content" id="paymentForm" autocomplete="off">
            <div class="modal-header">
                <h5 class="modal-title">💶 Payment for <span class="m-pnr pnr-pnr"></span></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger form-errors" style="display:none;"></div>
                <p class="mb-2 m-balance-text"></p>
                <div class="form-row">
                    <div class="form-group col-6">
                        <label for="p_amount">Amount (€) <span class="req">*</span></label>
                        <input type="number" step="0.01" min="0.01" class="form-control" id="p_amount" name="amount" required>
                    </div>
                    <div class="form-group col-6">
                        <label for="p_type">Paid by</label>
                        <select class="form-control pay-type" id="p_type" name="payment_type" data-bank="#p_bank_group">
                            <option value="cash">Cash</option>
                            <option value="card">Card</option>
                            <option value="bank">Bank transfer</option>
                        </select>
                    </div>
                </div>
                <div class="form-group" id="p_bank_group" style="display:none;">
                    <label for="p_card_name">Card / bank</label>
                    @include('admin.daily_report._bank_select', ['id' => 'p_card_name'])
                </div>
                <div class="form-group mb-0">
                    <label for="p_note">Note</label>
                    <input type="text" class="form-control" id="p_note" name="note" maxlength="500">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save payment</button>
            </div>
        </form>
    </div>
</div>
@endsection

@section('script')
<script>
$(function () {
    var BASE = @json(url('pnr-tracker'));
    var PARSE_URL = @json(route('pnr.parse_ttl'));
    var HOURS = @json($thresholds);
    var LEVELS = @json(PnrTracker::LEVELS);
    var HAS_SEARCH = @json($search !== '');
    var currentId = null;

    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'), 'Accept': 'application/json' } });

    /* ---------- live countdown (same rules as the server) ---------- */
    function levelFor(mins) {
        if (mins <= 0) return 'passed';
        var order = ['last_call', 'urgent', 'due', 'upcoming'];
        for (var i = 0; i < order.length; i++) {
            var h = parseFloat(HOURS[order[i]] || 0);
            if (h > 0 && mins <= h * 60) return order[i];
        }
        return 'on_hold';
    }
    function timeLeft(mins) {
        var total = Math.floor(Math.abs(mins)), d = Math.floor(total / 1440), h = Math.floor((total % 1440) / 60), m = total % 60;
        var text = d >= 7 ? d + 'd' : (d > 0 ? d + 'd ' + h + 'h' : (h > 0 ? h + 'h ' + m + 'm' : m + 'm'));
        return mins <= 0 ? 'passed ' + text + ' ago' : text + ' left';
    }
    function tick() {
        var now = Date.now(), counts = { passed: 0, urgent: 0, due: 0, upcoming: 0, on_hold: 0 };
        $('tr[data-open="1"]').each(function () {
            var mins = (Number(this.getAttribute('data-ttl')) - now) / 60000;
            var level = levelFor(mins), meta = LEVELS[level], group = level === 'last_call' ? 'urgent' : level;
            this.className = 'lvl-' + meta.css;
            this.setAttribute('data-level', group);
            $(this).find('.lvl-badge').text(meta.emoji + ' ' + meta.label);
            $(this).find('.countdown').text(timeLeft(mins));
            counts[group]++;
        });
        if (!HAS_SEARCH && $('tr[data-open="1"]').length) {
            $.each(counts, function (level, n) {
                $('[data-count="' + level + '"]').text(n).closest('.pnr-card').toggleClass('zero', n === 0);
            });
        }
        applyFilter();
    }
    setInterval(tick, 30000);

    /* ---------- card filter ---------- */
    var activeFilter = null;
    function applyFilter() {
        $('tbody tr').each(function () {
            $(this).toggle(!activeFilter || this.getAttribute('data-level') === activeFilter);
        });
        $('#filterNote').toggle(!!activeFilter);
    }
    $('.pnr-card[data-filter]').on('click', function () {
        var level = $(this).data('filter');
        if (@json($tab) !== 'open') { window.location = BASE + '?tab=open#' + level; return; }
        activeFilter = activeFilter === level ? null : level;
        $('.pnr-card').removeClass('active');
        if (activeFilter) { $(this).addClass('active'); $('#filterName').text($(this).find('.l').text()); }
        applyFilter();
    });
    $('#clearFilter').on('click', function (e) { e.preventDefault(); activeFilter = null; $('.pnr-card').removeClass('active'); applyFilter(); });
    if (location.hash && $('.pnr-card[data-filter="' + location.hash.substring(1) + '"]').length) {
        $('.pnr-card[data-filter="' + location.hash.substring(1) + '"]').trigger('click');
    }

    /* ---------- refresh every 5 minutes so everyone sees the team's changes ---------- */
    setInterval(function () {
        if (!$('.modal.show').length && !$('input:focus, textarea:focus, select:focus').length) location.reload();
    }, 300000);

    /* ---------- time-limit field: live preview + date picker ---------- */
    var previewTimer = null;
    $(document).on('input', '.ttl-input', function () {
        var $input = $(this), $preview = $input.closest('.ttl-group').find('.ttl-preview');
        clearTimeout(previewTimer);
        if (!$.trim($input.val())) { $preview.text('').removeClass('ok bad'); return; }
        previewTimer = setTimeout(function () {
            $.get(PARSE_URL, { value: $input.val() }).done(function (r) {
                if (r.ok) $preview.text('✓ ' + r.text + (r.left ? ' · ' + r.left : '')).removeClass('bad').addClass('ok');
                else $preview.text('✗ Can\'t read this. Type it like 25/11/2026 17:00 or 25NOV 1700').removeClass('ok').addClass('bad');
            });
        }, 300);
    });
    $(document).on('click', '.ttl-pick', function () {
        var native = $(this).closest('.ttl-group').find('.ttl-native')[0];
        try { native.showPicker(); } catch (e) { native.focus(); native.click(); }
    });
    $(document).on('change', '.ttl-native', function () {
        if (!this.value) return;
        var parts = this.value.split('T'), d = parts[0].split('-');
        $(this).closest('.ttl-group').find('.ttl-input').val(d[2] + '/' + d[1] + '/' + d[0] + ' ' + parts[1]).trigger('input');
    });

    /* ---------- helpers ---------- */
    function showErrors($form, xhr) {
        var box = $form.find('.form-errors'), messages = [];
        if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
            $.each(xhr.responseJSON.errors, function (field, list) { messages = messages.concat(list); });
        } else {
            messages.push('Could not save (error ' + xhr.status + '). Please try again.');
        }
        box.html($('<div>').append(messages.map(function (m) { return $('<div>').text(m); }))).show();
    }
    function submit($form, url, method) {
        var $btn = $form.find('[type=submit]').prop('disabled', true);
        $form.find('.form-errors').hide();
        $.ajax({ url: url, method: method, data: $form.serialize() })
            .done(function () { location.reload(); })
            .fail(function (xhr) { showErrors($form, xhr); $btn.prop('disabled', false); });
    }
    function row(el) { return $(el).closest('tr'); }
    function resetModal($modal) {
        $modal.find('form')[0].reset();
        $modal.find('.form-errors').hide();
        $modal.find('.ttl-preview').text('').removeClass('ok bad');
        $modal.find('.pay-type').each(function () { toggleBank($(this)); });
    }
    /* card / bank name: only for card and bank payments */
    function toggleBank($type) {
        var show = $type.val() === 'card' || $type.val() === 'bank', $group = $($type.data('bank'));
        $group.toggle(show);
        if (!show) $group.find('select').val('');
    }
    $(document).on('change', '.pay-type', function () { toggleBank($(this)); });

    /* ---------- add / edit ---------- */
    $('#f_pnr').on('input', function () { this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, ''); });
    $('#btnAddPnr').on('click', function () {
        currentId = null;
        resetModal($('#pnrModal'));
        $('#pnrModalTitle').text('Add PNR');
        $('#pnrModal .only-add').show();
        // a new PNR needs its route and travel date (the reminders use them); editing an older one doesn't
        $('#pnrModal .new-required').prop('required', true);
        $('#pnrModal .new-only').show();
        $('#moreDetails').collapse('hide');
        $('#pnrModal').modal('show');
    });
    $(document).on('click', '.act-edit', function (e) {
        e.preventDefault();
        currentId = row(this).data('id');
        resetModal($('#pnrModal'));
        $('#pnrModalTitle').text('Edit PNR ' + row(this).data('pnr'));
        $('#pnrModal .only-add').hide();
        $('#pnrModal .new-required').prop('required', false);
        $('#pnrModal .new-only').hide();
        $.get(BASE + '/' + currentId).done(function (t) {
            $('#f_pnr').val(t.pnr); $('#f_pax_name').val(t.pax_name); $('#f_ttl').val(t.ttl).trigger('input');
            $('#f_airline_id').val(t.airline_id || ''); $('#f_route').val(t.route || '');
            $('#f_travel_date').val(t.travel_date || ''); $('#f_pax_count').val(t.pax_count || ''); $('#f_customer_phone').val(t.customer_phone || '');
            $('#f_sale_price').val(parseFloat(t.sale_price) || ''); $('#f_remarks').val(t.remarks || '');
            $('#f_issued_price').val(parseFloat(t.issued_price) || '');
            if (t.system && !$('#f_system option').filter(function () { return this.value === t.system; }).length) {
                $('#f_system').append($('<option>').val(t.system).text(t.system));
            }
            $('#f_system').val(t.system || '');
            $('#moreDetails').collapse('show');
            $('#pnrModal').modal('show');
        });
    });
    $('#pnrForm').on('submit', function (e) {
        e.preventDefault();
        submit($(this), currentId ? BASE + '/' + currentId : BASE, currentId ? 'PUT' : 'POST');
    });
    $('#pnrModal').on('shown.bs.modal', function () { $('#f_pnr').trigger('focus'); });

    /* ---------- ticketed ---------- */
    $(document).on('click', '.act-ticketed', function () {
        var $r = row(this);
        currentId = $r.data('id');
        resetModal($('#ticketedModal'));
        $('#ticketedModal .m-pnr').text($r.data('pnr'));
        $('#ticketedModal .m-pax').text($r.data('pax'));
        var balance = $r.data('balance');
        $('#ticketedModal .m-balance').toggle(!!balance).text(balance ? '⚠ The customer still owes ' + balance + '.' : '');
        $('#ticketedModal').modal('show');
    });
    $('#ticketedModal').on('shown.bs.modal', function () { $('#t_ticket_number').trigger('focus'); });
    $('#ticketedForm').on('submit', function (e) { e.preventDefault(); submit($(this), BASE + '/' + currentId + '/status', 'POST'); });

    /* ---------- new time limit ---------- */
    $(document).on('click', '.act-ttl', function () {
        var $r = row(this);
        currentId = $r.data('id');
        resetModal($('#ttlModal'));
        $('#ttlModal .m-pnr').text($r.data('pnr'));
        $('#n_ttl').val($r.data('ttl-text')).trigger('input');
        $('#ttlModal').modal('show');
    });
    $('#ttlModal').on('shown.bs.modal', function () { $('#n_ttl').trigger('select'); });
    $('#ttlForm').on('submit', function (e) { e.preventDefault(); submit($(this), BASE + '/' + currentId + '/ttl', 'POST'); });

    /* ---------- payment ---------- */
    $(document).on('click', '.act-payment', function (e) {
        e.preventDefault();
        var $r = row(this);
        currentId = $r.data('id');
        resetModal($('#paymentModal'));
        $('#paymentModal .m-pnr').text($r.data('pnr'));
        $('#paymentModal .m-balance-text').text($r.data('balance') ? 'Still to pay: ' + $r.data('balance') : 'Nothing is due on this booking.');
        $('#paymentModal').modal('show');
    });
    $('#paymentModal').on('shown.bs.modal', function () { $('#p_amount').trigger('focus'); });
    $('#paymentForm').on('submit', function (e) { e.preventDefault(); submit($(this), BASE + '/' + currentId + '/payment', 'POST'); });

    /* ---------- other status changes ---------- */
    $(document).on('click', '.act-status', function (e) {
        e.preventDefault();
        var $r = row(this), status = $(this).data('status'), label = $(this).data('label');
        if (!confirm('Mark PNR ' + $r.data('pnr') + ' as ' + label + '?')) return;
        $.post(BASE + '/' + $r.data('id') + '/status', { status: status })
            .done(function () { location.reload(); })
            .fail(function () { alert('Could not change the status. Please try again.'); });
    });
});
</script>
@endsection
