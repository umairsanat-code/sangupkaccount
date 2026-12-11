<?php

namespace Tests\Support;

use App\Http\Requests\Admin\FlightSearchRequest;
use App\Models\AppSetting;
use App\Services\FlightSearch\PairBuilder;
use App\Services\FlightSearch\SerpApiClient;
use App\Services\FlightSearch\SerpApiKeys;
use Carbon\Carbon;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Fake Google Flights (SerpApi, through Http::fake) for the Cheapest Flight Finder tests: nothing real is called.
 * Two keys can be faked, each with its own searches left; a key with none left answers 429 like SerpApi.
 * Prices are made up but stable: earlier dates and shorter trips are cheaper, so tests know which pair wins.
 */
trait FlightSearchFakes
{
    /** @var array[] query of every SerpApi search (api_key removed; _key = the name of the key it used) */
    protected $serpRequests = [];

    /** @var string[] every SerpApi request in order: "account:main" or the engine */
    protected $serpOrder = [];

    /** @var array<string, array> fake accounts: name => [left, per_hour, this_hour, invalid] */
    protected $serpAccounts = [];

    /** Test keys (not real ones): name => key. */
    protected $serpKeys = [
        SerpApiKeys::MAIN   => 'test-main-serpapi-key-000000000001',
        SerpApiKeys::BACKUP => 'test-backup-serpapi-key-00000000002',
    ];

    protected function setUpFlightSearch(): void
    {
        config([
            'flight_search.serpapi.retry_pause_ms' => 0,
            'flight_search.country'  => 'ES',
            'flight_search.currency' => 'EUR',
        ]);
        $this->serpRequests = [];
        $this->serpOrder = [];
        $this->serpAccounts = [];
        AppSetting::flushCache();
        SerpApiClient::forgetAccounts();
    }

    protected function tearDownFlightSearch(): void
    {
        AppSetting::flushCache();
        SerpApiClient::forgetAccounts();
    }

    /** A date $days from today (Y-m-d). */
    protected function day(int $days): string
    {
        return today()->addDays($days)->toDateString();
    }

    protected function daysFromToday(string $date): int
    {
        return PairBuilder::daysBetween(today()->toDateString(), $date);
    }

    /** Normalised search parameters (what flight_searches.params stores); round trip MAD-LHR by default. */
    protected function searchParams(array $overrides = []): array
    {
        return FlightSearchRequest::normalize(array_merge([
            'trip_type' => 'round_trip', 'origin' => 'MAD', 'destination' => 'LHR', 'nearby' => false,
            'origin_extra' => [], 'destination_extra' => [],
            'outbound_dates' => [], 'return_dates' => [], 'min_stay' => null, 'max_stay' => null,
            'adults' => 1, 'children' => 0, 'infants_lap' => 0, 'infants_seat' => 0,
            'cabin' => 'economy', 'stops' => 'any', 'currency' => 'EUR',
            'include_airlines' => [], 'exclude_airlines' => [], 'alliances' => [],
            'layover_min' => null, 'layover_max' => null,
        ], $overrides));
    }

    /** Calendar price of the fake Google: 100 + days from today + 2 per day of stay (round trip). */
    protected function defaultDatePrice(string $origin, string $destination, string $out, ?int $stay): ?float
    {
        return 100.0 + $this->daysFromToday($out) + 2 * (int) $stay;
    }

