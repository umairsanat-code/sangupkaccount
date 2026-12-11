<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\FlightSearch;
use App\Models\User;
use App\Services\FlightSearch\SerpApiKeys;
use App\Support\Access;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\DefaultRolePermissions;
use Tests\Support\FlightSearchFakes;
use Tests\TestCase;

/**
 * Cheapest Flight Finder pages: form, validation, the search started by its results page (no queue), results
 * reuse, who sees what, Run again, and the SerpApi key settings. SerpApi is faked (Http::fake): no real request.
 * Runs on the local database inside a transaction that is rolled back after each test.
 */
class FlightFinderTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions, FlightSearchFakes;

    private $admin;
    private $staff;
    private $otherStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpFlightSearch();
        $this->useDefaultRolePermissions();
        $this->admin = $this->user('ff-admin', Access::ADMIN);
        $this->staff = $this->user('ff-staff', Access::STAFF);
        $this->otherStaff = $this->user('ff-staff2', Access::STAFF);

        // no saved keys (whatever is saved locally; rolled back) and never a real request to SerpApi
        foreach (array_keys(SerpApiKeys::SETTINGS) as $name) {
            SerpApiKeys::save($name, null);
        }
        Http::fake(function () {
            return Http::response(['error' => 'No real SerpApi request in tests'], 500);
        });
    }

    protected function tearDown(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->tearDownFlightSearch();
        parent::tearDown();
    }

    private function user(string $name, string $role): User
    {
        $user = User::create([
            'firstName' => 'Flight', 'lastName' => $name, 'email' => $name . '@sangu.test',
            'password' => Hash::make('secret-123'), 'status' => 'Active',
        ]);
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    /** The form as the browser sends it (strings, comma-separated airlines). */
    private function input(array $overrides = []): array
    {
        return array_merge([
            'trip_type' => 'round_trip', 'origin' => 'mad', 'destination' => 'LHR', 'nearby' => '0',
            'outbound_dates' => [$this->day(31), $this->day(30)], 'return_dates' => [$this->day(37)],
            'min_stay' => '', 'max_stay' => '',
            'adults' => '2', 'children' => '1', 'infants_lap' => '0', 'infants_seat' => '0',
            'cabin' => 'economy', 'stops' => 'max1', 'currency' => 'EUR',
            'include_airlines' => 'ib, BA', 'exclude_airlines' => '', 'layover_min' => '60', 'layover_max' => '540',
            'out_time_from' => '6', 'out_time_to' => '22', 'ret_time_from' => '', 'ret_time_to' => '',
            'out_max_hours' => '', 'ret_max_hours' => '',
        ], $overrides);
    }

    /** Round trip without children or filters that drop options. */
    private function plainInput(array $overrides = []): array
    {
        return $this->input($overrides + ['children' => '0', 'include_airlines' => '', 'stops' => 'any']);
    }

    private function multiCityInput(array $legs, array $overrides = []): array
    {
        return array_merge($this->input(['trip_type' => 'multi_city']), ['legs' => $legs, 'leg_min_gap' => '0', 'leg_max_gap' => '30'], $overrides);
    }

    private function leg(string $from, string $to, array $dates): array
    {
        return ['origin' => $from, 'destination' => $to, 'dates' => $dates, 'time_from' => '', 'time_to' => '', 'max_hours' => ''];
    }

    private function latestSearch(): FlightSearch
    {
        return FlightSearch::latest('id')->firstOrFail();
    }

    /** Fake SerpApi whose first flights are cheap with 2 long stops (300) or non-stop (330): the cheapest ≠ the best. */
    private function fakeTwoOptions(array $accounts = [SerpApiKeys::MAIN => 100]): void
    {
        $this->fakeSerpApi($accounts, null, function (array $query, array $legs, int $index) {
            [$from, $to, $date] = $legs[$index];
            if ($index > 0) {
                $token = json_decode(base64_decode($query['departure_token']), true);

                return [['direction' => $this->direction($from, $to, $date, $token['stops'], 120), 'price' => $token['price'], 'stops' => $token['stops']]];
            }

            return [
                ['direction' => $this->direction($from, $to, $date, 2, 120), 'price' => 300, 'stops' => 2],
                ['direction' => $this->direction($from, $to, $date, 0), 'price' => 330, 'stops' => 0],
            ];
        });
    }

    // ------------------------------------------------------------------------------------------------ pages

    public function test_the_form_opens_for_admin_and_staff_and_needs_the_permission(): void
    {
        $this->get('/flight-finder')->assertRedirect('/login');
        $this->fakeSerpApi();

        $this->actingAs($this->admin)->get('/flight-finder')->assertOk()
            ->assertSee('Cheapest Flight Finder')->assertSee('flight-finder.js', false)->assertSee('id="ffSubmit"', false)
            ->assertSee(route('flight_finder.settings'), false)->assertDontSee('No SerpApi key is set up yet');
        $this->actingAs($this->staff)->get('/flight-finder')->assertOk()
            ->assertSee('Cheapest Flight Finder')->assertDontSee(route('flight_finder.settings'), false);
        $this->actingAs($this->staff)->get('/daily_report')->assertSee(route('flight_finder.create'), false); // menu item

        Role::findByName(Access::STAFF, 'web')->revokePermissionTo('module.flight_finder');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($this->staff->fresh())->get('/flight-finder')->assertRedirect('/daily_report');
    }

    public function test_the_airport_list_is_served_to_logged_in_users(): void
    {
        $this->get('/flight-finder/airports.json')->assertRedirect('/login');

        $response = $this->actingAs($this->staff)->get('/flight-finder/airports.json')->assertOk();
        $data = json_decode(file_get_contents($response->baseResponse->getFile()->getPathname()), true);
        $codes = array_column($data['airports'], 0);
        $this->assertContains('MAD', $codes);
        $this->assertContains('LHE', $codes);
        $this->assertContains(['LHR', 'LGW', 'STN', 'LTN', 'LCY', 'SEN'], $data['groups']);
    }

    // ------------------------------------------------------------------------------------------------ saving a search

    public function test_a_valid_search_is_saved_and_its_page_starts_it(): void
    {
        $this->fakeSerpApi();
        $response = $this->actingAs($this->staff)->post('/flight-finder', $this->input());

        $search = $this->latestSearch();
        $response->assertRedirect(route('flight_finder.show', $search));
        $this->assertSame(FlightSearch::QUEUED, $search->status);
        $this->assertSame($this->staff->id, (int) $search->user_id);
        $this->assertSame('round_trip', $search->trip_type);
        $this->assertSame('MAD', $search->params['origin']);
        $this->assertSame([$this->day(30), $this->day(31)], $search->params['outbound_dates']);
        $this->assertSame(['IB', 'BA'], $search->params['include_airlines']);
        $this->assertSame([2, 1, 6, 22, null], [$search->params['adults'], $search->params['children'], $search->params['out_time_from'], $search->params['out_time_to'], $search->params['min_stay']]);
        $this->assertSame('MAD ⇄ LHR · 2 out × 1 back', $search->summary);
        $this->assertSame([], $this->serpRequests);   // nothing searched yet: the results page starts it

        $this->get(route('flight_finder.show', $search))->assertOk()
            ->assertSee('Searching Google Flights')
            ->assertSee(json_encode(route('flight_finder.run', $search)), false);
    }

    public function test_without_a_serpapi_key_no_search_starts(): void
    {
        $this->actingAs($this->admin)->get('/flight-finder')->assertOk()
            ->assertSee('No SerpApi key is set up yet')->assertSee('Add the keys in Settings');
        $this->actingAs($this->staff)->get('/flight-finder')->assertOk()
            ->assertSee('Ask an admin to add it on Flight Finder → Settings.');

        $this->post('/flight-finder', $this->input())
            ->assertSessionHasErrors(['origin' => 'Searches need a SerpApi key, and none is set up yet. An admin adds it on Flight Finder → Settings.']);
        $this->assertSame(0, FlightSearch::where('user_id', $this->staff->id)->count());
    }

    public function test_invalid_searches_are_refused_with_clear_messages(): void
    {
        $this->fakeSerpApi();
        $this->actingAs($this->staff);

        $this->post('/flight-finder', $this->input(['origin' => 'MA', 'destination' => 'MAD1']))
            ->assertSessionHasErrors(['origin' => 'The origin airport must be a 3-letter IATA airport code.', 'destination']);
        $this->post('/flight-finder', $this->input(['destination' => 'MAD']))
            ->assertSessionHasErrors(['destination' => 'The origin and destination must be different airports.']);
        $this->post('/flight-finder', $this->input(['outbound_dates' => [$this->day(-1)]]))
            ->assertSessionHasErrors(['outbound_dates.0']);
        $this->post('/flight-finder', $this->input(['return_dates' => []]))
            ->assertSessionHasErrors(['return_dates' => 'Pick at least one return date.']);
        $this->post('/flight-finder', $this->input(['include_airlines' => 'IB', 'exclude_airlines' => 'FR']))
            ->assertSessionHasErrors(['exclude_airlines' => 'Use either airlines to include (or an alliance) or airlines to exclude, not both.']);
        $this->post('/flight-finder', $this->input(['adults' => '1', 'infants_lap' => '2']))
            ->assertSessionHasErrors(['infants_lap']);
        $this->post('/flight-finder', $this->input(['adults' => '5', 'children' => '5']))
            ->assertSessionHasErrors(['adults' => 'Passengers in total must be 1 to 9 (now 10).']);
        $this->post('/flight-finder', $this->input(['min_stay' => '3', 'return_dates' => [$this->day(32)]]))
            ->assertSessionHasErrors(['return_dates']);   // no pair fits the stay limits
        $this->post('/flight-finder', $this->input(['nearby' => '1', 'origin_extra' => ['TOJ', 'XRY', 'AGP']]))
            ->assertSessionHasErrors(['origin_extra' => 'Add at most 2 nearby airports per side.']);

        $this->assertSame(0, FlightSearch::where('user_id', $this->staff->id)->count());
    }

    public function test_more_than_200_searches_is_refused(): void
    {
        $this->fakeSerpApi();
        $out = $ret = [];
        for ($d = 30; $d < 45; $d++) {
            $out[] = $this->day($d);
            $ret[] = $this->day($d + 20);
        }

        $response = $this->actingAs($this->staff)->post('/flight-finder', $this->input(['outbound_dates' => $out, 'return_dates' => $ret]));

        $response->assertSessionHasErrors('outbound_dates');
        $this->assertStringContainsString('225 date pairs × 1 airport combination(s) = 225 searches; the limit is 200',
            session('errors')->first('outbound_dates'));
    }

    public function test_multi_city_legs_must_be_in_order(): void
    {
        $this->fakeSerpApi();
        $this->actingAs($this->staff);

        $this->post('/flight-finder', $this->multiCityInput([$this->leg('MAD', 'DXB', [$this->day(30)]), $this->leg('DXB', 'ISB', [$this->day(20)])]))
            ->assertSessionHasErrors(['legs.1.dates']);
        $this->post('/flight-finder', $this->multiCityInput([$this->leg('MAD', 'DXB', [$this->day(30)])]))
            ->assertSessionHasErrors(['legs' => 'A multi-city trip has at least 2 legs.']);
        $this->post('/flight-finder', $this->multiCityInput([$this->leg('MAD', 'DXB', [$this->day(30)]), $this->leg('DXB', 'ISB', [$this->day(45)])], ['leg_max_gap' => '7']))
            ->assertSessionHasErrors(['legs']);   // 15 days apart, at most 7 allowed

        $this->post('/flight-finder', $this->multiCityInput([$this->leg('mad', 'dxb', [$this->day(30)]), $this->leg('DXB', 'ISB', [$this->day(30), $this->day(33)])]))
            ->assertSessionHasNoErrors();
        $search = $this->latestSearch();
        $this->assertSame('multi_city', $search->trip_type);
        $this->assertSame(['MAD', 'DXB'], [$search->params['legs'][0]['origin'], $search->params['legs'][0]['destination']]);
        $this->assertSame('MAD → DXB → ISB · 2 legs (1/2 dates)', $search->summary);
        $this->assertSame(FlightSearch::QUEUED, $search->status);
    }

    // ------------------------------------------------------------------------------------------------ running

    public function test_the_results_page_runs_the_search_at_once_and_shows_cheapest_best_table_and_grid(): void
    {
        $this->fakeTwoOptions([SerpApiKeys::MAIN => 200, SerpApiKeys::BACKUP => 250]);
        $this->actingAs($this->staff)->post('/flight-finder', $this->plainInput());
        $search = $this->latestSearch();
        $this->get(route('flight_finder.status', $search))->assertOk()->assertJson(['status' => 'queued', 'finished' => false]);

        // the page's run request searches now and answers when the search is over
        $this->postJson(route('flight_finder.run', $search))->assertOk()->assertJson(['status' => 'done', 'finished' => true, 'note' => 'Finished']);

        $search->refresh();
        $this->assertSame(FlightSearch::DONE, $search->status);
        $this->assertSame('serpapi', $search->source);
        $this->assertSame(300.0, $search->cheapest_price);
        $this->assertSame(330.0, (float) $search->results['best']['price']);
        $this->assertGreaterThan(0, $search->progress_total);
        $this->assertSame($search->progress_total, $search->progress_done);
        $this->assertNotNull($search->started_at);
        $this->assertTrue(Cache::has(FlightSearch::cacheKey($search->params_hash)));
        $searches = count($this->serpRequests);
        $this->assertSame(2 + 2, $searches);   // 2 date pairs, then the return flights of the cheapest and the best

        // a second run request (another tab, a reload) does not search again
        $this->postJson(route('flight_finder.run', $search))->assertOk()->assertJson(['status' => 'done', 'finished' => true]);
        $this->assertCount($searches, $this->serpRequests);
        $this->get(route('flight_finder.status', $search))->assertJson(['status' => 'done', 'finished' => true]);

        $this->get(route('flight_finder.show', $search))->assertOk()
            ->assertSee('Google Flights prices - re-verify in Amadeus before booking.')
            ->assertSee('Cheapest')->assertSee('Best')
            ->assertSee('EUR 300')->assertSee('EUR 330')
            ->assertSee('Copy for Amadeus')
            ->assertSee('ROUND TRIP MAD-LHR-MAD | ECONOMY | 2 ADT', false)
            ->assertSee('Price grid')
            ->assertSee('later flights for the cheapest and the best option only')
            ->assertSee('Google Flights (SerpApi)')
            ->assertSee('This search used 4 SerpApi searches.')
            ->assertSee('196')     // main key: 200 − 4 left
            ->assertDontSee('Searching Google Flights');
    }

    public function test_a_failed_search_shows_why(): void
    {
        $this->fakeSerpApi([SerpApiKeys::MAIN => 0]);
        $this->actingAs($this->admin)->post('/flight-finder', $this->input());
        $search = $this->latestSearch();

        $this->postJson(route('flight_finder.run', $search))->assertOk()->assertJson(['status' => 'failed', 'finished' => true]);

        $search->refresh();
        $this->assertSame(FlightSearch::FAILED, $search->status);
        $this->assertStringContainsString('No SerpApi key can search now (main key: no searches left this month).', $search->error);
        $this->get(route('flight_finder.show', $search))->assertOk()
            ->assertSee('The search did not finish.')->assertSee('Open Settings')->assertSee('Run again')
            ->assertDontSee('re-verify in Amadeus');   // no prices to re-verify
    }

    public function test_a_search_stopped_by_the_server_or_never_started_is_marked_failed(): void
    {
        $this->fakeSerpApi();
        $this->actingAs($this->staff)->post('/flight-finder', $this->input());
        $running = $this->latestSearch();
        DB::table('flight_searches')->where('id', $running->id)->update(['status' => FlightSearch::RUNNING, 'updated_at' => now()->subMinutes(10)]);
        $this->get('/flight-finder/history')->assertOk()->assertSee('Stopped')->assertDontSee('Running');

        $this->get(route('flight_finder.status', $running))->assertJson(['status' => 'failed', 'finished' => true]);
        $this->assertStringContainsString('The search stopped before it finished', $running->fresh()->error);

        $this->post('/flight-finder', $this->input(['outbound_dates' => [$this->day(40)], 'return_dates' => [$this->day(45)]]));
        $old = $this->latestSearch();
        DB::table('flight_searches')->where('id', $old->id)->update(['created_at' => now()->subHours(2)]);
        $this->get('/flight-finder')->assertOk()->assertSee('Not started')->assertDontSee('Starting</span>', false);

        $this->get(route('flight_finder.show', $old))->assertOk()->assertSee('saved but never started');
        $this->postJson(route('flight_finder.run', $old))->assertJson(['status' => 'failed']);
        $this->assertSame([], $this->serpRequests);
    }

    // ------------------------------------------------------------------------------------------------ reuse

    public function test_an_identical_search_reuses_the_results_of_the_last_hour(): void
    {
        $this->fakeSerpApi();
        $this->actingAs($this->staff)->post('/flight-finder', $this->input());
        $first = $this->latestSearch();

        // a second click before it runs (or while it runs) opens the same search
        $this->post('/flight-finder', $this->input())->assertRedirect(route('flight_finder.show', $first));
        $this->assertSame(1, FlightSearch::where('user_id', $this->staff->id)->count());

        // once it has finished (results cached), the same search is answered from the cache
        $this->postJson(route('flight_finder.run', $first))->assertJson(['status' => 'done']);
        $searches = count($this->serpRequests);

        $this->post('/flight-finder', $this->input());
        $second = $this->latestSearch();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(FlightSearch::DONE, $second->status);
        $this->assertTrue($second->from_cache);
        $this->assertSame($first->fresh()->cheapest_price, $second->cheapest_price);
        $this->assertCount($searches, $this->serpRequests);
        $this->get(route('flight_finder.show', $second))->assertOk()->assertSee('results reused')->assertSee('used no SerpApi search');
    }

    // ------------------------------------------------------------------------------------------------ who sees what

    public function test_staff_see_only_their_own_searches_and_admins_see_all(): void
    {
        $this->fakeSerpApi();
        $this->actingAs($this->staff)->post('/flight-finder', $this->input());
        $mine = $this->latestSearch();

        $this->actingAs($this->otherStaff)->get(route('flight_finder.show', $mine))->assertNotFound();
        $this->actingAs($this->otherStaff)->get(route('flight_finder.status', $mine))->assertNotFound();
        $this->actingAs($this->otherStaff)->postJson(route('flight_finder.run', $mine))->assertNotFound();
        $this->actingAs($this->otherStaff)->post(route('flight_finder.again', $mine))->assertNotFound();
        $this->actingAs($this->otherStaff)->get('/flight-finder/history')->assertOk()
            ->assertDontSee(route('flight_finder.show', $mine), false)->assertSee('You see your own searches');
        $this->assertSame([], $this->serpRequests);

        $this->actingAs($this->staff)->get('/flight-finder/history')->assertOk()->assertSee(route('flight_finder.show', $mine), false);
        $this->actingAs($this->admin)->get(route('flight_finder.show', $mine))->assertOk();
        $this->actingAs($this->admin)->get('/flight-finder/history')->assertOk()
            ->assertSee(route('flight_finder.show', $mine), false)->assertSee('Flight ff-staff');
    }

    // ------------------------------------------------------------------------------------------------ run again

    public function test_run_again_saves_the_same_search_or_sends_old_dates_back_to_the_form(): void
    {
        $this->fakeSerpApi();
        $this->actingAs($this->staff)->post('/flight-finder', $this->input());
        $search = $this->latestSearch();
        $search->forceFill(['status' => FlightSearch::FAILED, 'finished_at' => now()])->save();

        $this->post(route('flight_finder.again', $search));
        $again = $this->latestSearch();
        $this->assertNotSame($search->id, $again->id);
        $this->assertSame($search->params_hash, $again->params_hash);
        $this->assertSame(FlightSearch::QUEUED, $again->status);

        // a saved search whose dates are now in the past
        $old = FlightSearch::create([
            'user_id' => $this->staff->id, 'trip_type' => 'one_way', 'summary' => 'MAD → LHR · 1 out',
            'params' => $this->searchParams(['trip_type' => 'one_way', 'outbound_dates' => [$this->day(-3)]]),
            'params_hash' => str_repeat('a', 40), 'status' => FlightSearch::DONE,
        ]);
        $this->post(route('flight_finder.again', $old))
            ->assertRedirect(route('flight_finder.create', ['from' => $old->id]))
            ->assertSessionHas('again_failed')
            ->assertSessionHasErrors('outbound_dates.0');
        $this->get(route('flight_finder.create', ['from' => $old->id]))->assertOk()->assertSee('can’t run again as it was');
        $this->assertSame($old->id, $this->latestSearch()->id);   // no new search was saved
    }

    // ------------------------------------------------------------------------------------------------ SerpApi keys

    public function test_the_searches_left_for_the_form_are_counts_only(): void
    {
        $this->actingAs($this->staff)->getJson('/flight-finder/quota')->assertOk()->assertExactJson(['configured' => false, 'keys' => []]);

        $this->fakeSerpApi([SerpApiKeys::MAIN => 120, SerpApiKeys::BACKUP => ['left' => 250, 'hour_left' => 40]]);
        $response = $this->getJson('/flight-finder/quota')->assertOk()->assertJson(['configured' => true, 'keys' => [
            ['name' => 'main', 'label' => 'Main key', 'ok' => true, 'searches_left' => 120, 'per_month' => 250, 'hour_left' => null],
            ['name' => 'backup', 'label' => 'Backup key', 'ok' => true, 'searches_left' => 250, 'hour_left' => 40, 'per_hour' => 50],
        ]]);
        $this->assertStringNotContainsString($this->serpKeys[SerpApiKeys::MAIN], $response->getContent());
        $this->assertStringNotContainsString('owner@example.test', $response->getContent());
        $this->assertStringNotContainsString('must-never-be-kept', $response->getContent());
    }

    public function test_only_admins_and_the_super_admin_open_the_settings(): void
    {
        $super = $this->user('ff-super', Access::SUPER_ADMIN);

        $this->get('/flight-finder/settings')->assertRedirect('/login');
        $this->actingAs($this->staff)->get('/flight-finder/settings')->assertRedirect('/daily_report');
        $this->actingAs($this->staff)->post('/flight-finder/settings', ['main_key' => str_repeat('a', 64)])->assertRedirect('/daily_report');
        $this->actingAs($this->staff)->getJson('/flight-finder/settings/check')->assertForbidden();
        $this->assertNull(app(SerpApiKeys::class)->get(SerpApiKeys::MAIN));

        foreach ([$this->admin, $super] as $user) {
            $this->actingAs($user)->get('/flight-finder/settings')->assertOk()
                ->assertSee('Flight Finder settings')->assertSee('Main key')->assertSee('Backup key')->assertSee('not set');
        }
    }

    public function test_keys_are_saved_encrypted_checked_and_never_shown_again(): void
    {
        $main = 'a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b6c7d8e9f0main';
        $backup = 'f0e9d8c7b6a5f4e3d2c1b0a9f8e7d6c5b4a3f2e1d0c9b8a7f6e5d4c3b2a1back';
        $this->freshHttp();
        Http::fake(function (Request $request) use ($main) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query['api_key'] === $main
                ? Http::response(['plan_name' => 'Free Plan', 'searches_per_month' => 250, 'this_month_usage' => 10, 'total_searches_left' => 240])
                : Http::response(['error' => 'Invalid API key.'], 401);
        });
        $this->actingAs($this->admin);

        $this->post('/flight-finder/settings', ['main_key' => " {$main} ", 'backup_key' => $backup])
            ->assertRedirect(route('flight_finder.settings'))->assertSessionHasNoErrors();
        AppSetting::flushCache();

        // stored encrypted (APP_KEY), readable by the app
        $stored = DB::table('app_settings')->where('key', SerpApiKeys::SETTINGS[SerpApiKeys::MAIN])->value('value');
        $this->assertStringNotContainsString($main, $stored);
        $this->assertSame($main, Crypt::decryptString($stored));
        $this->assertSame([SerpApiKeys::MAIN => $main, SerpApiKeys::BACKUP => $backup], app(SerpApiKeys::class)->all());

        // the page shows the last 4 characters only; the check shows the counts only
        $this->get('/flight-finder/settings')->assertOk()
            ->assertSee('ends in main')->assertSee('ends in back')
            ->assertDontSee($main)->assertDontSee($backup);
        $check = $this->getJson('/flight-finder/settings/check')->assertOk()
            ->assertJson(['keys' => ['main' => ['ok' => true, 'searches_left' => 240, 'per_month' => 250, 'used' => 10], 'backup' => ['ok' => false, 'invalid' => true]]]);
        $this->assertStringNotContainsString($main, $check->getContent());

        // empty fields keep the saved keys; the remove box removes one; the same key twice is refused
        $this->post('/flight-finder/settings', ['main_key' => '', 'backup_key' => ''])->assertSessionHasNoErrors();
        AppSetting::flushCache();
        $this->assertSame([SerpApiKeys::MAIN => $main, SerpApiKeys::BACKUP => $backup], app(SerpApiKeys::class)->all());

        $this->post('/flight-finder/settings', ['remove_backup' => '1'])->assertSessionHasNoErrors();
        AppSetting::flushCache();
        $this->assertSame([SerpApiKeys::MAIN => $main], app(SerpApiKeys::class)->all());

        $this->post('/flight-finder/settings', ['backup_key' => $main])
            ->assertSessionHasErrors(['backup_key' => 'The backup key is the same as the main key: use the key of a second SerpApi account.']);
        $this->post('/flight-finder/settings', ['main_key' => 'not a key'])->assertSessionHasErrors('main_key');
        AppSetting::flushCache();
        $this->assertSame([SerpApiKeys::MAIN => $main], app(SerpApiKeys::class)->all());
    }

    public function test_a_search_uses_the_keys_saved_in_the_settings(): void
    {
        $main = str_repeat('m', 60) . 'KEY1';
        SerpApiKeys::save(SerpApiKeys::MAIN, $main);
        AppSetting::flushCache();
        $used = [];
        $this->freshHttp();
        Http::fake(function (Request $request) use (&$used) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $used[] = $query['api_key'];

            return Http::response(['plan_name' => 'Free Plan', 'searches_per_month' => 250, 'this_month_usage' => 0, 'total_searches_left' => 250]);
        });

        $this->actingAs($this->staff)->get('/flight-finder')->assertOk()->assertDontSee('No SerpApi key is set up yet');
        $this->getJson('/flight-finder/quota')->assertJson(['configured' => true, 'keys' => [['name' => 'main', 'searches_left' => 250]]]);
        $this->assertSame([$main], array_values(array_unique($used)));
    }
}
