<?php

namespace App\Modules\Procurement\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Modules\Access\Services\ApprovalEngine;
use App\Modules\Access\Services\DocumentNumberGenerator;
use App\Modules\Organization\Models\Branch;
use App\Modules\Procurement\Http\Requests\ApprovalActionRequest;
use App\Modules\Procurement\Http\Requests\ReviseChargesRequest;
use App\Modules\Procurement\Http\Requests\StorePurchaseOrderRequest;
use App\Modules\Procurement\Http\Requests\UpdatePurchaseOrderRequest;
use App\Modules\Procurement\Http\Requests\UpdateTallyImportNumberRequest;
use App\Modules\Procurement\Http\Resources\PurchaseOrderResource;
use App\Modules\Procurement\Models\PurchaseOrder;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Services\PurchaseOrderChargeRevisionService;
use App\Modules\Procurement\Services\PurchaseOrderNotifications;
use App\Modules\Procurement\Services\PurchaseOrderSorts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class PurchaseOrderController extends Controller
{
    private const RELATIONS = ['branch', 'supplier', 'currency', 'createdBy', 'approvedBy', 'items.product.category', 'items.uom', 'items.packings', 'approvalRequests', 'documents.uploadedBy', 'payments.createdBy', 'shipmentItems.shipment', 'chargeRevisions.revisedBy'];

    public function __construct(
        private readonly DocumentNumberGenerator $numberGenerator,
        private readonly ApprovalEngine $approvalEngine,
        private readonly PurchaseOrderChargeRevisionService $chargeRevisions,
        private readonly PurchaseOrderNotifications $notifications,
    ) {}

    /**
     * Price rate is per order unit, so it multiplies the order qty. The item
     * count is only a fallback for lines sent without an order qty.
     *
     * @param  array{qty: float|int|string, order_qty?: float|int|string|null, price_per_unit: float|int|string}  $item
     */
    private function lineAmount(array $item): float
    {
        return round((float) ($item['order_qty'] ?? $item['qty']) * (float) $item['price_per_unit'], 2);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', PurchaseOrder::class);
        $request->validate([
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $orders = QueryBuilder::for(PurchaseOrder::class)
            ->with(['branch', 'supplier', 'currency', 'createdBy', 'shipmentItems.shipment.containers.items'])
            ->allowedFilters(
                AllowedFilter::exact('status'),
                AllowedFilter::exact('supplier_id'),
                AllowedFilter::exact('branch_id'),
                AllowedFilter::exact('payment_type'),
                AllowedFilter::exact('incoterm'),
                AllowedFilter::callback('import_number', fn ($query, $value) => $this->filterImportNumber($query, (array) $value)),
                AllowedFilter::callback('from', fn ($query, $value) => $query->whereDate('order_date', '>=', $value)),
                AllowedFilter::callback('to', fn ($query, $value) => $query->whereDate('order_date', '<=', $value)),
                AllowedFilter::callback('search', fn ($query, $value) => $this->search($query, implode(',', (array) $value))),
                'po_number',
            )
            ->allowedSorts(...PurchaseOrderSorts::all())
            ->defaultSort('-created_at')
            // Settles equals, so no order is repeated or missed between pages.
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 50));

        return PurchaseOrderResource::collection($orders)
            // To filter by: only those with an order that the user may see.
            ->additional(['suppliers' => Supplier::query()
                ->whereIn('id', PurchaseOrder::query()->select('supplier_id'))
                ->orderBy('name')
                ->get(['id', 'name'])])
            ->response();
    }

    /**
     * Each word is in one of the order's numbers, its reference or its
     * supplier, or is the order date, as 2026-12-28 or 28/12/2026.
     *
     * @param  Builder<PurchaseOrder>  $query
     */
    private function search(Builder $query, string $text): void
    {
        foreach (preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $date = $this->typedDate($word);

            $query->where(fn (Builder $match) => $match
                ->whereAny(['po_number', 'order_ref', 'tally_import_number'], 'like', $like)
                ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', $like))
                ->when($date !== null, fn (Builder $any) => $any->orWhereDate('order_date', $date)));
        }
    }

    private function typedDate(string $word): ?string
    {
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $word, $parts)) {
            [, $year, $month, $day] = $parts;
        } elseif (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/', $word, $parts)) {
            [, $day, $month, $year] = $parts;
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * @param  Builder<PurchaseOrder>  $query
     * @param  list<string>  $wanted  ADDED, MISSING or both
     */
    private function filterImportNumber(Builder $query, array $wanted): void
    {
        $wanted = array_intersect(['ADDED', 'MISSING'], $wanted);

        // Both (or neither) selected means no narrowing.
        if (count($wanted) === 1) {
            $query->whereRaw("coalesce(tally_import_number, '') ".(reset($wanted) === 'ADDED' ? '<>' : '=')." ''");
        }
    }

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('view', $purchaseOrder);

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response();
    }

    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        $data = $request->validated();
        $branch = Branch::findOrFail($data['branch_id']);

        $purchaseOrder = DB::transaction(function () use ($data, $branch, $request) {
            $itemsTotal = collect($data['items'])->sum(fn ($item) => $this->lineAmount($item));
            $exchangeRate = $data['exchange_rate_to_sar'];

            $purchaseOrder = PurchaseOrder::create([
                'po_number' => $this->numberGenerator->next($branch, 'PO'),
                'order_ref' => $data['order_ref'] ?? null,
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'supplier_id' => $data['supplier_id'],
                'order_date' => $data['order_date'],
                'currency_id' => $data['currency_id'],
                'exchange_rate_to_sar' => $exchangeRate,
                'pi_amount' => $itemsTotal,
                'total_sar_amount' => $itemsTotal * $exchangeRate,
                'payment_type' => $data['payment_type'],
                'payment_days' => $data['payment_days'] ?? null,
                'incoterm' => $data['incoterm'] ?? null,
                'shipping_days' => $data['shipping_days'] ?? null,
                'container_count' => $data['container_count'] ?? null,
                'status' => 'DRAFT',
                'created_by' => $request->user()->id,
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $itemData) {
                $item = $purchaseOrder->items()->create([
                    'product_id' => $itemData['product_id'],
                    'description' => $itemData['description'] ?? null,
                    'qty' => $itemData['qty'],
                    'order_qty' => $itemData['order_qty'] ?? null,
                    'uom_id' => $itemData['uom_id'],
                    'price_per_unit' => $itemData['price_per_unit'],
                    'price_basis' => $itemData['price_basis'],
                    'currency_id' => $data['currency_id'],
                    'line_amount' => $this->lineAmount($itemData),
                    'packing_description' => $itemData['packing_description'] ?? null,
                    'additional_cost' => $itemData['additional_cost'] ?? null,
                    'freight_amount' => $itemData['freight_amount'] ?? null,
                    'direct_cost' => $itemData['direct_cost'] ?? null,
                    'markup_percent' => $itemData['markup_percent'] ?? null,
                    'selling_price' => $itemData['selling_price'] ?? null,
                ]);

                foreach ($itemData['packings'] ?? [] as $packing) {
                    $item->packings()->create($packing);
                }
            }

            return $purchaseOrder;
        });

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(UpdatePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $data = $request->validated();

        DB::transaction(function () use ($data, $purchaseOrder) {
            if (isset($data['items'])) {
                $itemsTotal = collect($data['items'])->sum(fn ($item) => $this->lineAmount($item));
                $existing = $purchaseOrder->items()->get()->keyBy('id');
                $purchaseOrder->items()->whereKeyNot(collect($data['items'])->pluck('id')->filter()->all())->delete();

                foreach ($data['items'] as $itemData) {
                    $item = $existing->get($itemData['id'] ?? null) ?? $purchaseOrder->items()->make();
                    $item->fill([
                        'product_id' => $itemData['product_id'],
                        'description' => $itemData['description'] ?? null,
                        'qty' => $itemData['qty'],
                        'order_qty' => $itemData['order_qty'] ?? null,
                        'uom_id' => $itemData['uom_id'],
                        'price_per_unit' => $itemData['price_per_unit'],
                        'price_basis' => $itemData['price_basis'],
                        'currency_id' => $data['currency_id'] ?? $purchaseOrder->currency_id,
                        'line_amount' => $this->lineAmount($itemData),
                        'packing_description' => $itemData['packing_description'] ?? null,
                        'additional_cost' => $itemData['additional_cost'] ?? null,
                        'freight_amount' => $itemData['freight_amount'] ?? null,
                        'direct_cost' => $itemData['direct_cost'] ?? null,
                        'markup_percent' => $itemData['markup_percent'] ?? null,
                        'selling_price' => $itemData['selling_price'] ?? null,
                    ])->save();

                    $item->packings()->delete();

                    foreach ($itemData['packings'] ?? [] as $packing) {
                        $item->packings()->create($packing);
                    }
                }

                $data['pi_amount'] = $itemsTotal;
            }

            $exchangeRate = $data['exchange_rate_to_sar'] ?? $purchaseOrder->exchange_rate_to_sar;
            $piAmount = $data['pi_amount'] ?? $purchaseOrder->pi_amount;

            $purchaseOrder->update([
                ...collect($data)->except(['items'])->all(),
                'total_sar_amount' => $piAmount * $exchangeRate,
            ]);
        });

        if ($purchaseOrder->status === 'PENDING_APPROVAL') {
            $this->notifications->changed($purchaseOrder, $request->user());
        }

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response();
    }

    public function destroy(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('delete', $purchaseOrder);

        $purchaseOrder->delete();

        return response()->json(status: 204);
    }

    public function updateTallyImportNumber(UpdateTallyImportNumberRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $purchaseOrder->update($request->validated());

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response();
    }

    public function reviseCharges(ReviseChargesRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->chargeRevisions->revise(
            $purchaseOrder,
            $request->validated('items'),
            $request->validated('reason'),
            $request->user(),
        );

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response();
    }

    public function submit(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorize('submit', $purchaseOrder);

        DB::transaction(function () use ($request, $purchaseOrder) {
            $this->approvalEngine->submit(
                $purchaseOrder,
                $request->user(),
                'purchase_orders',
                (float) $purchaseOrder->total_sar_amount,
            );

            $purchaseOrder->update(['status' => 'PENDING_APPROVAL']);
        });

        $this->notifications->submitted($purchaseOrder);

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response();
    }

    public function approve(ApprovalActionRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        DB::transaction(function () use ($request, $purchaseOrder) {
            $approvalRequest = $purchaseOrder->latestApprovalRequest();

            $this->approvalEngine->approve($approvalRequest, $request->user(), $request->validated('comment'));

            $purchaseOrder->refresh();

            if ($approvalRequest->fresh()->status === 'approved') {
                $purchaseOrder->update([
                    'status' => 'APPROVED',
                    'approved_by' => $request->user()->id,
                    'approved_at' => now(),
                ]);
            }
        });

        // With further steps to go, the order still waits for an approver.
        $purchaseOrder->status === 'APPROVED'
            ? $this->notifications->approved($purchaseOrder, $request->user(), $request->validated('comment'))
            : $this->notifications->submitted($purchaseOrder);

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response();
    }

    public function reject(ApprovalActionRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        DB::transaction(function () use ($request, $purchaseOrder) {
            $approvalRequest = $purchaseOrder->latestApprovalRequest();

            $this->approvalEngine->reject($approvalRequest, $request->user(), $request->validated('comment'));

            $purchaseOrder->update(['status' => 'REJECTED']);
        });

        $this->notifications->rejected($purchaseOrder, $request->user(), $request->validated('comment'));

        return (new PurchaseOrderResource($purchaseOrder->load(self::RELATIONS)))->response();
    }
}
