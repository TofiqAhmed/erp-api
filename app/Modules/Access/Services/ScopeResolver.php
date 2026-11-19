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
        return Cache::remember(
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
        return Cache::remember(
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
    }

    public function forgetCacheFor(User $user): void
    {
        Cache::forget("org-scope:branch-ids:{$user->id}");
        Cache::forget("org-scope:company-ids:{$user->id}");
    }
}
