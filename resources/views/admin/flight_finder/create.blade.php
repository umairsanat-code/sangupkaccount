@extends('layouts.master')

@php
    use App\Models\FlightSearch;
    $limits = config('flight_search.limits');
    $hourOptions = function ($selected, bool $end) {
        $html = '<option value="">any time</option>';
        for ($h = 0; $h < 24; $h++) {
            $html .= '<option value="' . $h . '"' . ($selected !== null && (int) $selected === $h ? ' selected' : '') . '>'
                . str_pad($h, 2, '0', STR_PAD_LEFT) . ($end ? ':59' : ':00') . '</option>';
        }

        return $html;
    };
    $statusBadge = [
        FlightSearch::QUEUED  => 'badge-secondary',
        FlightSearch::RUNNING => 'badge-info',
        FlightSearch::DONE    => 'badge-success',
        FlightSearch::FAILED  => 'badge-danger',
    ];
    $passengers = [
        ['id' => 'ffAdults',  'name' => 'adults',       'label' => 'Adults',          'hint' => '12+',     'min' => 1],
        ['id' => 'ffChildren', 'name' => 'children',    'label' => 'Children',        'hint' => '2–11',    'min' => 0],
        ['id' => 'ffInfSeat', 'name' => 'infants_seat', 'label' => 'Infants in seat', 'hint' => 'under 2', 'min' => 0],
        ['id' => 'ffInfLap',  'name' => 'infants_lap',  'label' => 'Infants on lap',  'hint' => 'under 2', 'min' => 0],
    ];
    // "More options" opens by itself when the search being changed uses one of them
    $moreUsed = $form['min_stay'] !== null || $form['max_stay'] !== null || $form['include_airlines'] || $form['exclude_airlines'] || $form['alliances']
        || $form['out_time_from'] !== null || $form['out_time_to'] !== null || $form['ret_time_from'] !== null || $form['ret_time_to'] !== null
        || $form['out_max_hours'] || $form['ret_max_hours'] || $form['stops'] !== config('flight_search.defaults.stops')
        || (string) $form['layover_min'] !== (string) config('flight_search.defaults.layover_min')
        || (string) $form['layover_max'] !== (string) config('flight_search.defaults.layover_max');
@endphp

@section('title', 'Cheapest Flight Finder')

@section('style')
<link href="{{ asset('css/flight-finder.css') }}?v={{ @filemtime(public_path('css/flight-finder.css')) }}" rel="stylesheet">
@endsection

