{{-- "Cheapest" / "Best" card. Needs $row, $kind (cheapest|best), $tags, $cardId and the helpers of show.blade.php. --}}
<div class="ff-card {{ $kind }}">
    <div class="d-flex justify-content-between align-items-start flex-wrap" style="gap:6px;">
        <div class="d-flex flex-wrap" style="gap:6px;">
            @foreach($tags as $tag)
                <span class="tag">{{ $tag }}</span>
            @endforeach
        </div>
        <span class="ff-badge {{ $row['source'] }}">{{ $sourceNames[$row['source']] ?? $row['source'] }}</span>
    </div>

    <div class="ff-price">
        {{ $money($row['price']) }}
        <small>{{ $basisText($row) }}</small>
    </div>

    <div class="ff-meta">
        @if($row['stops'] !== null)
            <span><b>{{ $row['stops'] }}</b> {{ $row['stops'] === 1 ? 'stop' : 'stops' }}</span>
        @endif
        @if($row['duration'] !== null)
            <span>travel time <b>{{ $minutes($row['duration']) }}</b></span>
        @endif
        @if($row['longest_layover'] !== null && $row['stops'])
            <span>longest layover <b>{{ $minutes($row['longest_layover']) }}</b></span>
        @endif
        @if(!empty($row['airlines']))
            <span>{{ implode(', ', $row['airlines']) }}</span>
        @endif
        @if($kind === 'best' && isset($row['score']) && $row['score'] !== null)
            <span title="price + {{ config('flight_search.scoring.per_stop') }} per stop + {{ config('flight_search.scoring.per_extra_hour') }} per hour slower than the fastest option">
                score <b>{{ number_format($row['score'], 0) }}</b>
            </span>
        @endif
    </div>

    <div>
        @include('admin.flight_finder._flights', ['row' => $row])
    </div>

    @if(!empty($row['note']))
        <div class="ff-note"><i class="fa fa-info-circle"></i> {{ $row['note'] }}</div>
    @endif

    <div class="mt-auto pt-1">
        <button type="button" class="btn btn-sm btn-outline-primary ff-copy" data-copy="{{ $cardId }}"><i class="fa fa-copy"></i> Copy for Amadeus</button>
        <textarea id="{{ $cardId }}" class="form-control form-control-sm d-none mt-2" rows="9" readonly>{{ $row['copy'] ?? '' }}</textarea>
    </div>
</div>
