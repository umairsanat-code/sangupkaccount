{{--
    PNR-tracking fields of the Daily Cash Book form: the same booking shows in the PNR Tracker.
    Needs $airlines (from PnrRules::lists()) and $ticket (null when creating).
--}}
@php
    $statusOptions = $ticket
        ? \App\Models\DailySaleTicket::STATUSES
        : ['booked' => 'Reserved', 'issue' => 'Ticketed'];
    $statusHelp = [
        'booked' => 'Reserved – on hold, time-limit alerts on',
        'issue'  => 'Ticketed – already issued, no alerts',
    ];
    $currentStatus = old('booking_status', $ticket ? $ticket->status : 'booked');
    // a new ticket needs its route and travel date (the PNR reminders use them); an older one can be saved without
    $required = $ticket ? '' : 'required';
@endphp
<div class="pnr-tracking-box mt-3">
    <div class="pnr-tracking-title">
        ✈️ PNR tracking
        <small>this booking also shows in the <a href="{{ route('pnr.index') }}" target="_blank">PNR Tracker</a></small>
    </div>
    <div class="row">
        <div class="col-md-6">
            <label>Booking status</label>
            <select name="booking_status" id="booking_status" class="form-control">
                @foreach($statusOptions as $value => $label)
                    <option value="{{ $value }}" {{ $currentStatus === $value ? 'selected' : '' }}>{{ $statusHelp[$value] ?? $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-md-6">
            <label>Airline</label>
            <select name="airline_id" class="form-control">
                <option value="">—</option>
                @foreach($airlines as $airline)
                    <option value="{{ $airline->id }}" {{ (string) old('airline_id', optional($ticket)->airline_id) === (string) $airline->id ? 'selected' : '' }}>
                        {{ $airline->name }}@if($airline->country) — {{ $airline->country }}@endif
                    </option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="row mt-2">
        <div class="col-md-6">
            <label>Route @unless($ticket)<span class="pnr-req">*</span>@endunless</label>
            <input type="text" name="route" class="form-control" maxlength="100" placeholder="e.g. BCN ISB" value="{{ old('route', optional($ticket)->route) }}" {{ $required }}>
        </div>
        <div class="col-md-6">
            <label>Travel date @unless($ticket)<span class="pnr-req">*</span>@endunless</label>
            <input type="date" name="travel_date" class="form-control" value="{{ old('travel_date', optional(optional($ticket)->travel_date)->format('Y-m-d')) }}" {{ $required }}>
            @unless($ticket)<small class="text-muted">The PNR reminders are based on it.</small>@endunless
        </div>
    </div>
    <div class="row mt-2">
        <div class="col-md-6">
            <label>Pax</label>
            <input type="number" name="pax_count" class="form-control" min="1" max="99" placeholder="1" value="{{ old('pax_count', optional($ticket)->pax_count) }}">
        </div>
        <div class="col-md-6">
            <label>Customer phone</label>
            <input type="text" name="customer_phone" class="form-control" maxlength="60" value="{{ old('customer_phone', optional($ticket)->customer_phone) }}">
        </div>
    </div>
</div>
