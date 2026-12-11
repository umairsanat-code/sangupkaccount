@extends('layouts.master')

@php
    use App\Models\FlightSearch;
    $statusBadge = [
        FlightSearch::QUEUED  => 'badge-secondary',
        FlightSearch::RUNNING => 'badge-info',
        FlightSearch::DONE    => 'badge-success',
        FlightSearch::FAILED  => 'badge-danger',
    ];
@endphp

@section('title', 'Flight search history')

@section('style')
<link href="{{ asset('css/flight-finder.css') }}?v={{ @filemtime(public_path('css/flight-finder.css')) }}" rel="stylesheet">
@endsection

@section('content')
<div class="content-wrapper ff-page">
    <div class="container-fluid pt-3 pb-4">

        <div class="card mb-3">
            <div class="card-body d-flex flex-wrap justify-content-between align-items-center py-3" style="gap:12px;">
                <div>
                    <h4 class="mb-1">🕘 Flight search history</h4>
                    <div class="ff-help">
                        Every Cheapest Flight Finder search with its parameters and results. <b>Run again</b> searches the same trip with today’s prices.
                        @unless($seesAll)<br>You see your own searches.@endunless
                    </div>
                </div>
                <a href="{{ route('flight_finder.create') }}" class="btn btn-primary"><i class="fa fa-search"></i> New search</a>
            </div>
        </div>

        <div class="card">
            <div class="card-body p-0">
                @if($searches->isEmpty())
                    <div class="text-center py-5 ff-muted">No searches yet. <a href="{{ route('flight_finder.create') }}">Start the first one</a>.</div>
                @else
                    <div class="table-responsive">
                        <table class="table table-hover mb-0 ff-table">
                            <thead>
                                <tr>
                                    <th>When</th>
                                    <th>Search</th>
                                    @if($seesAll)<th>Agent</th>@endif
                                    <th>Cheapest</th>
                                    <th>Status</th>
                                    <th class="text-right"></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($searches as $item)
                                    @php $p = new \App\Services\FlightSearch\SearchParams($item->params ?? []); @endphp
                                    <tr>
                                        <td>
                                            {{ $item->created_at->format('d M Y H:i') }}
                                            <span class="sub">{{ $item->created_at->diffForHumans() }}</span>
                                        </td>
                                        <td class="text-wrap" style="min-width:260px;">
                                            <a href="{{ route('flight_finder.show', $item) }}" class="font-weight-bold">{{ $item->summary }}</a>
                                            <span class="sub">{{ $item->tripLabel() }} · {{ $p->cabinLabel() }} · {{ $p->passengerCodes() }}</span>
                                        </td>
                                        @if($seesAll)
                                            <td>{{ $item->user->name ?? '–' }}</td>
                                        @endif
                                        <td>
                                            @if($item->cheapest_price !== null)
                                                <span class="price">{{ $item->currency }} {{ number_format($item->cheapest_price, floor($item->cheapest_price) == $item->cheapest_price ? 0 : 2) }}</span>
                                                @if($item->source === 'estimate')<span class="sub">estimate</span>@endif
                                            @else
                                                <span class="ff-muted">–</span>
                                            @endif
                                        </td>
                                        <td>
                                            <span class="badge {{ $statusBadge[$item->status] ?? 'badge-secondary' }}">{{ $item->statusLabel() }}</span>
                                            @if($item->from_cache)<span class="sub">results reused</span>@endif
                                        </td>
                                        <td class="text-right ff-actions">
                                            <a href="{{ route('flight_finder.show', $item) }}" class="btn btn-sm btn-light"><i class="fa fa-eye"></i> Open</a>
                                            @if($item->isFinished())
                                                <form method="POST" action="{{ route('flight_finder.again', $item) }}" class="d-inline m-0">
                                                    @csrf
                                                    <button type="submit" class="btn btn-sm btn-outline-primary"><i class="fa fa-redo"></i> Run again</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
            @if($searches->hasPages())
                <div class="card-footer bg-white d-flex justify-content-end">
                    {{ $searches->links('pagination::bootstrap-4') }}
                </div>
            @endif
        </div>
    </div>
</div>
@endsection
