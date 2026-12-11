<?php

namespace App\Services\FlightSearch;

use Illuminate\Support\Facades\Log;

/**
 * Runs one Cheapest Flight Finder search on SerpApi (Google Flights), inside the web request that starts it
 * (SearchRunner). The SerpApi searches of a step go out together, so a search takes seconds.
 *
 * Every SerpApi search uses one search of the plan (the main key, then the backup key). To use few of them:
 *
 * Round trip / one way
 *  Phase A (adults only): Google's price calendar. Round trip: one search per outbound date (it prices every
 *          return date after it), or one per trip length when that needs fewer. One way: one search per 60 days.
 *  Phase B: the cheapest date pairs (phase_b.top_pairs) with every passenger and filter → real flights and the
 *          round-trip price.
 *  Then the return flights of the cheapest and the best option (round trip): one search each (departure_token).
 *  Small searches skip Phase A: when checking every date pair costs no more, every pair is checked. When the
 *  calendar has no price at all (Google shows none, e.g. for some long stays), the pairs are checked one by
 *  one instead (up to serpapi.max_direct_checks).
 * Multi-city
 *  Phase A (adults only): a one-way price calendar per leg; the date combinations ranked by the sum of the leg
 *          prices.
 *  Phase B: the cheapest combinations priced as one multi-city trip; the later legs of the cheapest and the best
 *          option with departure_token. Without a multi-city price: the Phase A estimate, "Estimated (sum of
 *          one-ways)".
 */
class CheapestFlightService
{
    public const LABELS = [
        'serpapi'  => 'Google Flights (SerpApi)',
        'estimate' => 'Estimated (sum of one-ways)',
    ];

    private $serp;
    private $pairs;
    private $multi;
    private $scorer;
    private $filter;

    // state of the current run
    private $onProgress;
    private $done = 0;
    private $total = 0;
    private $note = '';
    private $notices = [];
    private $errors = [];
    private $accounts = [];
    private $budget;   // searches the keys had left at the start (null = unknown)

    public function __construct(SerpApiClient $serp, PairBuilder $pairs, MultiCityBuilder $multi, Scorer $scorer, OptionFilter $filter)
    {
        $this->serp = $serp;
        $this->pairs = $pairs;
        $this->multi = $multi;
        $this->scorer = $scorer;
        $this->filter = $filter;
    }

    /**
     * @param  array  $params  normalised search parameters (FlightSearchRequest::normalize)
     * @param  callable|null  $onProgress  function (int $done, int $total, string $note): void
     *
     * @throws SearchFailedException  no SerpApi key can search, not enough searches left, or nothing to search
     * @throws SearchTooLargeException
     */
    public function run(array $params, ?callable $onProgress = null): array
    {
        $this->reset($onProgress);
        $search = new SearchParams($params);
        $this->setNote('Checking the SerpApi searches left…');
        $this->startKeys();

        $results = $search->isMultiCity() ? $this->multiCity($search) : $this->simpleTrip($search);

        $this->keyNotices();
        $used = $this->serp->used();
        $this->accounts = $this->accountsAfter($used);

        return $results + [
            'trip_type'           => $search->tripType(),
            'currency'            => $search->currency(),
            'notices'             => array_values(array_unique($this->notices)),
            'errors'              => array_map('array_values', $this->errors),
            'serpapi'             => ['keys' => $this->accounts, 'checked_at' => now()->toIso8601String()],
            'serpapi_used'        => array_sum($used),
            'serpapi_used_by_key' => $used,
            'generated_at'        => now()->toIso8601String(),
        ];
    }

    /**
     * Searches a run will make at most (before SerpApi answers), the same rules as the run: for the search form.
     */
    public function estimate(array $params): int
    {
        $p = new SearchParams($params);
        if ($p->isMultiCity()) {
            $combinations = $this->multi->count(array_column($p->legs(), 'dates'), (int) ($p->get('leg_min_gap') ?? 0),
                (int) ($p->get('leg_max_gap') ?? config('flight_search.defaults.leg_max_gap', 30)));
            $calendar = count($this->legCalendarPlan($p));
            $top = min($this->topMultiCity(), $combinations);
            $later = 2 * (count($p->legs()) - 1);
            if ($combinations <= min($calendar + $top, $this->directLimit())) {
                return $combinations + $later;
            }

            return $calendar + $top + $later;
        }

        $pairs = $this->datePairs($p);
        $count = count($pairs) * count($p->airportCombinations());
        $calendar = count($this->calendarPlan($p, $p->airportCombinations(), $pairs));
        $top = min($this->topPairs(), $count);
        $later = $p->isRoundTrip() ? 2 : 0;
        if ($count <= min($calendar + $top, $this->directLimit())) {
            return $count + $later;
        }

        return $calendar + $top + $later;
    }

    // ---------------------------------------------------------------- round trip / one way

