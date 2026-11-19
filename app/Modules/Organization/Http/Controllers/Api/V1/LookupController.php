<?php

namespace App\Modules\Organization\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LookupController extends Controller
{
    public function regions(): JsonResponse
    {
        return response()->json(['data' => Region::query()->orderBy('name')->get(['id', 'code', 'name'])]);
    }

    public function countries(): JsonResponse
    {
        return response()->json([
            'data' => Country::query()->orderBy('name')->get(['id', 'iso2', 'iso3', 'name', 'region_id']),
        ]);
    }

    public function currencies(): JsonResponse
    {
        return response()->json(['data' => Currency::query()->orderBy('code')->get()]);
    }

    public function companies(): JsonResponse
    {
        return response()->json([
            'data' => Company::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'country_id', 'region_id']),
        ]);
    }

    /**
     * Companies the current user may switch the sidebar company switcher
     * to, i.e. their own org-scope — not the full company list `companies()`
     * returns for admin forms.
     */
    public function myCompanies(Request $request, ScopeResolver $scopeResolver): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $companyIds = $scopeResolver->accessibleCompanyIds($user);

        $query = Company::query()->where('is_active', true);

        if ($companyIds !== null) {
            $query->whereIn('id', $companyIds);
        }

        return response()->json([
            'data' => $query->orderBy('name')->get(['id', 'name', 'country_id', 'region_id']),
        ]);
    }
}
