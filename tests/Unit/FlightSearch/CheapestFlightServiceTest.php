<?php

namespace Tests\Unit\FlightSearch;

use App\Services\FlightSearch\CheapestFlightService;
use App\Services\FlightSearch\SearchFailedException;
use App\Services\FlightSearch\SearchTooLargeException;
use App\Services\FlightSearch\SerpApiKeys;
use Tests\Support\FlightSearchFakes;
use Tests\TestCase;

/**
 * The search on SerpApi (faked with Http::fake: no real request, no search used): Google's price calendar, the
 * cheapest pairs with their real flights, the later flights of the cheapest and the best option, small searches
 * checked directly, multi-city, the backup key when the main key is used up, and the searches budget.
 */
class CheapestFlightServiceTest extends TestCase
{
    use FlightSearchFakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFlightSearch();
    }

    protected function tearDown(): void
    {
        $this->tearDownFlightSearch();
        parent::tearDown();
    }

    private function service(): CheapestFlightService
    {
        return app(CheapestFlightService::class);
    }

    private function search(array $params): array
    {
        return $this->service()->run($params);
    }

    /** Round trip MAD-LHR, 5 outbound × 4 return dates = 20 date pairs: big enough for the price calendar. */
    private function bigRoundTrip(array $overrides = []): array
    {
        return $this->searchParams($overrides + [
            'outbound_dates' => array_map([$this, 'day'], range(30, 34)),
            'return_dates'   => array_map([$this, 'day'], range(40, 43)),
        ]);
    }

    private function days(array $dates): array
    {
        return array_map([$this, 'daysFromToday'], $dates);
    }

    // ------------------------------------------------------------------------------------------- round trip

    public function test_round_trip_prices_the_calendar_then_checks_the_3_cheapest_pairs_and_their_return_flights(): void
    {
        $this->fakeSerpApi();
        $params = $this->bigRoundTrip(['adults' => 2, 'children' => 1, 'stops' => 'max1', 'layover_min' => 60, 'layover_max' => 540]);
        $r = $this->search($params);

        // 1 free account check, 5 calendar searches (1 per outbound date), 3 pairs with flights, 1 return search
        $this->assertSame(['account:main', 'google_flights_calendar', 'google_flights_calendar', 'google_flights_calendar', 'google_flights_calendar',
            'google_flights_calendar', 'google_flights', 'google_flights', 'google_flights', 'google_flights'], $this->serpOrder);

        // Phase A: one round-trip calendar per outbound date, adults only, no layover / travel-time filter
        $calendar = $this->serpSearches('google_flights_calendar');
        $this->assertSame(range(30, 34), $this->days(array_column($calendar, 'date_range_start')));
        foreach ($calendar as $query) {
            $this->assertSame(['1', 'true', $this->day(43), 'MAD', 'LHR', '2', '0', '2'], [$query['type'], $query['fixed_outbound_date'], $query['date_range_end'],
                $query['departure_id'], $query['arrival_id'], $query['adults'], $query['children'], $query['stops']]);
            $this->assertArrayNotHasKey('layover_duration', $query);
            $this->assertArrayNotHasKey('max_duration', $query);
        }

        // Phase B: the 3 cheapest calendar pairs (100 + 2 × return day − outbound day) with every passenger and filter
        $flights = $this->serpSearches('google_flights');
        $checked = array_map(function ($query) {
            return [$this->daysFromToday($query['outbound_date']), $this->daysFromToday($query['return_date'])];
        }, array_slice($flights, 0, 3));
        $this->assertSame([[34, 40], [33, 40], [32, 40]], $checked);
        $this->assertSame(['1', '2', '1', '2', '60,540'], [$flights[0]['type'], $flights[0]['adults'], $flights[0]['children'], $flights[0]['sort_by'], $flights[0]['layover_duration']]);

        // the return flights of the cheapest option: the same search with its departure_token
        $this->assertNotEmpty($flights[3]['departure_token']);
        $this->assertSame([32, 40], [$this->daysFromToday($flights[3]['outbound_date']), $this->daysFromToday($flights[3]['return_date'])]);

        // cheapest: 32 → 40 with 1 stop, (150 + 32 + 40) × 3 passengers, both directions known; also the best
        $cheapest = $r['cheapest'];
        $this->assertSame([666.0, 'B', 'all', 'serpapi', 1], [$cheapest['price'], $cheapest['phase'], $cheapest['price_basis'], $cheapest['source'], $cheapest['stops']]);
        $this->assertSame([$this->day(32), $this->day(40)], $cheapest['dates']);
        $this->assertCount(2, $cheapest['directions']);
        $this->assertSame('LHR', $cheapest['directions'][1]['legs'][0]['from']);
        $this->assertTrue($cheapest['complete']);
        $this->assertSame($cheapest['key'], $r['best']['key']);
        $this->assertStringContainsString('ROUND TRIP MAD-LHR-MAD', $cheapest['copy']);

        $this->assertSame('serpapi', $r['source']);
        $this->assertSame(['pairs' => 20, 'priced' => 20, 'no_price' => 0], $r['counts']);
        $this->assertSame(['calendar', true, 146.0], [$r['grid']['basis'], $r['grid']['adults_only'], $r['grid']['min']]);
        $this->assertCount(20, $r['grid']['cells']);
        $this->assertSame(9, $r['serpapi_used']);
        $this->assertSame([SerpApiKeys::MAIN => 9], $r['serpapi_used_by_key']);
        $this->assertSame(91, $r['serpapi']['keys'][SerpApiKeys::MAIN]['searches_left']);   // 100 at the start
        $this->assertSame([], $r['notices']);
        $this->assertSame(10, $this->service()->estimate($params));   // at most: the best option's return flights too
    }

    public function test_a_cheapest_and_a_different_best_option_both_get_their_return_flights(): void
    {
        $this->fakeSerpApi();
        $r = $this->search($this->bigRoundTrip());

        // 1 passenger: 1 stop at 222 (score 222 + 25 + 3.5 h × 5 = 264.5) vs non-stop at 262 → best = non-stop
        $this->assertSame([222.0, 1], [$r['cheapest']['price'], $r['cheapest']['stops']]);
        $this->assertSame([262.0, 0], [$r['best']['price'], $r['best']['stops']]);
        $this->assertCount(2, $r['best']['directions']);
        $this->assertCount(2, array_filter($this->serpSearches('google_flights'), function ($query) {
            return !empty($query['departure_token']);
        }));
        $this->assertSame(10, $r['serpapi_used']);
    }

    public function test_a_small_round_trip_checks_every_pair_with_its_flights_and_skips_the_calendar(): void
    {
        $this->fakeSerpApi();
        $params = $this->searchParams(['outbound_dates' => [$this->day(30), $this->day(31), $this->day(32)], 'return_dates' => [$this->day(37), $this->day(38)]]);
        $r = $this->search($params);

        $this->assertSame([], $this->serpSearches('google_flights_calendar'));
        $this->assertCount(6 + 2, $this->serpSearches('google_flights'));   // 6 pairs + the cheapest's and the best's returns
        $this->assertSame('flights', $r['grid']['basis']);
        $this->assertFalse($r['grid']['adults_only']);
        $this->assertSame(150.0 + 30 + 37, $r['grid']['min']);   // the cheapest flight of each pair
        $this->assertSame([$this->day(30), $this->day(37)], $r['cheapest']['dates']);
        $this->assertSame(8, $this->service()->estimate($params));
    }

    public function test_long_stays_are_priced_as_real_round_trips(): void
    {
        $this->fakeSerpApi();
        // a month away: 30-day stays only, 10 outbound dates → 10 pairs
        $params = $this->searchParams([
            'outbound_dates' => array_map([$this, 'day'], range(30, 39)),
            'return_dates'   => array_map([$this, 'day'], range(60, 69)),
            'min_stay' => 30, 'max_stay' => 30,
        ]);
        $r = $this->search($params);

        // trips longer than Google's trip-length prices: each pair is checked as a round trip (type 1), never as 2 one-ways
        $this->assertSame([], $this->serpSearches('google_flights_calendar'));
        $firstSearches = array_filter($this->serpSearches('google_flights'), function ($query) {
            return empty($query['departure_token']);
        });
        $this->assertCount(10, $firstSearches);
        $this->assertSame(['1'], array_values(array_unique(array_column($firstSearches, 'type'))));
        $this->assertSame([$this->day(30), $this->day(60)], $r['cheapest']['dates']);
        $this->assertCount(2, $r['cheapest']['directions']);
        $this->assertSame(['pairs' => 10, 'priced' => 10, 'no_price' => 0], $r['counts']);
    }

    public function test_one_calendar_search_per_trip_length_when_that_needs_fewer_searches(): void
    {
        $this->fakeSerpApi();
        // 10 outbound dates, always 7 nights: 1 trip length instead of 10 outbound dates
        $params = $this->searchParams([
            'outbound_dates' => array_map([$this, 'day'], range(30, 39)),
            'return_dates'   => array_map([$this, 'day'], range(37, 46)),
            'min_stay' => 7, 'max_stay' => 7,
        ]);
        $r = $this->search($params);

        $calendar = $this->serpSearches('google_flights_calendar');
        $this->assertCount(1, $calendar);
        $this->assertSame(['7', $this->day(30), $this->day(46)], [$calendar[0]['round_trip_days'], $calendar[0]['date_range_start'], $calendar[0]['date_range_end']]);
        $this->assertArrayNotHasKey('fixed_outbound_date', $calendar[0]);
        $this->assertSame(['pairs' => 10, 'priced' => 10, 'no_price' => 0], $r['counts']);
        $this->assertSame(144.0, $r['grid']['min']);   // 100 + 30 + 2 × 7 on the first outbound date
        $this->assertSame([$this->day(30), $this->day(37)], $r['cheapest']['dates']);
        $this->assertSame(1 + 3 + 2, $this->service()->estimate($params));
    }

    public function test_when_the_calendar_has_no_price_the_pairs_are_checked_one_by_one(): void
    {
        $this->fakeSerpApi([SerpApiKeys::MAIN => 100], function () {
            return null;
        });
        $r = $this->search($this->bigRoundTrip());

        $this->assertCount(5, $this->serpSearches('google_flights_calendar'));
        $firstSearches = array_filter($this->serpSearches('google_flights'), function ($query) {
            return empty($query['departure_token']);
        });
        $this->assertCount(12, $firstSearches);   // spread over the 20 pairs, first and last included
        $this->assertContains('Google’s price calendar showed no price for these date pairs, so 12 of the 20 date pairs were checked one by one.', $r['notices']);
        $this->assertSame('flights', $r['grid']['basis']);
        $this->assertSame(['pairs' => 20, 'priced' => 12, 'no_price' => 8], $r['counts']);
        $this->assertNotNull($r['cheapest']);
    }

    // ------------------------------------------------------------------------------------------- one way

    public function test_one_way_prices_the_dates_in_one_calendar_search_then_checks_the_3_cheapest(): void
    {
        $this->fakeSerpApi();
        $params = $this->searchParams(['trip_type' => 'one_way', 'outbound_dates' => array_map([$this, 'day'], range(30, 41))]);
        $r = $this->search($params);

        $calendar = $this->serpSearches('google_flights_calendar');
        $this->assertCount(1, $calendar);
        $this->assertSame(['2', $this->day(30), $this->day(41)], [$calendar[0]['type'], $calendar[0]['date_range_start'], $calendar[0]['date_range_end']]);
        $flights = $this->serpSearches('google_flights');
        $this->assertSame([30, 31, 32], $this->days(array_column($flights, 'outbound_date')));
        $this->assertSame(['2'], array_values(array_unique(array_column($flights, 'type'))));

        $this->assertSame(180.0, $r['cheapest']['price']);   // 150 + 30, 1 stop
        $this->assertCount(1, $r['cheapest']['directions']);
        $this->assertNull($r['grid']);
        $this->assertSame(['calendar', 130.0], [$r['by_date']['basis'], $r['by_date']['min']]);
        $this->assertCount(12, $r['by_date']['dates']);
        $this->assertSame(4, $r['serpapi_used']);
        $this->assertSame(4, $this->service()->estimate($params));
    }

    // ------------------------------------------------------------------------------------------- keys

    public function test_the_backup_key_takes_over_when_the_main_key_runs_out_of_searches(): void
    {
        $this->fakeSerpApi([SerpApiKeys::MAIN => 3, SerpApiKeys::BACKUP => 100]);
        $r = $this->search($this->bigRoundTrip(['adults' => 2, 'children' => 1]));

        // the main key did 3 searches, then SerpApi refused it (429) and the same searches went to the backup key
        $this->assertSame(3, count(array_filter($this->serpRequests, function ($query) {
            return $query['_key'] === SerpApiKeys::MAIN;
        })));
        $this->assertContains('refused:main', $this->serpOrder);
        $this->assertNotContains('refused:backup', $this->serpOrder);
        $this->assertCount(5, $this->serpSearches('google_flights_calendar'));
        $this->assertSame([SerpApiKeys::MAIN => 3, SerpApiKeys::BACKUP => 6], $r['serpapi_used_by_key']);
        $this->assertSame(666.0, $r['cheapest']['price']);
        $this->assertContains('The main SerpApi key could not search (no searches left this month), so the backup key was used.', $r['notices']);
        $this->assertSame(0, $r['serpapi']['keys'][SerpApiKeys::MAIN]['searches_left']);
        $this->assertSame(94, $r['serpapi']['keys'][SerpApiKeys::BACKUP]['searches_left']);
    }

    public function test_a_main_key_without_searches_or_refused_is_skipped_from_the_start(): void
    {
        foreach ([[SerpApiKeys::MAIN => 0], [SerpApiKeys::MAIN => ['invalid' => true]], [SerpApiKeys::MAIN => ['left' => 50, 'hour_left' => 0]]] as $i => $main) {
            $this->setUpFlightSearch();
            $this->fakeSerpApi($main + [SerpApiKeys::BACKUP => 100]);
            $r = $this->search($this->bigRoundTrip());

            $this->assertSame([SerpApiKeys::BACKUP], array_values(array_unique(array_column($this->serpRequests, '_key'))), "case {$i}");
            $this->assertNotContains('refused:main', $this->serpOrder, "case {$i}: no search was sent with the main key");
            $this->assertSame([SerpApiKeys::BACKUP => 10], $r['serpapi_used_by_key'], "case {$i}");
            $why = ['no searches left this month', 'refused by SerpApi (invalid or disabled key)', 'hourly search limit reached'][$i];
            $this->assertContains("The main SerpApi key could not search ({$why}), so the backup key was used.", $r['notices'], "case {$i}");
        }
    }

    public function test_the_search_stops_when_no_key_is_set_or_none_can_search(): void
    {
        $this->app->instance(SerpApiKeys::class, new SerpApiKeys([]));
        try {
            $this->search($this->bigRoundTrip());
            $this->fail('no exception');
        } catch (SearchFailedException $e) {
            $this->assertStringContainsString('No SerpApi key is set up yet. An admin adds it on Flight Finder → Settings.', $e->getMessage());
        }

        $this->fakeSerpApi([SerpApiKeys::MAIN => 0, SerpApiKeys::BACKUP => ['invalid' => true]]);
        try {
            $this->search($this->bigRoundTrip());
            $this->fail('no exception');
        } catch (SearchFailedException $e) {
            $this->assertStringContainsString('No SerpApi key can search now (main key: no searches left this month; backup key: refused by SerpApi (invalid or disabled key))', $e->getMessage());
        }
        $this->assertSame([], $this->serpRequests);
    }

    public function test_a_search_needs_enough_searches_left_and_checks_fewer_pairs_when_the_keys_are_low(): void
    {
        // 5 calendar searches + 1 pair + its return flights = 7 at least
        $this->fakeSerpApi([SerpApiKeys::MAIN => 6]);
        try {
            $this->search($this->bigRoundTrip());
            $this->fail('no exception');
        } catch (SearchFailedException $e) {
            $this->assertStringContainsString('Not enough SerpApi searches left: this search needs at least 7 and the keys have 6 left.', $e->getMessage());
        }
        $this->assertSame([], $this->serpRequests);

        $this->setUpFlightSearch();
        $this->fakeSerpApi([SerpApiKeys::MAIN => 7]);
        $r = $this->search($this->bigRoundTrip());
        $this->assertCount(5, $this->serpSearches('google_flights_calendar'));
        $this->assertCount(2, $this->serpSearches('google_flights'));   // 1 pair + its return flights
        $this->assertSame(7, $r['serpapi_used']);
        $this->assertSame([$this->day(34), $this->day(40)], $r['cheapest']['dates']);
        $this->assertCount(2, $r['cheapest']['directions']);
    }

    // ------------------------------------------------------------------------------------------- multi-city

    public function test_multi_city_ranks_the_leg_calendars_then_prices_the_3_cheapest_combinations_as_one_trip(): void
    {
        $this->fakeSerpApi();
        $params = $this->searchParams([
            'trip_type' => 'multi_city', 'origin' => null, 'destination' => null,
            'legs' => [
                ['origin' => 'MAD', 'destination' => 'DXB', 'dates' => array_map([$this, 'day'], range(30, 33)), 'time_from' => null, 'time_to' => null, 'max_hours' => null],
                ['origin' => 'DXB', 'destination' => 'ISB', 'dates' => array_map([$this, 'day'], range(35, 38)), 'time_from' => 8, 'time_to' => 20, 'max_hours' => null],
            ],
            'leg_min_gap' => 0, 'leg_max_gap' => 30,
        ]);
        $r = $this->search($params);

        // Phase A: a one-way calendar per leg (the leg's own departure times)
        $calendar = $this->serpSearches('google_flights_calendar');
        $this->assertSame([['MAD', 'DXB', '2'], ['DXB', 'ISB', '2']], array_map(function ($query) {
            return [$query['departure_id'], $query['arrival_id'], $query['type']];
        }, $calendar));
        $this->assertSame('8,20', $calendar[1]['outbound_times']);

        // Phase B: the 3 cheapest combinations (sum of the legs) as one multi-city search
        $multi = array_values(array_filter($this->serpSearches('google_flights'), function ($query) {
            return empty($query['departure_token']);
        }));
        $this->assertCount(3, $multi);
        $this->assertSame('3', $multi[0]['type']);
        $legs = json_decode($multi[0]['multi_city_json'], true);
        $this->assertSame([['MAD', 'DXB', $this->day(30)], ['DXB', 'ISB', $this->day(35)]], array_map(function ($leg) {
            return [$leg['departure_id'], $leg['arrival_id'], $leg['date']];
        }, $legs));
        $this->assertSame('8,20', $legs[1]['times']);

        // cheapest: 150 + 30 + 35 with 1 stop; best: the non-stop at + 40 (fewer stops, faster); both completed
        $this->assertSame([215.0, 1], [$r['cheapest']['price'], $r['cheapest']['stops']]);
        $this->assertSame([255.0, 0], [$r['best']['price'], $r['best']['stops']]);
        $this->assertCount(2, $r['cheapest']['directions']);
        $this->assertCount(2, $r['best']['directions']);
        $this->assertFalse($r['estimate']);
        $this->assertSame(['pairs' => 16, 'priced' => 16, 'no_price' => 0], $r['counts']);
        $this->assertSame(265.0, $r['combinations'][0]['total']);
        $this->assertSame(7, $r['serpapi_used']);
        $this->assertSame(7, $this->service()->estimate($params));
    }

    public function test_multi_city_without_a_google_price_falls_back_to_the_estimate(): void
    {
        $this->fakeSerpApi([SerpApiKeys::MAIN => 100], null, function (array $query) {
            return (int) ($query['type'] ?? 0) === 3 ? [] : null;   // no multi-city fare
        });
        $r = $this->search($this->searchParams([
            'trip_type' => 'multi_city', 'origin' => null, 'destination' => null, 'adults' => 2, 'children' => 1,
            'legs' => [
                ['origin' => 'MAD', 'destination' => 'DXB', 'dates' => array_map([$this, 'day'], range(30, 33)), 'time_from' => null, 'time_to' => null, 'max_hours' => null],
                ['origin' => 'DXB', 'destination' => 'ISB', 'dates' => array_map([$this, 'day'], range(35, 38)), 'time_from' => null, 'time_to' => null, 'max_hours' => null],
            ],
            'leg_min_gap' => 0, 'leg_max_gap' => 30,
        ]));

        $this->assertTrue($r['estimate']);
        $this->assertSame('estimate', $r['source']);
        $this->assertSame([265.0, 'estimate', 'adults'], [$r['cheapest']['price'], $r['cheapest']['source'], $r['cheapest']['price_basis']]);
        $this->assertContains('Google Flights returned no multi-city price: showing the estimate (sum of one-way prices).', $r['notices']);
        $this->assertStringContainsString('adults only - check child/infant fare in Amadeus', $r['cheapest']['note']);
    }

    // ------------------------------------------------------------------------------------------- limits

    public function test_filters_go_to_serpapi_with_its_parameter_names(): void
    {
        $this->fakeSerpApi();
        $this->search($this->bigRoundTrip([
            'cabin' => 'business', 'stops' => 'nonstop', 'include_airlines' => ['IB', 'BA'], 'alliances' => ['ONEWORLD'],
            'out_time_from' => 6, 'out_time_to' => 22, 'ret_time_from' => 12, 'ret_time_to' => 23, 'out_max_hours' => 9, 'ret_max_hours' => 9,
        ]));

        $calendar = $this->serpSearches('google_flights_calendar')[0];
        $this->assertSame(['3', '1', 'IB,BA,ONEWORLD', '6,22', '12,23', 'EUR', 'es'], [$calendar['travel_class'], $calendar['stops'],
            $calendar['include_airlines'], $calendar['outbound_times'], $calendar['return_times'], $calendar['currency'], $calendar['gl']]);
        $this->assertArrayNotHasKey('max_duration', $calendar);
        $this->assertArrayNotHasKey('exclude_airlines', $calendar);   // empty values are not sent

        $flights = $this->serpSearches('google_flights')[0];
        $this->assertSame(['3', '1', 'IB,BA,ONEWORLD', '540'], [$flights['travel_class'], $flights['stops'], $flights['include_airlines'], $flights['max_duration']]);
    }

    public function test_too_many_date_pairs_are_refused_before_any_search(): void
    {
        config(['flight_search.limits.max_searches' => 10]);
        $this->fakeSerpApi();

        $this->expectException(SearchTooLargeException::class);
        try {
            $this->search($this->bigRoundTrip());
        } finally {
            $this->assertSame([], $this->serpRequests);
        }
    }
}