    private function simpleTrip(SearchParams $p): array
    {
        $roundTrip = $p->isRoundTrip();
        $combinations = $p->airportCombinations();
        $datePairs = $this->datePairs($p);

        $candidates = [];
        foreach ($combinations as [$origin, $destination]) {
            foreach ($datePairs as $pair) {
                $candidates[self::key($origin, $destination, $pair['out'], $pair['ret'])] = [
                    'origin' => $origin, 'destination' => $destination, 'out' => $pair['out'], 'ret' => $pair['ret'],
                    'stay' => $pair['stay'], 'price' => null,
                ];
            }
        }
        if (!$candidates) {
            throw new SearchFailedException('No date pair fits the stay limits.');
        }
        $cap = (int) config('flight_search.limits.max_searches', 200);
        if (count($candidates) > $cap) {
            throw new SearchTooLargeException(count($candidates), $cap);
        }

        $total = count($candidates);
        $unit = $roundTrip ? 'date pairs' : 'dates';
        $later = $roundTrip ? 1 : 0;   // at least the return flights of the cheapest option
        $calendar = $this->calendarPlan($p, $combinations, $datePairs);
        $direct = $total <= min(count($calendar) + min($this->topPairs(), $total), $this->directLimit());

        if ($direct) {
            // ---- small search: every pair with its real flights, no price calendar
            $basis = 'flights';
            $rows = $this->checkPairs($p, $this->affordable(array_values($candidates), $later, $unit), $candidates);
        } else {
            // ---- Phase A: Google's price calendar (adults only)
            $this->needs(count($calendar) + 1 + $later);
            $this->addTotal(count($calendar));
            $this->setNote('Phase A · Google price calendar · ' . count($calendar) . ' ' . (count($calendar) === 1 ? 'search' : 'searches'));
            $answers = $this->serpMany($calendar);
            foreach ($calendar as $i => $request) {
                foreach (SerpApiClient::calendarPrices($answers[$i] ?? []) as $row) {
                    $key = self::key($request['departure_id'], $request['arrival_id'], $row['outbound_date'], $roundTrip ? $row['return_date'] : null);
                    if (isset($candidates[$key]) && ($candidates[$key]['price'] === null || $row['price'] < $candidates[$key]['price'])) {
                        $candidates[$key]['price'] = round($row['price'], 2);
                    }
                }
            }

            $priced = self::countPriced($candidates);
            if ($priced === 0) {
                // the calendar had no price at all: check the pairs themselves
                $basis = 'flights';
                $check = $this->affordable(self::spread(array_values($candidates), $this->directLimit()), $later, $unit);
                $this->notices[] = 'Google’s price calendar showed no price for these ' . $unit . ', so '
                    . (count($check) < $total ? count($check) . ' of the ' . $total : 'all ' . $total) . " {$unit} were checked one by one.";
                $rows = $this->checkPairs($p, $check, $candidates);
            } else {
                // ---- Phase B: the cheapest pairs with every passenger and filter
                $basis = 'calendar';
                $top = self::cheapestCandidates($candidates, $this->phaseBCount($this->topPairs(), $later));
                $rows = $this->checkPairs($p, $top, $candidates, false);
                if ($priced < $total) {
                    $this->notices[] = ($total - $priced) . " of {$total} {$unit} had no price in Google’s price calendar (shown as “no price”).";
                }
            }
        }

        $priced = self::countPriced($candidates);
        $results = $this->finish($p, $rows);
        $results['counts'] = ['pairs' => $total, 'priced' => $priced, 'no_price' => $total - $priced];
        $results['grid'] = $roundTrip ? $this->grid($p, $candidates, count($combinations) > 1, $basis) : null;
        $results['by_date'] = $roundTrip ? null : $this->byDate($candidates, count($combinations) > 1, $basis);

        return $results;
    }

    /** @return array<int, array{out: string, ret: ?string, stay: ?int}> */
    private function datePairs(SearchParams $p): array
    {
        if ($p->isRoundTrip()) {
            return $this->pairs->pairs($p->outboundDates(), $p->returnDates(), $p->get('min_stay'), $p->get('max_stay'));
        }

        return array_map(function ($date) {
            return ['out' => $date, 'ret' => null, 'stay' => null];
        }, PairBuilder::sortedDates($p->outboundDates()));
    }

    /**
     * Phase A searches (google_flights_calendar, adults only), per airport combination.
     * Round trip: one per outbound date with fixed_outbound_date (the price of every return date up to the last
     * one), or one per trip length (round_trip_days) when that needs fewer searches and every trip is short
     * enough for Google's trip-length prices (serpapi.calendar_trip_days). One way: one per date range.
     */
    private function calendarPlan(SearchParams $p, array $combinations, array $datePairs): array
    {
        $filters = $this->serpFilters($p, $p->adultsOnly(), true);
        $maxDays = max(1, (int) config('flight_search.serpapi.calendar_max_days', 60));
        $calls = [];
        foreach ($combinations as [$origin, $destination]) {
            $base = ['engine' => 'google_flights_calendar', 'departure_id' => $origin, 'arrival_id' => $destination];
            if (!$p->isRoundTrip()) {
                foreach ($this->pairs->sweeps(array_column($datePairs, 'out'), PHP_INT_MAX, $maxDays) as $sweep) {
                    $calls[] = $base + ['type' => 2, 'date_range_start' => $sweep['from'], 'date_range_end' => $sweep['to']] + $filters;
                }
                continue;
            }
            if (!$datePairs) {
                continue;
            }

            $returns = [];
            foreach ($datePairs as $pair) {
                $returns[$pair['out']][] = $pair['ret'];
            }
            $perOutbound = [];
            foreach ($returns as $out => $rets) {
                $perOutbound[] = $base + ['type' => 1, 'fixed_outbound_date' => true, 'date_range_start' => $out, 'date_range_end' => max($rets)] + $filters;
            }

            $groups = $this->pairs->groupByStay($datePairs);
            $tripDays = (int) config('flight_search.serpapi.calendar_trip_days', 23);
            $perStay = [];
            if ($tripDays > 0 && max(array_keys($groups)) <= $tripDays) {
                foreach ($groups as $stay => $outs) {
                    foreach ($this->pairs->sweeps($outs, PHP_INT_MAX, max(1, $maxDays - (int) $stay)) as $sweep) {
                        $perStay[] = $base + ['type' => 1, 'round_trip_days' => (int) $stay, 'date_range_start' => $sweep['from'],
                            'date_range_end' => PairBuilder::addDays($sweep['to'], (int) $stay)] + $filters;
                    }
                }
            }
            $calls = array_merge($calls, $perStay && count($perStay) < count($perOutbound) ? $perStay : $perOutbound);
        }

        return $calls;
    }