@section('content')
<div class="content-wrapper ff-page">
    <div class="container-fluid pt-3 pb-4 ff-narrow">

        <div class="d-flex flex-wrap justify-content-between align-items-end mb-2" style="gap:8px;">
            <div>
                <h4 class="mb-0">✈️ Cheapest Flight Finder</h4>
                <div class="ff-help">Pick every date the passenger could travel: you get the cheapest and the best option on Google Flights. Book in Amadeus.</div>
            </div>
            <div class="d-flex" style="gap:6px;">
                <a href="{{ route('flight_finder.history') }}" class="btn btn-sm btn-outline-secondary"><i class="fa fa-history"></i> History</a>
                @if($canSettings)
                    <a href="{{ route('flight_finder.settings') }}" class="btn btn-sm btn-outline-secondary"><i class="fa fa-cog"></i> Settings</a>
                @endif
            </div>
        </div>

        @unless($keysSet)
            <div class="alert alert-warning py-2">
                <i class="fa fa-key mr-1"></i> No SerpApi key is set up yet, so searches can’t run.
                @if($canSettings)
                    <a href="{{ route('flight_finder.settings') }}" class="alert-link">Add the keys in Settings</a>.
                @else
                    Ask an admin to add it on Flight Finder → Settings.
                @endif
            </div>
        @endunless
        @if(session('again_failed'))
            <div class="alert alert-warning py-2">
                This saved search can’t run again as it was (for example some of its dates are in the past now). It is loaded below: change the dates and search again.
            </div>
        @endif
        @if($errors->any())
            <div class="alert alert-danger py-2">
                <ul class="mb-0 pl-3">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('flight_finder.store') }}" id="ffForm" class="card ff-search {{ $moreUsed ? 'ff-more-open' : '' }}" autocomplete="off">
            @csrf
            <div class="card-body">

                {{-- ===== trip type · passengers · cabin · currency ===== --}}
                <div class="ff-toprow">
                    <div class="ff-trip" role="radiogroup" aria-label="Trip type">
                        @foreach(FlightSearch::TRIP_TYPES as $value => $label)
                            <label class="{{ $form['trip_type'] === $value ? 'active' : '' }}">
                                <input type="radio" name="trip_type" value="{{ $value }}" {{ $form['trip_type'] === $value ? 'checked' : '' }}> {{ $label }}
                            </label>
                        @endforeach
                    </div>

                    <div class="ff-dd">
                        <button type="button" class="ff-dd-btn" data-pop="#ffPaxPop" aria-haspopup="true" aria-expanded="false">
                            <i class="fa fa-user"></i> <span id="ffPaxText">{{ $form['adults'] }} {{ (int) $form['adults'] === 1 ? 'adult' : 'adults' }}</span> <i class="fa fa-caret-down"></i>
                        </button>
                        <div class="ff-pop ff-pax-pop" id="ffPaxPop">
                            @foreach($passengers as $pax)
                                <div class="ff-pax-row">
                                    <label for="{{ $pax['id'] }}">{{ $pax['label'] }} <span class="ff-muted font-weight-normal">{{ $pax['hint'] }}</span></label>
                                    <div class="ff-stepper">
                                        <button type="button" data-step="-1" aria-label="One {{ strtolower($pax['label']) }} less">−</button>
                                        <input type="number" id="{{ $pax['id'] }}" name="{{ $pax['name'] }}" min="{{ $pax['min'] }}" max="{{ $pax['min'] ? $limits['max_passengers'] : $limits['max_passengers'] - 1 }}" value="{{ $form[$pax['name']] }}">
                                        <button type="button" data-step="1" aria-label="One {{ strtolower($pax['label']) }} more">+</button>
                                    </div>
                                </div>
                            @endforeach
                            <div class="d-flex justify-content-between align-items-center mt-2" style="gap:8px;">
                                <span id="ffPaxMsg" class="text-danger small font-weight-bold"></span>
                                <button type="button" class="btn btn-sm btn-primary ff-pop-done">Done</button>
                            </div>
                        </div>
                    </div>

                    <select class="ff-select" id="ffCabin" name="cabin" aria-label="Cabin">
                        @foreach(config('flight_search.cabins') as $value => $label)
                            <option value="{{ $value }}" {{ $form['cabin'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                    <select class="ff-select" id="ffCurrency" name="currency" aria-label="Currency">
                        @foreach(config('flight_search.currencies') as $code)
                            <option value="{{ $code }}" {{ $form['currency'] === $code ? 'selected' : '' }}>{{ $code }}</option>
                        @endforeach
                    </select>
                </div>

                {{-- ===== round trip / one way: From ⇄ To · Depart · Return ===== --}}
                <div class="ff-simple">
                    <div class="ff-bar">
                        <div class="ff-field ff-place">
                            <label for="ffOrigin">From</label>
                            <div class="ff-ac">
                                <input type="text" class="ff-code" id="ffOrigin" name="origin" value="{{ $form['origin'] }}" placeholder="City or airport" maxlength="40" autocomplete="off">
                            </div>
                            <span class="ff-airport-name"></span>
                        </div>
                        <button type="button" class="ff-swap" id="ffSwap" title="Swap From and To" aria-label="Swap From and To"><i class="fa fa-exchange-alt"></i></button>
                        <div class="ff-field ff-place">
                            <label for="ffDestination">To</label>
                            <div class="ff-ac">
                                <input type="text" class="ff-code" id="ffDestination" name="destination" value="{{ $form['destination'] }}" placeholder="City or airport" maxlength="40" autocomplete="off">
                            </div>
                            <span class="ff-airport-name"></span>
                        </div>
                        <div class="ff-field ff-when">
                            <label id="ffOutboundLabel">Depart</label>
                            <button type="button" class="ff-date-btn" data-pop="#ffOutPop" aria-haspopup="true" aria-expanded="false"><span class="ff-date-text" id="ffOutText"></span></button>
                            <div class="ff-pop ff-date-pop" id="ffOutPop">
                                <div id="ffOutbound"></div>
                                <div class="ff-pop-foot">
                                    <span class="ff-muted">Click every day that works · Shift+click adds the days between · up to {{ $limits['max_dates'] }}</span>
                                    <button type="button" class="btn btn-sm btn-primary ff-pop-done">Done</button>
                                </div>
                            </div>
                        </div>
                        <div class="ff-field ff-when ff-rt-only">
                            <label>Return</label>
                            <button type="button" class="ff-date-btn" data-pop="#ffRetPop" aria-haspopup="true" aria-expanded="false"><span class="ff-date-text" id="ffRetText"></span></button>
                            <div class="ff-pop ff-date-pop" id="ffRetPop">
                                <div id="ffReturn"></div>
                                <div class="ff-pop-foot">
                                    <span class="ff-muted">Each depart date is paired with each return date on or after it · up to {{ $limits['max_dates'] }}</span>
                                    <button type="button" class="btn btn-sm btn-primary ff-pop-done">Done</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="form-row ff-nearby mt-2">
                        <div class="col-md-6 mb-2">
                            <div class="ff-extra" id="ffOriginExtra" data-for="#ffOrigin" data-name="origin_extra[]">
                                <div class="ff-tags">
                                    <span class="ff-tags-label">Also from</span>
                                    <div class="ff-ac"><input type="text" class="form-control ff-code ff-tag-input" placeholder="airport" maxlength="40" autocomplete="off" aria-label="Add an origin airport"></div>
                                </div>
                                <div class="ff-suggest"></div>
                            </div>
                        </div>
                        <div class="col-md-6 mb-2">
                            <div class="ff-extra" id="ffDestinationExtra" data-for="#ffDestination" data-name="destination_extra[]">
                                <div class="ff-tags">
                                    <span class="ff-tags-label">Also to</span>
                                    <div class="ff-ac"><input type="text" class="form-control ff-code ff-tag-input" placeholder="airport" maxlength="40" autocomplete="off" aria-label="Add a destination airport"></div>
                                </div>
                                <div class="ff-suggest"></div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ===== multi-city: one line per flight ===== --}}
                <div class="ff-multi">
                    <div id="ffLegs"></div>
                    <div class="d-flex flex-wrap align-items-center" style="gap:8px 14px;">
                        <button type="button" class="btn btn-sm btn-outline-primary" id="ffAddLeg"><i class="fa fa-plus"></i> Add flight</button>
                        <span class="ff-inline">
                            Days between flights
                            <input type="number" class="form-control form-control-sm" id="ffGapMin" name="leg_min_gap" min="0" max="{{ $limits['max_gap_days'] }}" value="{{ $form['leg_min_gap'] }}" aria-label="Min days between flights">
                            to
                            <input type="number" class="form-control form-control-sm" id="ffGapMax" name="leg_max_gap" min="0" max="{{ $limits['max_gap_days'] }}" value="{{ $form['leg_max_gap'] }}" aria-label="Max days between flights">
                        </span>
                    </div>
                </div>

                {{-- ===== options · size · search ===== --}}
                <div class="ff-actionrow">
                    <div class="d-flex flex-wrap align-items-center" style="gap:6px 16px;">
                        <div class="custom-control custom-checkbox ff-simple">
                            <input type="hidden" name="nearby" value="0">
                            <input type="checkbox" class="custom-control-input" id="ffNearby" name="nearby" value="1" {{ $form['nearby'] ? 'checked' : '' }}>
                            <label class="custom-control-label" for="ffNearby">Nearby airports</label>
                        </div>
                        <button type="button" class="btn btn-link btn-sm p-0 ff-more-btn" id="ffMoreBtn" aria-expanded="{{ $moreUsed ? 'true' : 'false' }}" aria-controls="ffMore">
                            <i class="fa fa-sliders-h"></i> More options <span id="ffMoreCount"></span> <i class="fa fa-caret-down"></i>
                        </button>
                    </div>
                    <div class="ff-go">
                        <div class="ff-size" id="ffSize" aria-live="polite"></div>
                        <button type="submit" class="btn btn-primary ff-submit" id="ffSubmit"><i class="fa fa-search"></i> Search</button>
                    </div>
                </div>

                {{-- ===== more options ===== --}}
                <div class="ff-more" id="ffMore">
                    <div class="form-row">
                        <div class="form-group col-6 col-md-2 ff-rt-only">
                            <label for="ffMinStay">Min stay</label>
                            <div class="input-group input-group-sm">
                                <input type="number" class="form-control" id="ffMinStay" name="min_stay" min="0" max="{{ $limits['max_stay_days'] }}" value="{{ $form['min_stay'] }}" placeholder="any">
                                <div class="input-group-append"><span class="input-group-text">days</span></div>
                            </div>
                        </div>
                        <div class="form-group col-6 col-md-2 ff-rt-only">
                            <label for="ffMaxStay">Max stay</label>
                            <div class="input-group input-group-sm">
                                <input type="number" class="form-control" id="ffMaxStay" name="max_stay" min="0" max="{{ $limits['max_stay_days'] }}" value="{{ $form['max_stay'] }}" placeholder="any">
                                <div class="input-group-append"><span class="input-group-text">days</span></div>
                            </div>
                        </div>
                        <div class="form-group col-md-3">
                            <label for="ffStops">Stops</label>
                            <select class="custom-select custom-select-sm" id="ffStops" name="stops">
                                @foreach(config('flight_search.stops_options') as $value => $label)
                                    <option value="{{ $value }}" {{ $form['stops'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group col-md-5">
                            <label for="ffLayMin">Layover</label>
                            <div class="ff-inline">
                                <div class="input-group input-group-sm">
                                    <input type="number" class="form-control" id="ffLayMin" name="layover_min" min="0" max="1440" value="{{ $form['layover_min'] }}" placeholder="any" aria-label="Shortest layover">
                                    <div class="input-group-append"><span class="input-group-text">min</span></div>
                                </div>
                                to
                                <div class="input-group input-group-sm">
                                    <input type="number" class="form-control" id="ffLayMax" name="layover_max" min="1" max="2880" value="{{ $form['layover_max'] }}" placeholder="any" aria-label="Longest layover">
                                    <div class="input-group-append"><span class="input-group-text">min</span></div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label for="ffInclude">Only these airlines</label>
                            <input type="text" class="form-control form-control-sm text-uppercase" id="ffInclude" name="include_airlines"
                                   value="{{ implode(', ', (array) $form['include_airlines']) }}" placeholder="e.g. IB, BA (2-letter codes)" maxlength="60">
                        </div>
                        <div class="form-group col-md-4">
                            <label>Or alliance</label>
                            <div class="pt-1">
                                @foreach(config('flight_search.alliances') as $value => $label)
                                    <div class="custom-control custom-checkbox custom-control-inline">
                                        <input type="checkbox" class="custom-control-input" id="ffAlliance{{ $loop->index }}" name="alliances[]" value="{{ $value }}"
                                            {{ in_array($value, (array) $form['alliances'], true) ? 'checked' : '' }}>
                                        <label class="custom-control-label font-weight-normal" for="ffAlliance{{ $loop->index }}">{{ $label }}</label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="form-group col-md-4">
                            <label for="ffExclude">Exclude airlines</label>
                            <input type="text" class="form-control form-control-sm text-uppercase" id="ffExclude" name="exclude_airlines"
                                   value="{{ implode(', ', (array) $form['exclude_airlines']) }}" placeholder="e.g. FR, U2" maxlength="60">
                        </div>
                    </div>
                    <div class="text-danger small font-weight-bold mb-2" id="ffAirlineMsg"></div>

                    <div class="form-row ff-simple">
                        <div class="form-group col-md-4">
                            <label>Outbound departs</label>
                            <div class="ff-inline">
                                <select class="custom-select custom-select-sm" name="out_time_from" aria-label="Outbound departs from">{!! $hourOptions($form['out_time_from'], false) !!}</select>
                                to
                                <select class="custom-select custom-select-sm" name="out_time_to" aria-label="Outbound departs until">{!! $hourOptions($form['out_time_to'], true) !!}</select>
                            </div>
                        </div>
                        <div class="form-group col-md-2">
                            <label for="ffOutMax">Outbound max</label>
                            <div class="input-group input-group-sm">
                                <input type="number" class="form-control" id="ffOutMax" name="out_max_hours" min="1" max="99" value="{{ $form['out_max_hours'] }}" placeholder="any">
                                <div class="input-group-append"><span class="input-group-text">h</span></div>
                            </div>
                        </div>
                        <div class="form-group col-md-4 ff-rt-only">
                            <label>Return departs</label>
                            <div class="ff-inline">
                                <select class="custom-select custom-select-sm" name="ret_time_from" aria-label="Return departs from">{!! $hourOptions($form['ret_time_from'], false) !!}</select>
                                to
                                <select class="custom-select custom-select-sm" name="ret_time_to" aria-label="Return departs until">{!! $hourOptions($form['ret_time_to'], true) !!}</select>
                            </div>
                        </div>
                        <div class="form-group col-md-2 ff-rt-only">
                            <label for="ffRetMax">Return max</label>
                            <div class="input-group input-group-sm">
                                <input type="number" class="form-control" id="ffRetMax" name="ret_max_hours" min="1" max="99" value="{{ $form['ret_max_hours'] }}" placeholder="any">
                                <div class="input-group-append"><span class="input-group-text">h</span></div>
                            </div>
                        </div>
                    </div>
                    <div class="ff-multi ff-muted">Departure times and the longest travel time of each flight are under that flight, above.</div>
                </div>
            </div>
        </form>

        {{-- ===== Recent searches ===== --}}
        @if($recent->count())
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center py-2">
                    <h3 class="card-title">Recent searches</h3>
                    <a href="{{ route('flight_finder.history') }}" class="small font-weight-bold">All searches</a>
                </div>
                <div class="list-group list-group-flush">
                    @foreach($recent as $item)
                        <a href="{{ route('flight_finder.show', $item) }}" class="list-group-item list-group-item-action py-2 d-flex flex-wrap justify-content-between align-items-center" style="gap:6px;">
                            <span>
                                <b>{{ $item->summary }}</b>
                                <span class="ff-muted ml-1">{{ $item->tripLabel() }} · {{ $item->created_at->diffForHumans() }}@if($item->user && $item->user_id !== auth()->id()) · {{ $item->user->name }}@endif</span>
                            </span>
                            <span>
                                @if($item->cheapest_price !== null)
                                    <b class="mr-2">{{ $item->currency }} {{ number_format($item->cheapest_price, 0) }}</b>
                                @endif
                                <span class="badge {{ $statusBadge[$item->status] ?? 'badge-secondary' }}">{{ $item->statusLabel() }}</span>
                            </span>
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

@section('script')
<script>
    window.FF_CONFIG = {
        page: 'create',
        today: @json($today),
        airportsUrl: @json(route('flight_finder.airports')),
        quotaUrl: @json($keysSet ? route('flight_finder.quota') : null),
        keysSet: @json($keysSet),
        limits: @json($limits),
        defaults: @json(config('flight_search.defaults')),
        plan: {
            topPairs: {{ max(1, (int) config('flight_search.phase_b.top_pairs', 3)) }},
            topMulti: {{ max(1, (int) config('flight_search.phase_b.top_multi_city', 3)) }},
            calendarDays: {{ max(1, (int) config('flight_search.serpapi.calendar_max_days', 60)) }},
            tripDays: {{ (int) config('flight_search.serpapi.calendar_trip_days', 23) }},
            directMax: {{ max(1, (int) config('flight_search.serpapi.max_direct_checks', 12)) }}
        },
        form: @json($form)
    };
</script>
<script src="{{ asset('js/flight-finder.js') }}?v={{ @filemtime(public_path('js/flight-finder.js')) }}"></script>
@endsection
