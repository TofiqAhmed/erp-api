<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Http\Requests\LoginRequest;
use App\Modules\Access\Http\Requests\UpdateProfileRequest;
use App\Modules\Access\Services\PermissionResolver;
use App\Modules\Access\Services\ScopeResolver;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(LoginRequest $request, ScopeResolver $scopeResolver): JsonResponse
    {
        $throttleKey = Str::lower($request->string('email')).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            event(new Lockout($request));

            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'email' => __('Too many login attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]),
            ]);
        }

        if (! Auth::attempt($request->only('email', 'password'), remember: true)) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        if ($request->user('web')?->is_active === false) {
            Auth::guard('web')->logout();

            throw ValidationException::withMessages([
                'email' => __('Your account has been deactivated.'),
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        activity()->causedBy($request->user('web'))->log('logged in');

        return $this->me($request, $scopeResolver);
    }

    public function logout(Request $request): JsonResponse
    {
        if ($user = $request->user('web')) {
            activity()->causedBy($user)->log('logged out');
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => __('Logged out.')]);
    }

    public function me(Request $request, ScopeResolver $scopeResolver): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->load(['company:id,name', 'branch:id,name,code', 'departments:id,name', 'orgScopeAssignments']);

        $branchIds = $scopeResolver->accessibleBranchIds($user);

        return response()->json([
            'user' => $user->only(['id', 'name', 'email']),
            'company' => $user->company,
            'branch' => $user->branch,
            'departments' => $user->departments,
            'roles' => $user->getRoleNames(),
            'permissions' => app(PermissionResolver::class)->permissionsFor($user),
            'org_scope' => $user->orgScopeAssignments->map->only(['scope_type', 'scope_id']),
            'accessible_branch_ids' => $branchIds,
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request, ScopeResolver $scopeResolver): JsonResponse
    {
        $data = $request->validated();

        /** @var User $user */
        $user = $request->user();
        $user->name = $data['name'];
        $user->email = $data['email'];

        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
        }

        $user->save();

        return $this->me($request, $scopeResolver);
    }
}