    /**
     * Phase B: the flights of these date pairs (or dates), every passenger and filter, all at once.
     * $setPrices: the pair's price (grid) becomes its cheapest option that fits the filters.
     */
    private function checkPairs(SearchParams $p, array $list, array &$candidates, bool $setPrices = true): array
    {
        $filters = $this->serpFilters($p, $p->passengers());
        $requests = [];
        foreach (array_values($list) as $i => $candidate) {
            $requests[$i] = ['engine' => 'google_flights', 'type' => $p->isRoundTrip() ? 1 : 2,
                'departure_id' => $candidate['origin'], 'arrival_id' => $candidate['destination'],
                'outbound_date' => $candidate['out'], 'return_date' => $candidate['ret'], 'sort_by' => 2] + $filters;
        }
        $this->addTotal(count($requests));
        $this->setNote('Phase B · flights of ' . count($requests) . ' ' . ($p->isRoundTrip() ? 'date ' . (count($requests) === 1 ? 'pair' : 'pairs') : (count($requests) === 1 ? 'date' : 'dates')));
        $answers = $this->serpMany($requests);

        $rows = [];
        foreach (array_values($list) as $i => $candidate) {
            $items = $answers[$i];
            $pairRows = $this->candidateRows($p, $candidate, self::serpOptions(SerpApiClient::flightItems($items ?? []), $requests[$i]), $items === null);
            if ($setPrices) {
                $prices = array_column(array_filter($pairRows, function ($row) {
                    return $row['phase'] === 'B';
                }), 'price');
                $candidates[self::key($candidate['origin'], $candidate['destination'], $candidate['out'], $candidate['ret'])]['price'] = $prices ? min($prices) : null;
            }
            $rows = array_merge($rows, $pairRows);
        }

        return $rows;
    }

    // ---------------------------------------------------------------- multi-city

    private function multiCity(SearchParams $p): array
    {
        $legs = $p->legs();
        $legDates = array_column($legs, 'dates');
        $minGap = (int) ($p->get('leg_min_gap') ?? 0);
        $maxGap = (int) ($p->get('leg_max_gap') ?? config('flight_search.defaults.leg_max_gap', 30));
        $combinations = $this->multi->combinations($legDates, $minGap, $maxGap, (int) config('flight_search.limits.max_searches', 200));
        if (!$combinations) {
            throw new SearchFailedException('No date combination keeps the legs in order with the days between legs.');
        }

        $limits = $p->directionLimits();
        $later = count($legs) - 1;   // the later legs of the cheapest option
        $plan = $this->legCalendarPlan($p);
        $legPrices = array_fill(0, count($legs), []);
        $ranked = null;
        $pricedCombinations = [];
        $asCombination = function (array $dates) use ($legs) {
            return ['dates' => $dates, 'prices' => array_fill(0, count($legs), null), 'total' => null];
        };

        if (count($combinations) <= min(count($plan) + min($this->topMultiCity(), count($combinations)), $this->directLimit())) {
            // ---- small search: every combination priced as one trip, no price calendar
            $top = $this->affordable(array_map($asCombination, $combinations), $later, 'date combinations');
        } else {
            // ---- Phase A: one-way price calendar of every leg (adults only)
            $this->needs(count($plan) + 1 + $later);
            $this->addTotal(count($plan));
            $this->setNote('Phase A · one-way price calendar of the legs · ' . count($plan) . ' searches');
            $answers = $this->serpMany(array_column($plan, 'request'));
            foreach ($plan as $i => $item) {
                foreach (SerpApiClient::calendarPrices($answers[$i] ?? []) as $row) {
                    if (in_array($row['outbound_date'], $legs[$item['leg']]['dates'], true)) {
                        $date = $row['outbound_date'];
                        $legPrices[$item['leg']][$date] = min($legPrices[$item['leg']][$date] ?? INF, round($row['price'], 2));
                    }
                }
            }

            $ranked = $this->multi->rank($combinations, $legPrices);
            $pricedCombinations = array_values(array_filter($ranked, function ($combination) {
                return $combination['total'] !== null;
            }));
            $missing = count($ranked) - count($pricedCombinations);
            if ($pricedCombinations) {
                if ($missing > 0) {
                    $this->notices[] = "{$missing} of " . count($ranked) . ' date combinations have a leg without a price in Google’s price calendar (shown as “no price”).';
                }
                $top = array_slice($pricedCombinations, 0, $this->phaseBCount($this->topMultiCity(), $later));
            } else {
                $check = self::spread(array_map($asCombination, $combinations), $this->directLimit());
                $top = $this->affordable($check, $later, 'date combinations');
                $this->notices[] = 'Google’s price calendar showed no price for these legs, so ' . (count($top) < count($combinations)
                    ? count($top) . ' of the ' . count($combinations) : 'all ' . count($combinations)) . ' date combinations were priced one by one.';
            }
        }

        // ---- Phase B: the chosen combinations priced as one multi-city trip, all at once
        $filters = $this->serpFilters($p, $p->passengers());
        $requests = [];
        foreach ($top as $i => $combination) {
            $requests[$i] = ['engine' => 'google_flights', 'type' => 3, 'multi_city_json' => $this->multiCityJson($legs, $combination['dates'], $limits), 'sort_by' => 2] + $filters;
        }
        $this->addTotal(count($requests));
        $this->setNote('Phase B · multi-city price of ' . count($requests) . ' date ' . (count($requests) === 1 ? 'combination' : 'combinations'));
        $answers = $this->serpMany($requests);
        $rows = [];
        foreach ($top as $i => $combination) {
            $items = $answers[$i];
            $rows = array_merge($rows, $this->combinationRows($p, $combination, self::serpOptions(SerpApiClient::flightItems($items ?? []), $requests[$i]), $items === null));
        }

        $verified = array_filter($rows, function ($row) {
            return $row['phase'] === 'B' && $row['price_basis'] === 'all';
        });
        $estimate = false;
        if (!$verified) {
            $rows = [];
            if ($pricedCombinations) {
                $estimate = true;
                $this->notices[] = 'Google Flights returned no multi-city price: showing the estimate (sum of one-way prices).';
                $rows = array_map(function ($combination) use ($p) {
                    return $this->estimateRow($p, $combination);
                }, array_slice($pricedCombinations, 0, (int) config('flight_search.results.top', 10)));
            }
        }

        $priced = $pricedCombinations ? count($pricedCombinations) : count(array_unique(array_column($verified, 'key')));
        $results = $this->finish($p, array_values($rows), $estimate ? 'estimate' : null);
        $results['estimate'] = $estimate;
        $results['counts'] = ['pairs' => count($combinations), 'priced' => $priced, 'no_price' => count($combinations) - $priced];
        $results['combinations'] = $pricedCombinations ? array_slice($ranked, 0, (int) config('flight_search.results.top', 10)) : [];
        $results['leg_prices'] = $legPrices;

        return $results;
    }