    /**
     * Fake SerpApi with these keys: name => searches left this month, or [left, hour_left, invalid].
     * The searches the keys are used for come off their counts; a key with none left answers 429.
     * $datePrice(origin, destination, out, ?stay) gives the price calendar (null = no price);
     * $flights(query, legs, index, price) may replace the two google_flights options of a search.
     */
    protected function fakeSerpApi(array $accounts = [SerpApiKeys::MAIN => 100], ?callable $datePrice = null, ?callable $flights = null): void
    {
        $keys = [];
        $this->serpAccounts = [];
        foreach ($accounts as $name => $account) {
            $account = is_array($account) ? $account : ['left' => $account];
            $this->serpAccounts[$name] = $account + ['left' => 100, 'hour_left' => null, 'invalid' => false];
            $keys[$name] = $this->serpKeys[$name];
        }
        $this->app->instance(SerpApiKeys::class, new SerpApiKeys($keys));
        $names = array_flip($keys);

        $datePrice = $datePrice ?: function ($origin, $destination, $out, $stay) {
            return $this->defaultDatePrice($origin, $destination, $out, $stay);
        };

        $this->freshHttp();
        Http::fake(function (Request $request) use ($names, $datePrice, $flights) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $name = $names[$query['api_key'] ?? ''] ?? null;
            unset($query['api_key']);
            $account = $name !== null ? $this->serpAccounts[$name] : null;

            if ($account === null || $account['invalid']) {
                $this->serpOrder[] = ($path === '/account.json' ? 'account:' : 'refused:') . ($name ?? '?');

                return Http::response(['error' => 'Invalid API key. Your API key should be here: https://serpapi.com/manage-api-key'], 401);
            }
            if ($path === '/account.json') {
                $this->serpOrder[] = 'account:' . $name;
                $answer = [
                    'api_key' => 'must-never-be-kept', 'account_email' => 'owner@example.test', 'plan_name' => 'Free Plan',
                    'searches_per_month' => 250, 'this_month_usage' => 250 - $account['left'],
                    'plan_searches_left' => $account['left'], 'total_searches_left' => $account['left'],
                ];
                if ($account['hour_left'] !== null) {
                    $answer += ['account_rate_limit_per_hour' => 50, 'this_hour_searches' => 50 - $account['hour_left']];
                }

                return Http::response($answer);
            }
            if ($account['left'] <= 0) {
                $this->serpOrder[] = 'refused:' . $name;

                return Http::response(['error' => 'Your account has run out of searches.'], 429);
            }
            if ($account['hour_left'] !== null && $account['hour_left'] <= 0) {
                $this->serpOrder[] = 'refused:' . $name;

                return Http::response(['error' => 'You have reached the hourly throughput limit of your plan.'], 429);
            }

            $this->serpAccounts[$name]['left']--;
            if ($account['hour_left'] !== null) {
                $this->serpAccounts[$name]['hour_left']--;
            }
            $this->serpRequests[] = $query + ['_key' => $name];
            $this->serpOrder[] = $query['engine'] ?? '?';

            if (($query['engine'] ?? '') === 'google_flights_calendar') {
                return Http::response(['prices' => $this->calendarAnswer($query, $datePrice)]);
            }
            if (($query['engine'] ?? '') === 'google_flights') {
                return Http::response($this->serpFlightsAnswer($query, $flights));
            }

            return Http::response(['error' => 'Unknown fake request'], 400);
        });
    }

    /**
     * Forget earlier Http::fake() answers: a second Http::fake() adds its answer to the earlier ones and every
     * one of them runs. A new Factory, as the container now holds the faked one.
     */
    protected function freshHttp(): void
    {
        Http::swap(new Factory($this->app['events']));
    }

    /**
     * google_flights_calendar: type 2 = a price per departure date; type 1 with fixed_outbound_date = a price per
     * return date of that outbound date; type 1 with round_trip_days = a price per outbound date for that trip length.
     */
    private function calendarAnswer(array $query, callable $datePrice): array
    {
        $prices = [];
        $start = $query['date_range_start'];
        $end = $query['date_range_end'];
        $add = function (string $out, ?string $ret) use (&$prices, $query, $datePrice) {
            $price = $datePrice($query['departure_id'], $query['arrival_id'], $out, $ret === null ? null : PairBuilder::daysBetween($out, $ret));
            if ($price !== null) {
                $prices[] = ['outbound_date' => $out, 'return_date' => $ret, 'price' => $price];
            }
        };

        if ((int) $query['type'] === 2) {
            for ($date = $start; $date <= $end; $date = PairBuilder::addDays($date, 1)) {
                $add($date, null);
            }
        } elseif (($query['fixed_outbound_date'] ?? null) === 'true') {
            for ($ret = $start; $ret <= $end; $ret = PairBuilder::addDays($ret, 1)) {
                $add($start, $ret);
            }
        } else {
            $stay = (int) $query['round_trip_days'];
            for ($out = $start; PairBuilder::addDays($out, $stay) <= $end; $out = PairBuilder::addDays($out, 1)) {
                $add($out, PairBuilder::addDays($out, $stay));
            }
        }

        return array_map(function ($row) {
            return $row['return_date'] === null ? ['outbound_date' => $row['outbound_date'], 'price' => $row['price']] : $row;
        }, $prices);
    }

    /** google_flights: the options of the first leg, or of the leg a departure_token points to. */
    private function serpFlightsAnswer(array $query, ?callable $flights): array
    {
        if (!empty($query['departure_token'])) {
            $token = json_decode(base64_decode($query['departure_token']), true);
            $legs = $token['legs'];
            $index = $token['leg'];
            $price = $token['price'];
            $stops = $token['stops'];
        } elseif ((int) $query['type'] === 3) {
            $legs = array_map(function ($leg) {
                return [$leg['departure_id'], $leg['arrival_id'], $leg['date']];
            }, json_decode($query['multi_city_json'], true));
            $index = 0;
            $price = 150.0 + array_sum(array_map(function ($leg) {
                return $this->daysFromToday($leg[2]);
            }, $legs));
            $stops = null;
        } else {
            $legs = [[$query['departure_id'], $query['arrival_id'], $query['outbound_date']]];
            if ((int) $query['type'] === 1) {
                $legs[] = [$query['arrival_id'], $query['departure_id'], $query['return_date']];
            }
            $index = 0;
            $price = 150.0 + $this->daysFromToday($query['outbound_date']) + (isset($query['return_date']) ? $this->daysFromToday($query['return_date']) : 0);
            $stops = null;
        }
        $passengers = (int) ($query['adults'] ?? 1) + (int) ($query['children'] ?? 0) + (int) ($query['infants_in_seat'] ?? 0);

        // two options: cheaper with 1 stop, dearer non-stop, prices for every passenger. The later flights of an
        // option (departure_token) keep its stops and its price, as Google shows the whole trip's price.
        $options = $flights ? $flights($query, $legs, $index, $price) : null;
        if ($options === null) {
            [$from, $to, $date] = $legs[$index];
            $options = [];
            foreach ([[1, 0], [0, 40]] as [$optionStops, $extra]) {
                if ($stops !== null && $optionStops !== $stops) {
                    continue;
                }
                $options[] = ['direction' => $this->direction($from, $to, $date, $optionStops), 'stops' => $optionStops,
                    'price' => $stops !== null ? $price : ($price + $extra) * $passengers];
            }
        }

        $items = [];
        foreach ($options as $option) {
            $item = $this->serpItem($option['direction'], $option['price']);
            if ($index + 1 < count($legs)) {
                $item['departure_token'] = base64_encode(json_encode(['legs' => $legs, 'leg' => $index + 1, 'price' => $option['price'], 'stops' => $option['stops'] ?? null]));
            } else {
                $item['booking_token'] = 'book-' . $index;
            }
            $items[] = $item;
        }

        return ['best_flights' => array_slice($items, 0, 1), 'other_flights' => array_slice($items, 1)];
    }

    /**
     * One direction: legs of 2 h from $departHour, stops via CDG / FRA / AMS with $layover minutes each.
     */
    protected function direction(string $from, string $to, string $date, int $stops = 0, int $layover = 90, string $airline = 'IB', int $departHour = 9): array
    {
        $points = array_merge([$from], array_slice(['CDG', 'FRA', 'AMS'], 0, $stops), [$to]);
        $time = Carbon::parse($date . ' ' . sprintf('%02d:00', $departHour));
        $legs = [];
        $layovers = [];
        for ($i = 0; $i < count($points) - 1; $i++) {
            $arrival = $time->copy()->addMinutes(120);
            $legs[] = [
                'airline' => $airline, 'airline_name' => 'Test Air', 'flight_number' => (string) (3100 + $i),
                'from' => $points[$i], 'to' => $points[$i + 1],
                'departure' => $time->format('Y-m-d\TH:i'), 'arrival' => $arrival->format('Y-m-d\TH:i'), 'duration' => 120,
            ];
            if ($i < count($points) - 2) {
                $layovers[] = ['airport' => $points[$i + 1], 'minutes' => $layover, 'overnight' => false];
                $time = $arrival->copy()->addMinutes($layover);
            }
        }

        return ['duration' => 120 * count($legs) + $layover * $stops, 'stops' => $stops, 'layovers' => $layovers, 'legs' => $legs];
    }

    /** A direction in SerpApi's google_flights format. */
    protected function serpItem(array $direction, float $price): array
    {
        return [
            'flights' => array_map(function ($leg) {
                return [
                    'departure_airport' => ['id' => $leg['from'], 'time' => str_replace('T', ' ', $leg['departure'])],
                    'arrival_airport'   => ['id' => $leg['to'], 'time' => str_replace('T', ' ', $leg['arrival'])],
                    'duration'          => $leg['duration'],
                    'airline'           => 'Test Air',
                    'flight_number'     => $leg['airline'] . ' ' . $leg['flight_number'],
                ];
            }, $direction['legs']),
            'layovers' => array_map(function ($layover) {
                return ['id' => $layover['airport'], 'duration' => $layover['minutes']];
            }, $direction['layovers']),
            'total_duration' => $direction['duration'],
            'price'          => $price,
        ];
    }

    /** SerpApi searches made (account checks not counted), optionally of one engine. */
    protected function serpSearches(?string $engine = null): array
    {
        return array_values(array_filter($this->serpRequests, function ($query) use ($engine) {
            return $engine === null || ($query['engine'] ?? null) === $engine;
        }));
    }
}
