<?php

namespace Tests\Concerns;

use App\Models\Agent;
use App\Models\Airline;
use App\Models\Customer;
use App\Models\PaymentTicket;
use App\Models\Profit;
use App\Models\Sale;
use App\Models\Ticket;

/**
 * Tickets of the Tickets page / customer pages (tickets + sales + profits + payment_tickets), for tests that run
 * inside DatabaseTransactions.
 */
trait TicketFixtures
{
    protected function makeAgent(string $name): Agent
    {
        return Agent::create(['name' => $name]);
    }

    protected function makeAirline(string $name = 'Test Airways'): Airline
    {
        return Airline::create(['name' => $name, 'code' => 'TS', 'country' => 'Spain']);
    }

    protected function makeCustomer(string $name): Customer
    {
        return Customer::create(['name' => $name, 'id_card' => '']);
    }

    /**
     * A ticket with its sale (sale_date = the issue date), profit and payments.
     * $ticket: tickets columns (customer_id, airline_id, agent_id … are required); $sale: sales columns.
     */
    protected function makeTicket(array $ticket, array $sale = [], array $payments = []): Ticket
    {
        static $number = 0;
        $number++;

        $model = Ticket::create($ticket + [
            'ticket_number' => 'TST-' . str_pad((string) $number, 6, '0', STR_PAD_LEFT) . '-' . uniqid(),
            'flight_date' => '2026-12-20',
            'departure_city' => 'BCN',
            'destination_city' => 'ISB',
            'class' => 'Economy',
            'status' => 'Booked',
            'refund_status' => 'Not Refunded',
            'purchase_price' => 500,
            'customer_name' => 'TEST/PAX',
            'pnr' => 'PNR' . $number,
        ]);

        $paid = array_sum(array_column($payments, 'amount_paid'));
        $saleModel = Sale::create($sale + [
            'ticket_id' => $model->id,
            'sale_price' => 600,
            'sale_date' => '2026-12-02',
            'agent_id' => $model->agent_id,
            'payment_status' => 'Pending',
            'total_amount_paid' => $paid,
            'pending_amount' => ($sale['sale_price'] ?? 600) - $paid,
        ]);
        Profit::create(['sale_id' => $saleModel->id, 'profit_amount' => $saleModel->sale_price - $model->purchase_price]);
        foreach ($payments as $payment) {
            PaymentTicket::create($payment + [
                'sale_id' => $saleModel->id, 'payment_method' => 'Cash', 'card_number' => 'none', 'payment_date' => '2026-12-02',
            ]);
        }

        return $model;
    }
}
