<?php

namespace App\Services\FlightSearch;

/**
 * Multi-city date combinations: one date per leg, in leg order (each leg on or after the previous one) and with
 * min..max days between two legs. Phase A ranks them by the sum of the one-way leg prices ("estimate").
 */
class MultiCityBuilder
{
    /**
     * Number of valid combinations, counted without building them (dynamic programming), so a search with
     * thousands of combinations can be refused with its real size.
     *
     * @param  array<int, string[]>  $legDates  dates per leg (Y-m-d)
     */
    public function count(array $legDates, int $minGap = 0, int $maxGap = 30): int
    {
        $legDates = array_values(array_map([PairBuilder::class, 'sortedDates'], $legDates));
        if (!$legDates || in_array([], $legDates, true)) {
            return 0;
        }

        // ways[date] = number of valid sequences ending on that date of the current leg
        $ways = array_fill_keys($legDates[0], 1);
        for ($leg = 1; $leg < count($legDates); $leg++) {
            $next = [];
            foreach ($legDates[$leg] as $date) {
                $total = 0;
                foreach ($ways as $previous => $count) {
                    if ($this->gapAllowed((string) $previous, $date, $minGap, $maxGap)) {
                        $total += $count;
                    }
                }
                if ($total > 0) {
                    $next[$date] = $total;
                }
            }
            $ways = $next;
            if (!$ways) {
                return 0;
            }
        }

        return array_sum($ways);
    }

    /**
     * Every valid combination: list of dates, one per leg.
     *
     * @param  array<int, string[]>  $legDates
     * @return array<int, string[]>
     *
     * @throws SearchTooLargeException  when there are more than $cap combinations
     */
    public function combinations(array $legDates, int $minGap = 0, int $maxGap = 30, int $cap = 200): array
    {
        $count = $this->count($legDates, $minGap, $maxGap);
        if ($count > $cap) {
            throw new SearchTooLargeException($count, $cap);
        }

        $legDates = array_values(array_map([PairBuilder::class, 'sortedDates'], $legDates));
        $combinations = [[]];
        foreach ($legDates as $leg => $dates) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($dates as $date) {
                    if ($leg === 0 || $this->gapAllowed(end($combination), $date, $minGap, $maxGap)) {
                        $next[] = array_merge($combination, [$date]);
                    }
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * Combinations ranked by the sum of their leg prices (cheapest first). A combination with a leg
     * without price has no total and goes last.
     *
     * @param  array<int, string[]>  $combinations
     * @param  array<int, array<string, float|null>>  $legPrices  leg index => [date => price]
     * @return array<int, array{dates: string[], prices: array<int, float|null>, total: float|null}>
     */
    public function rank(array $combinations, array $legPrices): array
    {
        $ranked = [];
        foreach ($combinations as $dates) {
            $prices = [];
            $total = 0.0;
            foreach (array_values($dates) as $leg => $date) {
                $price = $legPrices[$leg][$date] ?? null;
                $prices[] = $price;
                $total = ($total === null || $price === null) ? null : $total + $price;
            }
            $ranked[] = ['dates' => array_values($dates), 'prices' => $prices, 'total' => $total === null ? null : round($total, 2)];
        }

        usort($ranked, function (array $a, array $b) {
            if ($a['total'] === null || $b['total'] === null) {
                return ($a['total'] === null) <=> ($b['total'] === null);
            }

            return [$a['total'], $a['dates']] <=> [$b['total'], $b['dates']];
        });

        return $ranked;
    }

    public function gapAllowed(string $previous, string $date, int $minGap, int $maxGap): bool
    {
        $gap = PairBuilder::daysBetween($previous, $date);

        return $gap >= 0 && $gap >= $minGap && $gap <= $maxGap;
    }
}
