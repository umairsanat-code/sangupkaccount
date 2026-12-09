<div style="font-family: Arial, Helvetica, sans-serif; color:#1f2937; max-width:760px; margin:0 auto;">
    <h2 style="margin:0 0 4px; font-size:20px;">🔔 Friendly reminder – TTL passed, not ticketed yet</h2>
    <p style="margin:0 0 6px; color:#6b7280; font-size:13px;">{{ $sentAt }} · the time limit of these Reserved PNRs has passed</p>
    <p style="margin:0 0 18px; font-size:13px;">Ticket them, update them with the new PNR and time limit if you rebooked, or mark them Expired / Cancelled in the PNR Tracker.</p>

    <table cellpadding="0" cellspacing="0" style="width:100%; border-collapse:collapse; font-size:13px;">
        <thead>
            <tr style="background:#991b1b; color:#ffffff; text-align:left;">
                <th style="padding:7px 8px;">PNR</th>
                <th style="padding:7px 8px;">Passenger</th>
                <th style="padding:7px 8px;">Airline / route</th>
                <th style="padding:7px 8px;">Travel date</th>
                <th style="padding:7px 8px;">Time limit</th>
                <th style="padding:7px 8px;">Agent</th>
                <th style="padding:7px 8px;">Balance due</th>
            </tr>
        </thead>
        <tbody>
            @foreach($groups as $group)
                <tr>
                    <td colspan="7" style="padding:10px 8px 6px; font-weight:bold; font-size:14px; border-bottom:2px solid #991b1b;">{{ $group['title'] }}</td>
                </tr>
                @foreach($group['rows'] as $row)
                    <tr style="background:#fef2f2;">
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb; font-weight:bold; font-family:monospace; font-size:14px;">{{ $row['pnr'] }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ $row['passenger'] }}@if($row['pax'] > 1) ({{ $row['pax'] }} pax)@endif</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ trim($row['airline'] . ' ' . $row['route']) ?: '—' }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb; white-space:nowrap; font-weight:bold; color:#1e40af;">
                            @if($row['travel']){{ $row['travel'] }}<br><span style="font-weight:normal; color:#6b7280;">{{ $row['travel_in'] }}</span>@else<span style="font-weight:normal; color:#6b7280;">not set</span>@endif
                        </td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb; white-space:nowrap;">{{ $row['ttl'] }}<br><span style="color:#b91c1c;">{{ $row['time_left'] }}</span></td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ $row['agent'] ?: '—' }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ $row['balance'] ?: '—' }}</td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    <p style="margin:22px 0 0;">
        <a href="{{ route('pnr.index') }}" style="display:inline-block; background:#2563eb; color:#ffffff; text-decoration:none; padding:10px 18px; border-radius:8px; font-weight:bold;">Open the PNR Tracker</a>
    </p>
    <p style="margin:16px 0 0; color:#9ca3af; font-size:11px;">Sent automatically by Sangu Accounts until each PNR is ticketed, gets a new time limit or is marked Expired / Cancelled. Change these reminders in PNR Tracker → Alert settings.</p>
</div>
