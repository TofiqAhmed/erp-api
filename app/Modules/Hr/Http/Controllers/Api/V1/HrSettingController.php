<?php

namespace App\Modules\Hr\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ScopeResolver;
use App\Modules\Hr\Models\HrSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HrSettingController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()->canAny(['employees.view', 'leaves.view-rules', 'leaves.edit-rules']), 403);

        return response()->json(['data' => HrSetting::current()]);
    }

    public function update(Request $request, ScopeResolver $scopeResolver): JsonResponse
    {
        // The rules apply to every branch, so a branch-limited user can't change them.
        abort_unless(
            $request->user()->can('leaves.edit-rules') && $scopeResolver->trueAccessibleBranchIds($request->user()) === null,
            403,
            'Only someone with access to all branches can change these rules.'
        );

        $settings = HrSetting::current();
        $settings->fill($request->validate([
            'leave_days' => ['required', 'integer', 'min:0', 'max:365'],
            'senior_leave_days' => ['required', 'integer', 'min:0', 'max:365'],
            'senior_after_years' => ['required', 'integer', 'min:1', 'max:50'],
            'total_leave_days' => ['sometimes', 'required', 'integer', 'min:0', 'max:365'],
            'max_carry_forward' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000'],
            'leave_allotment' => ['sometimes', 'required', 'in:after_year,at_start,as_earned'],
            'deduct_unpaid_leave' => ['sometimes', 'required', 'boolean'],
        ]))->save();

        return response()->json(['data' => $settings]);
    }
}
