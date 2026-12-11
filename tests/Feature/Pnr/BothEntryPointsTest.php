<?php

namespace Tests\Feature\Pnr;

use App\Models\Airline;
use App\Models\DailySaleTicket;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * A booking created in the Daily Cash Book or in the PNR Tracker is the same record on both pages.
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class BothEntryPointsTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $staff;
    private $ttl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->staff = User::create([
            'firstName' => 'Entry', 'lastName' => 'Tester', 'email' => 'entry-tester@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $this->staff->assignRole('Staff');
        $this->ttl = Carbon::now('Europe/Madrid')->addDays(3)->setTime(17, 0);
    }

    private function cashBookForm(array $overrides = []): array
    {
        return $overrides + [
            'date' => Carbon::now('Europe/Madrid')->toDateString(),
            'time_limit' => $this->ttl->format('Y-m-d\TH:i'),
            'ticket_number' => '',
            'pnr' => 'cb test1',
            'issued_price' => '450',
            'pax_name' => 'KHAN/ALI MR',
            'system' => 'Amadeus',
            'remarks' => 'from the cash book',
            'payment_stage' => 'first',
            'sale_price' => '500',
            'payment' => '100',
            'type' => 'cash',
            'booking_status' => 'booked',
            'airline_id' => Airline::query()->value('id'),
            'route' => 'BCN ISB',
            'travel_date' => $this->ttl->copy()->addDays(10)->toDateString(),
            'pax_count' => '2',
            'customer_phone' => '+34 600 000 000',
        ];
    }

    public function test_cash_book_booking_is_tracked_with_its_pnr_fields(): void
    {
        $this->actingAs($this->staff)->post(route('daily_report.store'), $this->cashBookForm())
            ->assertRedirect(route('daily_report.index'));

        $ticket = DailySaleTicket::where('pnr', 'CBTEST1')->firstOrFail();
        $this->assertSame('booked', $ticket->status);
        $this->assertSame('BCN ISB', $ticket->route);
        $this->assertSame(2, (int) $ticket->pax_count);
        $this->assertNotNull($ticket->airline_id);
        $this->assertSame($this->ttl->format('Y-m-d H:i'), $ticket->time_limit->format('Y-m-d H:i'));

        $this->actingAs($this->staff)->get(route('pnr.index'))
            ->assertOk()->assertSee('CBTEST1')->assertSee('KHAN/ALI MR')->assertSee('BCN ISB');
    }

    public function test_cash_book_ticketed_booking_gets_no_alerts(): void
    {
        $this->actingAs($this->staff)->post(route('daily_report.store'), $this->cashBookForm(['ticket_number' => '157-2412345678']));

        $ticket = DailySaleTicket::where('pnr', 'CBTEST1')->firstOrFail();
        $this->assertSame('issue', $ticket->status);
        $this->assertNotNull($ticket->ticketed_at);
    }

    public function test_editing_in_the_cash_book_keeps_the_time_limit(): void
    {
        $this->actingAs($this->staff)->post(route('daily_report.store'), $this->cashBookForm());
        $ticket = DailySaleTicket::where('pnr', 'CBTEST1')->firstOrFail();

        // the edit form shows the time limit as entered (it used to show it 2 hours later)
        $this->actingAs($this->staff)->get(route('daily_report.edit', $ticket->id))
            ->assertOk()->assertSee('value="' . $this->ttl->format('Y-m-d\TH:i') . '"', false);

        // saving the form unchanged keeps the time limit
        $this->actingAs($this->staff)->put(route('daily_report.update', $ticket->id), $this->cashBookForm(['pnr' => 'CBTEST1']));
        $this->assertSame($this->ttl->format('Y-m-d H:i'), $ticket->fresh()->time_limit->format('Y-m-d H:i'));
    }

    public function test_tracker_booking_opens_in_the_cash_book_form(): void
    {
        $this->actingAs($this->staff)->postJson(route('pnr.store'), [
            'pnr' => 'TRK0001', 'pax_name' => 'AHMED/SARA MS', 'ttl' => $this->ttl->format('d/m/Y H:i'),
            'route' => 'MAD LHE', 'travel_date' => $this->ttl->copy()->addDays(10)->toDateString(),
            'sale_price' => 800, 'received' => 200, 'payment_type' => 'bank',
        ])->assertOk();

        $ticket = DailySaleTicket::where('pnr', 'TRK0001')->firstOrFail();
        $this->assertSame(Carbon::now('Europe/Madrid')->toDateString(), $ticket->date->toDateString()); // in today's Cash Book
        $this->actingAs($this->staff)->get(route('daily_report.edit', $ticket->id))
            ->assertOk()->assertSee('MAD LHE')->assertSee('value="' . $this->ttl->format('Y-m-d\TH:i') . '"', false);
    }

    public function test_an_open_pnr_cannot_be_entered_twice_from_either_side(): void
    {
        $this->actingAs($this->staff)->postJson(route('pnr.store'), [
            'pnr' => 'DUPE001', 'pax_name' => 'X', 'ttl' => $this->ttl->format('d/m/Y H:i'),
            'route' => 'BCN ISB', 'travel_date' => $this->ttl->copy()->addDays(10)->toDateString(),
        ])->assertOk();

        $this->actingAs($this->staff)->post(route('daily_report.store'), $this->cashBookForm(['pnr' => 'dupe001']))
            ->assertSessionHasErrors('pnr');
    }
}
