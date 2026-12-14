<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    /**
     * Display order for the Roles & Permissions page: top-level authority
     * first, then department by department (supervisor before front-line
     * staff), with cross-cutting view-only roles last. Roles aren't always
     * created in this order (new ones get added to the catalog over time),
     * so this can't be left to the roles table's own id/insertion order.
     * Any role not listed here sorts after everything that is.
     *
     * @var list<string>
     */
    private const DISPLAY_ORDER = [
        'Super Admin',
        'CEO',
        'Regional Director',
        'Country Manager',
        'Branch Manager',
        'Procurement/Import Officer',
        'Warehouse/Logistics Officer',
        'Data Entry Operator',
        'Warehouse Staff',
        'Labour',
        'Sales Executive',
        'Salesman',
        'Sales Invoicing Officer',
        'Cash Officer',
        'Driver',
        'Human Resource',
        'Finance Viewer',
    ];

    /**
     * Split into finer ones; the rows are kept but no longer offered.
     *
     * @var list<string>
     */
    private const REPLACED_PERMISSIONS = ['leaves.view', 'leaves.manage'];

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('organization.manage-roles'), 403);

        // With a branch, each role shows what applies there.
        $branchId = $request->validate(['branch_id' => ['nullable', 'integer', 'exists:branches,id']])['branch_id'] ?? null;
        $overrides = $branchId === null
            ? collect()
            : BranchRolePermission::query()->where('branch_id', $branchId)->get()->pluck('permissions', 'role_id');

        $roles = Role::query()->with('permissions:id,name')
            ->whereNotIn('name', $request->user()->rolesNotAssignable())
            ->get()
            ->sortBy(function (Role $role) {
                $index = array_search($role->name, self::DISPLAY_ORDER, true);

                return $index === false ? count(self::DISPLAY_ORDER) : $index;
            })
            ->values()
            ->map(fn (Role $role) => [
                'id' => $role->id,
                'name' => $role->name,
                'permissions' => $overrides->get($role->id) ?? $role->permissions->pluck('name')->reject(fn (string $name) => str_starts_with($name, 'hr.') || in_array($name, self::REPLACED_PERMISSIONS, true))->values(),
                'is_custom' => $overrides->has($role->id),
            ]);

        return response()->json(['data' => $roles]);
    }

    /**
     * Just the role names, in display order, for the role picker on the Users
     * page. Open to anyone who can manage users (not only those who can manage
     * roles), since choosing a role for a user needs the list but not what each
     * role is allowed to do.
     */
    public function options(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()->can('organization.manage-users') || $request->user()->can('organization.manage-roles'),
            403
        );

        $names = Role::query()
            ->whereNotIn('name', $request->user()->rolesNotAssignable())
            ->pluck('name')
            ->sortBy(function (string $name) {
                $index = array_search($name, self::DISPLAY_ORDER, true);

                return $index === false ? count(self::DISPLAY_ORDER) : $index;
            })
            ->values();

        return response()->json(['data' => $names]);
    }

    public function permissions(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('organization.manage-roles'), 403);

        return response()->json(['data' => Permission::query()->where('name', 'not like', 'hr.%')->whereNotIn('name', self::REPLACED_PERMISSIONS)->orderBy('name')->pluck('name')]);
    }
}
