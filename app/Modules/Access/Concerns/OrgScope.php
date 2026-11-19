<?php

namespace App\Modules\Access\Concerns;

use App\Modules\Access\Services\ScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class OrgScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $user = Auth::user();

        if (! $user) {
            return;
        }

        $branchIds = app(ScopeResolver::class)->accessibleBranchIds($user);

        if ($branchIds === null) {
            return;
        }

        $builder->whereIn($model->getTable().'.branch_id', $branchIds);
    }
}
