@extends('layouts.master')

@php
    use App\Services\FlightSearch\SerpApiKeys;
    $help = [
        SerpApiKeys::MAIN   => 'Every search uses this key first.',
        SerpApiKeys::BACKUP => 'A second SerpApi account. Searches switch to it by themselves when the main key has no searches left this month, reaches its hourly limit, or is refused.',
    ];
@endphp

@section('title', 'Flight Finder settings')

@section('style')
<link href="{{ asset('css/flight-finder.css') }}?v={{ @filemtime(public_path('css/flight-finder.css')) }}" rel="stylesheet">
@endsection

@section('content')
<div class="content-wrapper ff-page">
    <div class="container-fluid pt-3 pb-4" style="max-width:980px;">
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3" style="gap:10px;">
            <div>
                <h4 class="mb-0">⚙️ Flight Finder settings</h4>
                <div class="ff-help">The SerpApi keys the Cheapest Flight Finder searches Google Flights with. Only admins see this page.</div>
            </div>
            <a href="{{ route('flight_finder.create') }}" class="btn btn-outline-secondary"><i class="fa fa-arrow-left"></i> Flight Finder</a>
        </div>

        @if($errors->any())
            <div class="alert alert-danger">
                <ul class="mb-0 pl-3">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('flight_finder.settings.update') }}" autocomplete="off">
            @csrf
            <div class="card mb-3">
                <div class="card-header"><h3 class="card-title">SerpApi keys</h3></div>
                <div class="card-body">
                    @foreach(SerpApiKeys::LABELS as $name => $label)
                        <div class="form-group {{ $loop->last ? 'mb-1' : 'mb-4' }}">
                            <label for="ffKey{{ $name }}">{{ $label }}
                                @if($saved[$name])
                                    <span class="ff-key-saved"><i class="fa fa-lock"></i> saved{{ $saved[$name]['hint'] ? ' · ends in ' . $saved[$name]['hint'] : '' }}</span>
                                @else
                                    <span class="ff-muted font-weight-normal">not set</span>
                                @endif
                            </label>
                            <div class="input-group ff-key-input">
                                <input type="password" class="form-control" id="ffKey{{ $name }}" name="{{ $name }}_key" maxlength="200" autocomplete="new-password" spellcheck="false"
                                       placeholder="{{ $saved[$name] ? 'leave empty to keep the saved key' : 'paste the API key from serpapi.com → Manage API key' }}">
                                <div class="input-group-append">
                                    <button type="button" class="btn btn-outline-secondary ff-key-show" data-for="#ffKey{{ $name }}" title="Show what you typed" aria-label="Show what you typed"><i class="fa fa-eye"></i></button>
                                </div>
                            </div>
                            <small class="form-text">{{ $help[$name] }}</small>
                            @if($saved[$name])
                                <div class="custom-control custom-checkbox mt-1">
                                    <input type="checkbox" class="custom-control-input" id="ffRemove{{ $name }}" name="remove_{{ $name }}" value="1">
                                    <label class="custom-control-label ff-muted font-weight-normal" for="ffRemove{{ $name }}">Remove the saved {{ strtolower($label) }}</label>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
                <div class="card-footer d-flex flex-wrap justify-content-between align-items-center" style="gap:8px;">
                    <span class="ff-muted">Keys are stored encrypted and are never shown again in full.</span>
                    <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save keys</button>
                </div>
            </div>
        </form>

        <div class="card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h3 class="card-title">Searches left</h3>
                <button type="button" class="btn btn-sm btn-outline-primary" id="ffCheckKeys"><i class="fa fa-sync-alt"></i> Check again</button>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table mb-0 ff-table">
                        <thead>
                            <tr>
                                <th>Key</th>
                                <th>Status</th>
                                <th>Left this month</th>
                                <th>Used this month</th>
                                <th>Left this hour</th>
                                <th>Plan</th>
                            </tr>
                        </thead>
                        <tbody id="ffKeyRows">
                            @foreach(SerpApiKeys::LABELS as $name => $label)
                                <tr data-key="{{ $name }}">
                                    <td><b>{{ $label }}</b></td>
                                    <td class="st">{!! $saved[$name] ? '<span class="ff-muted">checking…</span>' : '<span class="ff-muted">not set</span>' !!}</td>
                                    <td class="left">–</td>
                                    <td class="used">–</td>
                                    <td class="hour">–</td>
                                    <td class="plan">–</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer ff-muted">
                Checking uses no search. SerpApi’s free plan has 250 searches a month and 50 an hour per account.
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title">How searches use SerpApi</h3></div>
            <div class="card-body ff-muted" style="font-size:13px;">
                <ul class="mb-0 pl-3">
                    <li>Each request to SerpApi uses 1 search. A flight search usually takes 3–10: Google’s price calendar (1 per outbound date, or 1 per 60 days for one way),
                        the 3 cheapest date pairs with their real flights, and the return flights of the cheapest and the best option.</li>
                    <li>Small searches (a few date pairs) skip the price calendar and check every pair directly.</li>
                    <li>The same search again within an hour reuses the results and uses no search.</li>
                    <li>When the main key is refused (no searches left this month, hourly limit, invalid key), the search goes on with the backup key and says so on the results page.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
