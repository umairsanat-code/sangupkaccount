<?php

namespace App\Services\FlightSearch;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * SerpApi: Google Flights results over HTTP. Free plan: 250 searches a month and 50 an hour per account.
 *  - account.json              searches left on a key (free, not counted)
 *  - google_flights_calendar   the cheapest price per date
 *  - google_flights            flight options; departure_token = the return flights / the next leg
 * Every search uses one search of the account; the same search again within 1 hour comes from SerpApi's cache
 * and is free.
 *
 * Keys (SerpApiKeys): searches use the main key. When SerpApi refuses it (no searches left this month, hourly
 * limit reached, invalid key), the request goes again with the backup key, and the rest of the search uses the
 * backup key too. Several searches go out at once (searchMany), serpapi.concurrency at a time.
 * The keys are never logged and never appear in an error message.
 */
class SerpApiClient
{
    /** SerpApi's answer when Google has no flights for the dates (HTTP 200): an empty result, not an error. */
    private const NO_RESULTS = ["hasn't returned any results", 'has not returned any results', 'no results'];

    /** Why a key can't search now. */
    public const REASONS = [
        'quota'  => 'no searches left this month',
        'hourly' => 'hourly search limit reached',
        'key'    => 'refused by SerpApi (invalid or disabled key)',
    ];

    private const ACCOUNTS_CACHE = 'flight_finder:serpapi_accounts';

    /** @var SerpApiKeys */
    private $keys;

    /** @var array<string, string> key name => why it can't search now (REASONS) */
    private $refused = [];

    /** @var array<string, int> searches made per key name since reset() */
    private $used = [];

    public function __construct(SerpApiKeys $keys)
    {
        $this->keys = $keys;
    }

    public function configured(): bool
    {
        return $this->keys->any();
    }

    /** @return string[] the names of the keys that are set, main first */
    public function keyNames(): array
    {
        return array_keys($this->keys->all());
    }

    /** A new search: every key may be tried again and the counts start at 0. */
    public function reset(): void
    {
        $this->refused = [];
        $this->used = [];
    }

    /** Don't use this key for the rest of the search. */
    public function refuse(string $name, string $reason, ?string $error = null): void
    {
        if (isset($this->refused[$name])) {
            return;
        }
        $this->refused[$name] = $reason;
        Log::warning('[flight-finder] SerpApi key not used for the rest of the search', [
            'source' => 'serpapi', 'key' => $name, 'reason' => $reason, 'error' => $error === null ? null : $this->scrub($error),
        ]);
    }

    /** @return array<string, string> key name => reason */
    public function refused(): array
    {
        return $this->refused;
    }

    /** @return array<string, int> key name => searches made */
    public function used(): array
    {
        return $this->used;
    }

    public function usedTotal(): int
    {
        return array_sum($this->used);
    }

