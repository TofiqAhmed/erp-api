<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Http\Requests\StoreProductRequest;
use App\Modules\Procurement\Http\Requests\UpdateProductRequest;
use App\Modules\Procurement\Http\Resources\ProductResource;
use App\Modules\Procurement\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);

        $products = QueryBuilder::for(Product::class)
            ->with(['category', 'defaultUom'])
            ->allowedFilters('name', 'sku', AllowedFilter::exact('category_id'), AllowedFilter::exact('is_active'))
            ->allowedSorts('name', 'sku', 'created_at')
            ->defaultSort('name')
            ->paginate($request->integer('per_page', 50));

        return ProductResource::collection($products)->response();
    }

    public function show(Product $product): JsonResponse
    {
        abort_unless(request()->user()->can('products.view'), 403);

        return (new ProductResource($product->load(['category', 'defaultUom'])))->response();
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = Product::create($request->validated());

        return (new ProductResource($product->load(['category', 'defaultUom'])))->response()->setStatusCode(201);
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $product->update($request->validated());

        return (new ProductResource($product->load(['category', 'defaultUom'])))->response();
    }

    public function destroy(Product $product): JsonResponse
    {
        abort_unless(request()->user()->can('products.manage'), 403);

        $product->delete();

        return response()->json(status: 204);
    }
}