    /** Phase A searches of a multi-city trip: a one-way calendar per leg (and per 60 days of its dates). */
    private function legCalendarPlan(SearchParams $p): array
    {
        $filters = $this->serpFilters($p, $p->adultsOnly(), true);
        $limits = $p->directionLimits();
        $plan = [];
        foreach ($p->legs() as $index => $leg) {
            foreach ($this->pairs->sweeps($leg['dates'] ?? [], PHP_INT_MAX, max(1, (int) config('flight_search.serpapi.calendar_max_days', 60))) as $sweep) {
                $plan[] = ['leg' => $index, 'request' => ['engine' => 'google_flights_calendar', 'type' => 2,
                    'departure_id' => $leg['origin'], 'arrival_id' => $leg['destination'],
                    'date_range_start' => $sweep['from'], 'date_range_end' => $sweep['to'],
                    'outbound_times' => self::times($limits[$index]['times'] ?? null)] + $filters];
            }
        }

        return $plan;
    }

    private function multiCityJson(array $legs, array $dates, array $limits): string
    {
        $json = [];
        foreach ($legs as $index => $leg) {
            $item = ['departure_id' => $leg['origin'], 'arrival_id' => $leg['destination'], 'date' => $dates[$index]];
            if ($times = self::times($limits[$index]['times'] ?? null)) {
                $item['times'] = $times;
            }
            $json[] = $item;
        }

        return json_encode($json);
    }

    // ---------------------------------------------------------------- rows

    /** Rows of one date pair (or date): one per flight option, or the pair with its calendar price and a note. */
    private function candidateRows(SearchParams $p, array $candidate, array $options, bool $failed): array
    {
        $dates = $p->isRoundTrip() ? [$candidate['out'], $candidate['ret']] : [$candidate['out']];
        $routes = [$candidate['origin'] . '-' . $candidate['destination']];
        if ($p->isRoundTrip()) {
            $routes[] = $candidate['destination'] . '-' . $candidate['origin'];
        }

        return $this->optionRows($p, $dates, $routes, $candidate['price'], $options, $failed);
    }

    private function combinationRows(SearchParams $p, array $combination, array $options, bool $failed): array
    {
        $routes = array_map(function ($leg) {
            return $leg['origin'] . '-' . $leg['destination'];
        }, $p->legs());

        return $this->optionRows($p, $combination['dates'], $routes, $combination['total'], $options, $failed, true);
    }

    private function optionRows(SearchParams $p, array $dates, array $routes, ?float $phaseAPrice, array $options, bool $failed, bool $multiCity = false): array
    {
        $returned = array_values(array_filter($options, function ($option) {
            return isset($option['price']) && is_numeric($option['price']) && !empty($option['directions']);
        }));
        $kept = $this->filter->apply($returned, $p);
        usort($kept, function ($a, $b) {
            return (float) $a['price'] <=> (float) $b['price'];
        });
        $kept = array_slice($kept, 0, (int) config('flight_search.phase_b.max_options', 15));

        if (!$kept) {
            if ($failed) {
                $note = 'flight details not available (SerpApi error) - check in Amadeus';
            } elseif ($returned) {
                $note = 'no flight fits the stops / layover / travel-time limits - check in Amadeus';
            } elseif ($p->hasChildrenOrInfants()) {
                $note = 'check child/infant fare in Amadeus';
            } else {
                $note = 'no flight details found - check in Amadeus';
            }

            return [$this->row($dates, $routes, [
                'price'       => $phaseAPrice,
                'price_basis' => $p->hasChildrenOrInfants() ? 'adults' : 'all',
                'source'      => $multiCity ? 'estimate' : 'serpapi',
                'phase'       => 'A',
                'directions'  => [],
                'note'        => $note,
            ])];
        }

        return array_map(function ($option) use ($dates, $routes) {
            return $this->row($dates, $routes, [
                'price'       => round((float) $option['price'], 2),
                'price_basis' => 'all',
                'source'      => 'serpapi',
                'phase'       => 'B',
                'directions'  => array_values($option['directions']),
                'note'        => null,
                'token'       => $option['departure_token'] ?? null,
                'request'     => $option['request'] ?? null,
            ]);
        }, $kept);
    }

