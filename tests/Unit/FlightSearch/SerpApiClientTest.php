<?php

namespace Tests\Unit\FlightSearch;

use App\Services\FlightSearch\FlightSourceException;
use App\Services\FlightSearch\SerpApiClient;
use App\Services\FlightSearch\SerpApiKeys;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\FlightSearchFakes;
use Tests\TestCase;

/** SerpApi over Laravel's Http client, with a main and a backup key (faked: no real request, no search used). */
class SerpApiClientTest extends TestCase
{
    use FlightSearchFakes;

    private const MAIN_KEY = 'test-main-serpapi-key-000000000001';
    private const BACKUP_KEY = 'test-backup-serpapi-key-00000000002';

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

    private function client(bool $backup = false): SerpApiClient
    {
        return new SerpApiClient(new SerpApiKeys([SerpApiKeys::MAIN => self::MAIN_KEY] + ($backup ? [SerpApiKeys::BACKUP => self::BACKUP_KEY] : [])));
    }

    private static function query(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_accounts_give_the_searches_left_of_every_key_and_keep_nothing_else(): void
    {
        Http::fake(function (Request $request) {
            $key = self::query($request)['api_key'] ?? null;
            if ($key === self::BACKUP_KEY) {
                return Http::response(['error' => 'Invalid API key.'], 401);
            }

            return Http::response([
                'api_key' => self::MAIN_KEY, 'account_email' => 'owner@example.test', 'plan_name' => 'Free Plan',
                'searches_per_month' => 250, 'this_month_usage' => 12, 'total_searches_left' => 238,
                'account_rate_limit_per_hour' => 50, 'this_hour_searches' => 8,
            ]);
        });

        $client = $this->client(true);
        $accounts = $client->accounts();

        $this->assertSame([
            'ok' => true, 'searches_left' => 238, 'per_month' => 250, 'used' => 12, 'plan' => 'Free Plan', 'per_hour' => 50, 'hour_left' => 42,
        ], $accounts[SerpApiKeys::MAIN]);
        $this->assertSame(['ok' => false, 'invalid' => true, 'error' => 'Invalid API key.'], $accounts[SerpApiKeys::BACKUP]);
        $this->assertStringNotContainsString(self::MAIN_KEY, json_encode($accounts));
        $this->assertStringNotContainsString('owner@example.test', json_encode($accounts));
        Http::assertSentCount(2);   // both keys, sent together

        // the search form reuses the last answer for 10 minutes (no new request)
        $this->assertSame($accounts, $client->cachedAccounts()['accounts']);
        Http::assertSentCount(2);
        SerpApiClient::forgetAccounts();
        $client->cachedAccounts();
        Http::assertSentCount(4);
    }

    public function test_calendar_search_for_a_round_trip_with_a_fixed_outbound_date(): void
    {
        Http::fake(['serpapi.com/search.json*' => Http::response(['prices' => [
            ['outbound_date' => '2027-03-10', 'return_date' => '2027-03-17', 'price' => 210],
            ['outbound_date' => '2027-03-10', 'return_date' => '2027-03-18', 'price' => null],
        ]])]);

        $prices = $this->client()->calendar([
            'type' => 1, 'departure_id' => 'MAD', 'arrival_id' => 'LHR', 'fixed_outbound_date' => true,
            'date_range_start' => '2027-03-10', 'date_range_end' => '2027-03-18', 'currency' => 'EUR', 'children' => 0, 'return_times' => null,
        ]);

        $this->assertSame([['outbound_date' => '2027-03-10', 'return_date' => '2027-03-17', 'price' => 210.0]], $prices);
        Http::assertSent(function (Request $request) {
            $q = self::query($request);

            return $q['engine'] === 'google_flights_calendar' && $q['type'] === '1' && $q['fixed_outbound_date'] === 'true'
                && $q['date_range_start'] === '2027-03-10' && $q['date_range_end'] === '2027-03-18'
                && $q['api_key'] === self::MAIN_KEY && $q['gl'] === 'es' && $q['hl'] === 'en' && $q['children'] === '0'
                && !array_key_exists('return_times', $q);   // empty values are not sent
        });
    }

    public function test_flights_merges_best_and_other_flights(): void
    {
        $item = $this->serpItem($this->direction('MAD', 'LHR', '2027-03-10', 1, 75, 'IB'), 199);
        Http::fake(['serpapi.com/search.json*' => Http::response(['best_flights' => [$item], 'other_flights' => [$item + ['departure_token' => 'abc']]])]);

        $items = $this->client()->flights(['type' => 2, 'departure_id' => 'MAD', 'arrival_id' => 'LHR', 'outbound_date' => '2027-03-10']);
        $this->assertCount(2, $items);

        $direction = SerpApiClient::direction($items[0]);
        $this->assertSame(1, $direction['stops']);
        $this->assertSame(315, $direction['duration']);
        $this->assertSame([['airport' => 'CDG', 'minutes' => 75, 'overnight' => false]], $direction['layovers']);
        $this->assertSame(['airline' => 'IB', 'airline_name' => 'Test Air', 'flight_number' => '3100', 'from' => 'MAD', 'to' => 'CDG',
            'departure' => '2027-03-10T09:00', 'arrival' => '2027-03-10T11:00', 'duration' => 120], $direction['legs'][0]);
    }

    public function test_many_searches_go_together_and_come_back_in_order(): void
    {
        Http::fake(function (Request $request) {
            return Http::response(['prices' => [['outbound_date' => self::query($request)['date_range_start'], 'price' => 100]]]);
        });
        $client = $this->client();
        $finished = 0;

        $answers = $client->searchMany([
            'b' => ['engine' => 'google_flights_calendar', 'type' => 2, 'date_range_start' => '2027-03-02'],
            'a' => ['engine' => 'google_flights_calendar', 'type' => 2, 'date_range_start' => '2027-03-01'],
            'c' => ['engine' => 'google_flights_calendar', 'type' => 2, 'date_range_start' => '2027-03-03'],
        ], function (int $count) use (&$finished) {
            $finished += $count;
        });

        $this->assertSame(['b', 'a', 'c'], array_keys($answers));
        $this->assertSame('2027-03-01', SerpApiClient::calendarPrices($answers['a'])[0]['outbound_date']);
        $this->assertSame(3, $finished);
        $this->assertSame([SerpApiKeys::MAIN => 3], $client->used());
        Http::assertSentCount(3);
    }

    public function test_a_server_error_is_retried_once(): void
    {
        Http::fake(['serpapi.com/search.json*' => Http::sequence()
            ->push(['error' => 'Internal error'], 503)
            ->push(['prices' => [['outbound_date' => '2027-03-10', 'price' => 80]]])]);

        $this->assertSame(80.0, $this->client()->calendar(['type' => 2])[0]['price']);
        Http::assertSentCount(2);
    }

    public function test_when_the_main_key_is_used_up_the_searches_go_again_with_the_backup_key(): void
    {
        foreach (['Your account has run out of searches.' => 'quota', 'You have reached the hourly throughput limit of your plan.' => 'hourly'] as $error => $reason) {
            $sent = [];
            $this->freshHttp();
            Http::fake(function (Request $request) use ($error, &$sent) {
                $key = self::query($request)['api_key'];
                $sent[] = $key === self::MAIN_KEY ? 'main' : 'backup';

                return $key === self::MAIN_KEY ? Http::response(['error' => $error], 429) : Http::response(['best_flights' => []]);
            });
            $client = $this->client(true);

            $answers = $client->searchMany([['type' => 1], ['type' => 1], ['type' => 1]]);

            $this->assertSame(array_fill(0, 3, ['best_flights' => []]), $answers);
            $this->assertSame([SerpApiKeys::MAIN => $reason], $client->refused());
            $this->assertSame([SerpApiKeys::BACKUP => 3], $client->used());
            $this->assertSame(['main', 'main', 'main', 'backup', 'backup', 'backup'], $sent);   // sent together, then again
            $this->assertSame(SerpApiKeys::BACKUP, $client->activeKey());
        }
    }

    public function test_without_a_key_that_can_search_every_request_fails_with_the_reason(): void
    {
        Http::fake(['serpapi.com/search.json*' => Http::response(['error' => 'Invalid API key. Your API key should be here: https://serpapi.com/manage-api-key'], 401)]);
        $client = $this->client();

        $answers = $client->searchMany([['type' => 1], ['type' => 2]]);

        foreach ($answers as $answer) {
            $this->assertInstanceOf(FlightSourceException::class, $answer);
            $this->assertSame('key', $answer->kind);
            $this->assertSame('No SerpApi key can search now (main key: refused by SerpApi (invalid or disabled key)).', $answer->getMessage());
        }
        Http::assertSentCount(2);   // not tried again with the same key
        $this->assertSame([], $client->used());

        $this->expectException(FlightSourceException::class);
        $this->client()->search(['type' => 1]);
    }

    public function test_the_key_never_shows_in_errors_or_logs(): void
    {
        Log::spy();
        $tries = 0;
        Http::fake(function (Request $request) use (&$tries) {
            $tries++;
            throw new ConnectionException('cURL error 28: Operation timed out after 45001 milliseconds for ' . $request->url());
        });

        try {
            $this->client()->search(['engine' => 'google_flights', 'type' => 2]);
            $this->fail('no exception');
        } catch (FlightSourceException $e) {
            $this->assertSame('connection', $e->kind);
            $this->assertStringContainsString('SerpApi could not be reached: cURL error 28', $e->getMessage());
            $this->assertStringContainsString('api_key=…', $e->getMessage());
            $this->assertStringNotContainsString(self::MAIN_KEY, $e->getMessage());
        }
        $this->assertSame(2, $tries);   // tried once more

        $client = $this->client();
        $client->refuse(SerpApiKeys::MAIN, 'key', 'Invalid API key ' . self::MAIN_KEY);
        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context) {
            return strpos(json_encode($context), self::MAIN_KEY) === false && $context['key'] === SerpApiKeys::MAIN;
        });
    }

    public function test_no_results_is_an_empty_answer_and_no_key_an_error(): void
    {
        Http::fake(['serpapi.com/search.json*' => Http::response(['error' => "Google Flights hasn't returned any results for this query."], 200)]);
        $this->assertSame([], $this->client()->flights(['type' => 2]));

        $client = new SerpApiClient(new SerpApiKeys([]));
        $this->assertFalse($client->configured());
        $this->assertSame([], $client->accounts());
        try {
            $client->flights(['type' => 2]);
            $this->fail('no exception');
        } catch (FlightSourceException $e) {
            $this->assertSame('config', $e->kind);
        }
    }
}
