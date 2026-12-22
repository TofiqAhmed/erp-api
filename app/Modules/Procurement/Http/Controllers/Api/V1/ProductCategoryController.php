<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Http\JsonResponse;

/**
 * Categories are Tally stock groups (see TallyCatalogSyncService), so they
 * are only listed here.
 */
class ProductCategoryController extends Controller
{
    /**
     * A flat list; the client builds the tree from parent_id. products_count
     * covers only products directly in that category.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => ProductCategory::query()->withCount('products')->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }
}
