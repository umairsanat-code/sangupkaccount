@extends('layouts.master')

@php
    use App\Services\Tickets\TicketReport;
    use Carbon\Carbon;
    use Illuminate\Support\Str;

    $money = function ($value) { return TicketReport::money($value); };
    $day = function ($date) { return $date ? Carbon::parse($date)->format('d M Y') : '—'; };
    $f = $report->filters;
    $period = $report->period;
    $month = $period['month'];
    $monthKey = in_array($period['key'], ['month', 'w1', 'w2', 'w3', 'w4'], true) ? $period['key'] : 'month';
    $subtitle = $report->agentName() . ' · ' . $period['label'];
    $noAgent = $report->noAgent();

    // month list: the last 24 months (and the chosen one)
    $months = [];
    $cursor = $report->today->copy()->startOfMonth();
    for ($i = 0; $i < 24; $i++) {
        $months[$cursor->format('Y-m')] = $cursor->format('F Y');
        $cursor->subMonth();
    }
    $months[$month->format('Y-m')] = $month->format('F Y');
    krsort($months);
    $nextMonth = $month->copy()->addMonth();
@endphp

@section('title', 'Tickets')

@section('style')
<style>
    .tk-page .tk-help { color:#6b7280; font-size:13px; }
    .tk-filter-row { display:flex; align-items:flex-start; gap:10px; }
    .tk-filter-row + .tk-filter-row { margin-top:10px; }
    .tk-filter-label { flex:0 0 64px; font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.3px; color:#6b7280; padding-top:7px; }
    .tk-chips { display:flex; flex-wrap:wrap; gap:6px; align-items:center; }
    .tk-chip { display:inline-flex; align-items:center; gap:6px; padding:5px 12px; border-radius:999px; border:1px solid #d1d5db; background:#fff; color:#374151; font-size:13px; font-weight:600; line-height:1.3; }
    .tk-chip:hover, .tk-chip:focus { background:#f3f4f6; color:#111827; text-decoration:none; }
    .tk-chip.active, .tk-chip.active:hover { background:#1d4ed8; border-color:#1d4ed8; color:#fff; }
    .tk-picker { width:440px; max-width:100%; }
    .tk-picker select { width:100%; font-weight:600; }
    .tk-month { display:flex; align-items:center; gap:6px; }
    .tk-month select { width:auto; min-width:150px; }
    .tk-month .btn { padding:3px 10px; }
    .tk-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:10px; margin-bottom:12px; }
    .tk-stat { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:10px 14px; }
    .tk-stat .l { font-size:12px; font-weight:600; color:#6b7280; }
    .tk-stat .n { font-size:22px; font-weight:700; line-height:1.2; font-variant-numeric:tabular-nums; }
    .tk-stat.owed .n { color:#b45309; } .tk-stat.earned .n { color:#047857; } .tk-stat.earned.neg .n { color:#b91c1c; }
    table.tk-table { font-size:12.5px; }
    /* headers may wrap ("Issue / price") so the columns are as wide as their figures, not their titles */
    table.tk-table thead th { font-size:11px; line-height:1.25; text-transform:uppercase; color:#4b5563; background:#f9fafb; white-space:normal; vertical-align:bottom; padding:.4rem 16px .4rem .3rem; }
    table.tk-table td, table.tk-table tfoot th { vertical-align:middle; white-space:nowrap; padding:.3rem .3rem; }
    table.tk-table td.tk-wrap { white-space:normal; min-width:110px; max-width:210px; }
    table.tk-table td.tk-wrap-sm { white-space:normal; min-width:56px; max-width:130px; }
    table.tk-table td.tk-agent { white-space:normal; min-width:96px; max-width:150px; }
    table.tk-table .tk-num { font-variant-numeric:tabular-nums; }
    table.tk-table .num { text-align:right; font-variant-numeric:tabular-nums; }
    table.tk-table tfoot th { background:#eef2ff; border-top:2px solid #6366f1; font-size:13px; }
    table.tk-table .tk-mono { font-family:ui-monospace, Menlo, Consolas, monospace; }
    table.tk-table tr.tk-muted td { color:#9ca3af; }
    .tk-neg { color:#b91c1c; }
    .tk-status { display:inline-block; font-size:11px; font-weight:700; padding:2px 7px; border-radius:999px; }
    .tk-st-booked { background:#dcfce7; color:#166534; } .tk-st-checked-in { background:#dbeafe; color:#1e40af; }
    .tk-st-cancelled { background:#f3f4f6; color:#4b5563; } .tk-st-voided { background:#e5e7eb; color:#111827; }
    .tk-st-refunded { background:#ffedd5; color:#9a3412; }
    .tk-more label { font-size:12.5px; font-weight:600; margin-bottom:2px; }
    .tk-more-toggle { font-size:13px; font-weight:600; }
    @media (min-width: 768px) { .tk-more.collapse:not(.show) { display:block; } } /* always open on wider screens */
    .tk-more .form-group { margin-bottom:8px; }
    @media (max-width: 575.98px) {
        .tk-filter-row { flex-direction:column; gap:4px; }
        .tk-filter-label { flex:none; padding-top:0; }
        .tk-stats { grid-template-columns:repeat(2, 1fr); }
        .tk-stat .n { font-size:18px; }
    }
</style>
@endsection

@section('content')
<div class="content-wrapper tk-page">
    <div class="container-fluid pt-3 pb-4">

        {{-- ===== Header ===== --}}
        <div class="card mb-3">
            <div class="card-body py-3">
                <h4 class="mb-1 font-weight-bold">🎫 Tickets <small class="text-muted" style="font-size:15px;">· {{ $subtitle }}</small></h4>
                <div class="tk-help">
                    Issue date = the ticket's issue (sale) date. <b>Issue price</b> is what we owe the agent.
                    @if($seesProfit) <b>Earned</b> = sale price − issue price. @endif
                    The totals are under the table.
                </div>
            </div>
        </div>

        {{-- ===== Quick filters: agent, month, week ===== --}}
        <div class="card mb-3">
            <div class="card-body py-3">
                <div class="tk-filter-row">
                    <label class="tk-filter-label mb-0" for="tkAgent">Agent</label>
                    @php
                        $all = $report->allAgents();
                        // "60 tickets, €29,480.76 owed" (what we owe the agent for the tickets in this period)
                        $count = function ($row) use ($money) {
                            return $row->tickets . ($row->tickets === 1 ? ' ticket' : ' tickets')
                                . ($row->tickets ? ', ' . $money($row->issue) . ' owed' : '');
                        };
                        $knownAgent = $f['agent'] === null || $f['agent'] === 0 || $agents->contains('id', $f['agent']);
                    @endphp
                    <div class="tk-picker">
                        {{-- picking an agent opens the page for that agent, keeping the month, period and filters --}}
                        <select id="tkAgent" class="form-control form-control-sm">
                            <option value="" {{ $f['agent'] === null ? 'selected' : '' }} data-url="{{ $report->url(['agent' => null]) }}">All agents — {{ $count($all) }}</option>
                            @foreach($agents as $agent)
                                <option value="{{ $agent->id }}" {{ $f['agent'] === $agent->id ? 'selected' : '' }} data-url="{{ $report->url(['agent' => $agent->id]) }}">{{ $agent->name }} — {{ $count($agent) }}</option>
                            @endforeach
                            @if($noAgent)
                                {{-- tickets saved without an agent (add the agent on the ticket) --}}
                                <option value="0" {{ $f['agent'] === 0 ? 'selected' : '' }} data-url="{{ $report->url(['agent' => 0]) }}">No agent — {{ $count($noAgent) }}</option>
                            @endif
                            @unless($knownAgent)
                                <option value="{{ $f['agent'] }}" selected data-url="{{ $report->url() }}">{{ $report->agentName() }}</option>
                            @endunless
                        </select>
                    </div>
                </div>

                <div class="tk-filter-row">
                    <div class="tk-filter-label">Month</div>
                    <div class="tk-month">
                        <a href="{{ $report->monthUrl($month->copy()->subMonth()) }}" class="btn btn-light btn-sm" title="Previous month">‹</a>
                        <select id="tkMonth" class="form-control form-control-sm"
                                data-url="{{ $report->url(['period' => $monthKey, 'month' => '__MONTH__']) }}">
                            @foreach($months as $value => $label)
                                <option value="{{ $value }}" {{ $value === $month->format('Y-m') ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                        @if($nextMonth->lte($report->today))
                            <a href="{{ $report->monthUrl($nextMonth) }}" class="btn btn-light btn-sm" title="Next month">›</a>
                        @endif
                    </div>
                </div>

                <div class="tk-filter-row">
                    <div class="tk-filter-label">Period</div>
                    <div class="tk-chips">
                        @foreach($report->periodButtons() as $key => $label)
                            <a href="{{ $report->url(['period' => $key, 'month' => $month->format('Y-m')]) }}"
                               class="tk-chip {{ $period['key'] === $key ? 'active' : '' }}">{{ $label }}</a>
                        @endforeach
                        @if($period['key'] === 'custom')
                            <span class="tk-chip active">{{ $period['label'] }}</span>
                        @endif
                    </div>
                </div>

                {{-- ===== The other filters (the earlier ones of this page too); on phones behind a toggle ===== --}}
                <div class="tk-filter-row">
                    <div class="tk-filter-label">Filters</div>
                    <div class="flex-grow-1">
                <a class="tk-more-toggle d-inline-block d-md-none pt-1" data-toggle="collapse" href="#tkMore" role="button"
                   aria-expanded="{{ $report->hasMoreFilters() ? 'true' : 'false' }}">Show filters ▾</a>
                <form method="GET" action="{{ route('tickets.index') }}" id="tkMore"
                      class="tk-more collapse {{ $report->hasMoreFilters() ? 'show' : '' }}">
                    <input type="hidden" name="agent" value="{{ $f['agent'] }}">
                    <input type="hidden" name="period" value="{{ $period['key'] }}">
                    <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
                    <div class="form-row">
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkFrom">Issue date from</label>
                            <input type="date" id="tkFrom" name="from" class="form-control form-control-sm" value="{{ $period['key'] === 'custom' ? $period['from'] : '' }}">
                        </div>
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkTo">Issue date to</label>
                            <input type="date" id="tkTo" name="to" class="form-control form-control-sm" value="{{ $period['key'] === 'custom' ? $period['to'] : '' }}">
                        </div>
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkStatus">Status</label>
                            <select id="tkStatus" name="status" class="form-control form-control-sm">
                                @foreach(TicketReport::STATUSES as $value => $label)
                                    <option value="{{ $value }}" {{ $f['status'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkAirline">Airline</label>
                            <select id="tkAirline" name="airline_id" class="form-control form-control-sm">
                                <option value="">All airlines</option>
                                @foreach($airlines as $airline)
                                    <option value="{{ $airline->id }}" {{ $f['airline_id'] === $airline->id ? 'selected' : '' }}>{{ $airline->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkTicket">Ticket number</label>
                            <input type="text" id="tkTicket" name="ticket_number" class="form-control form-control-sm" value="{{ $f['ticket_number'] }}" placeholder="e.g. 157-24">
                        </div>
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkCity">Departure city</label>
                            <input type="text" id="tkCity" name="departure_city" class="form-control form-control-sm" value="{{ $f['departure_city'] }}" placeholder="e.g. BCN">
                        </div>
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkFlightFrom">Flight date from</label>
                            <input type="date" id="tkFlightFrom" name="flight_from" class="form-control form-control-sm" value="{{ $f['flight_from'] }}">
                        </div>
                        <div class="form-group col-6 col-md-4 col-xl-2">
                            <label for="tkFlightTo">Flight date to</label>
                            <input type="date" id="tkFlightTo" name="flight_to" class="form-control form-control-sm" value="{{ $f['flight_to'] }}">
                        </div>
                        <div class="form-group col-12 col-md-4 d-flex align-items-end" style="gap:8px;">
                            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
                            <a href="{{ route('tickets.index') }}" class="btn btn-light btn-sm">Reset all</a>
                        </div>
                    </div>
                </form>
                    </div>
                </div>
            </div>
        </div>

        @if($report->note)
            <div class="alert alert-info py-2">ℹ️ {{ $report->note }}</div>
        @endif

        {{-- ===== Totals (also under the table; both follow the table's search box) ===== --}}
        <div class="tk-stats">
            <div class="tk-stat"><div class="l">🎫 Tickets</div><div class="n" id="tkStatCount">{{ $totals['count'] }}</div></div>
            <div class="tk-stat owed">
                <div class="l">💶 Issue price · {{ $f['agent'] ? 'we owe ' . $report->agentName() : 'we owe the agents' }}</div>
                <div class="n" id="tkStatIssue">{{ $money($totals['issue']) }}</div>
            </div>
            <div class="tk-stat"><div class="l">🧾 Sale price</div><div class="n" id="tkStatSale">{{ $money($totals['sale']) }}</div></div>
            @if($seesProfit)
                <div class="tk-stat earned {{ $totals['earned'] < 0 ? 'neg' : '' }}">
                    <div class="l">📈 Earned (sale − issue)</div><div class="n" id="tkStatEarned">{{ $money($totals['earned']) }}</div>
                </div>
            @endif
        </div>
        @if($f['status'] === '')
            <div class="tk-help mb-2">Refunded tickets are left out, like on the agent statement (Status → Refunded shows them).</div>
        @endif

        {{-- ===== The tickets ===== --}}
        <div class="card">
            <div class="card-body p-2 p-md-3">
                <table id="ticketsTable" class="table table-sm table-bordered table-hover tk-table w-100"
                       data-title="Tickets – {{ $subtitle }}">
                    <thead>
                    <tr>
                        <th>Issue date</th>
                        <th class="col-agent">Agent</th>
                        <th>Ticket no.</th>
                        <th>PNR</th>
                        <th>Passenger</th>
                        <th>Airline</th>
                        <th>Route</th>
                        <th>Flight date</th>
                        <th>Status</th>
                        <th class="num col-issue">Issue price</th>
                        <th class="num col-sale">Sale price</th>
                        @if($seesProfit)<th class="num col-earned">Earned</th>@endif
                        <th class="no-sort no-export"></th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($rows as $row)
                        <tr class="{{ in_array($row->status_label, ['Cancelled', 'Voided', 'Refunded'], true) ? 'tk-muted' : '' }}">
                            <td data-order="{{ $row->issue_date }}" data-export="{{ $row->issue_date }}">{{ $day($row->issue_date) }}</td>
                            <td class="tk-agent">{{ $row->agent_name ?: 'No agent' }}</td>
                            <td class="tk-num">{{ $row->ticket_number }}</td>
                            <td class="tk-mono">{{ $row->pnr }}</td>
                            <td class="tk-wrap" data-search="{{ $row->passenger }} {{ $row->customer_full_name }}" title="Customer: {{ $row->customer_full_name }}">{{ $row->passenger }}</td>
                            <td class="tk-wrap-sm">{{ $row->airline_name }}</td>
                            <td>{{ $row->departure_city }} → {{ $row->destination_city }}</td>
                            <td data-order="{{ $row->flight_date }}" data-export="{{ $row->flight_date }}">{{ $day($row->flight_date) }}</td>
                            <td><span class="tk-status tk-st-{{ Str::slug((string) $row->status_label) }}">{{ $row->status_label }}</span></td>
                            <td class="num" data-order="{{ $row->purchase_price }}" data-export="{{ $row->purchase_price }}">{{ $money($row->purchase_price) }}</td>
                            <td class="num" data-order="{{ $row->sale_price ?? 0 }}" data-export="{{ $row->sale_price }}">{{ $row->sale_price === null ? '—' : $money($row->sale_price) }}</td>
                            @if($seesProfit)
                                <td class="num {{ ($row->earned ?? 0) < 0 ? 'tk-neg' : '' }}" data-order="{{ $row->earned ?? 0 }}" data-export="{{ $row->earned }}">{{ $row->earned === null ? '—' : $money($row->earned) }}</td>
                            @endif
                            <td class="text-center"><a href="{{ route('tickets-detail', $row->customer_id) }}" class="btn btn-outline-primary btn-sm py-0 px-2" title="Open the customer's tickets (edit, payments)" aria-label="Open the customer's tickets"><i class="fa fa-eye"></i></a></td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot>
                    <tr>
                        <th>Total</th>
                        <th></th>
                        <th id="tkFootCount">{{ $totals['count'] }} tickets</th>
                        <th></th><th></th><th></th><th></th><th></th><th></th>
                        <th class="num" id="tkFootIssue">{{ $money($totals['issue']) }}</th>
                        <th class="num" id="tkFootSale">{{ $money($totals['sale']) }}</th>
                        @if($seesProfit)<th class="num" id="tkFootEarned">{{ $money($totals['earned']) }}</th>@endif
                        <th></th>
                    </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.min.js"></script>
<script>
    $(function () {
        // the month list opens that month (keeping the week button when one is chosen)
        $('#tkMonth').on('change', function () {
            window.location = $(this).data('url').replace('__MONTH__', this.value);
        });
        // the agent dropdown opens that agent's tickets (same month, period and filters)
        $('#tkAgent').on('change', function () {
            window.location = $(this).find('option:selected').data('url');
        });
        // the filter form: empty fields stay out of the page address
        $('#tkMore').on('submit', function () {
            $(this).find('input, select').filter(function () { return this.value === ''; }).prop('disabled', true);
        });

        var money = function (v) {
            var s = Math.abs(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            return (v < 0 ? '−' : '') + '€' + s;
        };
        var $table = $('#ticketsTable');
        var title = $table.data('title');
        // exports get plain numbers and dates (Excel can add them up), not "€1,234.00"
        var exportOptions = {
            columns: ':not(.no-export)',
            format: {
                body: function (data, row, column, node) {
                    var raw = $(node).attr('data-export');
                    return raw !== undefined ? raw : $('<div>').html(data).text().trim();
                }
            }
        };

        $table.DataTable({
            dom: DT_DOM,
            order: [],                 // as listed: latest issue date first
            pageLength: 100,
            lengthMenu: [[25, 50, 100, 250, -1], [25, 50, 100, 250, 'All']],
            scrollX: true,
            columnDefs: [
                { targets: 'no-sort', orderable: false, searchable: false },
                { targets: 'col-agent', visible: {{ $f['agent'] === null ? 'true' : 'false' }} } // one agent chosen: in the title (still in the exports)
            ],
            language: { emptyTable: 'No tickets issued in this period.', zeroRecords: 'No ticket matches this search.' },
            buttons: [
                { extend: 'excelHtml5', text: 'Excel', title: title, footer: true, exportOptions: exportOptions },
                { extend: 'csvHtml5', text: 'CSV', title: title, footer: true, exportOptions: exportOptions },
                { extend: 'pdfHtml5', text: 'PDF', title: title, footer: true, orientation: 'landscape', pageSize: 'A4', exportOptions: exportOptions },
                { extend: 'print', text: 'Print', title: title, footer: true, exportOptions: { columns: ':not(.no-export)' } }
            ],
            // totals of the tickets shown (all pages; the search box narrows them)
            footerCallback: function () {
                var api = this.api();
                var sum = function (col) {
                    var total = 0;
                    api.column(col, { search: 'applied' }).nodes().each(function (cell) {
                        total += parseFloat($(cell).attr('data-order')) || 0;
                    });
                    return total;
                };
                var count = api.rows({ search: 'applied' }).count();
                var issue = sum('.col-issue'), sale = sum('.col-sale'), earned = sale - issue;
                $(api.column(2).footer()).text(count + ' tickets');
                $(api.column('.col-issue').footer()).text(money(issue));
                $(api.column('.col-sale').footer()).text(money(sale));
                $('#tkStatCount').text(count);
                $('#tkStatIssue').text(money(issue));
                $('#tkStatSale').text(money(sale));
                if ($('#tkStatEarned').length) { // only for roles that see profit
                    $(api.column('.col-earned').footer()).text(money(earned)).toggleClass('tk-neg', earned < 0);
                    $('#tkStatEarned').text(money(earned)).closest('.tk-stat').toggleClass('neg', earned < 0);
                }
            }
        });
    });
</script>
@endsection
