<?php

namespace App\Modules\Access\Services;

use App\Models\User;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use Illuminate\Support\Facades\Cache;

class ScopeResolver
{
    /**
     * Resolve a user's org-scope assignments down to the concrete branch ids
     * they may access.
     *
     * @return list<int>|null null means unrestricted (global scope, no filter to apply).
     */
    public function accessibleBranchIds(User $user): ?array
    {
        $baseBranchIds = Cache::remember(
            "org-scope:branch-ids:{$user->id}",
            now()->addMinutes(5),
            function () use ($user): ?array {
                $assignments = $user->orgScopeAssignments;

                if ($assignments->isEmpty()) {
                    return [];
                }

                $branchIds = collect();

                foreach ($assignments as $assignment) {
                    if ($assignment->scope_type === 'global') {
                        return null;
                    }

                    $branchIds = $branchIds->merge(match ($assignment->scope_type) {
                        'branch' => [$assignment->scope_id],
                        'company' => Branch::query()->where('company_id', $assignment->scope_id)->pluck('id'),
                        'country' => Branch::query()->where('country_id', $assignment->scope_id)->pluck('id'),
                        'region' => Branch::query()
                            ->whereHas('country', fn ($query) => $query->where('region_id', $assignment->scope_id))
                            ->pluck('id'),
                    });
                }

                return $branchIds->unique()->values()->all();
            }
        );

        return $this->narrowBranchIdsByActiveCompany($baseBranchIds);
    }

    /**
     * Resolve a user's org-scope assignments down to the concrete company ids
     * they may access. Used for company-level data (e.g. suppliers) that isn't
     * tied to a single branch.
     *
     * @return list<int>|null null means unrestricted (global scope, no filter to apply).
     */
    public function accessibleCompanyIds(User $user): ?array
    {
        $baseCompanyIds = Cache::remember(
            "org-scope:company-ids:{$user->id}",
            now()->addMinutes(5),
            function () use ($user): ?array {
                $assignments = $user->orgScopeAssignments;

                if ($assignments->isEmpty()) {
                    return [];
                }

                $companyIds = collect();

                foreach ($assignments as $assignment) {
                    if ($assignment->scope_type === 'global') {
                        return null;
                    }

                    $companyIds = $companyIds->merge(match ($assignment->scope_type) {
                        'branch' => [Branch::query()->whereKey($assignment->scope_id)->value('company_id')],
                        'company' => [$assignment->scope_id],
                        'country' => Company::query()->where('country_id', $assignment->scope_id)->pluck('id'),
                        'region' => Company::query()->where('region_id', $assignment->scope_id)->pluck('id'),
                    });
                }

                return $companyIds->filter()->unique()->values()->all();
            }
        );

        return $this->narrowCompanyIdsByActiveCompany($baseCompanyIds);
    }

    public function forgetCacheFor(User $user): void
    {
        Cache::forget("org-scope:branch-ids:{$user->id}");
        Cache::forget("org-scope:company-ids:{$user->id}");
    }

    /**
     * Narrow a user's base branch-id scope down to the single company they
     * are currently "viewing as" via the sidebar company switcher, if any.
     * The override is validated against the user's own scope by the
     * ApplyActiveCompanyScope middleware before it ever reaches here, so
     * this only ever narrows access — it can never widen it.
     *
     * @param  list<int>|null  $baseBranchIds
     * @return list<int>|null
     */
    private function narrowBranchIdsByActiveCompany(?array $baseBranchIds): ?array
    {
        $active = app(ActiveCompanyContext::class);

        if ($active->companyId() === null) {
            return $baseBranchIds;
        }

        $activeBranchIds = $active->branchIds() ?? [];

        if ($baseBranchIds === null) {
            return $activeBranchIds;
        }

        return array_values(array_intersect($baseBranchIds, $activeBranchIds));
    }

    /**
     * @param  list<int>|null  $baseCompanyIds
     * @return list<int>|null
     */
    private function narrowCompanyIdsByActiveCompany(?array $baseCompanyIds): ?array
    {
        $active = app(ActiveCompanyContext::class);
        $activeCompanyId = $active->companyId();

        if ($activeCompanyId === null) {
            return $baseCompanyIds;
        }

        if ($baseCompanyIds === null || in_array($activeCompanyId, $baseCompanyIds, true)) {
            return [$activeCompanyId];
        }

        return [];
    }
}
