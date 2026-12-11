<?php

namespace Tests\Feature\Tickets;

use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\Concerns\TicketFixtures;
use Tests\TestCase;

/**
 * Editing a ticket from a customer's ticket page (tickets-detail): the pop-up gets every saved detail, and saving
 * it keeps what wasn't changed (pax name, PNR, issue date, payment status, payments added later).
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class TicketEditTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions, TicketFixtures;

    private $admin;
    private $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->admin = User::create([
            'firstName' => 'Edit', 'lastName' => 'Tester', 'email' => 'ticket-edit-tester@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $this->admin->assignRole('Admin');

        $customer = $this->makeCustomer('KHAN FAMILY TEST');
        $this->ticket = $this->makeTicket([
            'customer_id' => $customer->id, 'airline_id' => $this->makeAirline()->id, 'agent_id' => $this->makeAgent('Edit Agent')->id,
            'customer_name' => 'KHAN/SARA MS', 'pnr' => 'EDT123', 'note' => 'window seat', 'class' => 'Business',
            'status' => 'Checked In', 'purchase_price' => 520,
        ], [
            'sale_price' => 650, 'sale_date' => '2026-12-03', 'payment_status' => 'Pending',
        ], [
            ['amount_paid' => 200, 'payment_method' => 'Bank', 'bank_name' => 'Caixa', 'payment_date' => '2026-12-03'],
            ['amount_paid' => 100, 'payment_method' => 'cash', 'payment_date' => '2026-12-06'], // "Clear payment" later
        ]);
    }

    /** The form as the Edit pop-up fills it in (nothing typed by hand). */
    private function filledForm(array $changes = []): array
    {
        $data = $this->actingAs($this->admin)->getJson(route('tickets.edit', $this->ticket->id))->assertOk()->json('data');
        $sale = $data['sales'][0];
        $paid = $sale['payment_method'];

        return $changes + [
            'ticket_id' => $data['id'], 'sale_id' => $sale['id'],
            'ticket_number' => $data['ticket_number'], 'flight_date' => substr($data['flight_date'], 0, 10),
            'airline_id' => $data['airline_id'], 'customer_name' => $data['customer_name'],
            'departure_city' => $data['departure_city'], 'destination_city' => $data['destination_city'],
            'class' => $data['class'], 'status' => $data['status'], 'purchase_price' => $data['purchase_price'],
            'sale_price' => $sale['sale_price'], 'sale_date' => substr($sale['sale_date'], 0, 10),
            'payment_status' => $sale['payment_status'], 'pnr' => $data['pnr'], 'agent_id' => $data['agent_id'],
            'note' => $data['note'], 'payment_received' => '1', 'amount_paid' => $paid['amount_paid'],
            'payment_method' => ucfirst(strtolower($paid['payment_method'])), 'bank_name' => $paid['bank_name'],
            'payment_date' => substr($paid['payment_date'], 0, 10),
        ];
    }

    public function test_the_edit_pop_up_gets_every_saved_detail(): void
    {
        $this->actingAs($this->admin)->getJson(route('tickets.edit', $this->ticket->id))
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'KHAN/SARA MS')
            ->assertJsonPath('data.pnr', 'EDT123')
            ->assertJsonPath('data.note', 'window seat')
            ->assertJsonPath('data.class', 'Business')
            ->assertJsonPath('data.status', 'Checked In')
            ->assertJsonPath('data.sales.0.sale_date', '2026-12-03')
            ->assertJsonPath('data.sales.0.payment_status', 'Pending')
            ->assertJsonPath('data.sales.0.payment_method.payment_method', 'Bank') // the first payment
            ->assertJsonPath('data.sales.0.payment_method.bank_name', 'Caixa');

        // the page fills those fields in (they used to stay empty)
        $page = $this->actingAs($this->admin)->get(route('tickets-detail', $this->ticket->customer_id))->assertOk();
        foreach (["\$('#edit_customer_name').val(data.customer_name", "\$('#edit_pnr_date').val(data.pnr", "\$('#edit_sale_date').val(",
                  "choose(\$('#edit_payment_status')", "choose(\$('#edit_status'), data.status)", 'value="Checked In"'] as $code) {
            $page->assertSee($code, false);
        }
    }

    public function test_saving_without_changes_keeps_everything(): void
    {
        $this->actingAs($this->admin)->putJson(route('tickets.update', $this->ticket->id), $this->filledForm(['payment_received' => '0']))
            ->assertOk()->assertJson(['success' => true]);

        $ticket = $this->ticket->fresh();
        $this->assertSame('KHAN/SARA MS', $ticket->customer_name);
        $this->assertSame('EDT123', $ticket->pnr);
        $this->assertSame('Checked In', $ticket->status);
        $sale = Sale::where('ticket_id', $ticket->id)->firstOrFail();
        $this->assertSame('2026-12-03', (string) $sale->sale_date);
        $this->assertSame('Pending', $sale->payment_status); // not turned into "Paid"
        $this->assertEquals(300, $sale->total_amount_paid);  // both payments still count
        $this->assertEquals(350, $sale->pending_amount);
        $this->assertEquals([200, 100], $sale->payments()->orderBy('id')->pluck('amount_paid')->map(function ($v) { return (float) $v; })->all());
    }

    public function test_changing_the_first_payment_and_the_price_moves_only_those_amounts(): void
    {
        $this->actingAs($this->admin)->putJson(route('tickets.update', $this->ticket->id), $this->filledForm([
            'amount_paid' => '250', 'sale_price' => '700', 'note' => 'aisle seat',
        ]))->assertOk()->assertJson(['success' => true]);

        $sale = Sale::where('ticket_id', $this->ticket->id)->firstOrFail();
        $this->assertEquals(350, $sale->total_amount_paid);  // 250 + the later 100
        $this->assertEquals(350, $sale->pending_amount);     // 700 - 350
        $this->assertEquals([250, 100], $sale->payments()->orderBy('id')->pluck('amount_paid')->map(function ($v) { return (float) $v; })->all());
        $this->assertEquals(180, $sale->profit->profit_amount); // 700 - 520
        $this->assertSame('aisle seat', $this->ticket->fresh()->note);
    }

    public function test_a_missing_field_is_reported_instead_of_failing_silently(): void
    {
        $this->actingAs($this->admin)->putJson(route('tickets.update', $this->ticket->id), $this->filledForm(['sale_date' => '']))
            ->assertStatus(422)->assertJsonValidationErrors('sale_date');
    }
}
