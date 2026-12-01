@extends('layouts.master')
@section('title', 'Edit Ticket')

@section('style')
    @include('admin.daily_report._pnr_form_style')
@endsection

@section('content')

    <div class="content-wrapper">
        <section class="content-header">
            <div class="container-fluid">
                <h1>Edit Ticket</h1>
            </div>
        </section>

        <div class="container-fluid">
            <div class="row">
                <div class="col-md-8 offset-md-2">
                    <div class="card">
                        <div class="card-header bg-white">
                            <h3 class="card-title">Update Ticket</h3>
                        </div>

                        <div class="card-body">
                            <form action="{{ route('daily_report.update', $ticket->id) }}" method="POST" autocomplete="off">
                                @csrf
                                @method('PUT')

                                <div class="row">
                                    <div class="col-md-6">
                                        <label>Date</label>
                                        <input type="date" class="form-control" name="date"
                                               value="{{ old('date', \Carbon\Carbon::parse($ticket->date)->format('Y-m-d')) }}" readonly>
                                    </div>

                                    <div class="col-md-6">
                                        <label>Ticketing time limit <small class="text-muted">(cancellation time, Madrid)</small></label>
                                        {{-- Madrid time as stored (the old "+2 hours" here moved the time limit 2h later on every save) --}}
                                        <input type="datetime-local" class="form-control" name="time_limit" required
                                               value="{{ old('time_limit', optional($ticket->time_limit)->copy()->timezone('Europe/Madrid')->format('Y-m-d\TH:i')) }}">
                                    </div>
                                </div>

                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Ticket Number</label>
                                        <input type="text" name="ticket_number" class="form-control"
                                               value="{{ old('ticket_number', $ticket->ticket_number) }}"
                                               autocomplete="off">
                                    </div>

                                    <div class="col-md-6">
                                        <label>PNR</label>
                                        <input type="text" name="pnr" class="form-control" style="text-transform:uppercase;"
                                               value="{{ old('pnr', $ticket->pnr) }}" required>
                                    </div>
                                </div>

                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Issue Price</label>
                                        <input type="text" name="issued_price" class="form-control"
                                               value="{{ old('issued_price', $ticket->issued_price) }}">
                                    </div>

                                    <div class="col-md-6">
                                        <label>Pax Name</label>
                                        <input type="text" name="pax_name" class="form-control"
                                               value="{{ old('pax_name', $ticket->pax_name) }}" required>
                                    </div>
                                </div>

                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>System</label>
                                        @include('admin.daily_report._system_select', ['current' => old('system', $ticket->system)])
                                    </div>

                                    <div class="col-md-6">
                                        <label>Remarks</label>
                                        <textarea name="remarks" class="form-control">{{ old('remarks', $ticket->remarks) }}</textarea>
                                    </div>
                                </div>

                                <!-- Payment Stage + Type -->
                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Payment Stage</label>
                                        <select name="payment_stage" class="form-control" required>
                                            <option value="">Select</option>
                                            <option value="first" {{ old('payment_stage', $ticket->payment_method) == 'first' ? 'selected' : '' }}>First</option>
                                            <option value="second" {{ old('payment_stage', $ticket->payment_method) == 'second' ? 'selected' : '' }}>Second</option>
                                            <option value="remaining" {{ old('payment_stage', $ticket->payment_method) == 'remaining' ? 'selected' : '' }}>Remaining</option>
                                        </select>
                                    </div>

                                    <div class="col-md-6">
                                        <label>Type</label>
                                        <select name="type" id="type" class="form-control" required>
                                            <option value="">Select</option>
                                            <option value="cash" {{ old('type', $ticket->type) == 'cash' ? 'selected' : '' }}>Cash</option>
                                            <option value="card" {{ old('type', $ticket->type) == 'card' ? 'selected' : '' }}>Card</option>
                                            <option value="bank" {{ old('type', $ticket->type) == 'bank' ? 'selected' : '' }}>Bank</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Card / bank name (card and bank payments) -->
                                <div class="row mt-2" id="card_name_div" style="display:none;">
                                    <div class="col-md-6">
                                        <label>Card / bank name</label>
                                        @include('admin.daily_report._bank_select', ['current' => old('card_name', $payment->card_name ?? '')])
                                    </div>
                                </div>
                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Sale Price</label>
                                        <input type="text" name="sale_price" class="form-control"
                                               value="{{ old('sale_price', $ticket->sale_price) }}" required>
                                    </div>

                                    <div class="col-md-6">
                                        <label>Payment</label>
                                        <input type="text" name="payment" class="form-control"
                                               value="{{ old('payment', $ticket->payment) }}" required>
                                    </div>
                                </div>

                                @include('admin.daily_report._pnr_tracking_fields', ['ticket' => $ticket])

                                <button class="btn btn-primary mt-3">Update Ticket</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

@endsection

@section('script')
    <script>
        document.addEventListener("DOMContentLoaded", function () {

            let type = document.getElementById('type');
            let cardDiv = document.getElementById('card_name_div');

            // card / bank name: for card and bank payments
            function toggleCard() {
                let show = type.value === 'card' || type.value === 'bank';
                cardDiv.style.display = show ? 'flex' : 'none';
                if (!show) { cardDiv.querySelector('select').value = ''; }
            }

            toggleCard();
            type.addEventListener('change', toggleCard);
        });
    </script>
@endsection
