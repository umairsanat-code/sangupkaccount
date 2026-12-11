<?php

namespace Tests\Feature\Pnr;

use App\Models\AppSetting;
use App\Models\DailySaleTicket;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * Add PNR / Cash Book form details: issue price for everyone, the card / bank account of card and bank
 * payments (same list as Card Payments), the booking systems list and the travel-reminder settings.
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class BookingFormDetailsTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $staff;
    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->staff = $this->user('formstaff', 'Staff');
        $this->admin = $this->user('formadmin', 'Admin');
        AppSetting::set('pnr.booking_systems', "NDC TK\nAmadeus\nSabre\nGalileo / Travelport\nAirline website\nConsolidator\nNDC EK\nNDC LLEGO");
    }

    private function user(string $name, string $role): User
    {
        $user = User::create([
            'firstName' => ucfirst($name), 'lastName' => 'Tester', 'email' => $name . '@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function ttl(): string
    {
        return Carbon::now('Europe/Madrid')->addDays(3)->format('d/m/Y 17:00');
    }

    private function addPnr(array $fields): DailySaleTicket
    {
        $this->actingAs($this->staff)->postJson(route('pnr.store'), $fields + [
            'pax_name' => 'KHAN/ALI MR', 'ttl' => $this->ttl(),
            'route' => 'BCN ISB', 'travel_date' => Carbon::now('Europe/Madrid')->addDays(30)->toDateString(),
        ])->assertOk();
        $this->flushSession();

        return DailySaleTicket::where('pnr', $fields['pnr'])->firstOrFail();
    }

    public function test_staff_can_enter_the_issue_price_when_adding_a_pnr(): void
    {
        $ticket = $this->addPnr(['pnr' => 'ISSUE01', 'sale_price' => 500, 'issued_price' => 420, 'system' => 'NDC TK']);

        $this->assertSame(420.0, (float) $ticket->issued_price);
        $this->assertSame('NDC TK', $ticket->system);
        $this->actingAs($this->staff)->getJson(route('pnr.show', $ticket))->assertOk()->assertJson(['issued_price' => 420]);

        // editing: changed when sent, kept when the form doesn't send it
        $this->actingAs($this->staff)->putJson(route('pnr.update', $ticket), [
            'pnr' => 'ISSUE01', 'pax_name' => 'KHAN/ALI MR', 'ttl' => $this->ttl(), 'issued_price' => 430,
        ])->assertOk();
        $this->assertSame(430.0, (float) $ticket->fresh()->issued_price);
        $this->actingAs($this->staff)->putJson(route('pnr.update', $ticket), [
            'pnr' => 'ISSUE01', 'pax_name' => 'KHAN/ALI MR', 'ttl' => $this->ttl(),
        ])->assertOk();
        $this->assertSame(430.0, (float) $ticket->fresh()->issued_price);
    }

    public function test_card_or_bank_name_is_saved_with_card_and_bank_payments_in_the_pnr_tracker(): void
    {
        $bank = $this->addPnr(['pnr' => 'BANK001', 'sale_price' => 500, 'received' => 100, 'payment_type' => 'bank', 'card_name' => 'BBVA SANGU']);
        $first = $bank->payments()->firstOrFail();
        $this->assertSame('Bank', $first->payment_method);
        $this->assertSame('BBVA SANGU', $first->card_name);
        $this->assertSame('first', $first->payment_stage);

        // cash: no card / bank name even if one was picked before switching to cash
        $cash = $this->addPnr(['pnr' => 'CASH001', 'sale_price' => 500, 'received' => 100, 'payment_type' => 'cash', 'card_name' => 'BBVA SANGU']);
        $this->assertNull($cash->payments()->firstOrFail()->card_name);

        // "Add payment" by card
        $this->actingAs($this->staff)->postJson(route('pnr.payment', $bank), [
            'amount' => 50, 'payment_type' => 'card', 'card_name' => 'SANTANDER SANGU',
        ])->assertOk();
        $second = $bank->payments()->latest('id')->firstOrFail();
        $this->assertSame('SANTANDER SANGU', $second->card_name);
        $this->assertSame('remaining', $second->payment_stage);

        // only the listed cards / banks
        $this->actingAs($this->staff)->postJson(route('pnr.payment', $bank), [
            'amount' => 50, 'payment_type' => 'bank', 'card_name' => 'SOME OTHER BANK',
        ])->assertStatus(422);
    }

    public function test_cash_book_keeps_the_bank_name_for_bank_payments(): void
    {
        $form = [
            'date' => Carbon::now('Europe/Madrid')->toDateString(), 'time_limit' => Carbon::now('Europe/Madrid')->addDays(3)->format('Y-m-d\T17:00'),
            'pnr' => 'CBBANK1', 'issued_price' => '450', 'pax_name' => 'KHAN/ALI MR', 'system' => 'Amadeus', 'remarks' => 'x',
            'payment_stage' => 'first', 'sale_price' => '500', 'payment' => '100', 'type' => 'bank', 'card_name' => 'LACIAXA IMRO',
            'route' => 'BCN ISB', 'travel_date' => Carbon::now('Europe/Madrid')->addDays(30)->toDateString(),
        ];
        $this->actingAs($this->staff)->post(route('daily_report.store'), $form)->assertRedirect(route('daily_report.index'));
        $ticket = DailySaleTicket::where('pnr', 'CBBANK1')->firstOrFail();
        $this->assertSame('LACIAXA IMRO', $ticket->payments()->firstOrFail()->card_name);

        // editing to cash clears it
        $this->actingAs($this->staff)->put(route('daily_report.update', $ticket->id), ['type' => 'cash'] + $form)->assertRedirect(route('daily_report.index'));
        $this->assertNull($ticket->payments()->firstOrFail()->card_name);
    }

    public function test_forms_show_the_card_bank_list_and_the_booking_systems_in_order(): void
    {
        $systems = ['NDC TK', 'Amadeus', 'Sabre', 'Galileo / Travelport', 'Airline website', 'Consolidator', 'NDC EK', 'NDC LLEGO'];
        $options = array_map(function ($s) {
            return '<option value="' . e($s) . '"';
        }, $systems);

        $this->actingAs($this->staff)->get(route('pnr.index'))->assertOk()
            ->assertSee('name="issued_price"', false)
            ->assertSee('name="card_name"', false)
            ->assertSee('<option value="LACIAXA IMRO"', false)
            ->assertSeeInOrder($options, false);

        $this->actingAs($this->staff)->get(route('daily_report.create'))->assertOk()
            ->assertSee('Card / bank name')
            ->assertSee('<option value="SANTANDER SANGU"', false)
            ->assertSeeInOrder($options, false);
    }

    public function test_admin_saves_the_travel_reminder_settings(): void
    {
        $this->actingAs($this->admin)->get(route('pnr.settings'))->assertOk()
            ->assertSee('Travel-date reminders')->assertSee('“Travelling today” group', false)
            ->assertSee('time limit has passed', false)->assertSee('name="passed_every"', false)->assertSee('name="passed_daily_days"', false);

        $this->actingAs($this->admin)->post(route('pnr.settings.update'), [
            'hours_upcoming' => 48, 'hours_due' => 24, 'hours_urgent' => 6, 'hours_last_call' => 1,
            'alert_channels' => 'both', 'alert_emails' => 'team@example.com', 'booking_systems' => "NDC TK\nAmadeus",
            'daily_time' => '07:30', 'travel_hold_days' => 21, 'travel_hold_every' => 5, 'travel_today' => '0',
            'passed_reminders' => '0', 'passed_every' => 5, 'passed_daily_days' => 3,
            'whatsapp_instance' => '710700000000', 'whatsapp_api_url' => 'https://7107.api.greenapi.com',
            'whatsapp_group_id' => '120363000000000001@g.us', 'whatsapp_group_name' => 'Team alerts',
            'whatsapp_today_group_id' => '120363000000000002@g.us', 'whatsapp_today_group_name' => 'Travelling today',
        ])->assertRedirect(route('pnr.settings'));

        AppSetting::flushCache();
        $this->assertSame('07:30', AppSetting::get('pnr.daily_time'));
        $this->assertSame('21', AppSetting::get('pnr.travel_hold_days'));
        $this->assertSame('5', AppSetting::get('pnr.travel_hold_every'));
        $this->assertSame('0', AppSetting::get('pnr.travel_today'));
        $this->assertSame('120363000000000002@g.us', AppSetting::get('pnr.whatsapp_today_group_id'));
        $this->assertSame('Travelling today', AppSetting::get('pnr.whatsapp_today_group_name'));
        $this->assertSame('0', AppSetting::get('pnr.passed_reminders'));
        $this->assertSame('5', AppSetting::get('pnr.passed_every'));
        $this->assertSame('3', AppSetting::get('pnr.passed_daily_days'));

        // a form without the "TTL passed" fields (a page opened before an update) leaves them as they are
        AppSetting::set('pnr.passed_reminders', '1');
        $this->actingAs($this->admin)->post(route('pnr.settings.update'), [
            'hours_upcoming' => 48, 'hours_due' => 24, 'hours_urgent' => 6, 'hours_last_call' => 1,
            'alert_channels' => 'both', 'daily_time' => '07:30', 'travel_hold_days' => 21, 'travel_hold_every' => 5,
        ])->assertRedirect(route('pnr.settings'));
        AppSetting::flushCache();
        $this->assertSame('1', AppSetting::get('pnr.passed_reminders'));
        $this->assertSame('5', AppSetting::get('pnr.passed_every'));
        $this->assertSame('3', AppSetting::get('pnr.passed_daily_days'));
    }
}