    private function estimateRow(SearchParams $p, array $combination): array
    {
        $routes = array_map(function ($leg) {
            return $leg['origin'] . '-' . $leg['destination'];
        }, $p->legs());

        return $this->row($combination['dates'], $routes, [
            'price'       => $combination['total'],
            'price_basis' => $p->hasChildrenOrInfants() ? 'adults' : 'all',
            'source'      => 'estimate',
            'phase'       => 'A',
            'directions'  => [],
            'note'        => 'Estimated (sum of one-ways)' . ($p->hasChildrenOrInfants() ? ', adults only - check child/infant fare in Amadeus' : ''),
            'leg_prices'  => $combination['prices'],
        ]);
    }

    private function row(array $dates, array $routes, array $data): array
    {
        return $data + [
            'dates'  => array_values($dates),
            'routes' => array_values($routes),
            'key'    => implode('|', $routes) . '|' . implode('|', $dates),
        ];
    }

    /**
     * Scores, the cheapest and best option (with their later flights, SerpApi departure_token) and the table.
     * Rows without a price are left out (their dates got no flight); their notes stay in the notices.
     */
    private function finish(SearchParams $p, array $rows, ?string $source = null): array
    {
        $directionsCount = $p->isMultiCity() ? count($p->legs()) : ($p->isRoundTrip() ? 2 : 1);
        $rows = array_values(array_filter($rows, function ($row) {
            return $row['price'] !== null;
        }));

        // Verified = flights priced for every passenger (Phase B). Only they compete for the cards, unless there
        // are none (then the Phase A prices are shown as they are, with their notes).
        $isVerified = function ($row) {
            return $row['phase'] === 'B' && $row['price_basis'] === 'all';
        };
        $verified = array_filter($rows, $isVerified);

        // Score and compare the directions known for every verified row (SerpApi gives the first flight of each
        // option; the later ones only for the cheapest and the best).
        $basis = $verified ? min(array_map(function ($row) {
            return count($row['directions']);
        }, $verified)) : $directionsCount;
        foreach ($rows as $index => $row) {
            $rows[$index] = $this->measure($row, $basis);
        }
        $rows = $this->scorer->score($rows);
        $verified = array_filter($rows, $isVerified);

        $cheapest = $this->scorer->cheapest($verified ?: $rows);
        $best = $this->scorer->best($verified) ?? $cheapest;

        // the later flights of the cheapest and the best option, both at once
        $open = [];
        foreach (['cheapest' => $cheapest, 'best' => $best] as $kind => $row) {
            if ($row && $row['source'] === 'serpapi' && count($row['directions']) < $directionsCount && !empty($row['token'])) {
                $open[$kind] = $row;
            }
        }
        if (isset($open['cheapest'], $open['best']) && self::sameOption($open['cheapest'], $open['best'])) {
            unset($open['best']);
        }
        if ($open) {
            $completed = $this->completeRows($open, $directionsCount);
            foreach ($completed as $done) {
                foreach ($rows as $index => $row) {
                    if (self::sameOption($row, $done)) {
                        $rows[$index] = $done;
                    }
                }
                if ($cheapest && self::sameOption($cheapest, $done)) {
                    $cheapest = $done;
                }
                if ($best && self::sameOption($best, $done)) {
                    $best = $done;
                }
            }
        }

        $table = $this->tableRows($rows);
        $clean = function (?array $row) use ($p) {
            if ($row === null) {
                return null;
            }
            unset($row['token'], $row['request']);
            $row['copy'] = AmadeusText::forRow($row, $p);

            return $row;
        };
        $source = $source ?? ($rows ? 'serpapi' : null);

        return [
            'source'           => $source,
            'source_label'     => self::LABELS[$source] ?? null,
            'estimate'         => $source === 'estimate',
            'basis_directions' => $basis,
            'directions'       => $directionsCount,
            'cheapest'         => $clean($cheapest),
            'best'             => $clean($best),
            'rows'             => array_map($clean, $table),
            'phase_b_rows'     => count(array_filter($rows, function ($row) {
                return $row['phase'] === 'B';
            })),
        ];
    }

    /** stops, duration and longest layover over the first $basis directions (null without details). */
    private function measure(array $row, int $basis): array
    {
        $directions = array_slice($row['directions'], 0, $basis);
        $row['airlines'] = self::airlines($row['directions']);
        $row['complete'] = count($row['directions']) === count($row['dates']);

        if (!$directions) {
            return $row + ['stops' => null, 'duration' => null, 'longest_layover' => null];
        }
        $layovers = [];
        foreach ($directions as $direction) {
            foreach ((array) ($direction['layovers'] ?? []) as $layover) {
                if (isset($layover['minutes'])) {
                    $layovers[] = (int) $layover['minutes'];
                }
            }
        }
        $row['stops'] = array_sum(array_map(function ($direction) {
            return (int) ($direction['stops'] ?? 0);
        }, $directions));
        $durations = array_column($directions, 'duration');
        $row['duration'] = in_array(null, $durations, true) ? null : array_sum($durations);
        $row['longest_layover'] = $layovers ? max($layovers) : ($row['stops'] === 0 ? 0 : null);

        return $row;
    }

