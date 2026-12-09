@extends('layouts.master')

@section('title', 'PNR alert settings')

@section('style')
<style>
    .set-card .card-header { font-weight:700; }
    .set-help { color:#6b7280; font-size:12.5px; }
    .status-line { font-weight:600; }
    .status-ok { color:#047857; } .status-warn { color:#b45309; } .status-bad { color:#b91c1c; }
    .cron-line { font-family:ui-monospace, Menlo, Consolas, monospace; font-size:12.5px; }
    #runResult { background:#f9fafb; border:1px solid #e5e7eb; border-radius:8px; padding:8px 12px; }
    .hours-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px; }
    .group-select { display:none; }
</style>
@endsection

@section('content')
<div class="content-wrapper">
    <div class="container-fluid pt-3 pb-4" style="max-width:980px;">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <div>
                <h4 class="mb-0 font-weight-bold">⚙️ PNR alert settings</h4>
                <div class="set-help">When time-limit alerts and the daily reminders go out, and who receives them. Only admins see this page.</div>
            </div>
            <a href="{{ route('pnr.index') }}" class="btn btn-outline-secondary"><i class="fa fa-arrow-left"></i> PNR Tracker</a>
        </div>

        @if($lastFailure)
            <div class="alert alert-warning">
                <b>Last failed alert</b> ({{ $lastFailure->channel }}, {{ $lastFailure->updated_at->timezone('Europe/Madrid')->format('d M H:i') }}): {{ $lastFailure->error }}
            </div>
        @endif

        {{-- ===== Is the automatic alert check running? (App\Services\Pnr\AlertRunner) ===== --}}
        @php
            $when = function ($time) {
                return $time ? $time->copy()->timezone('Europe/Madrid')->format('d M H:i') . ' (' . $time->diffForHumans() . ')' : null;
            };
        @endphp
        <div class="card set-card {{ $runner['cron_ok'] ? '' : 'border-danger' }}" id="alertCheck">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center" style="gap:8px;">
                <span>Automatic alert check</span>
                @if($runner['cron_ok'])
                    <span class="status-line status-ok">✅ Running every minute · last check {{ $when($runner['last_cron']) }}</span>
                @else
                    <span class="status-line status-bad">⛔ The server cron job is not running</span>
                @endif
            </div>
            <div class="card-body">
                @unless($runner['cron_ok'])
                    <p class="mb-2">
                        The server has not run the alert check @if($runner['last_cron'])since <b>{{ $when($runner['last_cron']) }}</b>.@else yet.@endif
                        Until it does, alerts are only checked while someone has the app open, so at night a time limit can pass without any alert.
                        @if($runner['last_run'] && $runner['last_trigger'] !== \App\Services\Pnr\AlertRunner::CRON)
                            Last check: {{ $when($runner['last_run']) }}, by {{ \App\Services\Pnr\AlertRunner::TRIGGERS[$runner['last_trigger']] ?? $runner['last_trigger'] }}.
                        @endif
                    </p>
                    <p class="mb-1"><b>To fix it:</b> cPanel → <b>Cron Jobs</b> → Add New Cron Job → Common Settings: <b>Once Per Minute (* * * * *)</b>, and this Command:</p>
                    <div class="input-group input-group-sm mb-1">
                        <input type="text" class="form-control cron-line" id="cronLine" value="{{ $cronCommand }}" readonly>
                        <div class="input-group-append">
                            <button type="button" class="btn btn-outline-secondary" id="btnCopyCron"><i class="fa fa-copy"></i> Copy</button>
                        </div>
                    </div>
                    <div class="set-help mb-3">Save it, wait 2 minutes and reload this page: it should say ✅ Running. If it doesn't, ask the hosting provider for the command-line path of PHP 8.1 and use it instead of the PHP path above.</div>
                @endunless
                <div class="d-flex flex-wrap justify-content-between align-items-center" style="gap:8px;">
                    <span class="set-help">Checks the PNRs now and sends whatever alert or reminder is due. Nothing that was already sent goes out twice.</span>
                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnRunNow"><i class="fa fa-play"></i> Run the alert check now</button>
                </div>
                <div id="runResult" class="mt-2 small" style="display:none;"></div>
            </div>
        </div>

        <form method="POST" action="{{ route('pnr.settings.update') }}" id="settingsForm" autocomplete="off">
            @csrf

            {{-- ===== When ===== --}}
            <div class="card set-card">
                <div class="card-header">1. Time-limit alerts</div>
                <div class="card-body">
                    <div class="hours-grid">
                        <div class="form-group mb-0">
                            <label>🟠 Due soon — hours before the time limit</label>
                            <input type="number" step="0.5" min="1" name="hours_due" value="{{ old('hours_due', $hours['due']) }}" class="form-control" required>
                        </div>
                        <div class="form-group mb-0">
                            <label>🔴 Urgent — hours before</label>
                            <input type="number" step="0.5" min="0.5" name="hours_urgent" value="{{ old('hours_urgent', $hours['urgent']) }}" class="form-control" required>
                        </div>
                        <div class="form-group mb-0">
                            <label>🔴 Last call — hours before <small class="text-muted">(0 = off)</small></label>
                            <input type="number" step="0.25" min="0" name="hours_last_call" value="{{ old('hours_last_call', $hours['last_call']) }}" class="form-control">
                        </div>
                        <div class="form-group mb-0">
                            <label>🟡 Upcoming — hours before <small class="text-muted">(colour only)</small></label>
                            <input type="number" step="1" min="1" name="hours_upcoming" value="{{ old('hours_upcoming', $hours['upcoming']) }}" class="form-control" required>
                        </div>
                    </div>
                    <div class="set-help mt-2">Each Reserved PNR gets one alert at Due soon, Urgent and Last call, and one when its time limit passes. Ticketed or cancelled PNRs are never alerted.</div>

                    <div class="form-group mt-3 mb-0">
                        <label class="d-block">Send alerts by <small class="text-muted">(also used for the 🔔 TTL-passed and 🧳 on-hold reminders)</small></label>
                        @foreach(['both' => 'WhatsApp + Email', 'whatsapp' => 'WhatsApp only', 'email' => 'Email only', 'off' => 'Off'] as $value => $label)
                            <div class="custom-control custom-radio custom-control-inline">
                                <input type="radio" id="ch_{{ $value }}" name="alert_channels" value="{{ $value }}" class="custom-control-input" {{ old('alert_channels', $channels) === $value ? 'checked' : '' }}>
                                <label class="custom-control-label" for="ch_{{ $value }}">{{ $label }}</label>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- ===== Travel date ===== --}}
            <div class="card set-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>2. Travel-date reminders <small class="text-muted font-weight-normal">(once a day · also for a passed TTL)</small></span>
                    @if($lastSent['today'])<span class="set-help">Last “travelling today” list: {{ \Carbon\Carbon::parse($lastSent['today'])->timezone('Europe/Madrid')->format('d M H:i') }}</span>@endif
                </div>
                <div class="card-body">
                    <div class="hours-grid">
                        <div class="form-group mb-0">
                            <label>🧳 On hold: first reminder — days before travel <small class="text-muted">(0 = off)</small></label>
                            <input type="number" step="1" min="0" max="365" name="travel_hold_days" value="{{ old('travel_hold_days', $daily['hold_days']) }}" class="form-control" required>
                        </div>
                        <div class="form-group mb-0">
                            <label>🧳 Then again every — days</label>
                            <input type="number" step="1" min="1" max="90" name="travel_hold_every" value="{{ old('travel_hold_every', $daily['hold_every']) }}" class="form-control" required>
                        </div>
                        <div class="form-group mb-0">
                            <label>🕗 Send the daily reminders at <small class="text-muted">(Madrid)</small></label>
                            <input type="time" name="daily_time" value="{{ old('daily_time', $daily['time']) }}" class="form-control" required>
                        </div>
                    </div>
                    <div class="set-help mt-2">A Reserved PNR that is still not ticketed is reminded when its travel date is this close, then again every few days until it is ticketed. These go to the team emails and the alerts WhatsApp group. Bookings without a travel date get no 🧳 reminders; once the time limit has passed, a PNR gets the 🔔 reminders below instead.</div>

                    <hr class="my-3">
                    <div class="custom-control custom-checkbox">
                        <input type="hidden" name="passed_reminders" value="0">
                        <input type="checkbox" class="custom-control-input" id="passed_reminders" name="passed_reminders" value="1" {{ old('passed_reminders', $daily['passed'] ? '1' : '0') === '1' ? 'checked' : '' }}>
                        <label class="custom-control-label" for="passed_reminders">🔔 Keep reminding about PNRs whose <b>time limit has passed</b> and that are still not ticketed</label>
                    </div>
                    <div class="hours-grid mt-2">
                        <div class="form-group mb-0">
                            <label>🔔 TTL passed: remind every — days</label>
                            <input type="number" step="1" min="1" max="90" name="passed_every" value="{{ old('passed_every', $daily['passed_every']) }}" class="form-control" required>
                        </div>
                        <div class="form-group mb-0">
                            <label>🔔 …and every day when travel is within — days</label>
                            <input type="number" step="1" min="0" max="90" name="passed_daily_days" value="{{ old('passed_daily_days', $daily['passed_daily']) }}" class="form-control" required>
                        </div>
                    </div>
                    <div class="set-help mt-2">Starts the day after the time limit passes (the ⛔ TTL passed alert goes out when it passes) and goes to the team emails and the alerts WhatsApp group, up to the travel date. Stops as soon as the PNR is ticketed, gets a new time limit (e.g. rebooked with a new PNR) or is marked Expired / Cancelled. PNRs without a travel date are reminded every few days too.</div>
                    <hr class="my-3">

                    <div class="custom-control custom-checkbox">
                        <input type="hidden" name="travel_today" value="0">
                        <input type="checkbox" class="custom-control-input" id="travel_today" name="travel_today" value="1" {{ old('travel_today', $daily['today'] ? '1' : '0') === '1' ? 'checked' : '' }}>
                        <label class="custom-control-label" for="travel_today">✈️ Every morning, post the passengers travelling with us that day in the <b>“Travelling today”</b> WhatsApp group (choose it in 4)</label>
                    </div>
                    <div class="set-help">Lists ticketed and on-hold bookings with today's travel date; on-hold ones are marked “NOT TICKETED”.</div>
                </div>
            </div>

            {{-- ===== Email ===== --}}
            <div class="card set-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>3. Team emails</span>
                    <span class="set-help">
                        @if($lastSent['email']) Last alert: {{ \Carbon\Carbon::parse($lastSent['email'])->timezone('Europe/Madrid')->format('d M H:i') }} @endif
                    </span>
                </div>
                <div class="card-body">
                    <textarea name="alert_emails" rows="4" class="form-control" placeholder="one email per line">{{ old('alert_emails', $emails) }}</textarea>
                    <div class="d-flex justify-content-between align-items-center mt-2">
                        <span class="set-help">One email per line. Everyone here gets every time-limit alert and the 🔔 TTL-passed and 🧳 on-hold reminders.</span>
                        <button type="button" class="btn btn-sm btn-outline-primary btn-test" data-channel="email"><i class="fa fa-paper-plane"></i> Send test email</button>
                    </div>
                </div>
            </div>

            {{-- ===== WhatsApp ===== --}}
            <div class="card set-card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span>4. WhatsApp groups (Green-API)</span>
                    @if($connected)
                        <span class="status-line status-ok">✅ Connected: {{ $groupName ?: $groupId }}@if($lastSent['whatsapp']) · last alert {{ \Carbon\Carbon::parse($lastSent['whatsapp'])->timezone('Europe/Madrid')->format('d M H:i') }}@endif</span>
                    @else
                        <span class="status-line status-warn">⚠️ Not connected yet</span>
                    @endif
                </div>
                <div class="card-body">
                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label>Instance ID</label>
                            <input type="text" name="whatsapp_instance" id="wa_instance" value="{{ old('whatsapp_instance', $instance) }}" class="form-control" placeholder="e.g. 7107…">
                        </div>
                        <div class="form-group col-md-8">
                            <label>API token</label>
                            <input type="password" name="whatsapp_token" id="wa_token" class="form-control" autocomplete="new-password"
                                   placeholder="{{ $hasToken ? '•••••••• saved — leave empty to keep it' : 'paste the apiTokenInstance from the Green-API console' }}">
                            @if($hasToken)
                                <div class="custom-control custom-checkbox mt-1">
                                    <input type="checkbox" class="custom-control-input" id="remove_token" name="remove_token" value="1">
                                    <label class="custom-control-label set-help" for="remove_token">Remove the saved token</label>
                                </div>
                            @endif
                        </div>
                    </div>
                    <div class="form-group">
                        <label>API URL <small class="text-muted">(filled in automatically from the Instance ID)</small></label>
                        <input type="url" name="whatsapp_api_url" id="wa_url" value="{{ old('whatsapp_api_url', $apiUrl) }}" class="form-control" placeholder="https://7107.api.greenapi.com">
                    </div>

                    <label>Alerts group <small class="text-muted">(time-limit alerts and on-hold travel reminders)</small></label>
                    <div class="d-flex flex-wrap align-items-center" style="gap:8px;">
                        <button type="button" class="btn btn-outline-primary" id="btnGroups"><i class="fa fa-users"></i> Load my groups</button>
                        <select class="form-control group-select" data-for="alerts" style="max-width:420px;"></select>
                        <span class="set-help group-current" data-for="alerts">
                            @if($groupId) Selected: <b>{{ $groupName ?: $groupId }}</b> @else No group selected. @endif
                        </span>
                    </div>
                    <input type="hidden" name="whatsapp_group_id" id="wa_group_id" value="{{ old('whatsapp_group_id', $groupId) }}">
                    <input type="hidden" name="whatsapp_group_name" id="wa_group_name" value="{{ old('whatsapp_group_name', $groupName) }}">

                    <label class="mt-3">“Travelling today” group <small class="text-muted">(passengers travelling with us that day)</small></label>
                    <div class="d-flex flex-wrap align-items-center" style="gap:8px;">
                        <select class="form-control group-select" data-for="today" style="max-width:420px;"></select>
                        <span class="set-help group-current" data-for="today">
                            @if($todayGroupId) Selected: <b>{{ $todayGroupName ?: $todayGroupId }}</b> @else No group selected — click <b>Load my groups</b>. @endif
                        </span>
                        <button type="button" class="btn btn-sm btn-outline-primary btn-test ml-auto" data-channel="whatsapp_today"><i class="fa fa-paper-plane"></i> Send test to this group</button>
                    </div>
                    <input type="hidden" name="whatsapp_today_group_id" id="wa_today_group_id" value="{{ old('whatsapp_today_group_id', $todayGroupId) }}">
                    <input type="hidden" name="whatsapp_today_group_name" id="wa_today_group_name" value="{{ old('whatsapp_today_group_name', $todayGroupName) }}">
                    <div id="groupMsg" class="set-help mt-1"></div>

                    <div class="d-flex justify-content-between align-items-center mt-3">
                        <span class="set-help">Find the Instance ID and API token at console.green-api.com. The phone that scanned its QR code must be a member of the group.</span>
                        <button type="button" class="btn btn-sm btn-outline-primary btn-test" data-channel="whatsapp"><i class="fa fa-paper-plane"></i> Send test to the alerts group</button>
                    </div>
                </div>
            </div>

            {{-- ===== Lists ===== --}}
            <div class="card set-card">
                <div class="card-header">5. Booking systems list</div>
                <div class="card-body">
                    <textarea name="booking_systems" rows="5" class="form-control">{{ old('booking_systems', $systems) }}</textarea>
                    <div class="set-help mt-1">One per line. Shown in the “Booking system” dropdown. Airlines come from the Airlines page.</div>
                </div>
            </div>

            <div class="text-right mb-4">
                <button type="submit" class="btn btn-primary btn-lg"><i class="fa fa-save"></i> Save settings</button>
            </div>
        </form>
    </div>
