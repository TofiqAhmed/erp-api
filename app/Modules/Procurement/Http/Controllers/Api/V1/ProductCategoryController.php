<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Models\ProductCategory;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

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

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        $data = $request->validate([
            'parent_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'code' => ['nullable', 'string', 'max:30', 'unique:product_categories,code'],
            'name' => ['required', 'string', 'max:255', $this->uniqueAmongSiblings($request->input('parent_id'))],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $data['code'] ??= $this->generateCode($data['name']);

        return response()->json(['data' => ProductCategory::create($data)], 201);
    }

    /**
     * Main (top-level) categories mirror Tally's, which the product import
     * matches by name, so they can't be renamed, moved or deleted here.
     */
    private const MAIN_CATEGORY_LOCKED = 'Main categories come from Tally and cannot be changed or deleted.';

    /**
     * Rename a sub-category, or move it (with everything under it) elsewhere.
     */
    public function update(Request $request, ProductCategory $productCategory): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        if ($productCategory->parent_id === null) {
            return response()->json(['message' => self::MAIN_CATEGORY_LOCKED], 422);
        }

        $parentId = $request->has('parent_id') ? $request->input('parent_id') : $productCategory->parent_id;
        $request->merge(['parent_id' => $parentId]);

        $data = $request->validate([
            'parent_id' => [
                'required',
                'integer',
                'exists:product_categories,id',
                function (string $attribute, mixed $value, Closure $fail) use ($productCategory): void {
                    if (in_array((int) $value, ProductCategory::subtreeIds([$productCategory->id]), true)) {
                        $fail('A category cannot be moved inside itself or its own sub-categories.');
                    }
                },
            ],
            'name' => ['required', 'string', 'max:255', $this->uniqueAmongSiblings($parentId, $productCategory->id)],
        ]);

        $productCategory->update($data);

        return response()->json(['data' => $productCategory]);
    }

    /**
     * Only an empty category can be deleted, so no product is ever left
     * without one.
     */
    public function destroy(Request $request, ProductCategory $productCategory): JsonResponse
    {
        abort_unless($request->user()->can('products.manage'), 403);

        if ($productCategory->parent_id === null) {
            return response()->json(['message' => self::MAIN_CATEGORY_LOCKED], 422);
        }

        if ($productCategory->children()->exists()) {
            return response()->json(['message' => 'Delete or move its sub-categories first.'], 422);
        }

        if ($productCategory->products()->exists()) {
            return response()->json(['message' => 'Move its products to another category first.'], 422);
        }

        $productCategory->delete();

        return response()->json(status: 204);
    }

    private function uniqueAmongSiblings(mixed $parentId, ?int $ignoreId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($parentId, $ignoreId): void {
            $exists = ProductCategory::query()
                ->where('parent_id', $parentId)
                ->where('name', trim((string) $value))
                ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
                ->exists();

            if ($exists) {
                $fail('A category with this name already exists here.');
            }
        };
    }

    private function generateCode(string $name): string
    {
        $base = Str::limit(Str::upper(Str::slug($name, '_')) ?: 'CATEGORY', 24, '');
        $code = $base;

        for ($suffix = 2; ProductCategory::query()->where('code', $code)->exists(); $suffix++) {
            $code = "{$base}_{$suffix}";
        }

        return $code;
    }
}
