<?php

namespace Tests\Feature;

use App\Models\Expense;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * Role-based access: SuperAdmin (everything), Admin (all modules by default), Staff (Query, PNR Tracker,
 * Daily Cash Book, Ticket Rebranding by default), editable on Roles & permissions by the SuperAdmin.
 * Runs against the local database inside a transaction that is rolled back after each test.
 */
class RolesAccessTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $super;
    private $admin;
    private $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->super = $this->user('rbac-super', Access::SUPER_ADMIN);
        $this->admin = $this->user('rbac-admin', Access::ADMIN);
        $this->staff = $this->user('rbac-staff', Access::STAFF);
    }

    protected function tearDown(): void
    {
        // role permissions changed by a test are rolled back in the database; forget Spatie's cached copy too
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        parent::tearDown();
    }

    private function user(string $name, string $role, string $status = 'Active'): User
    {
        $user = User::create([
            'firstName' => 'Rbac', 'lastName' => $name, 'email' => $name . '@sangu.test',
            'password' => Hash::make('secret-123'), 'status' => $status,
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_each_role_opens_only_its_modules(): void
    {
        // Staff: the four default modules
        foreach (['/daily_report', '/pnr-tracker', '/inquiries', '/ticket-rebranding'] as $url) {
            $this->actingAs($this->staff)->get($url)->assertOk();
        }
        // anything else sends them back to their first page with a message
        foreach (['/', '/home', '/members', '/expenses', '/airlines', '/pnr-tracker/settings', '/roles', '/activity-log', '/config-clear'] as $url) {
            $this->actingAs($this->staff)->get($url)->assertRedirect('/daily_report');
        }
        // AJAX calls get a 403
        $this->actingAs($this->staff)->getJson('/expenses')->assertForbidden();

        // Admin: every module, but not the SuperAdmin pages
        foreach (['/home', '/members', '/expenses', '/airlines', '/pnr-tracker/settings', '/activity-log', '/daily_report'] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
        }
        $this->actingAs($this->admin)->get('/roles')->assertRedirect('/home');
        $this->actingAs($this->admin)->get('/config-clear')->assertRedirect('/home');

        // SuperAdmin: everything, including Roles & permissions
        foreach (['/home', '/members', '/roles', '/expenses', '/pnr-tracker/settings'] as $url) {
            $this->actingAs($this->super)->get($url)->assertOk();
        }
    }

    public function test_menu_shows_only_the_roles_modules(): void
    {
        $staffMenu = $this->actingAs($this->staff)->get('/daily_report')->assertOk();
        $staffMenu->assertSee('Daily Cash Book')->assertSee('PNR Tracker')->assertSee('Query (Task)')->assertSee('Ticket Rebranding');
        foreach (['expenses', 'members', 'airlines', 'activity-log', 'home', 'roles'] as $path) {
            $staffMenu->assertDontSee('href="' . url($path) . '"', false);
        }

        $this->actingAs($this->admin)->get('/daily_report')->assertOk()
            ->assertSee('href="' . url('members') . '"', false)
            ->assertSee('href="' . url('expenses') . '"', false)
            ->assertDontSee('Roles &amp; permissions', false);

        $this->actingAs($this->super)->get('/daily_report')->assertOk()->assertSee('Roles &amp; permissions', false);
    }

    public function test_login_takes_each_role_to_its_first_page_and_refuses_banned_members(): void
    {
        $this->post('/login', ['email' => 'rbac-staff@sangu.test', 'password' => 'secret-123'])->assertRedirect('/daily_report');
        $this->post('/logout');
        $this->post('/login', ['email' => 'rbac-admin@sangu.test', 'password' => 'secret-123'])->assertRedirect('/home');
        $this->post('/logout');

        $banned = $this->user('rbac-banned', Access::STAFF, 'Banned');
        $this->post('/login', ['email' => $banned->email, 'password' => 'secret-123'])->assertSessionHasErrors('email');
        $this->assertGuest();

        // banned while signed in: signed out on the next page
        $this->actingAs($this->staff)->get('/daily_report')->assertOk();
        $this->staff->update(['status' => 'Banned']);
        $this->actingAs($this->staff->fresh())->get('/daily_report')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_bookings_are_a_fixed_rule_by_role(): void
    {
        // one Cash Book / PNR entry per role
        $pnrs = [];
        foreach (['super' => $this->super, 'admin' => $this->admin, 'staff' => $this->staff] as $key => $user) {
            $pnrs[$key] = 'RULE' . strtoupper($key);
            \App\Models\DailySaleTicket::create([
                'date' => now('Europe/Madrid')->toDateString(), 'pnr' => $pnrs[$key], 'system' => 'Amadeus', 'pax_name' => 'PAX/' . $key,
                'status' => 'booked', 'time_limit' => now()->addDays(2), 'sale_price' => 1, 'payment' => 0, 'pendings' => 1,
                'issued_price' => 0, 'type' => 'pending', 'user_id' => $user->id,
            ]);
        }
        $otherStaff = $this->user('rbac-staff2', Access::STAFF);

        // whatever is ticked (everything for Staff, only the two modules for Admin), the rule stays the same
        $this->actingAs($this->super)->post('/roles', ['permissions' => [
            Access::STAFF => array_keys(Access::permissions()),
            Access::ADMIN => ['module.cash_book', 'module.pnr_tracker'],
        ]])->assertRedirect(route('roles.edit'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $seen = function (User $user) {
            $html = $this->actingAs($user->fresh())->get('/pnr-tracker?tab=all')->assertOk()->getContent();
            $json = $this->actingAs($user->fresh())->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson('/daily_report?draw=1&start=0&length=500&start_date=2020-01-01&end_date=2030-12-31')->assertOk()->json('data');
            $cashBook = collect($json)->pluck('pnr')->map(function ($pnr) { return strip_tags($pnr); })->all();

            return array_values(array_filter(['super', 'admin', 'staff'], function ($key) use ($html, $cashBook, $user) {
                $inTracker = strpos($html, 'data-pnr="RULE' . strtoupper($key) . '"') !== false;
                $inCashBook = in_array('RULE' . strtoupper($key), $cashBook, true);
                $this->assertSame($inTracker, $inCashBook, "PNR Tracker and Cash Book disagree for {$user->email} / $key");

                return $inTracker;
            }));
        };

        $this->assertSame(['staff'], $seen($this->staff));
        $this->assertSame([], $seen($otherStaff));
        // Admin and SuperAdmin see the entries of every role
        $this->assertSame(['super', 'admin', 'staff'], $seen($this->admin));
        $this->assertSame(['super', 'admin', 'staff'], $seen($this->super));
    }

    public function test_public_sign_up_is_off(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'Someone', 'email' => 'rbac-signup@sangu.test', 'password' => 'secret-123', 'password_confirmation' => 'secret-123',
        ])->assertNotFound();
        $this->assertNull(User::where('email', 'rbac-signup@sangu.test')->first());
        $this->get('/login')->assertOk()->assertDontSee('href="' . url('register') . '"', false);
    }

    public function test_superadmin_decides_what_admin_and_staff_can_do(): void
    {
        $staffNow = Role::findByName(Access::STAFF, 'web')->permissions->pluck('name')->all();
        $adminNow = Role::findByName(Access::ADMIN, 'web')->permissions->pluck('name')->all();

        // an Admin can't change the permissions
        $this->actingAs($this->admin)->post('/roles', ['permissions' => [Access::STAFF => ['module.expenses']]])->assertRedirect('/home');
        $this->assertEqualsCanonicalizing($staffNow, Role::findByName(Access::STAFF, 'web')->permissions->pluck('name')->all());

        // the SuperAdmin gives Staff the Expenses and takes away Query (Task)
        $staffNew = array_values(array_diff(array_merge($staffNow, ['module.expenses']), ['module.queries']));
        $this->actingAs($this->super)->post('/roles', ['permissions' => [Access::STAFF => $staffNew, Access::ADMIN => $adminNow]])
            ->assertRedirect(route('roles.edit'));
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($this->staff->fresh())->get('/expenses')->assertOk();
        $this->actingAs($this->staff->fresh())->get('/inquiries')->assertRedirect('/daily_report');

        // Expenses without "records.delete": the list opens, deleting is refused
        $expense = Expense::create(['date' => now()->toDateString(), 'category' => 'Test', 'amount' => 1, 'description' => 'rbac test']);
        $this->actingAs($this->staff->fresh())->delete(route('expenses.destroy', $expense))->assertForbidden();
        $this->assertNotNull($expense->fresh());
        $this->actingAs($this->admin)->delete(route('expenses.destroy', $expense))->assertRedirect(route('expenses.index'));
        $this->assertNull($expense->fresh());
    }
}
