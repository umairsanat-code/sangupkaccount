<?php

namespace App\Services\Pnr;

use Carbon\Carbon;

/**
 * Reads a ticketing time limit typed the way staff see it (Europe/Madrid time):
 *   25/11/2026 17:00 · 25/11 17:00 · 25-11-26 1700 · 2026-11-25T17:00
 *   GDS style: 25NOV 1700 · 25NOV26 17:00 · TKTL25NOV/1700 · 1700/25NOV · 25 NOV 2026 17:00
 * Without a year: the next 25 Nov from today. Without a time: 23:59.
 */
class TtlParser
{
    private const MONTHS = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
    ];

    public static function parse(?string $input, ?Carbon $now = null): ?Carbon
    {
        $now = ($now ? $now->copy() : Carbon::now())->timezone(PnrTracker::TIMEZONE);
        $text = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $input)));
        if ($text === '') {
            return null;
        }

        // 2026-11-25T17:00 · 2026-11-25 17:00 · 2026-11-25
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[T ](\d{1,2})[:.](\d{2})(?::\d{2})?)?$/', $text, $m)) {
            return self::build((int) $m[3], (int) $m[2], (int) $m[1], $m[4] ?? null, $m[5] ?? null, $now);
        }

        // 25/11/2026 17:00 · 25-11-26 1700 · 25.11 17:00 · 25/11/2026
        if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})(?:[\/.\-](\d{4}|\d{2}))?(?:[ ,]+(?:AT )?(\d{1,2})[:.H]?(\d{2}))?$/', $text, $m)) {
            $year = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : null;

            return self::build((int) $m[1], (int) $m[2], $year, $m[4] ?? null, $m[5] ?? null, $now);
        }

        // GDS: 25NOV 1700 · 25NOV26/1700 · TKTL25NOV/1700 · 1700/25NOV · 25 NOV 2026 17:00
        $months = implode('|', array_keys(self::MONTHS));
        if (preg_match('/(\d{1,2}) ?(' . $months . ')(\d{4}|\d{2})?(?!\d)/', $text, $m, PREG_OFFSET_CAPTURE)) {
            $day = (int) $m[1][0];
            $month = self::MONTHS[$m[2][0]];
            $year = isset($m[3]) && $m[3][0] !== '' ? (int) $m[3][0] : null;
            $before = substr($text, 0, $m[0][1]);
            $after = substr($text, $m[0][1] + strlen($m[0][0]));

            // "25 NOV 2026 17:00": a separate 4-digit year that is followed by a time
            if ($year === null && preg_match('/^[ \/,]*(20\d{2})[ \/,]+(?=\d{1,2}[:.]?\d{2})/', $after, $y)) {
                $year = (int) $y[1];
                $after = substr($after, strlen($y[0]));
            }

            $hour = $minute = null;
            if (preg_match('/(?<!\d)(\d{1,2})[:.H]?(\d{2})(?!\d)/', $after, $t)) {
                [$hour, $minute] = [$t[1], $t[2]];
            } elseif (preg_match('/(?<!\d)(\d{1,2})[:.H]?(\d{2})(?!\d)\D*$/', $before, $t)) {
                [$hour, $minute] = [$t[1], $t[2]];
            }

            return self::build($day, $month, $year, $hour, $minute, $now);
        }

        return null;
    }

    private static function build(int $day, int $month, ?int $year, $hour, $minute, Carbon $now): ?Carbon
    {
        $hour = $hour === null || $hour === '' ? 23 : (int) $hour;
        $minute = $minute === null || $minute === '' ? 59 : (int) $minute;
        if ($hour > 23 || $minute > 59) {
            return null;
        }

        $guessYear = $year === null;
        if ($year !== null && $year < 100) {
            $year += 2000;
        }
        $year = $year ?? $now->year;

        if (!checkdate($month, $day, $year)) {
            // e.g. 29 FEB typed without a year: try next year
            if (!$guessYear || !checkdate($month, $day, $year + 1)) {
                return null;
            }
            $year++;
        }

        $date = Carbon::create($year, $month, $day, $hour, $minute, 0, PnrTracker::TIMEZONE);

        // No year typed and the date is long gone → it means next year (e.g. "05JAN" typed in December).
        if ($guessYear && $date->lt($now->copy()->subDays(60))) {
            $date->addYear();
        }

        return $date;
    }
}