@endsection

@section('script')
<script>
$(function () {
    'use strict';
    function esc(v) { return $('<div>').text(v === null || v === undefined ? '' : String(v)).html(); }
    function num(v) { return v === null || v === undefined ? '–' : esc(v); }

    $('.ff-key-show').on('click', function () {
        var $input = $($(this).data('for'));
        var show = $input.attr('type') === 'password';
        $input.attr('type', show ? 'text' : 'password');
        $(this).find('i').attr('class', show ? 'fa fa-eye-slash' : 'fa fa-eye');
    });

    function check() {
        var $btn = $('#ffCheckKeys').prop('disabled', true);
        $.getJSON(@json(route('flight_finder.settings.check'))).done(function (r) {
            $('#ffKeyRows tr').each(function () {
                var $tr = $(this), info = r.keys[$tr.data('key')];
                if (!info) {
                    $tr.find('.st').html('<span class="ff-muted">not set</span>');
                    $tr.find('.left, .used, .hour, .plan').text('–');
                    return;
                }
                if (!info.ok) {
                    $tr.find('.st').html('<span class="text-danger font-weight-bold">' + (info.invalid ? 'Refused by SerpApi' : 'Could not check') + '</span>' +
                        '<span class="sub">' + esc(info.error) + '</span>');
                    $tr.find('.left, .used, .hour, .plan').text('–');
                    return;
                }
                var empty = info.searches_left <= 0, hourFull = info.hour_left === 0;
                $tr.find('.st').html(empty ? '<span class="text-danger font-weight-bold">No searches left</span>'
                    : (hourFull ? '<span class="text-warning font-weight-bold">Hourly limit reached</span>' : '<span class="text-success font-weight-bold">Working</span>'));
                $tr.find('.left').html('<b>' + num(info.searches_left) + '</b>' + (info.per_month ? ' <span class="ff-muted">of ' + num(info.per_month) + '</span>' : ''));
                $tr.find('.used').html(num(info.used));
                $tr.find('.hour').html(info.hour_left === null ? '–' : num(info.hour_left) + (info.per_hour ? ' <span class="ff-muted">of ' + num(info.per_hour) + '</span>' : ''));
                $tr.find('.plan').html(num(info.plan));
            });
        }).fail(function () {
            toastr.error('The keys could not be checked. Please try again.');
        }).always(function () {
            $btn.prop('disabled', false);
        });
    }
    $('#ffCheckKeys').on('click', check);
    if ($('#ffKeyRows .st .ff-muted:contains("checking")').length) {
        check();
    }
});
</script>
@endsection
