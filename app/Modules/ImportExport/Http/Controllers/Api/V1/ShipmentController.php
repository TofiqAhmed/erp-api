<?php

namespace App\Modules\ImportExport\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\ImportExport\Http\Requests\OffloadContainerRequest;
use App\Modules\ImportExport\Http\Requests\StoreShipmentRequest;
use App\Modules\ImportExport\Http\Requests\UpdateShipmentRequest;
use App\Modules\ImportExport\Http\Resources\ShipmentResource;
use App\Modules\ImportExport\Models\Container;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\ImportExport\Models\ShipmentItem;
use App\Modules\Inventory\Http\Requests\ReceiveStockRequest;
use App\Modules\Inventory\Http\Resources\StockBatchResource;
use App\Modules\Inventory\Models\StockReceipt;
use App\Modules\Organization\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class ShipmentController extends Controller
{
    private const RELATIONS = ['supplier', 'branch', 'createdBy', 'containers', 'items.product'];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Shipment::class);

        $shipments = QueryBuilder::for(Shipment::class)
            ->with(['supplier', 'branch', 'containers'])
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('supplier_id'),
                AllowedFilter::exact('branch_id'),
                'bl_number',
            )
            ->allowedSorts('eta_date', 'bl_number', 'created_at')
            ->defaultSort('-created_at')
            ->paginate($request->integer('per_page', 50));

        return ShipmentResource::collection($shipments)->response();
    }

    public function show(Shipment $shipment): JsonResponse
    {
        $this->authorize('view', $shipment);

        return (new ShipmentResource($shipment->load(self::RELATIONS)))->response();
    }

    public function store(StoreShipmentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $branch = Branch::findOrFail($data['branch_id']);

        $shipment = DB::transaction(function () use ($data, $branch, $request) {
            $shipment = Shipment::create([
                'bl_number' => $data['bl_number'],
                'supplier_id' => $data['supplier_id'],
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'fasah_number' => $data['fasah_number'] ?? null,
                'status' => 'PENDING',
                'eta_date' => $data['eta_date'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            foreach ($data['containers'] as $container) {
                $shipment->containers()->create($container);
            }

            foreach ($data['items'] as $item) {
                $shipment->items()->create($item);
            }

            return $shipment;
        });

        return (new ShipmentResource($shipment->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(UpdateShipmentRequest $request, Shipment $shipment): JsonResponse
    {
        $shipment->update($request->validated());

        return (new ShipmentResource($shipment->load(self::RELATIONS)))->response();
    }

    public function destroy(Shipment $shipment): JsonResponse
    {
        $this->authorize('delete', $shipment);

        $shipment->delete();

        return response()->json(status: 204);
    }

    public function offloadContainer(
        OffloadContainerRequest $request,
        Shipment $shipment,
        Container $container
    ): JsonResponse {
        abort_unless($container->shipment_id === $shipment->id, 404);

        DB::transaction(function () use ($request, $shipment, $container) {
            $container->update([
                'qty_offloaded' => $request->has('qty_offloaded')
                    ? $request->float('qty_offloaded')
                    : $container->qty_declared,
                'unloaded_at' => now(),
                'unloaded_by' => $request->user()->id,
            ]);

            $shipment->refreshStatus();
        });

        return (new ShipmentResource($shipment->load(self::RELATIONS)))->response();
    }

    public function receiveStock(ReceiveStockRequest $request, Shipment $shipment): JsonResponse
    {
        $data = $request->validated();

        $batches = DB::transaction(function () use ($data, $shipment, $request) {
            $batches = [];

            foreach ($data['receipts'] as $receiptData) {
                $shipmentItem = ShipmentItem::where('shipment_id', $shipment->id)
                    ->findOrFail($receiptData['shipment_item_id']);

                $stockReceipt = StockReceipt::create([
                    'warehouse_id' => $data['warehouse_id'],
                    'shipment_id' => $shipment->id,
                    'purchase_order_item_id' => $shipmentItem->purchase_order_item_id,
                    'product_id' => $shipmentItem->product_id,
                    'received_date' => now()->toDateString(),
                    'received_by' => $request->user()->id,
                    'gross_qty' => $shipmentItem->qty,
                    'uom_id' => $shipmentItem->product->default_uom_id,
                ]);

                $batch = $stockReceipt->batches()->create([
                    'product_id' => $shipmentItem->product_id,
                    'warehouse_id' => $data['warehouse_id'],
                    'batch_number' => $receiptData['batch_number'],
                    'qty_received' => $shipmentItem->qty,
                    'qty_remaining' => $shipmentItem->qty,
                    'manufacture_date' => $receiptData['manufacture_date'] ?? null,
                    'expiry_date' => $receiptData['expiry_date'] ?? null,
                    'unit_cost_sar' => $receiptData['unit_cost_sar'] ?? null,
                    'status' => 'AVAILABLE',
                ]);

                $batch->ledgerEntries()->create([
                    'type' => 'RECEIPT',
                    'qty_delta' => $shipmentItem->qty,
                    'balance_after' => $shipmentItem->qty,
                    'reference_type' => Shipment::class,
                    'reference_id' => $shipment->id,
                    'created_by' => $request->user()->id,
                ]);

                $batches[] = $batch->load(['product', 'warehouse']);
            }

            return $batches;
        });

        return StockBatchResource::collection(collect($batches))->response()->setStatusCode(201);
    }
}
