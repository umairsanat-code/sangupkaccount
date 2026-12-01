<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Access;
use App\Traits\LogsActivity;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles & permissions (SuperAdmin only: the URL "roles" maps to SuperAdmin in Access::PATHS):
 * tick which modules and extra rights the Admin and Staff roles have. The SuperAdmin always has everything.
 */
class RolePermissionController extends Controller
{
    use LogsActivity;

    private const EDITABLE = [Access::ADMIN, Access::STAFF];

    public function edit()
    {
        $granted = [];
        foreach (self::EDITABLE as $name) {
            $granted[$name] = Role::findByName($name, 'web')->permissions->pluck('name')->all();
        }
        $counts = [];
        foreach (array_keys(Access::ROLES) as $name) {
            $counts[$name] = User::role($name)->count();
        }

        return view('admin.roles.permissions', [
            'modules'    => Access::MODULES,
            'extras'     => Access::EXTRAS,
            'roleLabels' => Access::ROLES,
            'editable'   => self::EDITABLE,
            'granted'    => $granted,
            'counts'     => $counts,
        ]);
    }

    public function update(Request $request)
    {
        $all = array_keys(Access::permissions());
        $data = $request->validate([
            'permissions'     => 'nullable|array',
            'permissions.*'   => 'array',
            'permissions.*.*' => ['string', Rule::in($all)],
        ]);

        $changes = [];
        foreach (self::EDITABLE as $name) {
            $role = Role::findByName($name, 'web');
            $before = $role->permissions->pluck('name')->all();
            $after = array_values(array_intersect($all, $data['permissions'][$name] ?? []));
            $role->syncPermissions($after);

            $added = array_diff($after, $before);
            $removed = array_diff($before, $after);
            if ($added || $removed) {
                $changes[] = Access::ROLES[$name] . ': ' . implode(', ', array_filter([
                    $added ? '+ ' . implode(', ', array_map([Access::class, 'label'], $added)) : null,
                    $removed ? '− ' . implode(', ', array_map([Access::class, 'label'], $removed)) : null,
                ]));
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if ($changes) {
            $this->logActivity('roles_update', 'Roles & permissions changed. ' . implode(' | ', $changes));
        }
        toastr()->success($changes ? 'Roles & permissions saved.' : 'Nothing changed.');

        return redirect()->route('roles.edit');
    }
}
