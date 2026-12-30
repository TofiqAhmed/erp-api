<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Services\PackSizeService;
use App\Modules\Procurement\Http\Requests\UpdateProductRequest;
use App\Modules\Procurement\Http\Resources\ProductResource;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Services\ProductSorts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Products come from Tally stock items (see TallyCatalogSyncService), so they
 * are neither created nor deleted here, and only the fields Tally does not
 * hold can be edited.
 */
class ProductController extends Controller
{
    public function __construct(private readonly PackSizeService $packs) {}

    public function index(Request $request, ProductSorts $sorts): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);

        $products = $this->filteredProducts()
            ->with(['category', 'defaultUom', 'weightUom'])
            ->allowedSorts(...$sorts->all())
            // Settles equals, so no product is repeated or missed between pages.
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($request->integer('per_page', 50));

        foreach ($products as $product) {
            $product->tallyPcsPerUnit = $this->packs->fixed($product);
        }

        return ProductResource::collection($products)->response();
    }

    /**
     * category_id includes sub-categories, in_category only the category
     * itself, and search needs every word to appear in the name or part number.
     *
     * @return QueryBuilder<Product>
     */
    private function filteredProducts(): QueryBuilder
    {
        return QueryBuilder::for(Product::class)
            ->allowedFilters(
                'name',
                'sku',
                AllowedFilter::callback('category_id', fn ($query, $value) => $query->whereIn('category_id', ProductCategory::subtreeIds((array) $value))),
                AllowedFilter::exact('in_category', 'category_id'),
                AllowedFilter::exact('is_active'),
                AllowedFilter::callback('origin', function ($query, $value): void {
                    $origins = array_intersect((array) $value, [Product::ORIGIN_IMPORT, Product::ORIGIN_LOCAL]);

                    // Both (or neither) selected means no narrowing.
                    if (count($origins) === 1) {
                        $query->origin(reset($origins));
                    }
                }),
                AllowedFilter::callback('search', function ($query, $value): void {
                    foreach (preg_split('/\s+/', implode(',', (array) $value), -1, PREG_SPLIT_NO_EMPTY) as $word) {
                        $like = '%'.addcslashes($word, '%_\\').'%';

                        $query->where(fn ($match) => $match->where('name', 'like', $like)->orWhere('part_no', 'like', $like));
                    }
                }),
            );
    }

    public function show(Product $product): JsonResponse
    {
        abort_unless(request()->user()->can('products.view'), 403);
        $product->tallyPcsPerUnit = $this->packs->fixed($product);

        return (new ProductResource($product->load(['category', 'defaultUom', 'weightUom'])))->response();
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $data = $request->validated();
        $product->tallyPcsPerUnit = $this->packs->fixed($product);
        abort_if(isset($data['pcs_per_unit']) && $product->tallyPcsPerUnit !== null, 422, 'The pack size of this product comes from Tally.');
        $product->update(Arr::except($data, 'pcs_per_unit'));

        if (array_key_exists('pcs_per_unit', $data)) {
            $product->confirmPcsPerUnit($data['pcs_per_unit'] === null ? null : (int) $data['pcs_per_unit'], $request->user()->id);
        }

        return (new ProductResource($product->load(['category', 'defaultUom', 'weightUom'])))->response();
    }
}