    /** The name of the key the next search uses, or null when no key can search. */
    public function activeKey(): ?string
    {
        foreach ($this->keyNames() as $name) {
            if (!isset($this->refused[$name])) {
                return $name;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------------------------------- accounts

    /**
     * Searches left on every key that is set (free calls, sent together), by key name:
     *  ok: true   searches_left (this month, extra credits included), per_month, used (this month), plan,
     *             per_hour and hour_left (null when SerpApi doesn't say)
     *  ok: false  error, and invalid: true when SerpApi refused the key
     * The answer is kept for 10 minutes for the search form (cachedAccounts).
     *
     * @return array<string, array>
     */
    public function accounts(): array
    {
        $keys = $this->keys->all();
        if (!$keys) {
            return [];
        }

        $url = $this->baseUrl() . '/account.json';
        try {
            $responses = Http::pool(function (Pool $pool) use ($keys, $url) {
                foreach ($keys as $name => $key) {
                    $pool->as($name)->timeout(20)->acceptJson()->get($url, ['api_key' => $key]);
                }
            });
        } catch (Throwable $e) {
            $responses = array_fill_keys(array_keys($keys), $e);
        }

        $accounts = [];
        foreach (array_keys($keys) as $name) {
            $accounts[$name] = $this->accountInfo($name, $responses[$name] ?? null);
        }
        $this->rememberAccounts($accounts);

        return $accounts;
    }

    /**
     * accounts() from the last 10 minutes when there is an answer for the same keys, else a fresh check.
     *
     * @return array{accounts: array<string, array>, checked_at: string}
     */
    public function cachedAccounts(): array
    {
        $cached = Cache::get(self::ACCOUNTS_CACHE);
        if (is_array($cached) && isset($cached['accounts'], $cached['checked_at']) && array_keys($cached['accounts']) === $this->keyNames()) {
            return $cached;
        }
        $accounts = $this->accounts();

        return ['accounts' => $accounts, 'checked_at' => now()->toIso8601String()];
    }

    /** Keep the searches left after a search (the start numbers minus the searches it made). */
    public function rememberAccounts(array $accounts): void
    {
        Cache::put(self::ACCOUNTS_CACHE, ['accounts' => $accounts, 'checked_at' => now()->toIso8601String()], now()->addMinutes(10));
    }

    public static function forgetAccounts(): void
    {
        Cache::forget(self::ACCOUNTS_CACHE);
    }

    /** @param  Response|Throwable|null  $response */
    private function accountInfo(string $name, $response): array
    {
        if (!$response instanceof Response) {
            $error = $response instanceof Throwable ? $this->scrub($response->getMessage()) : 'no answer';
            Log::warning('[flight-finder] SerpApi account check failed', ['source' => 'serpapi', 'key' => $name, 'error' => $error]);

            return ['ok' => false, 'invalid' => false, 'error' => 'SerpApi could not be reached.'];
        }

        $data = $response->json();
        if (!$response->successful() || !is_array($data) || isset($data['error'])) {
            $error = is_array($data) && isset($data['error']) ? $this->scrub((string) $data['error']) : 'SerpApi answered HTTP ' . $response->status() . '.';
            Log::warning('[flight-finder] SerpApi account check failed', ['source' => 'serpapi', 'key' => $name, 'status' => $response->status(), 'error' => $error]);

            return ['ok' => false, 'invalid' => in_array($response->status(), [400, 401, 403], true), 'error' => $error];
        }

        // only these fields: the answer also holds the key and the account's email, which are not kept
        $left = $data['total_searches_left'] ?? $data['plan_searches_left'] ?? null;
        $perHour = self::int($data['account_rate_limit_per_hour'] ?? null);
        $thisHour = self::int($data['this_hour_searches'] ?? null);

        return [
            'ok'            => true,
            'searches_left' => max(0, (int) $left),
            'per_month'     => self::int($data['searches_per_month'] ?? null),
            'used'          => self::int($data['this_month_usage'] ?? null),
            'plan'          => isset($data['plan_name']) ? (string) $data['plan_name'] : null,
            'per_hour'      => $perHour,
            'hour_left'     => $perHour !== null && $thisHour !== null ? max(0, $perHour - $thisHour) : null,
        ];
    }

    // ------------------------------------------------------------------------------------------- searches

    /**
     * Price per date (engine google_flights_calendar).
     *
     * @return array<int, array{outbound_date: string, return_date: ?string, price: float}>
     *
     * @throws FlightSourceException
     */
    public function calendar(array $params): array
    {
        return self::calendarPrices($this->search(['engine' => 'google_flights_calendar'] + $params));
    }

    /**
     * Flight options (engine google_flights).
     *
     * @throws FlightSourceException
     */
    public function flights(array $params): array
    {
        return self::flightItems($this->search(['engine' => 'google_flights'] + $params));
    }

    /**
     * One search.
     *
     * @throws FlightSourceException
     */
    public function search(array $params): array
    {
        $result = $this->searchMany([$params])[0];
        if ($result instanceof FlightSourceException) {
            throw $result;
        }

        return $result;
    }

    /**
     * Several searches at once, serpapi.concurrency at a time. A connection or server error is tried once more
     * (serpapi.retries); when SerpApi refuses the key, the request goes again with the next key.
     *
     * @param  array<int|string, array>  $requests  query parameters by id (engine included)
     * @param  callable|null  $onProgress  function (int $finished): void, after each group of answers
     * @return array<int|string, array|FlightSourceException>  by id, in the order of $requests: SerpApi's answer
     *                                                          ([] when Google found no flights), or why it failed
     */
    public function searchMany(array $requests, ?callable $onProgress = null): array
    {
        $results = [];
        $queue = array_keys($requests);
        $tries = array_fill_keys($queue, 0);
        $maxTries = 1 + max(0, (int) config('flight_search.serpapi.retries', 1));
        $size = max(1, (int) config('flight_search.serpapi.concurrency', 6));

        while ($queue) {
            $name = $this->activeKey();
            if ($name === null) {
                $error = $this->noKeyLeft();
                foreach ($queue as $id) {
                    $results[$id] = $error;
                }
                if ($onProgress) {
                    $onProgress(count($queue));
                }
                break;
            }

            $batch = array_splice($queue, 0, $size);
            $responses = $this->send($batch, $requests, (string) $this->keys->get($name));
            $again = [];
            $pause = false;
            $finished = 0;
            foreach ($batch as $id) {
                $outcome = $this->outcome($responses[$id] ?? null);
                if (isset($outcome['refused'])) {
                    $this->refuse($name, $outcome['refused'], $outcome['message']);
                    $again[] = $id;   // goes again with the next key; not counted as a try
                    continue;
                }
                $tries[$id]++;
                if (array_key_exists('data', $outcome)) {
                    $results[$id] = $outcome['data'];
                    $this->used[$name] = ($this->used[$name] ?? 0) + 1;
                    $finished++;
                } elseif ($outcome['retry'] && $tries[$id] < $maxTries) {
                    $again[] = $id;
                    $pause = true;
                } else {
                    $results[$id] = $outcome['error'];
                    $finished++;
                }
            }
            if ($pause) {
                $this->pause();
            }
            $queue = array_merge($again, $queue);
            if ($finished && $onProgress) {
                $onProgress($finished);
            }
        }

        $ordered = [];
        foreach (array_keys($requests) as $id) {
            $ordered[$id] = $results[$id];
        }

        return $ordered;
    }

    /** @return array<int|string, Response|Throwable|null> by id */
    private function send(array $ids, array $requests, string $key): array
    {
        $url = $this->baseUrl() . '/search.json';
        $timeout = max(5, (int) config('flight_search.serpapi.timeout', 45));

        if (count($ids) === 1) {
            $id = $ids[0];
            try {
                return [$id => Http::timeout($timeout)->acceptJson()->get($url, $this->query($requests[$id], $key))];
            } catch (Throwable $e) {   // ConnectionException
                return [$id => $e];
            }
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($ids, $requests, $key, $url, $timeout) {
                foreach ($ids as $id) {
                    $pool->as((string) $id)->timeout($timeout)->acceptJson()->get($url, $this->query($requests[$id], $key));
                }
            });
        } catch (Throwable $e) {
            return array_fill_keys($ids, $e);
        }

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $responses[(string) $id] ?? null;   // a Response, or the connection error
        }

        return $out;
    }

    private function query(array $params, string $key): array
    {
        $query = array_map(function ($value) {
            return is_bool($value) ? ($value ? 'true' : 'false') : $value;
        }, array_filter($params, function ($value) {
            return $value !== null && $value !== '' && $value !== [];
        }));
        $query += [
            'hl'       => config('flight_search.language'),
            'gl'       => strtolower((string) config('flight_search.country')),
            'currency' => config('flight_search.currency'),
        ];
        $query['api_key'] = $key;

        return $query;
    }

    /**
     * @param  Response|Throwable|null  $response
     * @return array  ['data' => answer] | ['refused' => reason, 'message' => text] | ['retry' => bool, 'error' => FlightSourceException]
     */
    private function outcome($response): array
    {
        if (!$response instanceof Response) {
            $why = $response instanceof Throwable ? $this->scrub($response->getMessage()) : 'no answer';

            return ['retry' => true, 'error' => new FlightSourceException('serpapi', 'SerpApi could not be reached: ' . $why, 'connection')];
        }

        $data = $response->json();
        $error = is_array($data) && isset($data['error']) ? $this->scrub((string) $data['error']) : null;
        if ($error !== null && self::isNoResults($error)) {
            return ['data' => []];   // Google found no flights for these dates: not an error
        }
        if ($response->successful() && is_array($data) && $error === null) {
            return ['data' => $data];
        }

        $status = $response->status();
        $message = $error !== null ? 'SerpApi: ' . $error : 'SerpApi answered HTTP ' . $status . '.';
        if ($status === 429) {   // this key's monthly searches are used up, or its hourly limit is reached
            return ['refused' => stripos((string) $error, 'run out of searches') !== false ? 'quota' : 'hourly', 'message' => $message];
        }
        if ($status === 401 || $status === 403) {
            return ['refused' => 'key', 'message' => $message];
        }

        return ['retry' => $response->serverError(), 'error' => new FlightSourceException('serpapi', $message, 'http')];
    }

    private function noKeyLeft(): FlightSourceException
    {
        if (!$this->configured()) {
            return new FlightSourceException('serpapi', 'No SerpApi key is set up (Flight Finder → Settings).', 'config');
        }

        return new FlightSourceException('serpapi', 'No SerpApi key can search now (' . $this->refusedSummary() . ').',
            array_intersect($this->refused, ['quota', 'hourly']) ? 'quota' : 'key');
    }

    /** "main key: no searches left this month; backup key: hourly search limit reached" */
    public function refusedSummary(): string
    {
        $parts = [];
        foreach ($this->refused as $name => $reason) {
            $parts[] = strtolower(SerpApiKeys::LABELS[$name] ?? $name) . ': ' . (self::REASONS[$reason] ?? $reason);
        }

        return implode('; ', $parts);
    }

    /** No key in an error text (Guzzle's connection errors repeat the URL, api_key included). */
    private function scrub(string $text): string
    {
        $text = preg_replace('/(api_key=)[^&\s"\']+/i', '$1…', $text);
        foreach ($this->keys->all() as $key) {
            $text = str_replace($key, '…', $text);
        }

        return $text;
    }

    // ------------------------------------------------------------------------------------------- answers

    /**
     * Calendar answer → prices.
     *
     * @return array<int, array{outbound_date: string, return_date: ?string, price: float}>
     */
    public static function calendarPrices(array $data): array
    {
        $prices = [];
        foreach ((array) ($data['prices'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['outbound_date']) || !is_numeric($row['price'] ?? null)) {
                continue;
            }
            $prices[] = [
                'outbound_date' => (string) $row['outbound_date'],
                'return_date'   => isset($row['return_date']) ? (string) $row['return_date'] : null,
                'price'         => (float) $row['price'],
            ];
        }

        return $prices;
    }

    /**
     * Flights answer → options (best_flights + other_flights), each with price, flights[], layovers[],
     * total_duration and departure_token / booking_token.
     *
     * @return array<int, array>
     */
    public static function flightItems(array $data): array
    {
        return array_values(array_filter(
            array_merge((array) ($data['best_flights'] ?? []), (array) ($data['other_flights'] ?? [])),
            'is_array'
        ));
    }

    /**
     * One google_flights item → our direction format: duration, stops, layovers[], legs[].
     */
    public static function direction(array $item): array
    {
        $legs = [];
        foreach ((array) ($item['flights'] ?? []) as $flight) {
            $number = trim((string) ($flight['flight_number'] ?? ''));
            $airline = '';
            if (preg_match('/^([A-Z0-9]{2})\s*(\d{1,5}[A-Z]?)$/i', $number, $m)) {
                $airline = strtoupper($m[1]);
                $number = $m[2];
            }
            $legs[] = [
                'airline'       => $airline,
                'airline_name'  => $flight['airline'] ?? null,
                'flight_number' => $number,
                'from'          => $flight['departure_airport']['id'] ?? null,
                'to'            => $flight['arrival_airport']['id'] ?? null,
                'departure'     => self::isoTime($flight['departure_airport']['time'] ?? null),
                'arrival'       => self::isoTime($flight['arrival_airport']['time'] ?? null),
                'duration'      => isset($flight['duration']) ? (int) $flight['duration'] : null,
            ];
        }

        $layovers = [];
        foreach ((array) ($item['layovers'] ?? []) as $layover) {
            $layovers[] = [
                'airport'   => $layover['id'] ?? null,
                'minutes'   => isset($layover['duration']) ? (int) $layover['duration'] : null,
                'overnight' => (bool) ($layover['overnight'] ?? false),
            ];
        }

        $duration = isset($item['total_duration']) ? (int) $item['total_duration'] : null;
        if ($duration === null && $legs) {
            $duration = array_sum(array_column($legs, 'duration')) + array_sum(array_column($layovers, 'minutes'));
        }

        return [
            'duration' => $duration,
            'stops'    => max(0, count($legs) - 1),
            'layovers' => $layovers,
            'legs'     => $legs,
        ];
    }

    private static function isoTime(?string $time): ?string
    {
        // SerpApi: "2026-12-11 07:15" → "2026-12-11T07:15"
        return $time ? str_replace(' ', 'T', trim($time)) : null;
    }

    private static function isNoResults(string $error): bool
    {
        foreach (self::NO_RESULTS as $text) {
            if (stripos($error, $text) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function int($value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('flight_search.serpapi.base_url', 'https://serpapi.com'), '/');
    }

    private function pause(): void
    {
        $ms = (int) config('flight_search.serpapi.retry_pause_ms', 1000);
        if ($ms > 0) {
            usleep($ms * 1000);
        }
    }
}
