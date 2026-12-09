<?php

namespace App\Services\Pnr;

use App\Models\DailySaleTicket;
use Carbon\Carbon;

/**
 * Text of the daily reminders (see TravelReminderSender). *bold* is WhatsApp formatting.
 */
class TravelReminderMessage
{
    /** @param DailySaleTicket[] $tickets */
    public static function ttlPassedSubject(array $tickets): string
    {
        $count = count($tickets);
        $pnrs = collect($tickets)->pluck('pnr');

        return '🔔 Reminder: ' . $count . ' ' . ($count === 1 ? 'PNR is' : 'PNRs are') . ' past the time limit and not ticketed – '
            . $pnrs->take(3)->implode(', ') . ($count > 3 ? ' +' . ($count - 3) : '');
    }

    /**
     * The PNRs of a "TTL passed" reminder in groups, in this order: travel date close (reminded every day),
     * travel date later, no travel date (both reminded every few days). Only the groups that have PNRs.
     *
     * @param DailySaleTicket[] $tickets
     * @return array<string, array{title:string, tickets:DailySaleTicket[]}>
     */
    public static function ttlPassedGroups(array $tickets, Carbon $now): array
    {
        $settings = TravelReminderSender::settings();
        $every = self::every($settings['passed_every']);
        $groups = [
            'soon'  => [
                'title'   => ($settings['passed_daily'] === 0 ? '✈️ Travelling today' : '✈️ Travel within ' . self::days($settings['passed_daily'])) . ' – reminder every day',
                'tickets' => [],
            ],
            'later' => ['title' => '🗓️ Travel later – reminder ' . $every, 'tickets' => []],
            'none'  => ['title' => '❔ No travel date – reminder ' . $every . ' (add the travel date in the tracker)', 'tickets' => []],
        ];

        foreach ($tickets as $ticket) {
            $key = !$ticket->travel_date ? 'none' : (TravelReminderSender::passedDaily($ticket, $settings, $now) ? 'soon' : 'later');
            $groups[$key]['tickets'][] = $ticket;
        }

        return array_filter($groups, function ($group) {
            return $group['tickets'];
        });
    }

    /**
     * Reserved PNRs whose time limit has passed and that are still not ticketed (team group / emails).
     *
     * @param DailySaleTicket[] $tickets
     */
    public static function ttlPassed(array $tickets, Carbon $now): string
    {
        $lines = [
            '🔔 *Friendly reminder – TTL passed, not ticketed yet* · ' . $now->copy()->timezone(PnrTracker::TIMEZONE)->format('D d M'),
            'The time limit of these Reserved PNRs has passed. Ticket them, update them with the new PNR and time limit if you rebooked, or mark them Expired / Cancelled.',
        ];

        foreach (self::ttlPassedGroups($tickets, $now) as $group) {
            $lines[] = '';
            $lines[] = '*' . $group['title'] . '*';
            foreach ($group['tickets'] as $ticket) {
                $row = PnrTracker::alertRow($ticket, $now);
                $lines[] = '• *' . $row['pnr'] . '* · ' . implode(' · ', self::who($row));
                $lines[] = '   ' . implode(' · ', array_filter([
                    $row['travel'] ? '✈️ Travels ' . $row['travel'] . ' (' . $row['travel_in'] . ')' : null,
                    'TTL ' . $row['ttl'] . ' (' . $row['time_left'] . ')',
                    $row['agent'],
                    $row['balance'] ? 'Due ' . $row['balance'] : null,
                ]));
            }
        }

        $lines[] = '';
        $lines[] = 'Open the PNR Tracker: ' . route('pnr.index');

        return implode("\n", $lines);
    }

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

    /** "1 day", "7 days" */
    private static function days(int $days): string
    {
        return $days . ' ' . ($days === 1 ? 'day' : 'days');
    }

    /** "every day", "every week", "every 10 days" */
    private static function every(int $days): string
    {
        if ($days === 1) {
            return 'every day';
        }

        return $days === 7 ? 'every week' : 'every ' . $days . ' days';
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
