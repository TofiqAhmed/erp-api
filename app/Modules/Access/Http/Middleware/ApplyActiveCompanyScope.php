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
 * Reads the optional X-Active-Company-Id / X-Active-Branch-Id headers the
 * sidebar company switcher sends and, if the requesting user is actually
 * allowed to view that company/branch (per their own org-scope
 * assignments), activates it for the rest of the request. ScopeResolver
 * then narrows every scoped query to it. A branch id, if present, wins and
 * narrows down to that single branch; otherwise a company id narrows to
 * every branch under that company.
 *
 * Only Super Admin may switch companies/branches at all; both headers are
 * ignored for every other role regardless of their own org-scope
 * assignments.
 *
 * An invalid or unauthorized id is silently ignored rather than rejected:
 * these headers only ever narrow what the user already sees, so ignoring a
 * bad value and falling back to the user's normal scope is safe.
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

        if (! $user || ! $user->hasRole(self::SWITCHER_ROLE)) {
            return $next($request);
        }

        if ($this->applyBranchOverride($request, $user)) {
            return $next($request);
        }

        $this->applyCompanyOverride($request, $user);

        return $next($request);
    }

    private function applyBranchOverride(Request $request, User $user): bool
    {
        $header = $request->header('X-Active-Branch-Id');

        if (! is_string($header) || ! ctype_digit($header)) {
            return false;
        }

        $branch = Branch::query()->find((int) $header);

        if (! $branch) {
            return false;
        }

        $accessibleBranchIds = $this->scopeResolver->accessibleBranchIds($user);

        if ($accessibleBranchIds !== null && ! in_array($branch->id, $accessibleBranchIds, true)) {
            return false;
        }

        $this->activeCompanyContext->set($branch->company_id, [$branch->id]);

        return true;
    }

    private function applyCompanyOverride(Request $request, User $user): void
    {
        $header = $request->header('X-Active-Company-Id');

        if (! is_string($header) || ! ctype_digit($header)) {
            return;
        }

        $companyId = (int) $header;
        $accessibleCompanyIds = $this->scopeResolver->accessibleCompanyIds($user);

        if ($accessibleCompanyIds === null || in_array($companyId, $accessibleCompanyIds, true)) {
            $branchIds = Branch::query()->where('company_id', $companyId)->pluck('id')->all();
            $this->activeCompanyContext->set($companyId, $branchIds);
        }
    }
}
