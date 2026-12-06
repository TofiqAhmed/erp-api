<?php

namespace App\Modules\Access\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the access of someone who was deactivated while still signed in.
 */
class RejectDeactivatedUser
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user('sanctum')?->is_active === false) {
            Auth::guard('web')->logout();

            return response()->json(['message' => 'Your account has been deactivated.'], 401);
        }

        return $next($request);
    }
}
