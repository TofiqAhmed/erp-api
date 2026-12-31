<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Models\BranchRolePermission;
use App\Modules\Access\Services\ScopeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        'Inventory Counter',
        'Labour',
        'Sales & Marketing Manager',
        'Sales Executive',
        'Sales Invoicing Officer',
        'Cash Officer',
        'Driver',
        'Human Resource',
        'Executive Accountant',
        'Accountant',
        'Tally Agent',
    ];

    /**
     * Split into finer ones; the rows are kept but no longer offered.
     *
     * @var list<string>
     */
    private const REPLACED_PERMISSIONS = ['leaves.view', 'leaves.manage'];

    public function index(Request $request, ScopeResolver $scopes): JsonResponse
    {
        abort_unless($request->user()->can('organization.manage-roles'), 403);

        // With a branch, each role shows what applies there.
        $branchId = $request->validate(['branch_id' => ['nullable', 'integer', 'exists:branches,id']])['branch_id'] ?? null;
        $overrides = $branchId === null
            ? collect()
            : BranchRolePermission::query()->where('branch_id', $branchId)->get()->pluck('permissions', 'role_id');

        // On the default list, the branches whose own list for a role means
        // a change here does not reach that role's users there.
        $customBranches = $branchId !== null
            ? collect()
            : BranchRolePermission::query()->join('branches', 'branches.id', '=', 'branch_role_permissions.branch_id')
                ->orderBy('branches.name')
                ->get(['branch_role_permissions.role_id', 'branches.id', 'branches.name'])
                ->groupBy('role_id')
                ->map(fn ($rows) => $rows->map(fn ($row) => ['id' => $row->id, 'name' => $row->name])->values());

        // Users holding each role, counted straight from the pivot table.
        $userCounts = DB::table(config('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->groupBy('role_id')
            ->pluck(DB::raw('count(*)'), 'role_id');

        // Their names, but only of users in branches the reader may see.
        $branchIds = $scopes->trueAccessibleBranchIds($request->user());

        $users = User::query()
            ->has('roles')
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->with(['branch:id,name', 'roles:id'])
            ->orderBy('name')
            ->get();

        $roles = Role::query()
            ->with('permissions:id,name')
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
                'custom_branches' => $customBranches->get($role->id, []),
                'users_count' => (int) ($userCounts[$role->id] ?? 0),
                'users' => $users->filter(fn (User $user): bool => $user->roles->contains('id', $role->id))->map(fn (User $user): array => [
                    ...$user->only(['id', 'name', 'email', 'is_active']),
                    'branch' => $user->branch?->name,
                ])->values(),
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
