{{--
    Card / bank account a card or bank payment went to. Same list as the Card Payments page
    (App\Models\CardPayment::BANK_NAMES), grouped by owner: SANGU, IMRO.
    Optional: $name (default card_name), $id, $current (an older value that isn't in the list is kept).
--}}
@php
    $current = (string) ($current ?? '');
    $banks = \App\Models\CardPayment::BANK_NAMES;
    $groups = collect($banks)->groupBy(function ($bank) { return \Illuminate\Support\Str::afterLast($bank, ' '); });
@endphp
<select name="{{ $name ?? 'card_name' }}" @isset($id) id="{{ $id }}" @endisset class="form-control">
    <option value="">Select card / bank</option>
    @foreach($groups as $owner => $names)
        <optgroup label="{{ $owner }}">
            @foreach($names as $bank)
                <option value="{{ $bank }}" {{ $current === $bank ? 'selected' : '' }}>{{ $bank }}</option>
            @endforeach
        </optgroup>
    @endforeach
    @if($current !== '' && !in_array($current, $banks, true))
        <option value="{{ $current }}" selected>{{ $current }}</option>
    @endif
</select>
