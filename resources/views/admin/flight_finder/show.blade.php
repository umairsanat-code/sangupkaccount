@extends('layouts.master')

@php
    use App\Models\FlightSearch;
    use Carbon\Carbon;

    $finished = $search->isFinished();
    $done = $search->status === FlightSearch::DONE;
    $cur = $r['currency'] ?? ($search->currency ?: $params->currency());
    $paxCodes = $params->passengerCodes();
    $multipleRoutes = !$params->isMultiCity() && count($params->airportCombinations()) > 1;
    $adultCount = $params->passengers()['adults'];
    $adultsLabel = $adultCount . ' ' . ($adultCount === 1 ? 'adult' : 'adults') . ($params->hasChildrenOrInfants() ? ' only' : '');

    // ----- formatting helpers (also used by the _option_card and _flights partials)
    $money = function ($value) use ($cur) {
        if ($value === null || $value === '') {
            return '–';
        }
        $value = (float) $value;

        return $cur . ' ' . number_format($value, floor($value) == $value ? 0 : 2);
    };
    $minutes = function ($m) {
        if ($m === null || $m === '') {
            return '–';
        }
        $m = (int) $m;

        return intdiv($m, 60) . 'h ' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT) . 'm';
    };
    $day = function ($date, string $format = 'D j M') {
        try {
            return Carbon::createFromFormat('!Y-m-d', (string) $date)->format($format);
        } catch (\Throwable $e) {
            return (string) $date;
        }
    };
    $clock = function ($iso) {
        return $iso && preg_match('/[T ](\d{2}:\d{2})/', (string) $iso, $m) ? $m[1] : '--:--';
    };
    $nextDay = function ($departure, $arrival) {
        if (!$departure || !$arrival) {
            return '';
        }
        $days = (int) round((strtotime(substr($arrival, 0, 10)) - strtotime(substr($departure, 0, 10))) / 86400);

        return $days > 0 ? ' +' . $days : '';
    };
    $dirLabels = $params->isMultiCity()
        ? array_map(function ($i) { return 'Leg ' . ($i + 1); }, array_keys($params->legs()))
        : ($params->isRoundTrip() ? ['Outbound', 'Return'] : ['Outbound']);
    $sourceNames = ['serpapi' => 'SerpApi', 'estimate' => 'Estimate'];
    $basisText = function (array $row) use ($paxCodes) {
        $all = ($row['price_basis'] ?? 'all') === 'all';
        if (($row['source'] ?? '') === 'estimate') {
            return 'estimate · ' . ($all ? $paxCodes : 'adults only');
        }

        return $all ? 'total · ' . $paxCodes : 'adults only';
    };
    $keyLabels = \App\Services\FlightSearch\SerpApiKeys::LABELS;

    // ----- what was searched
    $dateSummary = $params->isMultiCity()
        ? count($params->legs()) . ' legs, ' . implode(' / ', array_map(function ($leg) { return count($leg['dates'] ?? []); }, $params->legs())) . ' dates'
        : count($params->outboundDates()) . ($params->isRoundTrip() ? ' outbound × ' . count($params->returnDates()) . ' return dates' : ' dates');
    if ($params->isRoundTrip() && ($params->get('min_stay') !== null || $params->get('max_stay') !== null)) {
        $dateSummary .= ' · stay ' . ($params->get('min_stay') ?? 0) . '–' . ($params->get('max_stay') ?? '∞') . ' days';
    }
    $filterBits = [config('flight_search.stops_options.' . $params->get('stops'), $params->get('stops'))];
    if ($params->get('layover_min') !== null || $params->get('layover_max') !== null) {
        $filterBits[] = 'layovers ' . ($params->get('layover_min') ?? 0) . '–' . ($params->get('layover_max') ?? '∞') . ' min';
    }
    if ($params->get('include_airlines')) {
        $filterBits[] = 'only ' . implode(', ', $params->get('include_airlines'));
    }
    if ($params->get('alliances')) {
        $filterBits[] = implode(', ', array_map(function ($a) { return config('flight_search.alliances.' . $a, $a); }, $params->get('alliances')));
    }
    if ($params->get('exclude_airlines')) {
        $filterBits[] = 'not ' . implode(', ', $params->get('exclude_airlines'));
    }
    foreach ($params->directionLimits() as $i => $limit) {
        $bits = [];
        if ($limit['times']) {
            $bits[] = 'departs ' . str_pad($limit['times'][0], 2, '0', STR_PAD_LEFT) . ':00–' . str_pad($limit['times'][1], 2, '0', STR_PAD_LEFT) . ':59';
        }
        if ($limit['max_minutes']) {
            $bits[] = 'max ' . intdiv($limit['max_minutes'], 60) . ' h';
        }
        if ($bits) {
            $filterBits[] = strtolower($dirLabels[$i] ?? 'leg ' . ($i + 1)) . ' ' . implode(', ', $bits);
        }
    }

    // ----- results
    $cheapest = $r['cheapest'] ?? null;
    $best = $r['best'] ?? null;
    $sameCard = $cheapest && $best && $cheapest['key'] === $best['key'] && (float) $cheapest['price'] === (float) $best['price']
        && json_encode($cheapest['directions']) === json_encode($best['directions']);
    $rows = $r['rows'] ?? [];
    $errorCount = array_sum(array_map('count', $r['errors'] ?? []));
    $pct = $search->progress_total > 0 ? min(100, (int) round($search->progress_done * 100 / $search->progress_total)) : 0;
    $highlight = 1 + (float) config('flight_search.results.grid_highlight_pct', 10) / 100;
    $cellClass = function ($price, $min) use ($highlight) {
        if ($min === null || $price === null) {
            return '';
        }

        return abs((float) $price - (float) $min) < 0.005 ? 'min' : ((float) $price <= (float) $min * $highlight ? 'near' : '');
    };
