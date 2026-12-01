<?php

namespace Tests\Concerns;

use App\Support\Access;
use Illuminate\Support\Facades\DB;
use LogicException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Tests start from the default role permissions (Admin: everything, Staff: Access::STAFF_DEFAULTS), whatever is
 * ticked on the local Roles & permissions page. Only inside a DatabaseTransactions test, so the change is rolled
 * back after each test and the real settings are never touched (the test cache is the array store).
 */
trait DefaultRolePermissions
{
    protected function useDefaultRolePermissions(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('useDefaultRolePermissions() needs DatabaseTransactions: it would change the real roles.');
        }

        Role::findByName(Access::ADMIN, 'web')->syncPermissions(array_keys(Access::permissions()));
        Role::findByName(Access::STAFF, 'web')->syncPermissions(Access::STAFF_DEFAULTS);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