</div>
@endsection

@section('script')
<script>
$(function () {
    $.ajaxSetup({ headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'), 'Accept': 'application/json' } });

    // API URL follows the Instance ID (Green-API uses the first 4 digits) unless typed by hand
    $('#wa_instance').on('input', function () {
        var digits = this.value.replace(/\D/g, '');
        if (digits.length >= 4) $('#wa_url').val('https://' + digits.substring(0, 4) + '.api.greenapi.com');
    });

    var GROUP_FIELDS = { alerts: ['#wa_group_id', '#wa_group_name'], today: ['#wa_today_group_id', '#wa_today_group_name'] };
    $('#btnGroups').on('click', function () {
        var $btn = $(this).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Loading…');
        $('#groupMsg').text('');
        $.post(@json(route('pnr.settings.groups')), {
            whatsapp_instance: $('#wa_instance').val(), whatsapp_api_url: $('#wa_url').val(), whatsapp_token: $('#wa_token').val()
        }).done(function (r) {
            if (!r.ok) { $('#groupMsg').text('⚠️ ' + r.message); return; }
            if (!r.groups.length) { $('#groupMsg').text('No groups found for this WhatsApp account.'); return; }
            $('.group-select').each(function () {
                var key = $(this).data('for');
                var $s = $(this).empty().append($('<option>').val('').text(key === 'today' ? '— choose the “Travelling today” group —' : '— choose the alerts group —'));
                r.groups.forEach(function (g) { $s.append($('<option>').val(g.id).text(g.name)); });
                $s.val($(GROUP_FIELDS[key][0]).val()).show();
            });
            $('#groupMsg').text('Choose the groups, then click Save settings.');
        }).fail(function () {
            $('#groupMsg').text('⚠️ Could not load groups. Please try again.');
        }).always(function () {
            $btn.prop('disabled', false).html('<i class="fa fa-users"></i> Load my groups');
        });
    });
    $('.group-select').on('change', function () {
        var key = $(this).data('for'), name = this.value ? $(this).find('option:selected').text() : '';
        $(GROUP_FIELDS[key][0]).val(this.value);
        $(GROUP_FIELDS[key][1]).val(name);
        $('.group-current[data-for="' + key + '"]').html(this.value ? 'Selected: <b></b> (not saved yet)' : 'No group selected.').find('b').text(name);
    });

    $('#btnRunNow').on('click', function () {
        var $btn = $(this).prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Checking…');
        $.post(@json(route('pnr.settings.run')))
            .done(function (r) {
                r.ok ? toastr.success(r.message) : toastr.error(r.message);
                var $box = $('#runResult').empty().show();
                (r.lines || [r.message]).forEach(function (line) { $box.append($('<div>').text(line)); });
            })
            .fail(function () { toastr.error('The alert check could not run. Please try again.'); })
            .always(function () { $btn.prop('disabled', false).html('<i class="fa fa-play"></i> Run the alert check now'); });
    });
    $('#btnCopyCron').on('click', function () {
        var input = document.getElementById('cronLine');
        input.select();
        try { document.execCommand('copy'); toastr.success('Cron command copied.'); } catch (e) { toastr.info('Select the command and copy it.'); }
    });

    $('.btn-test').on('click', function () {
        var $btn = $(this).prop('disabled', true);
        $.post(@json(route('pnr.settings.test')), { channel: $btn.data('channel') })
            .done(function (r) { r.ok ? toastr.success(r.message) : toastr.error(r.message); })
            .fail(function () { toastr.error('The test could not be sent.'); })
            .always(function () { $btn.prop('disabled', false); });
    });
});
</script>
@endsection
