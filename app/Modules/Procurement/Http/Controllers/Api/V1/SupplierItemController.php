<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Procurement\Models\SupplierItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupplierItemController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('suppliers.view'), 403);

        $items = SupplierItem::query()
            ->with(['product', 'currency'])
            ->when($request->integer('supplier_id'), fn ($query, $supplierId) => $query->where('supplier_id', $supplierId))
            ->when($request->integer('product_id'), fn ($query, $productId) => $query->where('product_id', $productId))
            ->get();

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('suppliers.manage'), 403);

        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'supplier_sku' => ['nullable', 'string', 'max:255'],
            'last_price' => ['nullable', 'numeric', 'min:0'],
            'currency_id' => ['nullable', 'integer', 'exists:currencies,id'],
        ]);

        $item = SupplierItem::create($data);

        return response()->json(['data' => $item->load(['product', 'currency'])], 201);
    }
}
