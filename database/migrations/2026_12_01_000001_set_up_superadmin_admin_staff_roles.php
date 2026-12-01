<?php

use App\Models\User;
use App\Support\Access;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Role-based access with Spatie laravel-permission: three roles (SuperAdmin, Admin, Staff) and one permission
 * per module / extra right (App\Support\Access).
 *
 * Starting point (change it afterwards on Members and Roles & permissions):
 *  - SuperAdmin: qa@techswivel.com (if that account doesn't exist: the first account that had the old admin role)
 *  - Admin: Sanat (sanat.sango@gmail.com); the Admin role starts with every permission
 *  - Staff: everyone else; the Staff role starts with Query, PNR Tracker, Daily Cash Book and Ticket Rebranding
 * The old roles (admin, seller, buyer, user, Test) and the old unused permissions are removed.
 */
class SetUpSuperadminAdminStaffRoles extends Migration
{
    private const SUPER_ADMIN_EMAILS = ['qa@techswivel.com'];
    private const ADMIN_EMAILS = ['sanat.sango@gmail.com'];
    private const GUARD = 'web';

    public function up()
    {
        $tables = config('permission.table_names');
        $modelKey = config('permission.column_names.model_morph_key', 'model_id');
        $userType = (new User())->getMorphClass();
        $now = now();

        // accounts that had the old "admin" role (fallback SuperAdmin)
        $oldAdminRoleIds = DB::table($tables['roles'])->where('guard_name', self::GUARD)->get(['id', 'name'])
            ->filter(function ($role) {
                return strcasecmp($role->name, 'admin') === 0;
            })->pluck('id');
        $oldAdminUserIds = DB::table($tables['model_has_roles'])->whereIn('role_id', $oldAdminRoleIds)
            ->where('model_type', $userType)->orderBy($modelKey)->pluck($modelKey);

        // 1. the three roles ("admin" becomes "Admin": names are compared without case in MySQL)
        $roleIds = [];
        foreach (array_keys(Access::ROLES) as $name) {
            $existing = DB::table($tables['roles'])->where('guard_name', self::GUARD)->get(['id', 'name'])
                ->first(function ($role) use ($name) {
                    return strcasecmp($role->name, $name) === 0;
                });
            if ($existing) {
                DB::table($tables['roles'])->where('id', $existing->id)->update(['name' => $name, 'updated_at' => $now]);
                $roleIds[$name] = $existing->id;
            } else {
                $roleIds[$name] = DB::table($tables['roles'])->insertGetId(['name' => $name, 'guard_name' => self::GUARD, 'created_at' => $now, 'updated_at' => $now]);
            }
        }

        // 2. permissions
        $permissionIds = [];
        foreach (array_keys(Access::permissions()) as $name) {
            $id = DB::table($tables['permissions'])->where('guard_name', self::GUARD)->where('name', $name)->value('id');
            $permissionIds[$name] = $id ?: DB::table($tables['permissions'])->insertGetId(['name' => $name, 'guard_name' => self::GUARD, 'created_at' => $now, 'updated_at' => $now]);
        }

        // 3. what each role can do (SuperAdmin needs none: it is allowed everything)
        DB::table($tables['role_has_permissions'])->whereIn('role_id', array_values($roleIds))->delete();
        $grants = [
            Access::ADMIN => array_keys(Access::permissions()),
            Access::STAFF => Access::STAFF_DEFAULTS,
        ];
        foreach ($grants as $role => $names) {
            foreach ($names as $name) {
                DB::table($tables['role_has_permissions'])->insert(['permission_id' => $permissionIds[$name], 'role_id' => $roleIds[$role]]);
            }
        }

        // 4. one role per member
        $users = DB::table('users')->orderBy('id')->get(['id', 'email']);
        $hasEmail = function ($user, array $emails) {
            foreach ($emails as $email) {
                if (strcasecmp(trim((string) $user->email), $email) === 0) {
                    return true;
                }
            }

            return false;
        };
        $superAdminIds = $users->filter(function ($user) use ($hasEmail) {
            return $hasEmail($user, self::SUPER_ADMIN_EMAILS);
        })->pluck('id')->all();
        if (!$superAdminIds) {
            $fallback = $oldAdminUserIds->first() ?: optional($users->first())->id;
            $superAdminIds = $fallback ? [$fallback] : [];
        }

        DB::table($tables['model_has_roles'])->where('model_type', $userType)->delete();
        foreach ($users as $user) {
            if (in_array($user->id, $superAdminIds, true)) {
                $role = Access::SUPER_ADMIN;
            } elseif ($hasEmail($user, self::ADMIN_EMAILS)) {
                $role = Access::ADMIN;
            } else {
                $role = Access::STAFF;
            }
            DB::table($tables['model_has_roles'])->insert(['role_id' => $roleIds[$role], 'model_type' => $userType, $modelKey => $user->id]);
        }

        // 5. remove the old roles and permissions (the pivot tables have no foreign keys here, so clean them too)
        $oldRoleIds = DB::table($tables['roles'])->whereNotIn('id', array_values($roleIds))->pluck('id');
        DB::table($tables['model_has_roles'])->whereIn('role_id', $oldRoleIds)->delete();
        DB::table($tables['role_has_permissions'])->whereIn('role_id', $oldRoleIds)->delete();
        DB::table($tables['roles'])->whereIn('id', $oldRoleIds)->delete();

        $oldPermissionIds = DB::table($tables['permissions'])->whereNotIn('id', array_values($permissionIds))->pluck('id');
        DB::table($tables['model_has_permissions'])->whereIn('permission_id', $oldPermissionIds)->delete();
        DB::table($tables['role_has_permissions'])->whereIn('permission_id', $oldPermissionIds)->delete();
        DB::table($tables['permissions'])->whereIn('id', $oldPermissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down()
    {
        // Not reversible automatically: the old roles (admin, seller, buyer, user, Test) and who had them are gone.
        // Restore the role tables from a backup if they are ever needed again.
    }
}
