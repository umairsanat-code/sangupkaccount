<?php

namespace App\Services\Pnr;

use App\Models\DailySaleTicket;
use Carbon\Carbon;

/**
 * Text of the daily travel-date reminders (see TravelReminderSender). *bold* is WhatsApp formatting.
 */
class TravelReminderMessage
{
    /** @param DailySaleTicket[] $tickets */
    public static function onHoldSubject(array $tickets): string
    {
        $count = count($tickets);
        $pnrs = collect($tickets)->pluck('pnr');

        return '🧳 Travel date coming up: ' . $count . ' ' . ($count === 1 ? 'PNR is' : 'PNRs are') . ' still on hold – '
            . $pnrs->take(3)->implode(', ') . ($count > 3 ? ' +' . ($count - 3) : '');
    }

    /**
     * On-hold PNRs whose travel date is coming up (team group / emails).
     *
     * @param DailySaleTicket[] $tickets
     */
    public static function onHold(array $tickets, Carbon $now): string
    {
        $lines = [
            '🧳 *Travel date coming up – still on hold* · ' . $now->copy()->timezone(PnrTracker::TIMEZONE)->format('D d M'),
            'These PNRs are not ticketed yet:',
        ];

        foreach ($tickets as $ticket) {
            $row = PnrTracker::alertRow($ticket, $now);
            $lines[] = '';
            $lines[] = '• *' . $row['pnr'] . '* · ' . implode(' · ', self::who($row));
            $lines[] = '   ' . implode(' · ', array_filter([
                '✈️ Travels ' . $row['travel'] . ' (' . $row['travel_in'] . ')',
                'TTL ' . $row['ttl'],
                $row['agent'],
                $row['balance'] ? 'Due ' . $row['balance'] : null,
            ]));
        }

        $lines[] = '';
        $lines[] = 'Open the PNR Tracker: ' . route('pnr.index');

        return implode("\n", $lines);
    }

    /**
     * Bookings travelling today (their own WhatsApp group).
     *
     * @param DailySaleTicket[] $tickets
     */
    public static function today(array $tickets, Carbon $now): string
    {
        $passengers = collect($tickets)->sum(function ($ticket) {
            return max(1, (int) $ticket->pax_count);
        });
        $lines = [
            '✈️ *Travelling with us today* · ' . $now->copy()->timezone(PnrTracker::TIMEZONE)->format('D d M'),
            $passengers . ' ' . ($passengers === 1 ? 'passenger' : 'passengers') . ' · ' . count($tickets) . ' ' . (count($tickets) === 1 ? 'booking' : 'bookings'),
        ];

        foreach ($tickets as $ticket) {
            $row = PnrTracker::alertRow($ticket, $now);
            $lines[] = '';
            $lines[] = '• *' . $row['pnr'] . '* · ' . implode(' · ', self::who($row));
            $details = array_filter([
                $row['ticket_number'] ? '🎫 ' . $row['ticket_number'] : null,
                $row['phone'] ? '📞 ' . $row['phone'] : null,
                $row['agent'],
                $row['balance'] ? 'Due ' . $row['balance'] : null,
            ]);
            if ($details) {
                $lines[] = '   ' . implode(' · ', $details);
            }
            if ($row['on_hold']) {
                $lines[] = '   ⚠️ *NOT TICKETED – still on hold* (TTL ' . $row['ttl'] . ')';
            }
        }

        return implode("\n", $lines);
    }

    /** Passenger (pax) · airline route */
    private static function who(array $row): array
    {
        return array_values(array_filter([
            $row['passenger'] . ($row['pax'] > 1 ? ' (' . $row['pax'] . ' pax)' : ''),
            trim($row['airline'] . ' ' . $row['route']),
        ]));
    }
}
