<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Http\Requests\ImportProductsRequest;
use App\Modules\Procurement\Http\Requests\StoreProductRequest;
use App\Modules\Procurement\Http\Requests\UpdateProductRequest;
use App\Modules\Procurement\Http\Resources\ProductResource;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Services\ProductStockItemImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    public function __construct(private ProductStockItemImportService $importer) {}

    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.view'), 403);

        $products = $this->filteredProducts()
            ->with(['category', 'defaultUom', 'weightUom'])
            ->allowedSorts('name', 'sku', 'created_at')
            ->defaultSort('name')
            ->paginate($request->integer('per_page', 50));

        return ProductResource::collection($products)->response();
    }

    /**
     * Every id matching the current filters, for "select all" across pages.
     */
    public function ids(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        return response()->json(['data' => $this->filteredProducts()->pluck('products.id')]);
    }

    /**
     * Move many products to one category at once.
     */
    public function assignCategory(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:product_categories,id'],
            'product_ids' => ['required', 'array', 'min:1', 'max:10000'],
            'product_ids.*' => ['integer', 'distinct'],
        ]);

        $updated = Product::query()->whereKey($data['product_ids'])->update(['category_id' => $data['category_id']]);

        return response()->json(['updated' => $updated]);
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

        return (new ProductResource($product->load(['category', 'defaultUom', 'weightUom'])))->response();
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = Product::create($request->validated());

        return (new ProductResource($product->load(['category', 'defaultUom', 'weightUom'])))->response()->setStatusCode(201);
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $product->update($request->validated());

        return (new ProductResource($product->load(['category', 'defaultUom', 'weightUom'])))->response();
    }

    public function destroy(Product $product): JsonResponse
    {
        abort_unless(request()->user()->can('products.manage'), 403);

        $product->delete();

        return response()->json(status: 204);
    }

    public function import(ImportProductsRequest $request): JsonResponse
    {
        $result = $this->importer->import(
            $request->file('file')->getRealPath(),
            commit: $request->boolean('commit'),
        );

        return response()->json($result);
    }

    public function importSample(Request $request): StreamedResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['Name of Item', 'Under', 'Units', 'per'], null, 'A1');
        $sheet->fromArray(['10 KG BAISAN POWDER (901503)', 'Lentils', 'Bag', 'Bag'], null, 'A2');

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer): void {
            $writer->save('php://output');
        }, 'product-import-sample.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
