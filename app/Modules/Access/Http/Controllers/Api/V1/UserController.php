<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Http\Requests\StoreUserRequest;
use App\Modules\Access\Http\Requests\UpdateUserRequest;
use App\Modules\Access\Http\Resources\UserResource;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Access\Services\ScopeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class UserController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', User::class);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $users = QueryBuilder::for(User::class)
            ->with('departments')
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->allowedFilters('name', 'email', AllowedFilter::exact('branch_id'), AllowedFilter::exact('company_id'))
            ->allowedSorts('name', 'email', 'created_at')
            ->defaultSort('name')
            ->paginate($request->integer('per_page', 50));

        return UserResource::collection($users)->response();
    }

    public function show(User $user): JsonResponse
    {
        $this->authorize('view', $user);

        return (new UserResource($user->load('departments')))->response();
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = User::create([
            ...collect($data)->only(['name', 'email', 'employee_code', 'company_id', 'branch_id', 'is_active'])->all(),
            'password' => Hash::make($data['password']),
        ]);

        $user->assignRole($data['role']);

        if (! empty($data['department_ids'])) {
            $user->departments()->sync($data['department_ids']);
        }

        OrgScopeAssignment::create([
            'user_id' => $user->id,
            'scope_type' => $data['org_scope']['scope_type'],
            'scope_id' => $data['org_scope']['scope_id'] ?? null,
        ]);

        return (new UserResource($user->load('departments')))->response()->setStatusCode(201);
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $data = $request->validated();

        $user->fill(collect($data)->only(['name', 'email', 'employee_code', 'company_id', 'branch_id', 'is_active'])->all());

        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        $user->save();

        if (isset($data['role'])) {
            $user->syncRoles([$data['role']]);
        }

        if (isset($data['department_ids'])) {
            $user->departments()->sync($data['department_ids']);
        }

        if (isset($data['org_scope'])) {
            $user->orgScopeAssignments()->delete();
            OrgScopeAssignment::create([
                'user_id' => $user->id,
                'scope_type' => $data['org_scope']['scope_type'],
                'scope_id' => $data['org_scope']['scope_id'] ?? null,
            ]);
            $this->scopeResolver->forgetCacheFor($user);
        }

        return (new UserResource($user->load('departments')))->response();
    }

    public function destroy(User $user): JsonResponse
    {
        $this->authorize('delete', $user);

        $user->delete();

        return response()->json(status: 204);
    }
}
