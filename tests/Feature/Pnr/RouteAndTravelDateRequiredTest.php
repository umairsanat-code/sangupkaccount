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
 * A new booking (PNR Tracker "Add PNR" or the Daily Cash Book form) must have its route and travel date, because
 * the travel-date reminders are based on them. Editing an older booking that has neither still saves.
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class RouteAndTravelDateRequiredTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $staff;
    private $ttl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->staff = User::create([
            'firstName' => 'Route', 'lastName' => 'Tester', 'email' => 'route-tester@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $this->staff->assignRole('Staff');
        $this->ttl = Carbon::now('Europe/Madrid')->addDays(3)->setTime(17, 0);
    }

    private function cashBookForm(array $overrides = []): array
    {
        return $overrides + [
            'date' => Carbon::now('Europe/Madrid')->toDateString(), 'time_limit' => $this->ttl->format('Y-m-d\TH:i'),
            'pnr' => 'RTREQ01', 'issued_price' => '450', 'pax_name' => 'KHAN/ALI MR', 'system' => 'Amadeus',
            'remarks' => 'x', 'payment_stage' => 'first', 'sale_price' => '500', 'payment' => '100', 'type' => 'cash',
            'booking_status' => 'booked',
        ];
    }

    public function test_add_pnr_needs_the_route_and_travel_date(): void
    {
        $this->actingAs($this->staff)->postJson(route('pnr.store'), [
            'pnr' => 'RTREQ02', 'pax_name' => 'KHAN/ALI MR', 'ttl' => $this->ttl->format('d/m/Y H:i'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['route', 'travel_date'])
            ->assertJsonFragment(['travel_date' => ['Add the travel date: the PNR reminders are based on it.']]);
        $this->assertFalse(DailySaleTicket::where('pnr', 'RTREQ02')->exists());

        $this->actingAs($this->staff)->postJson(route('pnr.store'), [
            'pnr' => 'RTREQ02', 'pax_name' => 'KHAN/ALI MR', 'ttl' => $this->ttl->format('d/m/Y H:i'),
            'route' => 'BCN ISB', 'travel_date' => $this->ttl->copy()->addDays(20)->toDateString(),
        ])->assertOk();
        $this->assertTrue(DailySaleTicket::where('pnr', 'RTREQ02')->where('route', 'BCN ISB')->exists());
    }

    public function test_cash_book_needs_the_route_and_travel_date_for_a_new_ticket(): void
    {
        $this->actingAs($this->staff)->post(route('daily_report.store'), $this->cashBookForm())
            ->assertSessionHasErrors(['route', 'travel_date']);
        $this->assertFalse(DailySaleTicket::where('pnr', 'RTREQ01')->exists());

        $this->actingAs($this->staff)->post(route('daily_report.store'), $this->cashBookForm([
            'route' => 'MAD LHE', 'travel_date' => $this->ttl->copy()->addDays(20)->toDateString(),
        ]))->assertRedirect(route('daily_report.index'));
        $this->assertTrue(DailySaleTicket::where('pnr', 'RTREQ01')->where('route', 'MAD LHE')->exists());
    }

    public function test_an_older_booking_without_them_can_still_be_edited(): void
    {
        $old = DailySaleTicket::create([
            'user_id' => $this->staff->id, 'date' => Carbon::now('Europe/Madrid')->toDateString(),
            'pnr' => 'RTOLD01', 'pax_name' => 'OLD/PAX', 'system' => 'Amadeus', 'sale_price' => 500, 'issued_price' => 450,
            'payment' => 0, 'pendings' => 500, 'remarks' => 'x', 'status' => 'booked', 'time_limit' => $this->ttl,
        ]);

        // PNR Tracker "Edit"
        $this->actingAs($this->staff)->putJson(route('pnr.update', $old), [
            'pnr' => 'RTOLD01', 'pax_name' => 'OLD/PAX MR', 'ttl' => $this->ttl->format('d/m/Y H:i'),
        ])->assertOk();
        $this->assertSame('OLD/PAX MR', $old->fresh()->pax_name);

        // Daily Cash Book "Edit"
        $this->actingAs($this->staff)->put(route('daily_report.update', $old->id), $this->cashBookForm(['pnr' => 'RTOLD01']))
            ->assertSessionHasNoErrors()->assertRedirect(route('daily_report.index'));
        $this->assertNull($old->fresh()->travel_date);
    }

    public function test_the_forms_mark_them_required_only_when_adding(): void
    {
        $create = $this->actingAs($this->staff)->get(route('daily_report.create'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="route"[^>]*required/', $create);
        $this->assertMatchesRegularExpression('/name="travel_date"[^>]*required/', $create);

        $ticket = DailySaleTicket::create([
            'user_id' => $this->staff->id, 'date' => Carbon::now('Europe/Madrid')->toDateString(),
            'pnr' => 'RTOLD02', 'pax_name' => 'OLD/PAX', 'system' => 'Amadeus', 'sale_price' => 500, 'issued_price' => 450,
            'payment' => 0, 'pendings' => 500, 'remarks' => 'x', 'status' => 'booked', 'time_limit' => $this->ttl,
        ]);
        $edit = $this->actingAs($this->staff)->get(route('daily_report.edit', $ticket->id))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/name="route"[^>]*required/', $edit);
        $this->assertDoesNotMatchRegularExpression('/name="travel_date"[^>]*required/', $edit);

        // PNR Tracker pop-up: required is switched on when "Add PNR" opens it
        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk()
            ->assertSee('id="f_route" name="route"', false)->assertSee("\$('#pnrModal .new-required').prop('required', true)", false);
    }
}
