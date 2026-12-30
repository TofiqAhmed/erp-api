<?php

namespace App\Modules\ImportExport\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\ImportExport\Http\Requests\OffloadContainerRequest;
use App\Modules\ImportExport\Http\Requests\StoreShipmentRequest;
use App\Modules\ImportExport\Http\Requests\UpdateShipmentRequest;
use App\Modules\ImportExport\Http\Resources\ShipmentResource;
use App\Modules\ImportExport\Models\Container;
use App\Modules\ImportExport\Models\Shipment;
use App\Modules\ImportExport\Services\ShipmentSorts;
use App\Modules\Organization\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class ShipmentController extends Controller
{
    private const RELATIONS = ['supplier', 'branch', 'createdBy', 'containers.items.product', 'items.product.category', 'items.purchaseOrderItem.purchaseOrder', 'items.purchaseOrderItem.uom', 'items.purchaseOrderItem.packings'];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Shipment::class);

        $shipments = QueryBuilder::for(Shipment::class)
            ->with(['supplier', 'branch', 'containers', 'items.purchaseOrderItem.purchaseOrder'])
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('supplier_id'),
                AllowedFilter::exact('branch_id'),
                'bl_number',
            )
            ->allowedSorts(...ShipmentSorts::all())
            ->defaultSort('-created_at')
            // Settles equals, so no shipment is repeated or missed between pages.
            ->orderByDesc('id')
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
                'bl_date' => $data['bl_date'] ?? null,
                'supplier_id' => $data['supplier_id'],
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'fasah_number' => $data['fasah_number'] ?? null,
                'status' => 'PENDING',
                'eta_date' => $data['eta_date'] ?? null,
                'payment_due_date' => $data['payment_due_date'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $this->createContainers($shipment, $data['containers']);

            foreach ($data['items'] as $item) {
                $shipment->items()->create($item);
            }

            $shipment->relatedPurchaseOrders()->each(
                fn ($purchaseOrder) => $purchaseOrder->recomputeShipmentStatus()
            );

            return $shipment;
        });

        return (new ShipmentResource($shipment->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(UpdateShipmentRequest $request, Shipment $shipment): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($data, $shipment) {
            if (isset($data['branch_id'])) {
                $data['company_id'] = Branch::findOrFail($data['branch_id'])->company_id;
            }

            // Edit is only allowed while the shipment is still PENDING (see
            // ShipmentPolicy::update), when every container's qty_offloaded
            // is still 0 — so replacing containers/items here can't discard
            // any offload or stock-receipt history.
            if (isset($data['containers'])) {
                $shipment->containers()->delete();

                $this->createContainers($shipment, $data['containers']);
            }

            if (isset($data['items'])) {
                $shipment->items()->delete();

                foreach ($data['items'] as $item) {
                    $shipment->items()->create($item);
                }
            }

            $shipment->update(collect($data)->except(['containers', 'items'])->all());

            $shipment->refreshStatus();
        });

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
            $received = $this->offloadItems($container, $request);

            $container->update([
                'qty_offloaded' => $received,
                'unloaded_at' => $request->has('unloaded_at')
                    ? $request->date('unloaded_at')
                    : now(),
                'unloaded_by' => $request->user()->id,
                'remarks' => $request->input('remarks'),
            ]);

            $shipment->refreshStatus();
        });

        return (new ShipmentResource($shipment->load(self::RELATIONS)))->response();
    }

    /**
     * A container's declared qty is the total of the products packed in it.
     *
     * @param  array<int, array{container_number: string, items: array<int, array{product_id: int, purchase_order_item_id?: int|null, qty: float|int|string}>}>  $containers
     */
    private function createContainers(Shipment $shipment, array $containers): void
    {
        foreach ($containers as $data) {
            $container = $shipment->containers()->create([
                'container_number' => $data['container_number'],
                'qty_declared' => collect($data['items'])->sum(fn ($item) => (float) $item['qty']),
            ]);

            $container->items()->createMany($data['items']);
        }
    }

    /**
     * Record what was received of each product and return the container total.
     * With no quantities given, everything declared was received.
     */
    private function offloadItems(Container $container, OffloadContainerRequest $request): float
    {
        $given = collect($request->validated('items'))->pluck('qty_offloaded', 'id');
        $items = $container->items()->get();

        foreach ($items as $item) {
            $item->update([
                'qty_offloaded' => $given->get($item->id)
                    ?? ($request->has('qty_offloaded') ? $request->float('qty_offloaded') : $item->qty),
            ]);
        }

        // Containers booked before their contents were recorded have no items.
        if ($items->isEmpty()) {
            return $request->has('qty_offloaded') ? $request->float('qty_offloaded') : (float) $container->qty_declared;
        }

        return round((float) $items->sum('qty_offloaded'), 3);
    }
}
