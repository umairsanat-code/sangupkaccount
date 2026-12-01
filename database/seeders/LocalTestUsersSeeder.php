<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\Access;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/**
 * LOCAL DEVELOPMENT ONLY — creates one test login per role (SuperAdmin, Admin, Staff).
 *
 *   ./dev.sh artisan db:seed --class=LocalTestUsersSeeder
 *
 * Every account uses the same password (LOCAL_TEST_PASSWORD below).
 * Refuses to run outside APP_ENV=local. Never ship these users to production:
 * delete them (emails end in @sangu.test) before exporting a DB dump.
 */
class LocalTestUsersSeeder extends Seeder
{
    public const LOCAL_TEST_PASSWORD = 'Sangu-Local-2026!';

    public const USERS = [
        // role             => [firstName, lastName, email]
        Access::SUPER_ADMIN => ['Test', 'SuperAdmin', 'superadmin@sangu.test'],
        Access::ADMIN       => ['Test', 'Admin',      'admin@sangu.test'],
        Access::STAFF       => ['Test', 'Staff',      'staff@sangu.test'],
    ];

    /** Test logins for the old roles (seller, user, buyer, Test, none): removed when they have no bookings. */
    private const OBSOLETE = ['user@sangu.test', 'buyer@sangu.test', 'tester@sangu.test', 'norole@sangu.test'];

    public function run()
    {
        if (!App::environment('local')) {
            $this->command->error('LocalTestUsersSeeder only runs when APP_ENV=local. Aborted.');
            return;
        }

        foreach (self::USERS as $role => [$first, $last, $email]) {
            $user = User::updateOrCreate(
                ['email' => $email],
                [
                    'firstName' => $first,
                    'lastName'  => $last,
                    'password'  => Hash::make(self::LOCAL_TEST_PASSWORD),
                    'status'    => 'Active',
                ]
            );

            $user->syncRoles([Role::findByName($role, 'web')]);

            $this->command->info(sprintf('%-24s role: %s', $email, $role));
        }

        foreach (User::whereIn('email', self::OBSOLETE)->get() as $old) {
            if (DB::table('daily_sale_tickets')->where('user_id', $old->id)->exists()) {
                $this->command->warn($old->email . ' kept: it has bookings');
                continue;
            }
            $old->syncRoles([]);
            $old->delete();
            $this->command->info($old->email . ' removed (old test login)');
        }
    }
}
