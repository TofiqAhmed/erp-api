<?php

namespace App\Modules\Access\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps one request from loading a whole table into memory. The web app's own
 * lists ask for 5,000 rows at most.
 */
class LimitPageSize
{
    private const MAX = 5000;

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->query->has('per_page')) {
            $asked = $request->query->all()['per_page'];

            if (is_numeric($asked) && $asked > self::MAX) {
                $request->query->set('per_page', (string) self::MAX);
            }
        }

        return $next($request);
    }
}