    /**
     * The later flights of some options (round trip return, multi-city legs): departure_token, one search per
     * option and leg, the options of a leg all at once. The cheapest flight of each leg is chosen; the price
     * becomes the price of the whole itinerary.
     *
     * @param  array<string, array>  $rows
     * @return array<string, array>
     */
    private function completeRows(array $rows, int $directionsCount): array
    {
        $tokens = [];
        foreach ($rows as $kind => $row) {
            $tokens[$kind] = $row['token'];
        }

        while (true) {
            $requests = [];
            foreach ($rows as $kind => $row) {
                if ($tokens[$kind] && count($row['directions']) < $directionsCount) {
                    $requests[$kind] = $row['request'] + ['departure_token' => $tokens[$kind]];
                }
            }
            $left = $this->left();
            if ($left !== null) {
                $requests = array_slice($requests, 0, $left, true);
            }
            if (!$requests) {
                break;
            }

            $first = reset($rows);
            $leg = count($first['directions']);
            $this->addTotal(count($requests));
            $this->setNote($directionsCount === 2 && $leg === 1 ? 'Return flights of the cheapest and the best option' : 'Flights of leg ' . ($leg + 1));
            $answers = $this->serpMany($requests);
            foreach ($requests as $kind => $request) {
                $options = array_values(array_filter(self::serpOptions(SerpApiClient::flightItems($answers[$kind] ?? []), $request), function ($option) {
                    return is_numeric($option['price']);
                }));
                if (!$options) {
                    $tokens[$kind] = null;
                    continue;
                }
                usort($options, function ($a, $b) {
                    return (float) $a['price'] <=> (float) $b['price'];
                });
                $next = $options[0];
                $rows[$kind]['directions'][] = $next['directions'][0];
                $rows[$kind]['price'] = round((float) $next['price'], 2);
                $tokens[$kind] = $next['departure_token'] ?? null;
            }
        }

        foreach ($rows as $kind => $row) {
            $row['complete'] = count($row['directions']) === count($row['dates']);
            if (!$row['complete']) {
                $row['note'] = trim(($row['note'] ? $row['note'] . '; ' : '') . 'later flights not loaded - choose them in Amadeus');
            }
            $row['airlines'] = self::airlines($row['directions']);
            $rows[$kind] = $row;
        }

        return $rows;
    }

    /** Verified rows first (cheapest first), at most a few options of the same dates, top N. */
    private function tableRows(array $rows): array
    {
        usort($rows, function ($a, $b) {
            $rank = function ($row) {
                return ($row['phase'] === 'B' && $row['price_basis'] === 'all') ? 0 : 1;
            };

            return [$rank($a), $a['price'] ?? INF, $a['score'] ?? INF] <=> [$rank($b), $b['price'] ?? INF, $b['score'] ?? INF];
        });

        $perDates = (int) config('flight_search.results.rows_per_dates', 3);
        $counts = [];
        $table = [];
        foreach ($rows as $row) {
            $counts[$row['key']] = ($counts[$row['key']] ?? 0) + 1;
            if ($counts[$row['key']] > $perDates) {
                continue;
            }
            $table[] = $row;
            if (count($table) >= (int) config('flight_search.results.top', 10)) {
                break;
            }
        }

        return $table;
    }

    /**
     * Round trip price grid: outbound × return dates, the cheapest airport combination per cell.
     * basis "calendar": Google's price calendar (adults only); "flights": the cheapest flight that fits the
     * filters (every passenger).
     */
    private function grid(SearchParams $p, array $candidates, bool $multipleRoutes, string $basis): array
    {
        $cells = [];
        foreach ($candidates as $candidate) {
            $key = $candidate['out'] . '|' . $candidate['ret'];
            $current = $cells[$key] ?? null;
            if ($current === null || ($candidate['price'] !== null && ($current['price'] === null || $candidate['price'] < $current['price']))) {
                $cells[$key] = ['price' => $candidate['price'], 'route' => $candidate['origin'] . '-' . $candidate['destination']];
            }
        }
        $prices = array_values(array_filter(array_column($cells, 'price'), 'is_numeric'));

        return [
            'out'             => PairBuilder::sortedDates($p->outboundDates()),
            'ret'             => PairBuilder::sortedDates($p->returnDates()),
            'cells'           => $cells,
            'min'             => $prices ? min($prices) : null,
            'multiple_routes' => $multipleRoutes,
            'basis'           => $basis,
            'adults_only'     => $basis === 'calendar' && $p->hasChildrenOrInfants(),
        ];
    }

    /** One way: the cheapest price per date. */
    private function byDate(array $candidates, bool $multipleRoutes, string $basis): array
    {
        $dates = [];
        foreach ($candidates as $candidate) {
            $current = $dates[$candidate['out']] ?? null;
            if ($current === null || ($candidate['price'] !== null && ($current['price'] === null || $candidate['price'] < $current['price']))) {
                $dates[$candidate['out']] = ['price' => $candidate['price'], 'route' => $candidate['origin'] . '-' . $candidate['destination']];
            }
        }
        ksort($dates);
        $prices = array_values(array_filter(array_column($dates, 'price'), 'is_numeric'));

        return ['dates' => $dates, 'min' => $prices ? min($prices) : null, 'multiple_routes' => $multipleRoutes, 'basis' => $basis];
    }

