<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Cheapest Flight Finder module permission (App\Support\Access::MODULES). Admin and Staff get it to start with;
 * the SuperAdmin can untick it on Roles & permissions. Safe to run again.
 */
class AddFlightFinderPermission extends Migration
{
    private const PERMISSION = 'module.flight_finder';
    private const GUARD = 'web';
    private const ROLES = ['Admin', 'Staff'];

    public function up()
    {
        $tables = config('permission.table_names');
        $now = now();

        $permissionId = DB::table($tables['permissions'])->where('guard_name', self::GUARD)->where('name', self::PERMISSION)->value('id')
            ?: DB::table($tables['permissions'])->insertGetId([
                'name' => self::PERMISSION, 'guard_name' => self::GUARD, 'created_at' => $now, 'updated_at' => $now,
            ]);

        $roleIds = DB::table($tables['roles'])->where('guard_name', self::GUARD)->whereIn('name', self::ROLES)->pluck('id');
        foreach ($roleIds as $roleId) {
            $exists = DB::table($tables['role_has_permissions'])
                ->where('permission_id', $permissionId)->where('role_id', $roleId)->exists();
            if (!$exists) {
                DB::table($tables['role_has_permissions'])->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down()
    {
        $tables = config('permission.table_names');
        $ids = DB::table($tables['permissions'])->where('name', self::PERMISSION)->pluck('id');

        DB::table($tables['role_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['model_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['permissions'])->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
