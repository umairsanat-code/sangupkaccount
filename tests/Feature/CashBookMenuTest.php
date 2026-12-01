<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * Sidebar: "Daily Cash Book" is one menu item that opens the tickets list (no sub-menu), and the old
 * "Confirm Ticket" page is no longer shown. Runs against the local database inside a transaction.
 */
class CashBookMenuTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
    }

    private function user(string $role): User
    {
        $user = User::create([
            'firstName' => 'Menu', 'lastName' => ucfirst($role), 'email' => 'menu-' . $role . '@sangu.test',
            'password' => Hash::make('not-used'), 'status' => 'Active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_daily_cash_book_is_one_menu_item_without_confirm_ticket(): void
    {
        $cashBookLink = '#<li class="nav-item">\s*<a href="' . preg_quote(route('daily_report.index'), '#')
            . '" class="nav-link[^"]*">\s*<i class="nav-icon fa fa-binoculars"></i>\s*<p>Daily Cash Book</p>#';

        $users = ['admin' => $this->user('Admin'), 'seller' => $this->user('Staff')];
        foreach ($users as $role => $user) {
            $html = $this->actingAs($user)->get(route('pnr.index'))->assertOk()->getContent();

            $this->assertMatchesRegularExpression($cashBookLink, $html, "$role: Daily Cash Book should be a single link");
            $this->assertStringNotContainsString('Confirm Ticket', $html);
            $this->assertStringNotContainsString('New Tickets', $html);
        }

        // on a Cash Book page the item is highlighted
        $html = $this->actingAs($users['admin'])->get(route('daily_report.create'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#class="nav-link active-nav">\s*<i class="nav-icon fa fa-binoculars"></i>\s*<p>Daily Cash Book</p>#', $html);
    }

    public function test_the_old_confirm_ticket_address_opens_the_cash_book(): void
    {
        $this->actingAs($this->user('Admin'))->get('/with-ticket')->assertRedirect(route('daily_report.index'));
    }
}