    // ---------------------------------------------------------------- SerpApi

    /** The keys' searches left (free check); a key that can't search now is skipped from the start. */
    private function startKeys(): void
    {
        $this->serp->reset();
        if (!$this->serp->configured()) {
            throw new SearchFailedException('No SerpApi key is set up yet. An admin adds it on Flight Finder → Settings.');
        }

        $this->accounts = $this->serp->accounts();
        $budget = 0;
        $known = true;
        foreach ($this->accounts as $name => $info) {
            if (!$info['ok']) {
                if (!empty($info['invalid'])) {
                    $this->serp->refuse($name, 'key', $info['error'] ?? null);
                } else {
                    $known = false;   // SerpApi could not be reached for this key: try it anyway
                }
                continue;
            }
            $left = $info['hour_left'] === null ? $info['searches_left'] : min($info['searches_left'], $info['hour_left']);
            if ($left <= 0) {
                $this->serp->refuse($name, $info['searches_left'] <= 0 ? 'quota' : 'hourly');
                continue;
            }
            $budget += $left;
        }

        if ($this->serp->activeKey() === null) {
            throw new SearchFailedException('No SerpApi key can search now (' . $this->serp->refusedSummary() . '). '
                . 'Add a key with searches left on Flight Finder → Settings, or try again when the plan renews.');
        }
        $this->budget = $known ? $budget : null;
    }

    /** What the agent should know about the keys: the backup was used, or a key was refused. */
    private function keyNotices(): void
    {
        $refused = $this->serp->refused();
        $used = $this->serp->used();
        foreach ($refused as $name => $reason) {
            $label = strtolower(SerpApiKeys::LABELS[$name] ?? $name);
            $why = SerpApiClient::REASONS[$reason] ?? $reason;
            if ($name === SerpApiKeys::MAIN && !empty($used[SerpApiKeys::BACKUP])) {
                $this->notices[] = "The main SerpApi key could not search ({$why}), so the backup key was used.";
            } else {
                $this->notices[] = "The SerpApi {$label} can’t search now ({$why}). An admin can check it on Flight Finder → Settings.";
            }
        }
    }

    /** The searches left per key after this search: the start numbers minus the searches it made. */
    private function accountsAfter(array $used): array
    {
        $accounts = $this->accounts;
        foreach ($accounts as $name => $info) {
            if (!empty($info['ok']) && !empty($used[$name])) {
                $accounts[$name]['searches_left'] = max(0, $info['searches_left'] - $used[$name]);
                $accounts[$name]['used'] = $info['used'] === null ? null : $info['used'] + $used[$name];
                if ($info['hour_left'] !== null) {
                    $accounts[$name]['hour_left'] = max(0, $info['hour_left'] - $used[$name]);
                }
            }
        }
        if ($accounts) {
            $this->serp->rememberAccounts($accounts);
        }

        return $accounts;
    }

    /**
     * SerpApi searches at once; each answer moves the progress on. A failed search is logged and gives null.
     *
     * @param  array<int|string, array>  $requests  query parameters (engine included)
     * @return array<int|string, ?array>
     */
    private function serpMany(array $requests): array
    {
        if (!$requests) {
            return [];
        }
        $answers = $this->serp->searchMany($requests, function (int $finished) {
            $this->advance($finished);
        });

        $out = [];
        foreach ($answers as $id => $answer) {
            if ($answer instanceof FlightSourceException) {
                $this->sourceError($answer, $requests[$id]);
                $out[$id] = null;
            } else {
                $out[$id] = $answer;
            }
        }

        return $out;
    }

    /** Searches still allowed in this run (null = no known limit). */
    private function left(): ?int
    {
        return $this->budget === null ? null : max(0, $this->budget - $this->serp->usedTotal());
    }

    /** @throws SearchFailedException when the keys have fewer searches left than the search needs */
    private function needs(int $searches): void
    {
        $left = $this->left();
        if ($left !== null && $left < $searches) {
            throw new SearchFailedException("Not enough SerpApi searches left: this search needs at least {$searches} and the keys have {$left} left. "
                . 'Pick fewer dates or airports, or add a key with searches left on Flight Finder → Settings.');
        }
    }

    /** Phase B size: $wanted, less when the keys have few searches left (at least 1). */
    private function phaseBCount(int $wanted, int $later): int
    {
        $left = $this->left();

        return $left === null ? $wanted : max(1, min($wanted, $left - $later));
    }

    /** The items the keys can still check, one search each, keeping $later searches for the later flights. */
    private function affordable(array $items, int $later, string $unit): array
    {
        $left = $this->left();
        if ($left === null || count($items) + $later <= $left) {
            return $items;
        }
        $this->needs(1 + $later);
        $kept = array_slice($items, 0, max(1, $left - $later));
        $this->notices[] = 'Only ' . count($kept) . ' of ' . count($items) . " {$unit} were checked: the SerpApi keys have {$left} searches left.";

        return $kept;
    }

    private function topPairs(): int
    {
        return max(1, (int) config('flight_search.phase_b.top_pairs', 3));
    }

    private function topMultiCity(): int
    {
        return max(1, (int) config('flight_search.phase_b.top_multi_city', 3));
    }

    private function directLimit(): int
    {
        return max(1, (int) config('flight_search.serpapi.max_direct_checks', 12));
    }

