<?php

namespace App\Services\FlightSearch;

use Carbon\CarbonImmutable;

/**
 * Round trip / one-way date planning:
 *  - every valid (outbound, return) pair: return on or after the outbound date and inside the min/max stay;
 *  - pairs grouped by trip length (one SerpApi price-calendar search per trip length, round_trip_days);
 *  - "sweeps": runs of dates that fit one price-calendar search (SerpApi prices up to 60 days in one request,
 *    and only the dates asked for are kept).
 */
class PairBuilder
{
    /**
     * @param  string[]  $outbound  Y-m-d
     * @param  string[]  $return    Y-m-d
     * @return array<int, array{out: string, ret: string, stay: int}>  sorted by outbound, then return date
     */
    public function pairs(array $outbound, array $return, ?int $minStay = null, ?int $maxStay = null): array
    {
        $outbound = self::sortedDates($outbound);
        $return = self::sortedDates($return);

        $pairs = [];
        foreach ($outbound as $out) {
            foreach ($return as $ret) {
                $stay = self::daysBetween($out, $ret);
                if ($stay < 0 || ($minStay !== null && $stay < $minStay) || ($maxStay !== null && $stay > $maxStay)) {
                    continue;
                }
                $pairs[] = ['out' => $out, 'ret' => $ret, 'stay' => $stay];
            }
        }

        return $pairs;
    }

    /**
     * Pairs grouped by trip length (days): stay => outbound dates (sorted, unique).
     *
     * @return array<int, string[]>
     */
    public function groupByStay(array $pairs): array
    {
        $groups = [];
        foreach ($pairs as $pair) {
            $groups[$pair['stay']][$pair['out']] = $pair['out'];
        }
        ksort($groups);

        return array_map(function (array $dates) {
            return self::sortedDates($dates);
        }, $groups);
    }

    /**
     * Split dates into the ranges searched in one call: dates at most $gapDays empty days apart stay together,
     * and one range never spans more than $maxSpanDays days.
     *
     * @param  string[]  $dates
     * @return array<int, array{from: string, to: string, dates: string[]}>
     */
    public function sweeps(array $dates, int $gapDays = 0, int $maxSpanDays = 45): array
    {
        $sweeps = [];
        $current = [];
        foreach (self::sortedDates($dates) as $date) {
            if ($current) {
                $gap = self::daysBetween(end($current), $date) - 1;
                $span = self::daysBetween($current[0], $date) + 1;
                if ($gap > $gapDays || $span > $maxSpanDays) {
                    $sweeps[] = $current;
                    $current = [];
                }
            }
            $current[] = $date;
        }
        if ($current) {
            $sweeps[] = $current;
        }

        return array_map(function (array $run) {
            return ['from' => $run[0], 'to' => end($run), 'dates' => $run];
        }, $sweeps);
    }

    /** Date pairs (or dates) × airport combinations: the number that the 200 cap applies to. */
    public function countSearches(int $datePairs, int $airportCombinations): int
    {
        return $datePairs * max(1, $airportCombinations);
    }

    /** @return string[] unique, sorted Y-m-d */
    public static function sortedDates(array $dates): array
    {
        $dates = array_values(array_unique(array_filter(array_map('strval', $dates), 'strlen')));
        sort($dates);

        return $dates;
    }

    public static function daysBetween(string $from, string $to): int
    {
        return (int) CarbonImmutable::createFromFormat('!Y-m-d', $from, 'UTC')
            ->diffInDays(CarbonImmutable::createFromFormat('!Y-m-d', $to, 'UTC'), false);
    }

    public static function addDays(string $date, int $days): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')->addDays($days)->format('Y-m-d');
    }
}
