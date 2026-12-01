<?php

namespace Tests\Feature;

use App\Models\DailySaleTicket;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\DefaultRolePermissions;
use Tests\TestCase;

/**
 * Members page: admins assign roles to every member, but only a SuperAdmin can change, ban or delete a
 * SuperAdmin or make one; nobody changes their own role or bans / deletes themselves; members with
 * records can't be deleted. Runs against the local database inside a transaction.
 */
class MembersRolesTest extends TestCase
{
    use DatabaseTransactions, DefaultRolePermissions;

    private $super;
    private $admin;
    private $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDefaultRolePermissions();
        $this->super = $this->user('mem-super', Access::SUPER_ADMIN);
        $this->admin = $this->user('mem-admin', Access::ADMIN);
        $this->staff = $this->user('mem-staff', Access::STAFF);
    }

    private function user(string $name, string $role): User
    {
        $user = User::create([
            'firstName' => 'Member', 'lastName' => $name, 'email' => $name . '@sangu.test',
            'password' => Hash::make('secret-123'), 'status' => 'Active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function form(User $user, array $changes = []): array
    {
        return $changes + ['firstName' => $user->firstName, 'lastName' => $user->lastName, 'email' => $user->email];
    }

    public function test_admin_adds_members_and_assigns_admin_or_staff(): void
    {
        $add = function (string $role) {
            return $this->actingAs($this->admin)->postJson(route('members.store'), [
                'first_name' => 'New', 'last_name' => $role, 'email' => 'mem-new-' . strtolower($role) . '@sangu.test',
                'password' => 'secret-123', 'password_confirmation' => 'secret-123', 'role' => $role,
            ]);
        };
        $add(Access::STAFF)->assertOk();
        $add(Access::ADMIN)->assertOk();
        $this->assertTrue(User::where('email', 'mem-new-admin@sangu.test')->first()->hasRole(Access::ADMIN));
        $add(Access::SUPER_ADMIN)->assertStatus(422);
        $this->assertNull(User::where('email', 'mem-new-superadmin@sangu.test')->first());

        // promote / demote other members
        $this->actingAs($this->admin)->putJson(route('members.update', $this->staff->id), $this->form($this->staff, ['role' => Access::ADMIN]))->assertOk();
        $this->assertTrue($this->staff->fresh()->hasRole(Access::ADMIN));
        $this->actingAs($this->admin)->putJson(route('members.update', $this->staff->id), $this->form($this->staff, ['role' => Access::SUPER_ADMIN]))->assertStatus(422);
        $this->assertFalse($this->staff->fresh()->hasRole(Access::SUPER_ADMIN));
    }

    public function test_admin_cannot_modify_ban_or_delete_a_superadmin(): void
    {
        $this->actingAs($this->admin)->getJson(route('members.edit', $this->super->id))->assertForbidden();
        $this->actingAs($this->admin)->putJson(route('members.update', $this->super->id), $this->form($this->super, ['firstName' => 'Changed', 'role' => Access::STAFF]))->assertForbidden();
        $this->actingAs($this->admin)->postJson(route('members.toggleStatus', $this->super->id))->assertForbidden();
        $this->actingAs($this->admin)->deleteJson(route('members.destroy', $this->super->id))->assertForbidden();

        $super = $this->super->fresh();
        $this->assertSame('Member', $super->firstName);
        $this->assertSame('Active', $super->status);
        $this->assertTrue($super->hasRole(Access::SUPER_ADMIN));

        // the Members page shows it locked for the admin
        $this->actingAs($this->admin)->get(route('members.index'))->assertOk()->assertSee('Only a Super Admin can change this member.');

        // a SuperAdmin can change another SuperAdmin
        $other = $this->user('mem-super2', Access::SUPER_ADMIN);
        $this->actingAs($this->super)->putJson(route('members.update', $other->id), $this->form($other, ['role' => Access::ADMIN]))->assertOk();
        $this->assertTrue($other->fresh()->hasRole(Access::ADMIN));
    }

    public function test_nobody_changes_their_own_role_or_bans_or_deletes_themselves(): void
    {
        foreach ([$this->admin, $this->super] as $me) {
            $role = Access::roleOf($me);
            $other = $role === Access::ADMIN ? Access::STAFF : Access::ADMIN;
            $this->actingAs($me)->putJson(route('members.update', $me->id), $this->form($me, ['role' => $other]))->assertStatus(422);
            $this->actingAs($me)->postJson(route('members.toggleStatus', $me->id))->assertStatus(422);
            $this->actingAs($me)->deleteJson(route('members.destroy', $me->id))->assertStatus(422);
            $this->assertTrue($me->fresh()->hasRole($role));
            $this->assertSame('Active', $me->fresh()->status);

            // their own name / password can still be changed
            $this->actingAs($me)->putJson(route('members.update', $me->id), $this->form($me, ['lastName' => 'Renamed']))->assertOk();
            $this->assertSame('Renamed', $me->fresh()->lastName);
        }
    }

    public function test_members_with_records_are_banned_not_deleted(): void
    {
        DailySaleTicket::create([
            'date' => now()->toDateString(), 'pnr' => 'MEMREC1', 'system' => 'Amadeus', 'pax_name' => 'X', 'status' => 'booked',
            'time_limit' => now()->addDay(), 'sale_price' => 1, 'payment' => 0, 'pendings' => 1, 'issued_price' => 0,
            'type' => 'pending', 'user_id' => $this->staff->id,
        ]);
        $this->actingAs($this->admin)->deleteJson(route('members.destroy', $this->staff->id))
            ->assertStatus(422)->assertJsonFragment(['message' => 'Member mem-staff has 1 booking or record in the app, so they can’t be deleted (their records would lose their name). Ban them instead.']);
        $this->assertNotNull($this->staff->fresh());

        // banning works
        $this->actingAs($this->admin)->postJson(route('members.toggleStatus', $this->staff->id))->assertOk();
        $this->assertSame('Banned', $this->staff->fresh()->status);

        // a member without records is deleted, with their role
        $empty = $this->user('mem-empty', Access::STAFF);
        $this->actingAs($this->admin)->deleteJson(route('members.destroy', $empty->id))->assertOk();
        $this->assertNull(User::find($empty->id));
        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $empty->id)->where('model_type', User::class)->count());
    }

    public function test_edit_data_never_includes_the_password(): void
    {
        $json = $this->actingAs($this->admin)->getJson(route('members.edit', $this->staff->id))->assertOk()->json();
        $this->assertSame(['id', 'firstName', 'lastName', 'email', 'role'], array_keys($json));
        $this->assertSame(Access::STAFF, $json['role']);
    }
}
