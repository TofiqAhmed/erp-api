<?php

namespace App\Modules\Access\Http\Middleware;

use App\Models\User;
use App\Modules\Access\Services\ActiveCompanyContext;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Organization\Models\Branch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the optional X-Active-Company-Id header the sidebar company
 * switcher sends and, if the requesting user is actually allowed to view
 * that company (per their own org-scope assignments), activates it for the
 * rest of the request. ScopeResolver then narrows every scoped query to it.
 *
 * Only Super Admin may switch companies at all; the header is ignored for
 * every other role regardless of their own org-scope assignments.
 *
 * An invalid or unauthorized company id is silently ignored rather than
 * rejected: this header only ever narrows what the user already sees, so
 * ignoring a bad value and falling back to the user's normal scope is safe.
 */
class ApplyActiveCompanyScope
{
    private const SWITCHER_ROLE = 'Super Admin';

    public function __construct(
        private ScopeResolver $scopeResolver,
        private ActiveCompanyContext $activeCompanyContext,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $header = $request->header('X-Active-Company-Id');

        if ($user && $user->hasRole(self::SWITCHER_ROLE) && is_string($header) && ctype_digit($header)) {
            $companyId = (int) $header;
            $accessibleCompanyIds = $this->scopeResolver->accessibleCompanyIds($user);

            if ($accessibleCompanyIds === null || in_array($companyId, $accessibleCompanyIds, true)) {
                $branchIds = Branch::query()->where('company_id', $companyId)->pluck('id')->all();
                $this->activeCompanyContext->set($companyId, $branchIds);
            }
        }

        return $next($request);
    }
}