@endphp

@section('title', 'Flight search · ' . $params->routeLabel())

@section('style')
<link href="{{ asset('css/flight-finder.css') }}?v={{ @filemtime(public_path('css/flight-finder.css')) }}" rel="stylesheet">
@endsection

@section('content')
<div class="content-wrapper ff-page">
    <div class="container-fluid pt-3 pb-4">

        {{-- ===== What was searched ===== --}}
        <div class="card mb-3">
            <div class="card-body d-flex flex-wrap justify-content-between align-items-center py-3" style="gap:12px;">
                <div>
                    <h4 class="mb-1">✈️ {{ $params->routeLabel() }}</h4>
                    <div class="ff-meta">
                        <span><b>{{ $search->tripLabel() }}</b></span>
                        <span>{{ $params->cabinLabel() }}</span>
                        <span>{{ $paxCodes }}</span>
                        <span>{{ $dateSummary }}</span>
                        <span>{{ implode(' · ', $filterBits) }}</span>
                    </div>
                    <div class="ff-muted mt-1">
                        Searched {{ $search->created_at->format('d M Y, H:i') }}@if($search->user) by {{ $search->user->name }}@endif
                    </div>
                </div>
                <div class="d-flex flex-wrap" style="gap:8px;">
                    <a href="{{ route('flight_finder.create', ['from' => $search->id]) }}" class="btn btn-outline-secondary"><i class="fa fa-pen"></i> Change search</a>
                    @if($finished)
                        <form method="POST" action="{{ route('flight_finder.again', $search) }}" class="m-0">
                            @csrf
                            <button type="submit" class="btn btn-outline-primary"><i class="fa fa-redo"></i> Run again</button>
                        </form>
                    @endif
                    <a href="{{ route('flight_finder.create') }}" class="btn btn-primary"><i class="fa fa-plus"></i> New search</a>
                </div>
            </div>
        </div>

        @unless($search->status === FlightSearch::FAILED)
            <div class="alert alert-warning ff-banner mb-3">
                <i class="fa fa-exclamation-triangle mr-1"></i> Google Flights prices - re-verify in Amadeus before booking.
            </div>
        @endunless

        {{-- ===== Running (the page starts the search, then shows its progress) ===== --}}
        @unless($finished)
            <div class="card mb-3">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center flex-wrap mb-2" style="gap:8px;">
                        <b id="ffStatus"><span class="spinner-border spinner-border-sm mr-1" role="status"></span> Searching Google Flights…</b>
                        <span class="ff-muted" id="ffDone">@if($search->progress_total > 0){{ $search->progress_done }} / {{ $search->progress_total }} searches done @endif</span>
                    </div>
                    <div class="progress ff-progress">
                        <div class="progress-bar progress-bar-striped progress-bar-animated" id="ffBar" role="progressbar" style="width: {{ max(5, $pct) }}%;" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                    <div class="ff-muted mt-2" id="ffNote">{{ $search->progress_note }}</div>
                    <div class="ff-muted mt-2">Usually 10–40 seconds. The results show here by themselves; if you leave the page, the search goes on and its result will be in the search history.</div>
                </div>
            </div>
        @endunless

        {{-- ===== Failed ===== --}}
        @if($search->status === FlightSearch::FAILED)
            <div class="alert alert-danger">
                <b>The search did not finish.</b> {{ $search->error }}
                @if($canSettings && \Illuminate\Support\Str::contains((string) $search->error, 'Settings'))
                    <a href="{{ route('flight_finder.settings') }}" class="alert-link ml-1">Open Settings</a>
                @endif
            </div>
        @endif

        {{-- ===== Results ===== --}}
        @if($done)
            <div class="ff-meta mb-3">
                <span>Prices: <b>{{ $r['source_label'] ?? 'none found' }}</b></span>
                @if(!empty($r['counts']))
                    <span>
                        <b>{{ $r['counts']['priced'] }}</b> of {{ $r['counts']['pairs'] }}
                        {{ $params->isMultiCity() ? 'date combinations' : ($params->isRoundTrip() ? 'date pairs' : 'dates') }} priced
                    </span>
                @endif
                @if(!empty($r['serpapi']['keys']))
                    <span>
                        SerpApi searches left:
                        @foreach($r['serpapi']['keys'] as $name => $info)
                            {{ strtolower($keyLabels[$name] ?? $name) }}
                            <b>{{ !empty($info['ok']) ? $info['searches_left'] : '?' }}</b>@if(!empty($info['ok']) && !empty($info['per_month']))<span class="ff-muted">/{{ $info['per_month'] }}</span>@endif{{ $loop->last ? '' : ',' }}
                        @endforeach
                        @if($canSettings)<a href="{{ route('flight_finder.settings') }}" class="ml-1" title="SerpApi keys"><i class="fa fa-cog"></i></a>@endif
                    </span>
                @endif
                @if($search->from_cache)
                    <span class="badge badge-info">Same search less than {{ config('flight_search.cache_minutes') }} min before: results reused</span>
                @endif
                @if(!empty($r['generated_at']))
                    <span>prices from {{ Carbon::parse($r['generated_at'])->timezone(config('app.timezone'))->format('d M, H:i') }}</span>
                @endif
            </div>

            @foreach($r['notices'] ?? [] as $notice)
                <div class="alert alert-info py-2 mb-2"><i class="fa fa-info-circle mr-1"></i> {{ $notice }}</div>
            @endforeach

            @if(!empty($r['estimate']))
                <div class="alert alert-warning py-2">
                    <b>Estimated (sum of one-ways):</b> these multi-city prices add up one-way prices{{ $params->hasChildrenOrInfants() ? ' for the adults only' : '' }}.
                    The real multi-city fare can be different: price the itinerary in Amadeus.
                </div>
            @endif

            @if($errorCount)
                <details class="mb-3 small">
                    <summary class="text-danger font-weight-bold">{{ $errorCount }} price source {{ $errorCount === 1 ? 'error' : 'errors' }} during the search</summary>
                    <ul class="mb-1 mt-1">
                        @foreach($r['errors'] as $source => $messages)
                            @foreach($messages as $message)
                                <li><b>{{ $sourceNames[$source] ?? $source }}:</b> {{ $message }}</li>
                            @endforeach
                        @endforeach
                    </ul>
                    <span class="ff-muted">Details (with the search parameters) are in the app log, marked [flight-finder].</span>
                </details>
            @endif

            @if(!$cheapest)
                <div class="card mb-3">
                    <div class="card-body text-center py-5">
                        <div style="font-size:34px;">🛫</div>
                        <h5 class="mt-2">No prices found</h5>
                        <div class="ff-muted">Google Flights had no price for these dates and filters. Try other dates, fewer filters (stops, airlines, times) or nearby airports.</div>
                    </div>
                </div>
            @else
                {{-- cards --}}
                <div class="ff-cards">
                    @if($sameCard)
                        @include('admin.flight_finder._option_card', ['row' => $cheapest, 'kind' => 'cheapest', 'tags' => ['Cheapest', 'Best'], 'cardId' => 'ffCopyCheapest'])
                    @else
                        @include('admin.flight_finder._option_card', ['row' => $cheapest, 'kind' => 'cheapest', 'tags' => ['Cheapest'], 'cardId' => 'ffCopyCheapest'])
                        @if($best)
                            @include('admin.flight_finder._option_card', ['row' => $best, 'kind' => 'best', 'tags' => ['Best'], 'cardId' => 'ffCopyBest'])
                        @endif
                    @endif
                </div>
                <div class="ff-muted mb-3">
                    <b>Best</b> = lowest of price + {{ $cur }} {{ config('flight_search.scoring.per_stop') }} per stop + {{ $cur }} {{ config('flight_search.scoring.per_extra_hour') }}
                    per hour slower than the fastest option.@if($sameCard) Here the cheapest option is also the best one.@endif
                    @if(($r['basis_directions'] ?? 0) && ($r['basis_directions'] ?? 0) < ($r['directions'] ?? 0))
                        Stops, layovers and travel time compare the first {{ $r['basis_directions'] === 1 ? 'flight' : $r['basis_directions'] . ' flights' }} of each option
                        (SerpApi loads the later flights for the cheapest and the best option only).
                    @endif
                </div>

                {{-- ranked table --}}
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:6px;">
                        <h3 class="card-title">Top {{ count($rows) }} {{ count($rows) === 1 ? 'option' : 'options' }}</h3>
                        <span class="ff-muted">Click Price, Stops, Longest layover or Travel time to sort. <b>Copy</b> copies the option for Amadeus.</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 ff-table" id="ffTable">
                                <thead>
                                    <tr>
                                        <th class="no-sort">Dates</th>
                                        <th>Price</th>
                                        <th class="no-sort">Airlines</th>
                                        <th>Stops</th>
                                        <th>Longest layover</th>
                                        <th>Travel time</th>
                                        <th class="no-sort"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($rows as $index => $row)
                                        <tr>
                                            <td class="dates">
                                                @if($params->isMultiCity())
                                                    @foreach($row['dates'] as $i => $date)
                                                        <div>{{ $day($date) }} <span class="ff-muted">{{ $row['routes'][$i] ?? '' }}</span></div>
                                                    @endforeach
                                                @elseif($params->isRoundTrip())
                                                    {{ $day($row['dates'][0]) }} → {{ $day($row['dates'][1] ?? null) }}
                                                    <span class="sub">
                                                        {{ \App\Services\FlightSearch\PairBuilder::daysBetween($row['dates'][0], $row['dates'][1]) }} nights{{ $multipleRoutes ? ' · ' . $row['routes'][0] : '' }}
                                                    </span>
                                                @else
                                                    {{ $day($row['dates'][0]) }}
                                                    @if($multipleRoutes)<span class="sub">{{ $row['routes'][0] }}</span>@endif
                                                @endif
                                                @if(!empty($row['note']))
                                                    <span class="sub text-wrap" style="color:#92400e; max-width:260px;">{{ $row['note'] }}</span>
                                                @endif
                                            </td>
                                            <td data-order="{{ $row['price'] ?? 999999999 }}">
                                                <span class="price">{{ $money($row['price']) }}</span>
                                                <span class="sub">{{ $basisText($row) }}</span>
                                            </td>
                                            <td>{{ !empty($row['airlines']) ? implode(', ', $row['airlines']) : '–' }}</td>
                                            <td data-order="{{ $row['stops'] ?? 99 }}">{{ $row['stops'] ?? '–' }}</td>
                                            <td data-order="{{ $row['longest_layover'] ?? 99999 }}">
                                                {{ $row['longest_layover'] === null ? '–' : ($row['longest_layover'] ? $minutes($row['longest_layover']) : 'none') }}
                                            </td>
                                            <td data-order="{{ $row['duration'] ?? 999999 }}">{{ $minutes($row['duration']) }}</td>
                                            <td class="text-right ff-actions">
                                                @if(!empty($row['directions']))
                                                    <button type="button" class="btn btn-sm btn-light ff-details-btn" aria-expanded="false"><i class="fa fa-chevron-down"></i> Flights</button>
                                                @endif
                                                <button type="button" class="btn btn-sm btn-outline-primary ff-copy" data-copy="ffCopyRow{{ $index }}" title="Copy for Amadeus" aria-label="Copy for Amadeus"><i class="fa fa-copy"></i> Copy</button>
                                                <textarea id="ffCopyRow{{ $index }}" class="form-control form-control-sm d-none mt-1" rows="8" readonly>{{ $row['copy'] ?? '' }}</textarea>
                                                <div class="d-none ff-details-src">@include('admin.flight_finder._flights', ['row' => $row])</div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif

            {{-- round trip: price grid (Google's price calendar, or the flights checked one by one) --}}
            @if(!empty($r['grid']) && $r['grid']['out'] && $r['grid']['ret'])
                @php
                    $grid = $r['grid'];
                    $gridCalendar = ($grid['basis'] ?? 'calendar') === 'calendar';
                @endphp
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:6px;">
                        <h3 class="card-title">Price grid · outbound × return</h3>
                        <span class="ff-muted">
                            Round-trip price, {{ $gridCalendar ? $adultsLabel : 'every passenger' }}.
                            <span class="ff-badge" style="background:#059669;color:#fff;">cheapest</span>
                            <span class="ff-badge" style="background:#d1fae5;color:#065f46;">within {{ config('flight_search.results.grid_highlight_pct') }}%</span>
                        </span>
                    </div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="ff-grid-table">
                                <thead>
                                    <tr>
                                        <th class="text-left">Out ↓ / Back →</th>
                                        @foreach($grid['ret'] as $ret)
                                            <th>{{ $day($ret, 'D') }}<br>{{ $day($ret, 'j M') }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($grid['out'] as $out)
                                        <tr>
                                            <th class="text-left">{{ $day($out) }}</th>
                                            @foreach($grid['ret'] as $ret)
                                                @php $cell = $grid['cells'][$out . '|' . $ret] ?? null; @endphp
                                                @if(!$cell)
                                                    <td class="none" title="Not searched (return before outbound or outside the stay limits)">·</td>
                                                @elseif($cell['price'] === null)
                                                    <td class="noprice" title="No price found">no price</td>
                                                @else
                                                    <td class="{{ $cellClass($cell['price'], $grid['min']) }}" title="{{ $day($out) }} → {{ $day($ret) }} · {{ $cell['route'] }}">
                                                        {{ number_format((float) $cell['price'], 0) }}
                                                        @if($grid['multiple_routes'])<small>{{ $cell['route'] }}</small>@endif
                                                    </td>
                                                @endif
                                            @endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        <div class="ff-muted mt-2">
                            @if($gridCalendar)
                                Prices in {{ $cur }} from Google’s price calendar (round-trip fares, any stops). The options above were checked again with every passenger and filter.
                            @else
                                Prices in {{ $cur }}: the cheapest round-trip flight of each date pair with every passenger and filter.
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            {{-- one way: price per date (Phase A) --}}
            @if(!empty($r['by_date']['dates']))
                @php $byDate = $r['by_date']; @endphp
                <div class="card mb-3">
                    <div class="card-header"><h3 class="card-title">Price per date</h3></div>
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="ff-grid-table">
                                <thead>
                                    <tr>
                                        @foreach($byDate['dates'] as $date => $cell)
                                            <th>{{ $day($date, 'D') }}<br>{{ $day($date, 'j M') }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr>
                                        @foreach($byDate['dates'] as $date => $cell)
                                            @if($cell['price'] === null)
                                                <td class="noprice">no price</td>
                                            @else
                                                <td class="{{ $cellClass($cell['price'], $byDate['min']) }}" title="{{ $cell['route'] }}">
                                                    {{ number_format((float) $cell['price'], 0) }}
                                                    @if($byDate['multiple_routes'])<small>{{ $cell['route'] }}</small>@endif
                                                </td>
                                            @endif
                                        @endforeach
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="ff-muted mt-2">
                            @if(($byDate['basis'] ?? 'calendar') === 'calendar')
                                Prices in {{ $cur }} for {{ $adultsLabel }}, from Google’s price calendar (any stops). The options above were checked again with every passenger and filter.
                            @else
                                Prices in {{ $cur }}: the cheapest flight of each date with every passenger and filter.
                            @endif
                        </div>
                    </div>
                </div>
            @endif

            {{-- multi-city: date combinations ranked by the sum of one-way prices (Phase A) --}}
            @if(!empty($r['combinations']))
                <div class="card mb-3">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:6px;">
                        <h3 class="card-title">Cheapest date combinations · sum of one-way prices</h3>
                        <span class="ff-muted">{{ $adultsLabel }} · estimates</span>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-sm mb-0 ff-table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        @foreach($params->legs() as $i => $leg)
                                            <th>Leg {{ $i + 1 }} · {{ $leg['origin'] }}-{{ $leg['destination'] }}</th>
                                        @endforeach
                                        <th>Sum</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($r['combinations'] as $k => $combination)
                                        <tr>
                                            <td>{{ $k + 1 }}</td>
                                            @foreach($combination['dates'] as $i => $date)
                                                <td>{{ $day($date) }}<span class="sub">{{ $combination['prices'][$i] === null ? 'no price' : $money($combination['prices'][$i]) }}</span></td>
                                            @endforeach
                                            <td class="price">{{ $combination['total'] === null ? 'no price' : $money($combination['total']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endif

            @php
                $usedByKey = array_filter($r['serpapi_used_by_key'] ?? []);
                $usedTotal = (int) ($r['serpapi_used'] ?? 0);
            @endphp
            <div class="ff-muted">
                @if($search->from_cache)
                    These results were reused, so this search used no SerpApi search.
                @else
                    This search used {{ $usedTotal }} SerpApi {{ $usedTotal === 1 ? 'search' : 'searches' }}@if(count($usedByKey) > 1 || ($usedByKey && !isset($usedByKey[\App\Services\FlightSearch\SerpApiKeys::MAIN])))
                        ({{ implode(', ', array_map(function ($name, $count) use ($keyLabels) { return strtolower($keyLabels[$name] ?? $name) . ' ' . $count; }, array_keys($usedByKey), $usedByKey)) }})@endif.
                @endif
            </div>
        @endif
    </div>
</div>
@endsection

@section('script')
<script>
    window.FF_CONFIG = {
        page: 'show',
        statusUrl: @json(route('flight_finder.status', $search)),
        runUrl: @json(route('flight_finder.run', $search)),
        status: @json($search->status),
        finished: @json($finished)
    };
</script>
<script src="{{ asset('js/flight-finder.js') }}?v={{ @filemtime(public_path('js/flight-finder.js')) }}"></script>
@endsection
