<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Bookings (Daily Cash Book + PNR Tracker) are a fixed rule by role, in code (App\Support\Access::seesAllBookings):
 * Staff see only the entries they added themselves, Admin and SuperAdmin see everyone's.
 * The "bookings.view_all" tick box from the previous migration is removed.
 */
class MakeBookingVisibilityAFixedRoleRule extends Migration
{
    public function up()
    {
        $tables = config('permission.table_names');
        $ids = DB::table($tables['permissions'])->where('name', 'bookings.view_all')->pluck('id');

        DB::table($tables['role_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['model_has_permissions'])->whereIn('permission_id', $ids)->delete();
        DB::table($tables['permissions'])->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down()
    {
        // Nothing to restore: the rule lives in code now (Access::seesAllBookings).
    }
}
