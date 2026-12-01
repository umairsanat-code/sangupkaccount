@php
    $colors = [
        'passed'  => ['#7f1d1d', '#fee2e2'],
        'urgent'  => ['#b91c1c', '#fef2f2'],
        'due'     => ['#c2410c', '#fff7ed'],
    ];
@endphp
<div style="font-family: Arial, Helvetica, sans-serif; color:#1f2937; max-width:760px; margin:0 auto;">
    <h2 style="margin:0 0 4px; font-size:20px;">⏰ PNR alerts</h2>
    <p style="margin:0 0 18px; color:#6b7280; font-size:13px;">{{ $sentAt }} (Madrid time) · these Reserved PNRs need ticketing</p>

    @foreach($sections as $level => $section)
        @php [$fg, $bg] = $colors[$section['css']] ?? ['#1f2937', '#f3f4f6']; @endphp
        <h3 style="margin:18px 0 8px; font-size:15px; color:{{ $fg }};">{{ $section['heading'] }}</h3>
        <table cellpadding="0" cellspacing="0" style="width:100%; border-collapse:collapse; font-size:13px;">
            <thead>
                <tr style="background:{{ $fg }}; color:#ffffff; text-align:left;">
                    <th style="padding:7px 8px;">PNR</th>
                    <th style="padding:7px 8px;">Passenger</th>
                    <th style="padding:7px 8px;">Airline / route</th>
                    <th style="padding:7px 8px;">Time limit</th>
                    <th style="padding:7px 8px;">Time left</th>
                    <th style="padding:7px 8px;">Agent</th>
                    <th style="padding:7px 8px;">Balance due</th>
                </tr>
            </thead>
            <tbody>
                @foreach($section['rows'] as $row)
                    <tr style="background:{{ $bg }};">
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb; font-weight:bold; font-family:monospace; font-size:14px;">{{ $row['pnr'] }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ $row['passenger'] }}@if($row['pax'] > 1) ({{ $row['pax'] }} pax)@endif</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ trim($row['airline'] . ' ' . $row['route']) ?: '—' }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb; white-space:nowrap;">{{ $row['ttl'] }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb; white-space:nowrap; font-weight:bold; color:{{ $fg }};">{{ $row['time_left'] }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ $row['agent'] ?: '—' }}</td>
                        <td style="padding:7px 8px; border-bottom:1px solid #e5e7eb;">{{ $row['balance'] ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endforeach

    <p style="margin:22px 0 0;">
        <a href="{{ route('pnr.index') }}" style="display:inline-block; background:#2563eb; color:#ffffff; text-decoration:none; padding:10px 18px; border-radius:8px; font-weight:bold;">Open the PNR Tracker</a>
    </p>
    <p style="margin:16px 0 0; color:#9ca3af; font-size:11px;">Sent automatically by Sangu Accounts. Change who receives these alerts in PNR Tracker → Alert settings.</p>
</div>
