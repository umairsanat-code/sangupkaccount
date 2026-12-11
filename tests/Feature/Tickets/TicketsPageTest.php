<?php

namespace Tests\Feature\Tickets;

use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketReport;
use App\Support\Access;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\DefaultRolePermissions;
use Tests\Concerns\TicketFixtures;
use Tests\TestCase;

/**
 * The Tickets page: tickets by agent and issue date (last 7 days, month, weeks 1–7 / 8–15 / 16–23 / 24–end,
 * custom dates, all), both prices and the totals, plus the older filters.
 * The test tickets are issued in 2031, after the local data, and belong to test agents, so the real tickets
 * never mix in. Runs inside a transaction that is rolled back after each test.
 */
class TicketsPageTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions, TicketFixtures;

    private const TODAY = '2031-03-20';

    private $admin;
    private $ali;
    private $bilal;
    private $airline;
    private $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->admin = $this->user('tickets-page-admin@sangu.test', Access::ADMIN);
        $this->ali = $this->makeAgent('Agent Ali Test');
        $this->bilal = $this->makeAgent('Agent Bilal Test');
        $this->airline = $this->makeAirline();
        $this->customer = $this->makeCustomer('Report Customer Test');
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 12:00', 'Europe/Madrid'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $email, string $role): User
    {
        $user = User::create([
            'firstName' => 'Tickets', 'lastName' => 'Tester', 'email' => $email,
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function ticket($agent, string $issueDate, float $issue, float $sale, array $ticket = []): Ticket
    {
        return $this->makeTicket($ticket + [
            'customer_id' => $this->customer->id, 'airline_id' => $this->airline->id, 'agent_id' => $agent->id,
            'purchase_price' => $issue,
        ], ['sale_price' => $sale, 'sale_date' => $issueDate]);
    }

    private function report(array $query): TicketReport
    {
        return TicketReport::fromRequest(Request::create('/tickets', 'GET', $query), Carbon::parse(self::TODAY, 'Europe/Madrid'));
    }

    private function numbers(TicketReport $report): array
    {
        return $report->rows()->pluck('ticket_number')->all();
    }

    public function test_the_week_month_and_custom_periods(): void
    {
        $today = Carbon::parse(self::TODAY, 'Europe/Madrid');
        $range = function (?string $key, ?string $month = null, ?string $from = null, ?string $to = null) use ($today) {
            $period = TicketReport::resolvePeriod($key, $month, $from, $to, $today);

            return [$period['key'], $period['from'], $period['to']];
        };

        $this->assertSame(['last7', '2031-03-14', '2031-03-20'], $range(null));        // the default: the last 7 days
        $this->assertSame(['last7', '2031-03-14', '2031-03-20'], $range('nonsense'));
        $this->assertSame(['month', '2031-03-01', '2031-03-31'], $range('month'));    // this month
        $this->assertSame(['month', '2031-03-01', '2031-03-31'], $range('month', '2031-13'));
        $this->assertSame(['w1', '2031-02-01', '2031-02-07'], $range('w1', '2031-02'));
        $this->assertSame(['w2', '2031-02-08', '2031-02-15'], $range('w2', '2031-02'));
        $this->assertSame(['w3', '2031-02-16', '2031-02-23'], $range('w3', '2031-02'));
        $this->assertSame(['w4', '2031-02-24', '2031-02-28'], $range('w4', '2031-02'));  // to the month's end
        $this->assertSame(['w4', '2032-02-24', '2032-02-29'], $range('w4', '2032-02'));
        $this->assertSame(['w4', '2031-03-24', '2031-03-31'], $range('w4', '2031-03'));
        $this->assertSame(['all', null, null], $range('all'));
        $this->assertSame(['custom', '2031-03-01', '2031-03-10'], $range('w2', null, '2031-03-10', '2031-03-01')); // dates win, in order
        $this->assertSame(['custom', '2031-03-05', null], $range(null, null, '2031-03-05'));
        $this->assertSame(['last7', '2031-03-14', '2031-03-20'], $range('custom'));     // custom without dates

        $this->assertSame('8–15 Feb 2031', TicketReport::resolvePeriod('w2', '2031-02', null, null, $today)['label']);
        $this->assertSame(['last7' => 'Last 7 days', 'month' => 'Whole Feb', 'w1' => '1–7', 'w2' => '8–15', 'w3' => '16–23', 'w4' => '24–28', 'all' => 'All dates'],
            $this->report(['period' => 'w1', 'month' => '2031-02'])->periodButtons());
    }

    public function test_tickets_and_totals_by_agent_period_and_status(): void
    {
        $a1 = $this->ticket($this->ali, '2031-03-02', 500, 600);
        $a2 = $this->ticket($this->ali, '2031-03-10', 400, 450);
        $a3 = $this->ticket($this->ali, '2031-03-18', 300, 280);
        $a4 = $this->ticket($this->ali, '2031-03-19', 1000, 1100, ['refund_status' => 'Refunded']);
        $this->ticket($this->bilal, '2031-03-09', 200, 260);
        $b2 = $this->ticket($this->bilal, '2031-03-25', 150, 150, ['status' => 'Cancelled']);

        // Ali, whole March: latest issue date first, refunded left out (as on the agent statement)
        $march = $this->report(['agent' => $this->ali->id, 'period' => 'month', 'month' => '2031-03']);
        $this->assertSame([$a3->ticket_number, $a2->ticket_number, $a1->ticket_number], $this->numbers($march));
        $this->assertEquals(['count' => 3, 'issue' => 1200, 'sale' => 1330, 'earned' => 130], $march->totals());
        $this->assertEquals(-20, $march->rows()->first()->earned);

        $week2 = $this->report(['agent' => $this->ali->id, 'period' => 'w2', 'month' => '2031-03']);
        $this->assertSame([$a2->ticket_number], $this->numbers($week2));

        // status filter
        $this->assertSame([$a4->ticket_number], $this->numbers($this->report(['agent' => $this->ali->id, 'period' => 'month', 'month' => '2031-03', 'status' => 'refunded'])));
        $this->assertCount(4, $this->report(['agent' => $this->ali->id, 'period' => 'month', 'month' => '2031-03', 'status' => 'all'])->rows());
        $this->assertSame([$b2->ticket_number], $this->numbers($this->report(['agent' => $this->bilal->id, 'period' => 'w4', 'month' => '2031-03'])));
        $this->assertSame([$b2->ticket_number], $this->numbers($this->report(['agent' => $this->bilal->id, 'period' => 'w4', 'month' => '2031-03', 'status' => 'cancelled'])));
        $this->assertCount(0, $this->report(['agent' => $this->bilal->id, 'period' => 'w4', 'month' => '2031-03', 'status' => 'booked'])->rows());

        // agent buttons: each agent's tickets and what we owe, in the chosen period, whichever agent is chosen
        $agents = $week2->agents()->keyBy('id');
        $this->assertEquals([1, 400], [$agents[$this->ali->id]->tickets, $agents[$this->ali->id]->issue]);
        $this->assertEquals([1, 200], [$agents[$this->bilal->id]->tickets, $agents[$this->bilal->id]->issue]);
        $this->assertEquals([2, 600], [$week2->allAgents()->tickets, $week2->allAgents()->issue]);
    }

    public function test_tickets_without_an_agent_have_their_own_choice(): void
    {
        $this->ticket($this->ali, '2031-03-10', 400, 450);
        $none = $this->makeTicket([
            'customer_id' => $this->customer->id, 'airline_id' => $this->airline->id, 'agent_id' => null, 'purchase_price' => 50,
        ], ['sale_price' => 70, 'sale_date' => '2031-03-11', 'agent_id' => 0]);

        // they count under "All agents" and under "No agent", so the buttons add up to the total
        $week = $this->report(['period' => 'w2', 'month' => '2031-03']);
        $this->assertEquals([1, 50], [$week->noAgent()->tickets, $week->noAgent()->issue]);
        $this->assertEquals([2, 450], [$week->allAgents()->tickets, $week->allAgents()->issue]);

        $chosen = $this->report(['agent' => 0, 'period' => 'w2', 'month' => '2031-03']);
        $this->assertSame([$none->ticket_number], $this->numbers($chosen));
        $this->assertSame('No agent', $chosen->agentName());
        $this->assertNull($this->report(['period' => 'w1', 'month' => '2031-03'])->noAgent()); // none that week: no button

        $this->actingAs($this->admin)->get('/tickets?agent=0&period=w2&month=2031-03')->assertOk()
            ->assertSee('No agent · 8–15 Mar 2031', false)
            ->assertSee('<option value="0" selected', false)
            ->assertSee('No agent — 1 ticket, €50.00 owed', false)
            ->assertSee($none->ticket_number);
    }

    public function test_the_earlier_filters_still_work(): void
    {
        $other = $this->makeAirline('Other Test Air');
        $mad = $this->ticket($this->ali, '2031-03-03', 100, 120, [
            'departure_city' => 'MAD', 'flight_date' => '2031-04-10', 'ticket_number' => 'OLDF-111-' . uniqid(),
        ]);
        $bcn = $this->ticket($this->ali, '2031-03-03', 100, 120, [
            'departure_city' => 'BCN', 'flight_date' => '2031-05-01', 'airline_id' => $other->id, 'ticket_number' => 'OLDF-222-' . uniqid(),
        ]);
        $find = function (array $filters) {
            return $this->numbers($this->report($filters + ['agent' => $this->ali->id, 'period' => 'all']));
        };

        $this->assertSame([$mad->ticket_number], $find(['departure_city' => 'mad']));
        $this->assertSame([$mad->ticket_number], $find(['flight_from' => '2031-04-01', 'flight_to' => '2031-04-30']));
        $this->assertSame([$bcn->ticket_number], $find(['flight_from' => '2031-04-15']));
        $this->assertSame([$bcn->ticket_number], $find(['airline_id' => $other->id]));
        $this->assertSame([$bcn->ticket_number], $find(['ticket_number' => 'OLDF-222']));
    }

    public function test_the_page_opens_on_the_last_7_days_or_else_the_latest_7_days_with_tickets(): void
    {
        $early = $this->ticket($this->ali, '2031-03-05', 100, 130);
        $late = $this->ticket($this->ali, '2031-03-10', 100, 130);
        $future = $this->ticket($this->ali, '2031-03-28', 100, 130); // issue date after today: not "the latest"
        $bilal = $this->ticket($this->bilal, '2031-03-19', 100, 130);

        // nothing for Ali in 14–20 Mar: the 7 days up to his latest issue date (4–10 Mar)
        $this->actingAs($this->admin)->get('/tickets?agent=' . $this->ali->id)->assertOk()
            ->assertSee('No tickets were issued in the last 7 days', false)
            ->assertSee('4 Mar – 10 Mar 2031', false)
            ->assertSeeInOrder([$late->ticket_number, $early->ticket_number])
            ->assertDontSee($future->ticket_number)
            ->assertDontSee($bilal->ticket_number);

        // chosen on purpose: the last 7 days stay empty
        $this->actingAs($this->admin)->get('/tickets?period=last7&agent=' . $this->ali->id)->assertOk()
            ->assertDontSee('No tickets were issued in the last 7 days', false)
            ->assertDontSee($late->ticket_number);

        // tickets in the last 7 days: just those
        $this->actingAs($this->admin)->get('/tickets?agent=' . $this->bilal->id)->assertOk()
            ->assertDontSee('No tickets were issued in the last 7 days', false)
            ->assertSee($bilal->ticket_number)
            ->assertSee('Last 7 days (14 Mar – 20 Mar 2031)', false);
    }

    public function test_the_page_shows_both_prices_the_totals_and_the_agent_picker(): void
    {
        $a1 = $this->ticket($this->ali, '2031-03-02', 500, 600);
        $a3 = $this->ticket($this->ali, '2031-03-18', 300, 280);
        $this->ticket($this->bilal, '2031-03-09', 200, 260);

        $page = $this->actingAs($this->admin)->get('/tickets?period=month&month=2031-03&agent=' . $this->ali->id)->assertOk();
        // the agent dropdown: every agent with its tickets and what we owe in the period, the chosen one selected
        $page->assertSee('<select id="tkAgent"', false)
            ->assertSee('<option value="' . $this->ali->id . '" selected', false)
            ->assertSee('All agents — 3 tickets, €1,000.00 owed', false)
            ->assertSee('Agent Ali Test — 2 tickets, €800.00 owed', false)
            ->assertSee('Agent Bilal Test — 1 ticket, €200.00 owed', false)
            ->assertDontSee('class="tk-chip active">Agent', false)
            ->assertSee('Agent Ali Test · March 2031', false)
            ->assertSeeInOrder(['18 Mar 2031', $a3->ticket_number, '€300.00', '€280.00', '−€20.00', '02 Mar 2031', $a1->ticket_number, '€500.00', '€600.00', '€100.00'], false)
            ->assertSeeInOrder(['tkFootCount', '2 tickets', '€800.00', '€880.00', '€80.00'], false)
            ->assertSee(route('tickets-detail', $this->customer->id), false)
            ->assertSee(route('tickets.index', ['agent' => $this->bilal->id, 'period' => 'month', 'month' => '2031-03'])) // (escaped: &amp;)
            ->assertSee('<th class="num col-earned">Earned</th>', false)
            ->assertSee('pageLength: 100,', false); // 100 tickets a page to start with
    }

    public function test_roles_without_finance_view_do_not_see_what_was_earned(): void
    {
        Role::findByName(Access::STAFF, 'web')->givePermissionTo('module.tickets');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $staff = $this->user('tickets-page-staff@sangu.test', Access::STAFF);
        $this->ticket($this->ali, '2031-03-18', 300, 280);

        $this->actingAs($staff)->get('/tickets?period=month&month=2031-03&agent=' . $this->ali->id)->assertOk()
            ->assertSee('€300.00')->assertSee('€280.00')
            ->assertDontSee('<th class="num col-earned">', false)
            ->assertDontSee('Earned (sale', false)
            ->assertDontSee('−€20.00', false);
    }

    public function test_the_buttons_keep_the_other_filters(): void
    {
        $query = function (string $url) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

            return $params;
        };
        $custom = $this->report(['agent' => $this->ali->id, 'from' => '2031-03-01', 'to' => '2031-03-05', 'airline_id' => $this->airline->id]);

        // another agent: same dates and filters
        $this->assertEquals(
            ['agent' => $this->bilal->id, 'period' => 'custom', 'from' => '2031-03-01', 'to' => '2031-03-05', 'month' => null, 'airline_id' => $this->airline->id],
            $query($custom->url(['agent' => $this->bilal->id])) + ['month' => null]
        );
        // a week button replaces the custom dates
        $this->assertEquals(
            ['agent' => $this->ali->id, 'period' => 'w2', 'month' => '2031-03', 'airline_id' => $this->airline->id],
            $query($custom->url(['period' => 'w2', 'month' => '2031-03']))
        );
        // another month keeps the chosen week
        $week3 = $this->report(['period' => 'w3', 'month' => '2031-03']);
        $this->assertEquals(['period' => 'w3', 'month' => '2031-02'], $query($week3->monthUrl(Carbon::parse('2031-02-01'))));
    }
}
