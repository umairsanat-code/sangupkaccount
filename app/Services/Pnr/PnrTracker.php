<?php

namespace App\Services\Pnr;

use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use Carbon\Carbon;

/**
 * Works out how urgent a PNR is from its status and ticketing time limit (TTL),
 * using the hours set in PNR alert settings. Same colours as the team's old Google Sheet.
 */
class PnrTracker
{
    public const TIMEZONE = 'Europe/Madrid';

    public const PASSED    = 'passed';
    public const LAST_CALL = 'last_call';
    public const URGENT    = 'urgent';
    public const DUE       = 'due';
    public const UPCOMING  = 'upcoming';
    public const ON_HOLD   = 'on_hold';
    public const TICKETED  = 'ticketed';
    public const CLOSED    = 'closed';

    /** Levels that send an alert, most severe first. */
    public const ALERT_LEVELS = [self::PASSED, self::LAST_CALL, self::URGENT, self::DUE];

    public const LEVELS = [
        self::PASSED    => ['emoji' => '⛔', 'label' => 'TTL passed', 'css' => 'passed'],
        self::LAST_CALL => ['emoji' => '🔴', 'label' => 'Last call',  'css' => 'urgent'],
        self::URGENT    => ['emoji' => '🔴', 'label' => 'Urgent',     'css' => 'urgent'],
        self::DUE       => ['emoji' => '🟠', 'label' => 'Due soon',   'css' => 'due'],
        self::UPCOMING  => ['emoji' => '🟡', 'label' => 'Upcoming',   'css' => 'upcoming'],
        self::ON_HOLD   => ['emoji' => '🟢', 'label' => 'On hold',    'css' => 'on-hold'],
        self::TICKETED  => ['emoji' => '✅', 'label' => 'Ticketed',   'css' => 'ticketed'],
        self::CLOSED    => ['emoji' => '⚪', 'label' => 'Closed',     'css' => 'closed'],
    ];

    /** Hours before the TTL at which each level starts (0 = level switched off). */
    public static function thresholds(): array
    {
        $hours = function (string $key, $default) {
            return max(0, (float) AppSetting::get($key, $default));
        };

        return [
            self::LAST_CALL => $hours('pnr.hours_last_call', 1),
            self::URGENT    => $hours('pnr.hours_urgent', 6),
            self::DUE       => $hours('pnr.hours_due', 24),
            self::UPCOMING  => $hours('pnr.hours_upcoming', 48),
        ];
    }

    public static function levelFor(string $status, ?float $minutesLeft, array $thresholds): string
    {
        if (in_array($status, DailySaleTicket::TICKETED_STATUSES, true)) {
            return self::TICKETED;
        }
        if (!in_array($status, DailySaleTicket::OPEN_STATUSES, true)) {
            return self::CLOSED;
        }
        if ($minutesLeft === null) {
            return self::ON_HOLD;
        }
        if ($minutesLeft <= 0) {
            return self::PASSED;
        }
        foreach ([self::LAST_CALL, self::URGENT, self::DUE, self::UPCOMING] as $level) {
            $hours = (float) ($thresholds[$level] ?? 0);
            if ($hours > 0 && $minutesLeft <= $hours * 60) {
                return $level;
            }
        }

        return self::ON_HOLD;
    }

    public static function level(DailySaleTicket $ticket, ?Carbon $now = null, ?array $thresholds = null): string
    {
        return self::levelFor(
            (string) $ticket->status,
            self::minutesLeft($ticket, $now ?: Carbon::now()),
            $thresholds ?? self::thresholds()
        );
    }

    public static function minutesLeft(DailySaleTicket $ticket, Carbon $now): ?float
    {
        if (empty($ticket->getAttributes()['time_limit'])) {
            return null;
        }

        return ($ticket->time_limit->getTimestamp() - $now->getTimestamp()) / 60;
    }

    /** "2d 4h", "5h 10m", "45m" or "passed 3h 5m ago". */
    public static function formatTimeLeft(?float $minutes): string
    {
        if ($minutes === null) {
            return '';
        }

        $total = (int) floor(abs($minutes));
        $days = intdiv($total, 1440);
        $hours = intdiv($total % 1440, 60);
        $mins = $total % 60;

        if ($days >= 7) {
            $text = $days . 'd';
        } elseif ($days > 0) {
            $text = $days . 'd ' . $hours . 'h';
        } elseif ($hours > 0) {
            $text = $hours . 'h ' . $mins . 'm';
        } else {
            $text = $mins . 'm';
        }

        return $minutes <= 0 ? 'passed ' . $text . ' ago' : $text;
    }

    /** TTL as staff read it: "Wed 25 Nov 17:00" (year added when it isn't this year). */
    public static function formatTtl(?Carbon $ttl): string
    {
        if (!$ttl) {
            return '';
        }

        $local = $ttl->copy()->timezone(self::TIMEZONE);

        return $local->format($local->year === Carbon::now(self::TIMEZONE)->year ? 'D d M H:i' : 'D d M Y H:i');
    }

    /** Travel date as staff read it: "Mon 21 Dec" (year added when it isn't this year). */
    public static function formatDate(?Carbon $date): string
    {
        if (!$date) {
            return '';
        }

        return $date->format($date->year === Carbon::now(self::TIMEZONE)->year ? 'D d M' : 'D d M Y');
    }

    /** Whole days from today (Madrid) to a date: 0 = today, 1 = tomorrow, negative = in the past. */
    public static function daysUntil(Carbon $date, Carbon $now): int
    {
        // compare calendar dates at UTC midnight, so summer/winter time changes don't matter
        $today = Carbon::parse($now->copy()->timezone(self::TIMEZONE)->toDateString(), 'UTC');

        return (int) $today->diffInDays(Carbon::parse($date->toDateString(), 'UTC'), false);
    }

    /** "today", "tomorrow", "in 12 days", "2 days ago". */
    public static function formatDaysUntil(Carbon $date, Carbon $now): string
    {
        $days = self::daysUntil($date, $now);
        if ($days === 0) {
            return 'today';
        }
        if ($days === 1) {
            return 'tomorrow';
        }

        return $days > 0 ? 'in ' . $days . ' days' : abs($days) . ' days ago';
    }

    public static function money($amount): string
    {
        $amount = (float) $amount;

        return '€' . number_format($amount, floor($amount) == $amount ? 0 : 2);
    }

    /** Everything an alert or reminder shows about one PNR. */
    public static function alertRow(DailySaleTicket $ticket, Carbon $now): array
    {
        $balance = $ticket->balanceDue();
        $number = trim((string) $ticket->ticket_number); // old Cash Book rows use 0 for "no ticket number"

        return [
            'pnr'       => $ticket->pnr,
            'passenger' => trim((string) $ticket->pax_name),
            'pax'       => $ticket->pax_count,
            'airline'   => optional($ticket->airline)->name,
            'route'     => $ticket->route,
            'system'    => $ticket->system,
            'ttl'       => self::formatTtl($ticket->time_limit),
            'time_left' => self::formatTimeLeft(self::minutesLeft($ticket, $now)),
            'agent'     => optional($ticket->user)->firstName,
            'balance'   => $balance > 0 ? self::money($balance) : null,
            'travel'    => self::formatDate($ticket->travel_date),
            'travel_in' => $ticket->travel_date ? self::formatDaysUntil($ticket->travel_date, $now) : '',
            'ticket_number' => ($number !== '' && $number !== '0') ? $number : null,
            'phone'     => $ticket->customer_phone ?: null,
            'on_hold'   => $ticket->isOpen(),
        ];
    }
}
