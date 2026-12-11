{{-- Flights of one result row, direction by direction (outbound / return, or multi-city legs). Needs $row and the helpers of show.blade.php. --}}
@foreach($row['dates'] as $i => $date)
    @php $direction = $row['directions'][$i] ?? null; @endphp
    <div class="ff-dir">
        <div class="ff-dir-head">
            {{ $dirLabels[$i] ?? 'Leg ' . ($i + 1) }} · {{ $day($date) }} · {{ $row['routes'][$i] ?? '' }}
            @if($direction)
                <span class="ff-muted text-capitalize font-weight-normal">
                    · {{ (int) ($direction['stops'] ?? 0) === 0 ? 'non-stop' : $direction['stops'] . ' ' . ((int) $direction['stops'] === 1 ? 'stop' : 'stops') }}
                    · {{ $minutes($direction['duration'] ?? null) }}
                </span>
            @endif
        </div>
        @if($direction && !empty($direction['legs']))
            @foreach($direction['legs'] as $k => $leg)
                <div class="ff-leg-line">
                    <b>{{ ($leg['airline'] ?? '') . ($leg['flight_number'] ?? '') ?: '--' }}</b>
                    {{ $leg['from'] ?? '???' }} {{ $clock($leg['departure'] ?? null) }} → {{ $leg['to'] ?? '???' }} {{ $clock($leg['arrival'] ?? null) }}{{ $nextDay($leg['departure'] ?? null, $leg['arrival'] ?? null) }}
                    @if(!empty($leg['airline_name']))<span class="ff-muted">{{ $leg['airline_name'] }}</span>@endif
                </div>
                @php
                    $layover = $direction['layovers'][$k] ?? null;
                    $nextFrom = $direction['legs'][$k + 1]['from'] ?? null;
                    $changeTo = $nextFrom && !empty($leg['to']) && $nextFrom !== $leg['to'] ? $nextFrom : null;   // e.g. lands at LGW, next flight from LHR
                @endphp
                @if($layover && $k < count($direction['legs']) - 1)
                    <div class="ff-leg-line"><span class="lay">↳ {{ $minutes($layover['minutes'] ?? null) }} layover in {{ $layover['airport'] ?? '?' }}{{ !empty($layover['overnight']) ? ' (overnight)' : '' }}</span>
                        @if($changeTo)<span class="ff-airport-change">change of airport: {{ $leg['to'] }} → {{ $changeTo }}</span>@endif
                    </div>
                @elseif($changeTo)
                    <div class="ff-leg-line"><span class="ff-airport-change">↳ change of airport: {{ $leg['to'] }} → {{ $changeTo }}</span></div>
                @endif
            @endforeach
        @else
            <div class="ff-muted">Flights: choose them in Amadeus.</div>
        @endif
    </div>
@endforeach
