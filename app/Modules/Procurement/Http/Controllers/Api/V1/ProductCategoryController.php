<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => ProductCategory::query()->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        $data = $request->validate([
            'parent_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'code' => ['required', 'string', 'max:30', 'unique:product_categories,code'],
            'name' => ['required', 'string', 'max:255'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $category = ProductCategory::create($data);

        return response()->json(['data' => $category], 201);
    }
}
