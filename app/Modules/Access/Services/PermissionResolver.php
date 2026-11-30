<?php

namespace App\Modules\Access\Services;

use App\Models\User;
use App\Modules\Access\Models\BranchRolePermission;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;

/**
 * What a user may do, taking their branch into account: a role's permissions
 * can be set differently for each branch. The branch that counts is the user's
 * own; users without one get the roles' default permissions.
 */
class PermissionResolver
{
    public const SUPER_ADMIN = 'Super Admin';

    public function allows(User $user, string $permission): bool
    {
        $overrides = $this->overridesFor($user);

        // Nothing customised for this user's branch: the defaults apply.
        if ($overrides->isEmpty()) {
            return $user->checkPermissionTo($permission);
        }

        if ($user->permissions->contains('name', $permission)) {
            return true;
        }

        // A user holding several roles gets whatever any one of them allows.
        return $user->roles->contains(fn ($role) => $overrides->has($role->id)
            ? in_array($permission, $overrides->get($role->id), true)
            : $role->hasPermissionTo($permission));
    }

    /**
     * @return Collection<int, string>
     */
    public function permissionsFor(User $user): Collection
    {
        if ($this->overridesFor($user)->isEmpty()) {
            return $user->getAllPermissions()->pluck('name')->values();
        }

        return Permission::query()->pluck('name')
            ->filter(fn (string $permission) => $this->allows($user, $permission))
            ->values();
    }

    /**
     * Permission lists replacing the defaults in the user's branch, keyed by
     * role id. Super Admin is never restricted.
     *
     * @return Collection<int, array<int, string>>
     */
    private function overridesFor(User $user): Collection
    {
        if ($user->branch_id === null || $user->hasRole(self::SUPER_ADMIN)) {
            return collect();
        }

        return BranchRolePermission::query()
            ->where('branch_id', $user->branch_id)
            ->whereIn('role_id', $user->roles->pluck('id'))
            ->get()
            ->pluck('permissions', 'role_id');
    }
}
