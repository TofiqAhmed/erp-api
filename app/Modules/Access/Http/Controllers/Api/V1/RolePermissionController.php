<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Models\BranchRolePermission;
use App\Modules\Access\Services\PermissionResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

class RolePermissionController extends Controller
{
    /**
     * Set a role's permissions, either for one branch or, with no branch, the
     * default used everywhere that hasn't been customised.
     */
    public function update(Request $request, Role $role): JsonResponse
    {
        $this->guard($request, $role);

        $data = $request->validate([
            'branch_id' => ['present', 'nullable', 'integer', 'exists:branches,id'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', 'distinct', 'exists:permissions,name'],
        ]);

        if ($data['branch_id'] === null) {
            $role->syncPermissions($data['permissions']);
        } else {
            BranchRolePermission::query()->updateOrCreate(
                ['branch_id' => $data['branch_id'], 'role_id' => $role->id],
                ['permissions' => array_values($data['permissions']), 'updated_by' => $request->user()->id],
            );
        }

        $this->record($request, $role, $data['branch_id'], $data['permissions'], 'role permissions updated');

        return response()->json(['message' => 'Permissions saved.']);
    }

    /**
     * Drop a branch's own settings so the role follows the default again.
     */
    public function destroy(Request $request, Role $role): JsonResponse
    {
        $this->guard($request, $role);

        $data = $request->validate(['branch_id' => ['required', 'integer', 'exists:branches,id']]);

        BranchRolePermission::query()->where('branch_id', $data['branch_id'])->where('role_id', $role->id)->delete();

        $this->record($request, $role, (int) $data['branch_id'], null, 'role permissions reset to default');

        return response()->json(['message' => 'Reset to default.']);
    }

    private function guard(Request $request, Role $role): void
    {
        abort_unless($request->user()->hasRole(PermissionResolver::SUPER_ADMIN), 403);

        // Restricting Super Admin could lock everyone out of this screen.
        abort_if($role->name === PermissionResolver::SUPER_ADMIN, 422, 'Super Admin always has every permission.');
    }

    /**
     * @param  array<int, string>|null  $permissions
     */
    private function record(Request $request, Role $role, ?int $branchId, ?array $permissions, string $event): void
    {
        activity()
            ->causedBy($request->user())
            ->withProperties(['role' => $role->name, 'branch_id' => $branchId, 'permissions' => $permissions])
            ->log($event);
    }
}
