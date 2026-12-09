<?php

namespace Tests\Feature\Pnr;

use App\Models\DailySaleTicket;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * PNR Tracker, "✅ Ticketed this month" card: it opens the Ticketed tab with only the tickets issued this month
 * (Madrid), and its number matches that list. Bookings issued before the "ticketed on" date existed count by
 * their booking date. Runs against the local database inside a transaction that is rolled back after each test.
 */
class TicketedThisMonthTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $staff;
    private $colleague;
    private $monthStart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->staff = $this->user('month-staff');
        $this->colleague = $this->user('month-colleague');
        $this->monthStart = Carbon::now('Europe/Madrid')->startOfMonth();
    }

    private function user(string $name): User
    {
        $user = User::create([
            'firstName' => 'Month', 'lastName' => 'Tester', 'email' => $name . '@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $user->assignRole('Staff');

        return $user;
    }

    private function booking(string $pnr, string $status, ?Carbon $ticketedAt, Carbon $date, ?User $user = null): DailySaleTicket
    {
        $ticket = DailySaleTicket::create([
            'date' => $date->toDateString(), 'pnr' => $pnr, 'system' => 'Amadeus', 'pax_name' => 'PAX/' . $pnr,
            'time_limit' => $date->copy()->addDay(), 'status' => $status, 'user_id' => ($user ?: $this->staff)->id,
            'sale_price' => 500, 'payment' => 500, 'pendings' => 0, 'issued_price' => 450, 'type' => 'cash',
        ]);
        $ticket->ticketed_at = $ticketedAt ? $ticketedAt->copy()->timezone('UTC') : null;
        $ticket->save();

        return $ticket;
    }

    private function seedMonth(): void
    {
        $lastMonth = $this->monthStart->copy()->subDays(3);
        $this->booking('TMNOW1', 'issue', Carbon::now(), Carbon::now('Europe/Madrid'));
        $this->booking('TMRISU', 'reissue', $this->monthStart->copy()->addMinutes(5), $lastMonth); // booked last month, reissued this month
        $this->booking('TMOLD1', 'issue', null, $this->monthStart->copy());                         // before "ticketed on" existed
        $this->booking('TMLAST', 'issue', $lastMonth, $lastMonth);                                  // last month
        $this->booking('TMOLD2', 'issue', null, $lastMonth);
        $this->booking('TMOPEN', 'booked', null, Carbon::now('Europe/Madrid'));                    // still Reserved
        $this->booking('TMVOID', 'void', Carbon::now(), Carbon::now('Europe/Madrid'));             // voided
        $this->booking('TMCOLL', 'issue', Carbon::now(), Carbon::now('Europe/Madrid'), $this->colleague); // a colleague's
    }

    public function test_card_opens_the_tickets_issued_this_month(): void
    {
        $this->seedMonth();
        $url = route('pnr.index', ['tab' => 'ticketed', 'period' => 'month']);

        $this->actingAs($this->staff)->get(route('pnr.index'))
            ->assertOk()
            ->assertSee('href="' . e($url) . '"', false)
            ->assertSeeInOrder(['<div class="n">3</div>', 'Ticketed this month'], false);

        $this->actingAs($this->staff)->get($url)
            ->assertOk()
            ->assertSee('Showing only the tickets issued in')
            ->assertSee($this->monthStart->format('F Y'))
            ->assertSee('TMNOW1')->assertSee('TMRISU')->assertSee('TMOLD1')
            ->assertDontSee('TMLAST')->assertDontSee('TMOLD2')->assertDontSee('TMOPEN')->assertDontSee('TMVOID')
            ->assertDontSee('TMCOLL');
    }

    public function test_ticketed_tab_without_the_card_still_shows_every_ticket(): void
    {
        $this->seedMonth();

        $this->actingAs($this->staff)->get(route('pnr.index', ['tab' => 'ticketed']))
            ->assertOk()
            ->assertDontSee('Showing only the tickets issued in')
            ->assertSee('TMNOW1')->assertSee('TMRISU')->assertSee('TMOLD1')->assertSee('TMLAST')->assertSee('TMOLD2')
            ->assertDontSee('TMOPEN')->assertDontSee('TMCOLL');
    }

    public function test_search_keeps_the_month_filter(): void
    {
        $this->seedMonth();

        $this->actingAs($this->staff)->get(route('pnr.index', ['tab' => 'ticketed', 'period' => 'month', 'q' => 'TM']))
            ->assertOk()
            ->assertSee('name="period" value="month"', false)
            ->assertSee('TMNOW1')->assertDontSee('TMLAST');
    }

    public function test_empty_month(): void
    {
        $this->actingAs($this->staff)->get(route('pnr.index', ['tab' => 'ticketed', 'period' => 'month']))
            ->assertOk()
            ->assertSee('No tickets issued in ' . $this->monthStart->format('F Y') . ' yet.');
    }
}
