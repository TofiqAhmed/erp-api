<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Http\Requests\InviteUsersRequest;
use App\Modules\Access\Http\Requests\StoreUserRequest;
use App\Modules\Access\Http\Requests\UpdateUserRequest;
use App\Modules\Access\Http\Resources\UserResource;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Access\Notifications\UserInvitation;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Services\EmployeeAccount;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class UserController extends Controller
{
    public function __construct(private readonly ScopeResolver $scopeResolver) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', User::class);

        $branchIds = $this->scopeResolver->accessibleBranchIds($request->user());

        $users = QueryBuilder::for(User::class)
            ->with(['departments', 'orgScopeAssignments'])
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

        return (new UserResource($user->load(['departments', 'orgScopeAssignments'])))->response();
    }

    public function store(StoreUserRequest $request, EmployeeAccount $accounts): JsonResponse
    {
        $data = $request->validated();
        $this->ensureScopeIsAllowed($request, $data);

        // Looked up inside the signed-in person's own branches.
        $employee = empty($data['employee_id']) ? null : Employee::query()->findOrFail($data['employee_id']);

        $user = User::create([
            ...collect($data)->only(['name', 'email', 'employee_code', 'company_id', 'branch_id', 'is_active'])->all(),
            'password' => Hash::make($data['password']),
        ]);

        $user->assignRole($this->rolesFrom($data));

        if ($employee !== null) {
            $accounts->link($employee, $user);
        }

        if (! empty($data['department_ids'])) {
            $user->departments()->sync($data['department_ids']);
        }

        OrgScopeAssignment::create([
            'user_id' => $user->id,
            'scope_type' => $data['org_scope']['scope_type'],
            'scope_id' => $data['org_scope']['scope_id'] ?? null,
        ]);

        return (new UserResource($user->load(['departments', 'orgScopeAssignments'])))->response()->setStatusCode(201);
    }

    /**
     * Emails an invitation to each address. An address whose email can't be
     * sent is reported back, and no new account is kept for it.
     */
    public function invite(InviteUsersRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->ensureScopeIsAllowed($request, $data);

        // Re-inviting changes the person's role and access, so it needs the
        // same rights as editing them. Checked for all before anything is sent.
        User::whereIn('email', $data['emails'])->get()
            ->each(fn (User $user) => $this->authorize('update', $user));

        $sent = [];
        $failed = [];

        foreach ($data['emails'] as $email) {
            try {
                DB::transaction(function () use ($request, $data, $email): void {
                    $user = User::firstOrNew(['email' => $email]);

                    if (! $user->exists) {
                        $user->fill(['name' => Str::before($email, '@'), 'password' => Str::random(40), 'is_active' => false]);
                    }

                    $user->fill(['company_id' => $data['company_id'] ?? null, 'branch_id' => $data['branch_id'] ?? null]);
                    $user->forceFill(['invited_at' => now()])->save();
                    $user->syncRoles($this->rolesFrom($data));
                    $user->orgScopeAssignments()->delete();
                    OrgScopeAssignment::create([
                        'user_id' => $user->id,
                        'scope_type' => $data['org_scope']['scope_type'],
                        'scope_id' => $data['org_scope']['scope_id'] ?? null,
                    ]);
                    $this->scopeResolver->forgetCacheFor($user);

                    $notification = new UserInvitation(
                        Password::broker('invites')->createToken($user),
                        $request->user()->name,
                        $data['note'] ?? null,
                    );

                    // Some SMTP servers (Mailtrap's sandbox among them) limit
                    // how many emails may be sent per second.
                    retry(3, fn () => $user->notify($notification), 1100);
                });

                $sent[] = $email;
            } catch (TransportExceptionInterface $exception) {
                report($exception);
                $failed[] = $email;
            }
        }

        return response()->json(['sent' => $sent, 'failed' => $failed]);
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $data = $request->validated();
        $this->ensureScopeIsAllowed($request, $data);
        $this->ensureOwnRightsAreKept($request, $user, $data);

        $user->fill(collect($data)->only(['name', 'email', 'employee_code', 'company_id', 'branch_id', 'is_active'])->all());

        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        $user->save();

        if (isset($data['roles']) || isset($data['role'])) {
            $user->syncRoles($this->rolesFrom($data));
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

        return (new UserResource($user->load(['departments', 'orgScopeAssignments'])))->response();
    }

    /**
     * Someone limited to certain branches may only place a user inside those
     * branches: they can't hand out global (or any wider) access than they
     * have themselves.
     *
     * @param  array<string, mixed>  $data
     */
    private function ensureScopeIsAllowed(Request $request, array $data): void
    {
        $allowed = $this->scopeResolver->accessibleBranchIds($request->user());

        if ($allowed === null) {
            return;
        }

        $scope = $data['org_scope'] ?? null;

        abort_if(
            $scope !== null && ($scope['scope_type'] !== 'branch' || ! in_array((int) ($scope['scope_id'] ?? 0), $allowed, true)),
            403,
            'You can only give a user access to your own branches.'
        );

        abort_if(
            ($data['branch_id'] ?? null) !== null && ! in_array((int) $data['branch_id'], $allowed, true),
            403,
            'You can only place a user in your own branches.'
        );
    }

    /**
     * Nobody but a Super Admin widens their own rights: someone who may manage
     * users could otherwise give themselves any role.
     *
     * @param  array<string, mixed>  $data
     */
    private function ensureOwnRightsAreKept(Request $request, User $user, array $data): void
    {
        if (! $request->user()->is($user) || $user->isSuperAdmin()) {
            return;
        }

        $scope = fn (?string $type, mixed $id): string => $type.':'.($type === 'global' ? '' : (int) $id);
        $current = $user->orgScopeAssignments()->get();

        $changed = ((isset($data['roles']) || isset($data['role']))
                && collect($this->rolesFrom($data))->sort()->values()->all() !== $user->getRoleNames()->sort()->values()->all())
            || (array_key_exists('branch_id', $data) && (int) $data['branch_id'] !== (int) $user->branch_id)
            || (isset($data['org_scope'])
                && $current->map(fn (OrgScopeAssignment $row) => $scope($row->scope_type, $row->scope_id))->all()
                    !== [$scope($data['org_scope']['scope_type'], $data['org_scope']['scope_id'] ?? null)]);

        abort_if($changed, 403, 'Only a Super Admin can change your own role, branch or access.');
    }

    /**
     * The roles asked for: the list, or the single role of older clients.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function rolesFrom(array $data): array
    {
        return array_values(array_unique($data['roles'] ?? [$data['role']]));
    }

    public function destroy(User $user): JsonResponse
    {
        $this->authorize('delete', $user);

        // Purchase orders, stock entries and the like keep who made them, so
        // the database refuses to remove such a user.
        try {
            DB::transaction(function () use ($user): void {
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->tokens()->delete();
                $user->delete();
            });
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23000') {
                throw $exception;
            }

            abort(422, "{$user->name} has records in the system and cannot be deleted. Deactivate this user instead.");
        }

        return response()->json(status: 204);
    }
}
