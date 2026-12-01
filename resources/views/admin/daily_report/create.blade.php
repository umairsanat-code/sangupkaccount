@extends('layouts.master')
@section('title', 'Create Ticket')

@section('style')
    @include('admin.daily_report._pnr_form_style')
@endsection

@section('content')

    <div class="content-wrapper">
        <section class="content-header">
            <div class="container-fluid">
                <h1>Create Ticket</h1>
            </div>
        </section>

        <div class="container-fluid">
            <div class="row">
                <div class="col-md-8 offset-md-2">
                    <div class="card">
                        <div class="card-header bg-white">
                            <h3 class="card-title">Add New Ticket</h3>
                        </div>

                        <div class="card-body">
                            <form action="{{ route('daily_report.store') }}" method="POST" autocomplete="off">
                                @csrf

                                <div class="row">
                                    <div class="col-md-6">
                                        <label>Date</label>
                                        <input type="date" class="form-control" name="date" id="date"
                                               value="{{ old('date', now('Europe/Madrid')->toDateString()) }}" readonly>
                                    </div>

                                    <div class="col-md-6">
                                        <label>Ticketing time limit <small class="text-muted">(cancellation time, Madrid)</small></label>
                                        <input type="datetime-local" class="form-control" name="time_limit" value="{{ old('time_limit') }}" required>
                                    </div>
                                </div>

                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Ticket Number</label>
                                        <input type="text" name="ticket_number" id="ticket_number" class="form-control" value="{{ old('ticket_number') }}">
                                    </div>

                                    <div class="col-md-6">
                                        <label>PNR</label>
                                        <input type="text" name="pnr" id="pnr" class="form-control" style="text-transform:uppercase;" value="{{ old('pnr') }}" required>
                                    </div>
                                </div>

                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Issue Amount</label>
                                        <input type="text" name="issued_price" class="form-control" value="{{ old('issued_price') }}">
                                    </div>

                                    <div class="col-md-6">
                                        <label>Pax Name</label>
                                        <input type="text" name="pax_name" class="form-control" value="{{ old('pax_name') }}" required>
                                    </div>
                                </div>

                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>System</label>
                                        @include('admin.daily_report._system_select', ['current' => old('system')])
                                    </div>

                                    <div class="col-md-6">
                                        <label>Remarks</label>
                                        <textarea name="remarks" class="form-control" required>{{ old('remarks') }}</textarea>
                                    </div>
                                </div>

                                <!-- Payment Stage -->
                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Payment Stage</label>
                                        <select name="payment_stage" class="form-control" required>
                                            <option value="">Select</option>
                                            <option value="first" {{ old('payment_stage') === 'first' ? 'selected' : '' }}>First Payment</option>
                                            <option value="second" {{ old('payment_stage') === 'second' ? 'selected' : '' }}>Second Payment</option>
                                            <option value="remaining" {{ old('payment_stage') === 'remaining' ? 'selected' : '' }}>Remaining</option>
                                        </select>
                                    </div>

                                    <div class="col-md-6">
                                        <label>Sale Price</label>
                                        <input type="text" name="sale_price" class="form-control" value="{{ old('sale_price') }}" required>
                                    </div>
                                </div>

                                <!-- Payment + Type -->
                                <div class="row mt-2">
                                    <div class="col-md-6">
                                        <label>Payment</label>
                                        <input type="text" name="payment" class="form-control" value="{{ old('payment') }}" required>
                                    </div>

                                    <div class="col-md-6">
                                        <label>Type</label>
                                        <select name="type" id="type" class="form-control" required>
                                            <option value="">Select Type</option>
                                            <option value="cash" {{ old('type') === 'cash' ? 'selected' : '' }}>Cash</option>
                                            <option value="card" {{ old('type') === 'card' ? 'selected' : '' }}>Card</option>
                                            <option value="bank" {{ old('type') === 'bank' ? 'selected' : '' }}>Bank</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Card / bank name (card and bank payments) -->
                                <div class="row mt-2" id="card_name_div" style="display:none;">
                                    <div class="col-md-6">
                                        <label>Card / bank name</label>
                                        @include('admin.daily_report._bank_select', ['current' => old('card_name')])
                                    </div>
                                </div>

                                @include('admin.daily_report._pnr_tracking_fields', ['ticket' => null])

                                <button class="btn btn-primary mt-3">Create Ticket</button>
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

            // PNR in capitals, no spaces
            let pnr = document.getElementById('pnr');
            pnr.addEventListener('input', function () { this.value = this.value.toUpperCase().replace(/\s/g, ''); });

            // A ticket number means the booking is already issued
            let ticketNumber = document.getElementById('ticket_number');
            let status = document.getElementById('booking_status');
            ticketNumber.addEventListener('input', function () {
                if (this.value.trim() !== '') { status.value = 'issue'; }
            });
        });
    </script>
@endsection
