{{-- Booking system dropdown (list edited in PNR Tracker → Alert settings). Keeps an older value that isn't in the list. --}}
@php $current = (string) ($current ?? ''); @endphp
<select name="system" class="form-control" required>
    <option value="">Select</option>
    @foreach($systems as $system)
        <option value="{{ $system }}" {{ strcasecmp($current, $system) === 0 ? 'selected' : '' }}>{{ $system }}</option>
    @endforeach
    @if($current !== '' && !collect($systems)->contains(function ($s) use ($current) { return strcasecmp($s, $current) === 0; }))
        <option value="{{ $current }}" selected>{{ $current }}</option>
    @endif
</select>
