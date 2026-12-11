<?php

namespace Tests\Feature\Customers;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\Concerns\TicketFixtures;
use Tests\TestCase;

/**
 * Customer list: each customer (head of family) carries its family members (the passenger names on its tickets),
 * and the list's search box looks in them too.
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class FamilyMemberSearchTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions, TicketFixtures;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->admin = User::create([
            'firstName' => 'Family', 'lastName' => 'Tester', 'email' => 'family-tester@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $this->admin->assignRole('Admin');
    }

    public function test_each_customer_lists_its_family_members_once(): void
    {
        $family = $this->makeCustomer('Khan Family Test');
        $other = $this->makeCustomer('Other Family Test');
        $common = ['airline_id' => $this->makeAirline()->id, 'agent_id' => $this->makeAgent('Family Agent')->id];
        foreach (['KHAN/SARA MS', 'KHAN/ALI MR', 'KHAN/SARA  MS', ' Khan Family Test ', ''] as $pax) {
            $this->makeTicket(['customer_id' => $family->id, 'customer_name' => $pax] + $common);
        }
        $this->makeTicket(['customer_id' => $other->id, 'customer_name' => 'RAZA/OMAR MR'] + $common);

        $data = collect($this->actingAs($this->admin)->getJson('/teams/all')->assertOk()->json('data'))->keyBy('id');

        // A–Z, each name once (extra spaces ignored), without the head of family's own name or empty names
        $this->assertSame(['KHAN/ALI MR', 'KHAN/SARA MS'], $data[$family->id]['family_members']);
        $this->assertSame(['RAZA/OMAR MR'], $data[$other->id]['family_members']);
        $this->assertSame('Khan Family Test', $data[$family->id]['name']);
    }

    public function test_the_list_search_includes_the_family_members(): void
    {
        $this->actingAs($this->admin)->get('/teams')->assertOk()
            ->assertSee("if (type === 'filter') return [data].concat(members).join(' ');", false)
            ->assertSee('Family: ', false);
    }
}
