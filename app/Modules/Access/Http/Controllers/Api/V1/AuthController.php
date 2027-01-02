<?php

namespace App\Modules\Access\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Http\Requests\LoginRequest;
use App\Modules\Access\Http\Requests\UpdateProfileRequest;
use App\Modules\Access\Models\LoginEvent;
use App\Modules\Access\Services\LoginRecorder;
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
    /** Wrong passwords one address may send in ten minutes, over all accounts. */
    private const FAILURES_PER_ADDRESS = 30;

    public function login(LoginRequest $request, ScopeResolver $scopeResolver, LoginRecorder $recorder): JsonResponse
    {
        $throttleKey = Str::lower($request->string('email')).'|'.$request->ip();

        // Trying one password on many accounts never fills the first counter.
        $addressKey = 'login-failures|'.$request->ip();
        $lockedKey = match (true) {
            RateLimiter::tooManyAttempts($throttleKey, 5) => $throttleKey,
            RateLimiter::tooManyAttempts($addressKey, self::FAILURES_PER_ADDRESS) => $addressKey,
            default => null,
        };

        if ($lockedKey !== null) {
            event(new Lockout($request));
            $recorder->record($request, LoginEvent::LOCKED, email: $request->string('email')->toString());

            $seconds = RateLimiter::availableIn($lockedKey);

            throw ValidationException::withMessages([
                'email' => __('Too many login attempts. Please try again in :seconds seconds.', ['seconds' => $seconds]),
            ]);
        }

        if (! Auth::attempt($request->only('email', 'password'), remember: true)) {
            RateLimiter::hit($throttleKey, 60);
            RateLimiter::hit($addressKey, 600);
            $recorder->record($request, LoginEvent::FAILED, User::query()->where('email', $request->string('email'))->first(), $request->string('email')->toString());

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        if ($request->user('web')?->is_active === false) {
            $recorder->record($request, LoginEvent::BLOCKED, $request->user('web'));
            Auth::guard('web')->logout();

            throw ValidationException::withMessages([
                'email' => __('Your account has been deactivated.'),
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        $event = $recorder->record($request, LoginEvent::LOGIN, $request->user('web'));
        activity()->causedBy($request->user('web'))->withProperties($this->where($event))->log('logged in');

        return $this->me($request, $scopeResolver);
    }

    public function logout(Request $request, LoginRecorder $recorder): JsonResponse
    {
        if ($user = $request->user('web')) {
            $event = $recorder->record($request, LoginEvent::LOGOUT, $user);
            activity()->causedBy($user)->withProperties($this->where($event))->log('logged out');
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
        /** @var User $user */
        $user = $request->user();
        $user->password = Hash::make($request->validated('password'));
        $user->save();

        return $this->me($request, $scopeResolver);
    }

    /**
     * Where a sign-in came from, for the activity log.
     *
     * @return array<string, string>
     */
    private function where(LoginEvent $event): array
    {
        return array_filter([
            'ip' => $event->ip_address,
            'device' => trim(implode(' · ', array_filter([$event->browser, $event->platform, $event->device_type]))),
            'location' => trim(implode(', ', array_filter([$event->city, $event->country]))),
        ]);
    }
}
