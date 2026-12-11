<?php

namespace Tests\Feature\Pnr;

use App\Models\DailySaleTicket;
use App\Models\User;
use App\Services\Pnr\PnrTracker;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * PNR Tracker and Daily Cash Book: staff see and change only the bookings they added, admins see all of them.
 * The booking forms (PNR Tracker pop-up, Daily Cash Book) have no vendor field.
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class StaffVisibilityTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $ali;
    private $sara;
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->ali = $this->user('ali', 'Staff');
        $this->sara = $this->user('sara', 'Staff');
        $this->admin = $this->user('boss', 'Admin');
    }

    private function user(string $name, string $role): User
    {
        $user = User::create([
            'firstName' => ucfirst($name), 'lastName' => 'Tester', 'email' => $name . '-visibility@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function ttl(int $hoursLeft): string
    {
        return Carbon::now('Europe/Madrid')->addHours($hoursLeft)->format('d/m/Y H:i');
    }

    private function addPnr(User $user, string $pnr, int $hoursLeft = 72, array $extra = []): DailySaleTicket
    {
        $this->actingAs($user)->postJson(route('pnr.store'), $extra + [
            'pnr' => $pnr, 'pax_name' => 'PAX/' . $pnr, 'ttl' => $this->ttl($hoursLeft),
            'route' => 'BCN ISB', 'travel_date' => Carbon::now('Europe/Madrid')->addDays(30)->toDateString(),
        ])->assertOk();
        // the "PNR … added." toast is flashed to the session, which all requests of a test share
        $this->flushSession();

        return DailySaleTicket::where('pnr', $pnr)->firstOrFail();
    }

    public function test_staff_see_only_their_own_pnrs_and_admins_see_all(): void
    {
        $this->addPnr($this->ali, 'VISALI1');
        $this->addPnr($this->sara, 'VISSARA1');

        foreach (['open', 'all'] as $tab) {
            $this->actingAs($this->ali)->get(route('pnr.index', ['tab' => $tab]))
                ->assertOk()->assertSee('VISALI1')->assertDontSee('VISSARA1');
            $this->actingAs($this->sara)->get(route('pnr.index', ['tab' => $tab]))
                ->assertOk()->assertSee('VISSARA1')->assertDontSee('VISALI1');
            $this->actingAs($this->admin)->get(route('pnr.index', ['tab' => $tab]))
                ->assertOk()->assertSee('VISALI1')->assertSee('VISSARA1');
        }

        // searching for a colleague's PNR finds nothing
        $this->actingAs($this->ali)->get(route('pnr.index', ['tab' => 'all', 'q' => 'VISSARA1']))
            ->assertOk()->assertDontSee('PAX/VISSARA1')->assertSee('Nothing found');
    }

    public function test_cards_count_only_the_users_own_pnrs(): void
    {
        $this->addPnr($this->ali, 'VISALI1');
        $this->addPnr($this->sara, 'VISSARA1');
        $this->addPnr($this->sara, 'VISSARA2');

        $this->actingAs($this->ali)->get(route('pnr.index'))->assertViewHas('openTotal', 1);
        $this->actingAs($this->sara)->get(route('pnr.index'))->assertViewHas('openTotal', 2);
        $this->actingAs($this->admin)->get(route('pnr.index'))->assertViewHas('openTotal', DailySaleTicket::open()->count());
    }

    public function test_red_badge_counts_only_the_users_own_urgent_pnrs(): void
    {
        $this->addPnr($this->sara, 'VISSARA1', 2); // 2 hours left: urgent

        $this->actingAs($this->ali)->get(route('pnr.index'))->assertDontSee('PNR(s) need ticketing now');
        $this->actingAs($this->sara)->get(route('pnr.index'))->assertSee('1 PNR(s) need ticketing now');

        $allUrgent = DailySaleTicket::open()
            ->where('time_limit', '<=', Carbon::now()->addMinutes((int) round(PnrTracker::thresholds()[PnrTracker::URGENT] * 60)))
            ->count();
        $this->actingAs($this->admin)->get(route('pnr.index'))->assertSee($allUrgent . ' PNR(s) need ticketing now');
    }

    public function test_staff_cannot_open_or_change_a_colleagues_pnr(): void
    {
        $ticket = $this->addPnr($this->sara, 'VISSARA1');
        $newTtl = $this->ttl(120);

        $this->actingAs($this->ali)->getJson(route('pnr.show', $ticket))->assertNotFound();
        $this->actingAs($this->ali)->putJson(route('pnr.update', $ticket), ['pnr' => 'VISSARA1', 'pax_name' => 'CHANGED', 'ttl' => $newTtl])->assertNotFound();
        $this->actingAs($this->ali)->postJson(route('pnr.status', $ticket), ['status' => 'cancel'])->assertNotFound();
        $this->actingAs($this->ali)->postJson(route('pnr.ttl', $ticket), ['ttl' => $newTtl])->assertNotFound();
        $this->actingAs($this->ali)->postJson(route('pnr.payment', $ticket), ['amount' => 10, 'payment_type' => 'cash'])->assertNotFound();

        $fresh = $ticket->fresh();
        $this->assertSame('PAX/VISSARA1', $fresh->pax_name);
        $this->assertSame('booked', $fresh->status);
        $this->assertSame($ticket->time_limit->format('Y-m-d H:i'), $fresh->time_limit->format('Y-m-d H:i'));
        $this->assertSame(0, $fresh->payments()->count());

        // the staff member who added it, and admins, can
        $this->actingAs($this->sara)->getJson(route('pnr.show', $ticket))->assertOk()->assertJson(['pnr' => 'VISSARA1']);
        $this->actingAs($this->admin)->postJson(route('pnr.status', $ticket), ['status' => 'cancel'])->assertOk();
        $this->assertSame('cancel', $ticket->fresh()->status);
    }

    public function test_staff_cannot_open_or_change_a_colleagues_cash_book_ticket(): void
    {
        $ticket = $this->addPnr($this->sara, 'VISSARA1', 72, ['sale_price' => 500, 'received' => 100, 'payment_type' => 'cash']);
        $today = Carbon::now('Europe/Madrid')->toDateString();
        $form = [
            'date' => $today, 'pnr' => 'VISSARA1', 'system' => 'Amadeus', 'pax_name' => 'CHANGED', 'sale_price' => 1,
            'payment' => 1, 'payment_stage' => 'first', 'type' => 'cash', 'time_limit' => $this->ttl(120), 'remarks' => 'x',
        ];

        // typing the ticket's address or id: "not found" for a colleague
        $this->actingAs($this->ali)->get(route('daily_report.show', $ticket->id))->assertNotFound();
        $this->actingAs($this->ali)->get(route('daily_report.edit', $ticket->id))->assertNotFound();
        $this->actingAs($this->ali)->put(route('daily_report.update', $ticket->id), $form)->assertNotFound();
        $this->actingAs($this->ali)->postJson(route('daily_report.update_status'), ['id' => $ticket->id, 'status' => 'cancel'])->assertNotFound();
        $this->actingAs($this->ali)->postJson(route('ticket.payment.store'), [
            'ticket_id' => $ticket->id, 'amount' => 50, 'payment_date' => $today, 'payment_method' => 'Cash',
        ])->assertNotFound();
        $this->actingAs($this->ali)->postJson(route('ticket.payment.store'), ['ticket_id' => [$ticket->id], 'amount' => 50])->assertNotFound();
        $this->actingAs($this->ali)->delete(route('daily_report.destroy', $ticket->id))->assertNotFound();
        // Details and Payment history are Cash Book screens too: a colleague's ticket is "not found"
        $this->actingAs($this->ali)->getJson(route('ticket.details', $ticket->id))->assertNotFound();
        $this->actingAs($this->ali)->get(route('ticket.payment.history', $ticket->id))->assertNotFound();

        $fresh = $ticket->fresh();
        $this->assertNotNull($fresh, 'the ticket was deleted');
        $this->assertSame('PAX/VISSARA1', $fresh->pax_name);
        $this->assertSame('booked', $fresh->status);
        $this->assertSame(1, $fresh->payments()->count());
        $this->assertSame(400.0, (float) $fresh->pendings);

        // the staff member who added it, and admins, can
        $this->actingAs($this->sara)->get(route('daily_report.edit', $ticket->id))->assertOk()->assertSee('VISSARA1');
        $this->actingAs($this->sara)->get(route('daily_report.show', $ticket->id))->assertOk()->assertSee('VISSARA1');
        $this->actingAs($this->sara)->getJson(route('ticket.details', $ticket->id))->assertOk()->assertJsonFragment(['pnr' => 'VISSARA1']);
        $this->actingAs($this->sara)->get(route('ticket.payment.history', $ticket->id))->assertOk();
        $this->actingAs($this->sara)->postJson(route('ticket.payment.store'), [
            'ticket_id' => $ticket->id, 'amount' => 50, 'payment_date' => $today, 'payment_method' => 'Cash',
        ])->assertOk();
        $this->assertSame(350.0, (float) $ticket->fresh()->pendings);
        $this->actingAs($this->admin)->get(route('daily_report.edit', $ticket->id))->assertOk();
        $this->actingAs($this->admin)->getJson(route('ticket.details', $ticket->id))->assertOk()->assertJsonFragment(['pnr' => 'VISSARA1']);
        $this->actingAs($this->admin)->postJson(route('daily_report.update_status'), ['id' => $ticket->id, 'status' => 'cancel'])->assertOk();
        $this->assertSame('cancel', $ticket->fresh()->status);
    }

    public function test_booking_forms_have_no_vendor_field(): void
    {
        $ticket = $this->addPnr($this->ali, 'VISALI1', 72, ['agent_id' => DB::table('agents')->value('id')]);

        // a vendor sent anyway is not saved
        $this->assertNull(DB::table('daily_sale_tickets')->where('id', $ticket->id)->value('agent_id'));
        $this->assertArrayNotHasKey('agent_id', $this->actingAs($this->ali)->getJson(route('pnr.show', $ticket))->json());

        foreach ([$this->ali, $this->admin] as $user) {
            foreach ([route('pnr.index'), route('daily_report.create'), route('daily_report.edit', $ticket->id)] as $url) {
                $this->actingAs($user)->get($url)->assertOk()
                    ->assertDontSee('name="agent_id"', false)
                    ->assertDontSee('Vendor</label>', false);
            }
        }
    }
}
