<?php

namespace App\Services\FlightSearch;

use Carbon\CarbonImmutable;

/**
 * Plain text for the "Copy for Amadeus" button: trip, cabin, passengers (Amadeus passenger types), every
 * direction/leg with its date and flights (number, date, airports, times) and the Google Flights price.
 */
class AmadeusText
{
    public static function forRow(array $row, SearchParams $params): string
    {
        $tripType = strtoupper(str_replace('_', ' ', $params->tripType()));
        $lines = [
            'Cheapest Flight Finder - re-verify in Amadeus before booking',
            implode(' | ', array_filter([$tripType . ' ' . self::routeChain($row), strtoupper($params->cabinLabel()), $params->passengerCodes()])),
        ];

        $labels = $params->isMultiCity()
            ? array_map(function ($i) {
                return 'LEG' . ($i + 1);
            }, array_keys($row['dates']))
            : ['OUT', 'RET'];

        foreach ($row['dates'] as $i => $date) {
            $route = $row['routes'][$i] ?? '';
            $lines[] = ($labels[$i] ?? 'LEG' . ($i + 1)) . ' ' . self::gdsDate($date, true) . ' ' . $route;
            $direction = $row['directions'][$i] ?? null;
            if (!$direction || empty($direction['legs'])) {
                $lines[] = '  flights: choose in Amadeus';
                continue;
            }
            foreach ($direction['legs'] as $k => $leg) {
                $lines[] = '  ' . self::flightLine($leg);
                $next = $direction['legs'][$k + 1]['from'] ?? null;
                if ($next && !empty($leg['to']) && $next !== $leg['to']) {   // e.g. lands at LGW, next flight from LHR
                    $lines[] = '  CHANGE OF AIRPORT ' . $leg['to'] . '-' . $next;
                }
            }
        }

        if (isset($row['price']) && $row['price'] !== null) {
            $basis = ($row['price_basis'] ?? 'all') === 'all' ? 'all passengers' : 'adults only';
            $lines[] = 'Google Flights price: ' . number_format((float) $row['price'], 2, '.', '') . ' ' . $params->currency()
                . ' (' . $basis . (($row['source'] ?? '') === 'estimate' ? ', estimate' : '') . ')';
        }
        if (!empty($row['note'])) {
            $lines[] = 'Note: ' . $row['note'];
        }

        return implode("\n", $lines);
    }

    /** IB3166  01MAR  MADLHR  0715 0840+1 */
    public static function flightLine(array $leg): string
    {
        $flight = ($leg['airline'] ?? '') . ($leg['flight_number'] ?? '');
        $departure = self::parse($leg['departure'] ?? null);
        $arrival = self::parse($leg['arrival'] ?? null);
        $nextDay = '';
        if ($departure && $arrival) {
            $days = (int) $departure->startOfDay()->diffInDays($arrival->startOfDay(), false);
            $nextDay = $days > 0 ? '+' . $days : ($days < 0 ? (string) $days : '');
        }

        return trim(sprintf(
            '%-8s %s  %s%s  %s %s%s',
            $flight !== '' ? $flight : '--',
            $departure ? strtoupper($departure->format('dM')) : '-----',
            $leg['from'] ?? '???',
            $leg['to'] ?? '???',
            $departure ? $departure->format('Hi') : '----',
            $arrival ? $arrival->format('Hi') : '----',
            $nextDay
        ));
    }

    /** 01MAR26 (or 01MAR without the year) */
    public static function gdsDate(string $date, bool $withYear = false): string
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC');

        return strtoupper($day->format($withYear ? 'dMy' : 'dM'));
    }

    private static function routeChain(array $row): string
    {
        $codes = [];
        foreach ($row['routes'] ?? [] as $route) {
            [$from, $to] = array_pad(explode('-', $route), 2, '');
            if (end($codes) !== $from) {
                $codes[] = $from;
            }
            $codes[] = $to;
        }

        return implode('-', $codes);
    }

    private static function parse(?string $time): ?CarbonImmutable
    {
        if (!$time) {
            return null;
        }
        try {
            return CarbonImmutable::parse($time, 'UTC');
        } catch (\Throwable $e) {
            return null;
        }
    }
}