    /** SerpApi parameters for the search filters. Calendar searches take fewer of them. */
    private function serpFilters(SearchParams $p, array $passengers, bool $calendar = false): array
    {
        $filters = $p->filters();
        $limits = $p->directionLimits();
        $params = [
            'currency'         => $p->currency(),
            'travel_class'     => ['economy' => 1, 'premium_economy' => 2, 'business' => 3, 'first' => 4][$filters['cabin']] ?? 1,
            'stops'            => ['any' => 0, 'nonstop' => 1, 'max1' => 2, 'max2' => 3][$filters['stops']] ?? 0,
            'adults'           => $passengers['adults'],
            'children'         => $passengers['children'],
            'infants_in_seat'  => $passengers['infants_seat'],
            'infants_on_lap'   => $passengers['infants_lap'],
            'include_airlines' => implode(',', array_merge($filters['airlines'], $filters['alliances'])),
            'exclude_airlines' => implode(',', $filters['exclude_airlines']),
        ];
        if (!$p->isMultiCity()) {
            $params['outbound_times'] = self::times($limits[0]['times']);
            if ($p->isRoundTrip()) {
                $params['return_times'] = self::times($limits[1]['times']);
            }
        }
        if (!$calendar) {
            if ($filters['layover_min'] !== null || $filters['layover_max'] !== null) {
                $params['layover_duration'] = (int) ($filters['layover_min'] ?? 0) . ',' . (int) ($filters['layover_max'] ?? 2880);
            }
            $params['max_duration'] = $p->commonMaxMinutes();
        }

        return $params;
    }

    /** SerpApi items → options (price, first direction, departure_token for the next leg). */
    private static function serpOptions(array $items, array $request): array
    {
        $options = [];
        foreach ($items as $item) {
            $options[] = [
                'price'           => is_numeric($item['price'] ?? null) ? (float) $item['price'] : null,
                'directions'      => [SerpApiClient::direction($item)],
                'departure_token' => $item['departure_token'] ?? null,
                'request'         => $request,
            ];
        }

        return $options;
    }

    private static function times(?array $window): ?string
    {
        return $window ? $window[0] . ',' . $window[1] : null;
    }

    private function sourceError(FlightSourceException $e, ?array $request = null): void
    {
        $messages = $this->errors[$e->source] ?? [];
        if (!in_array($e->getMessage(), $messages, true) && count($messages) < 5) {
            $this->errors[$e->source][] = $e->getMessage();
        }
        if ($request !== null) {
            unset($request['api_key']);
        }
        Log::error('[flight-finder] ' . $e->source . ' request failed', [
            'source' => $e->source, 'kind' => $e->kind, 'error' => $e->getMessage(), 'params' => $request,
        ]);
    }

    // ---------------------------------------------------------------- helpers

    private static function key(string $origin, string $destination, string $out, ?string $ret): string
    {
        return $origin . '-' . $destination . '|' . $out . '|' . ($ret ?? '');
    }

    private static function sameOption(array $a, array $b): bool
    {
        return $a['key'] === $b['key'] && ($a['token'] ?? null) === ($b['token'] ?? null)
            && json_encode($a['directions'][0] ?? null) === json_encode($b['directions'][0] ?? null);
    }

    /** @return string[] airline codes of every flight, in order */
    private static function airlines(array $directions): array
    {
        $airlines = [];
        foreach ($directions as $direction) {
            foreach ((array) ($direction['legs'] ?? []) as $leg) {
                if (!empty($leg['airline'])) {
                    $airlines[$leg['airline']] = $leg['airline'];
                }
            }
        }

        return array_values($airlines);
    }

    private static function countPriced(array $candidates): int
    {
        return count(array_filter($candidates, function ($candidate) {
            return $candidate['price'] !== null;
        }));
    }

    /** The cheapest priced candidates; on a tie the earlier dates. */
    private static function cheapestCandidates(array $candidates, int $limit): array
    {
        $priced = array_values(array_filter($candidates, function ($candidate) {
            return $candidate['price'] !== null;
        }));
        usort($priced, function ($a, $b) {
            return [$a['price'], $a['out'], $a['ret'] ?? ''] <=> [$b['price'], $b['out'], $b['ret'] ?? ''];
        });

        return array_slice($priced, 0, $limit);
    }

    /** At most $limit items, spread evenly over the list (first and last included). */
    private static function spread(array $items, int $limit): array
    {
        $items = array_values($items);
        $count = count($items);
        if ($count <= $limit) {
            return $items;
        }
        if ($limit <= 1) {
            return [$items[0]];
        }
        $picked = [];
        for ($i = 0; $i < $limit; $i++) {
            $picked[] = $items[(int) round($i * ($count - 1) / ($limit - 1))];
        }

        return $picked;
    }

    private function reset(?callable $onProgress): void
    {
        $this->onProgress = $onProgress;
        $this->done = 0;
        $this->total = 0;
        $this->note = '';
        $this->notices = [];
        $this->errors = [];
        $this->accounts = [];
        $this->budget = null;
    }

    private function addTotal(int $count): void
    {
        $this->total = max($this->done, $this->total + $count);
        $this->report();
    }

    private function setNote(string $note): void
    {
        $this->note = $note;
        $this->report();
    }

    private function advance(int $count = 1): void
    {
        $this->done += $count;
        $this->total = max($this->total, $this->done);
        $this->report();
    }

    private function report(): void
    {
        if ($this->onProgress) {
            ($this->onProgress)($this->done, $this->total, $this->note);
        }
    }
}
