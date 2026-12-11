<?php

namespace App\Services\FlightSearch;

/**
 * Read-only view of a search's parameters (the normalised form input saved in flight_searches.params),
 * with the derived values the services need: airport combinations, passengers, per-direction limits.
 */
class SearchParams
{
    /** @var array */
    private $params;

    public function __construct(array $params)
    {
        $this->params = $params;
    }

    public function get(string $key, $default = null)
    {
        return $this->params[$key] ?? $default;
    }

    public function toArray(): array
    {
        return $this->params;
    }

    public function tripType(): string
    {
        return $this->params['trip_type'] ?? 'round_trip';
    }

    public function isRoundTrip(): bool
    {
        return $this->tripType() === 'round_trip';
    }

    public function isMultiCity(): bool
    {
        return $this->tripType() === 'multi_city';
    }

    /** @return string[] main airport first, then the nearby ones */
    public function origins(): array
    {
        return array_values(array_unique(array_merge([$this->params['origin'] ?? ''], $this->params['origin_extra'] ?? [])));
    }

    /** @return string[] */
    public function destinations(): array
    {
        return array_values(array_unique(array_merge([$this->params['destination'] ?? ''], $this->params['destination_extra'] ?? [])));
    }

    /**
     * Every origin × destination combination (round trip / one way), the main airports first.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function airportCombinations(): array
    {
        $combinations = [];
        foreach ($this->origins() as $origin) {
            foreach ($this->destinations() as $destination) {
                if ($origin !== $destination) {
                    $combinations[] = [$origin, $destination];
                }
            }
        }

        return $combinations;
    }

    /** @return string[] */
    public function outboundDates(): array
    {
        return $this->params['outbound_dates'] ?? [];
    }

    /** @return string[] */
    public function returnDates(): array
    {
        return $this->params['return_dates'] ?? [];
    }

    /** @return array<int, array{origin: string, destination: string, dates: string[], time_from: ?int, time_to: ?int, max_hours: ?int}> */
    public function legs(): array
    {
        return array_values($this->params['legs'] ?? []);
    }

    /** @return array{adults: int, children: int, infants_seat: int, infants_lap: int} */
    public function passengers(): array
    {
        return [
            'adults'       => (int) ($this->params['adults'] ?? 1),
            'children'     => (int) ($this->params['children'] ?? 0),
            'infants_seat' => (int) ($this->params['infants_seat'] ?? 0),
            'infants_lap'  => (int) ($this->params['infants_lap'] ?? 0),
        ];
    }

    /** Phase A searches adults only: children and infants can thin out the date results. */
    public function adultsOnly(): array
    {
        return ['adults' => $this->passengers()['adults'], 'children' => 0, 'infants_seat' => 0, 'infants_lap' => 0];
    }

    public function hasChildrenOrInfants(): bool
    {
        $p = $this->passengers();

        return $p['children'] + $p['infants_seat'] + $p['infants_lap'] > 0;
    }

    public function totalPassengers(): int
    {
        return array_sum($this->passengers());
    }

    public function currency(): string
    {
        return $this->params['currency'] ?? config('flight_search.currency', 'EUR');
    }

    /**
     * Number of directions (round trip 2, one way 1, multi-city one per leg) with their departure window
     * ([from hour, to hour] or null) and longest travel time in minutes (or null).
     *
     * @return array<int, array{times: ?array, max_minutes: ?int}>
     */
    public function directionLimits(): array
    {
        if ($this->isMultiCity()) {
            return array_map(function (array $leg) {
                return [
                    'times'       => self::window($leg['time_from'] ?? null, $leg['time_to'] ?? null),
                    'max_minutes' => isset($leg['max_hours']) ? (int) $leg['max_hours'] * 60 : null,
                ];
            }, $this->legs());
        }

        $limits = [[
            'times'       => self::window($this->params['out_time_from'] ?? null, $this->params['out_time_to'] ?? null),
            'max_minutes' => isset($this->params['out_max_hours']) ? (int) $this->params['out_max_hours'] * 60 : null,
        ]];
        if ($this->isRoundTrip()) {
            $limits[] = [
                'times'       => self::window($this->params['ret_time_from'] ?? null, $this->params['ret_time_to'] ?? null),
                'max_minutes' => isset($this->params['ret_max_hours']) ? (int) $this->params['ret_max_hours'] * 60 : null,
            ];
        }

        return $limits;
    }

    /** The longest travel time to send to a source that takes a single value: only when every direction has one. */
    public function commonMaxMinutes(): ?int
    {
        $values = array_column($this->directionLimits(), 'max_minutes');
        if (!$values || in_array(null, $values, true)) {
            return null;
        }

        return max($values);
    }

    /** Filters shared by every leg (sent to SerpApi). */
    public function filters(): array
    {
        return [
            'cabin'            => $this->params['cabin'] ?? 'economy',
            'stops'            => $this->params['stops'] ?? 'any',
            'airlines'         => array_values($this->params['include_airlines'] ?? []),
            'exclude_airlines' => array_values($this->params['exclude_airlines'] ?? []),
            'alliances'        => array_values($this->params['alliances'] ?? []),
            'layover_min'      => $this->params['layover_min'] ?? null,
            'layover_max'      => $this->params['layover_max'] ?? null,
        ];
    }

    public function maxStops(): ?int
    {
        return ['nonstop' => 0, 'max1' => 1, 'max2' => 2][$this->params['stops'] ?? 'any'] ?? null;
    }

    /** "MAD → LHR", "MAD/TOJ → LHR/LGW" or "MAD → DXB → ISB" */
    public function routeLabel(): string
    {
        if ($this->isMultiCity()) {
            $codes = [];
            foreach ($this->legs() as $leg) {
                if (end($codes) !== $leg['origin']) {
                    $codes[] = $leg['origin'];
                }
                $codes[] = $leg['destination'];
            }

            return implode(' → ', $codes);
        }

        $arrow = $this->isRoundTrip() ? ' ⇄ ' : ' → ';

        return implode('/', $this->origins()) . $arrow . implode('/', $this->destinations());
    }

    /** Short line for the history list: route and how many dates were asked. */
    public function summary(): string
    {
        if ($this->isMultiCity()) {
            $counts = array_map(function (array $leg) {
                return count($leg['dates'] ?? []);
            }, $this->legs());

            return $this->routeLabel() . ' · ' . count($counts) . ' legs (' . implode('/', $counts) . ' dates)';
        }

        $text = $this->routeLabel() . ' · ' . count($this->outboundDates()) . ' out';
        if ($this->isRoundTrip()) {
            $text .= ' × ' . count($this->returnDates()) . ' back';
        }

        return $text;
    }

    /** "2 ADT 1 CHD 1 INF" (Amadeus passenger type codes; INS = infant with a seat). */
    public function passengerCodes(): string
    {
        $p = $this->passengers();
        $parts = [];
        foreach (['adults' => 'ADT', 'children' => 'CHD', 'infants_lap' => 'INF', 'infants_seat' => 'INS'] as $key => $code) {
            if ($p[$key] > 0) {
                $parts[] = $p[$key] . ' ' . $code;
            }
        }

        return implode(' ', $parts);
    }

    public function cabinLabel(): string
    {
        $cabin = $this->params['cabin'] ?? 'economy';

        return config('flight_search.cabins.' . $cabin, ucfirst($cabin));
    }

    public static function window($from, $to): ?array
    {
        if ($from === null && $to === null) {
            return null;
        }
        $from = $from === null ? 0 : (int) $from;
        $to = $to === null ? 23 : (int) $to;

        return ($from <= 0 && $to >= 23) ? null : [$from, $to];
    }
}
