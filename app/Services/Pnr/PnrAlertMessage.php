<?php

namespace App\Services\Pnr;

use Carbon\Carbon;

/**
 * Text of the alerts. One message lists every PNR that reached a new level, most urgent first.
 */
class PnrAlertMessage
{
    /** Heading per alert level, e.g. "🔴 URGENT – TTL within 6h". */
    public static function heading(string $level, ?array $thresholds = null): string
    {
        $thresholds = $thresholds ?? PnrTracker::thresholds();
        $hours = function (string $key) use ($thresholds) {
            $h = (float) ($thresholds[$key] ?? 0);
            return ($h == floor($h) ? (int) $h : $h) . 'h';
        };

        switch ($level) {
            case PnrTracker::PASSED:
                return '⛔ TTL PASSED – check with the airline';
            case PnrTracker::LAST_CALL:
                return '🔴 LAST CALL – TTL within ' . $hours(PnrTracker::LAST_CALL);
            case PnrTracker::URGENT:
                return '🔴 URGENT – TTL within ' . $hours(PnrTracker::URGENT);
            case PnrTracker::DUE:
                return '🟠 DUE SOON – TTL within ' . $hours(PnrTracker::DUE);
            default:
                return $level;
        }
    }

    public static function subject(array $byLevel): string
    {
        $tickets = collect($byLevel)->flatten();
        $first = array_key_first($byLevel);
        $pnrs = $tickets->pluck('pnr')->take(3)->implode(', ') . ($tickets->count() > 3 ? ' +' . ($tickets->count() - 3) : '');

        return PnrTracker::LEVELS[$first]['emoji'] . ' PNR alert: ' . $tickets->count() . ' ' . ($tickets->count() === 1 ? 'PNR needs' : 'PNRs need') . ' ticketing – ' . $pnrs;
    }

    /** WhatsApp text (*bold* is WhatsApp formatting). */
    public static function whatsapp(array $byLevel, Carbon $now): string
    {
        $lines = ['⏰ *PNR alerts* · ' . $now->copy()->timezone(PnrTracker::TIMEZONE)->format('D d M H:i')];

        foreach ($byLevel as $level => $tickets) {
            $lines[] = '';
            $lines[] = '*' . self::heading($level) . '*';
            foreach ($tickets as $ticket) {
                $row = PnrTracker::alertRow($ticket, $now);
                $what = array_filter([
                    $row['passenger'] . ($row['pax'] > 1 ? ' (' . $row['pax'] . ' pax)' : ''),
                    trim($row['airline'] . ' ' . $row['route']),
                ]);
                $when = array_filter([
                    'TTL ' . $row['ttl'],
                    $level === PnrTracker::PASSED ? $row['time_left'] : $row['time_left'] . ' left',
                    $row['agent'],
                    $row['balance'] ? 'Due ' . $row['balance'] : null,
                ]);
                $lines[] = '• *' . $row['pnr'] . '* · ' . implode(' · ', $what);
                $lines[] = '   ' . implode(' · ', $when);
            }
        }

        $lines[] = '';
        $lines[] = 'Open the PNR Tracker: ' . route('pnr.index');

        return implode("\n", $lines);
    }
}
