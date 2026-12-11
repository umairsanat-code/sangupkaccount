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
 * PNR Tracker, Open tab: sorted by time limit (TTL), latest first; the same TTL shows the newest PNR first.
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class OpenListOrderTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->staff = User::create([
            'firstName' => 'Order', 'lastName' => 'Tester', 'email' => 'order-list@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $this->staff->assignRole('Staff');
    }

    private function addPnr(string $pnr, int $hoursLeft): DailySaleTicket
    {
        $this->actingAs($this->staff)->postJson(route('pnr.store'), [
            'pnr' => $pnr, 'pax_name' => 'PAX/' . $pnr,
            'ttl' => Carbon::now('Europe/Madrid')->addHours($hoursLeft)->format('d/m/Y H:i'),
            'route' => 'BCN ISB', 'travel_date' => Carbon::now('Europe/Madrid')->addDays(30)->toDateString(),
        ])->assertOk();
        $this->flushSession();

        return DailySaleTicket::where('pnr', $pnr)->firstOrFail();
    }

    public function test_open_pnrs_are_sorted_by_time_limit_latest_first(): void
    {
        $this->addPnr('ORDSOON', 3);
        $this->addPnr('ORDLATE', 240);
        $this->addPnr('ORDPAST', 1)->update(['time_limit' => Carbon::now()->subHours(5)]); // time limit already passed
        $this->addPnr('ORDMIDA', 48);
        $this->addPnr('ORDMIDB', 48)->update(['time_limit' => DailySaleTicket::where('pnr', 'ORDMIDA')->value('time_limit')]); // same TTL, added later

        $this->actingAs($this->staff)->get(route('pnr.index', ['tab' => 'open']))
            ->assertOk()
            ->assertSeeInOrder(['ORDLATE', 'ORDMIDB', 'ORDMIDA', 'ORDSOON', 'ORDPAST']);
    }
}
