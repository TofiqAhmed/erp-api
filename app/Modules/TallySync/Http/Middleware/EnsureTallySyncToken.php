<?php

namespace App\Modules\TallySync\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only the on-site sync agent's token through. Sanctum's own ability
 * check is not enough here: a signed-in browser session and any
 * wildcard ("*") token pass every ability check, so this requires a real
 * personal access token that carries exactly the tally:sync ability.
 */
class EnsureTallySyncToken
{
    public const ABILITY = 'tally:sync';

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken
            || in_array('*', $token->abilities ?? [], true)
            || ! in_array(self::ABILITY, $token->abilities ?? [], true)) {
            return response()->json(['message' => 'This endpoint is only for the Tally sync agent.'], 403);
        }

        return $next($request);
    }
}
