<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('organization.manage-roles'), 403);

        $roles = Role::query()->with('permissions:id,name')->get()->map(fn (Role $role) => [
            'id' => $role->id,
            'name' => $role->name,
            'permissions' => $role->permissions->pluck('name'),
        ]);

        return response()->json(['data' => $roles]);
    }

    public function permissions(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('organization.manage-roles'), 403);

        return response()->json(['data' => Permission::query()->orderBy('name')->pluck('name')]);
    }
}
