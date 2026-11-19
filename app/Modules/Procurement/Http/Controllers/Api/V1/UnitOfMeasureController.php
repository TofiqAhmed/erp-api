<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UnitOfMeasureController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => UnitOfMeasure::query()->orderBy('code')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'unique:units_of_measure,code'],
            'name' => ['required', 'string', 'max:255'],
            'base_unit_id' => ['nullable', 'integer', 'exists:units_of_measure,id'],
            'conversion_factor' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $unit = UnitOfMeasure::create($data);

        return response()->json(['data' => $unit], 201);
    }
}
