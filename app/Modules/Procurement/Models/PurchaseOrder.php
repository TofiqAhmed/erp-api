<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use App\Modules\Access\Concerns\HasOrgScope;
use App\Modules\Access\Models\ApprovalRequest;
use App\Modules\ImportExport\Models\ShipmentItem;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PurchaseOrder extends Model
{
    use HasOrgScope, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'total_sar_amount', 'approved_by'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    protected $fillable = [
        'po_number', 'order_ref', 'tally_invoice_number', 'company_id', 'branch_id', 'supplier_id', 'order_date', 'currency_id',
        'exchange_rate_to_sar', 'pi_amount', 'total_sar_amount',
        'payment_type', 'payment_days', 'incoterm', 'shipping_days', 'container_count', 'status', 'created_by', 'approved_by', 'approved_at', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'approved_at' => 'datetime',
            'exchange_rate_to_sar' => 'decimal:6',
            'pi_amount' => 'decimal:2',
            'total_sar_amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<Currency, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return HasMany<PurchaseOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    /**
     * @return HasMany<PurchaseOrderChargeRevision, $this>
     */
    public function chargeRevisions(): HasMany
    {
        return $this->hasMany(PurchaseOrderChargeRevision::class);
    }

    /**
     * @return HasMany<PurchaseOrderDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(PurchaseOrderDocument::class);
    }

    /**
     * @return MorphMany<ApprovalRequest, $this>
     */
    public function approvalRequests(): MorphMany
    {
        return $this->morphMany(ApprovalRequest::class, 'approvable');
    }

    public function latestApprovalRequest(): ?ApprovalRequest
    {
        return $this->approvalRequests()->latest('requested_at')->first();
    }

    /**
     * Shipment items that were received against this order's line items.
     *
     * @return HasManyThrough<ShipmentItem, PurchaseOrderItem, $this>
     */
    public function shipmentItems(): HasManyThrough
    {
        return $this->hasManyThrough(
            ShipmentItem::class,
            PurchaseOrderItem::class,
            'purchase_order_id',
            'purchase_order_item_id',
        );
    }

    /**
     * Recompute this order's status from the shipments booked against it.
     * Call after a shipment is created or its status changes. Only touches
     * orders that are already approved and in the shipping pipeline.
     *
     * SHIPPED and PARTIALLY_SHIPPED are deliberately distinct: SHIPPED means
     * a shipment exists but nothing has been received against it yet;
     * PARTIALLY_SHIPPED means receiving (container offload) has actually
     * started but isn't done for every shipment. Without this split both
     * cases collapsed into the same "Partially shipped" label, even though
     * one is purely about dispatch and the other about goods receipt.
     */
    public function recomputeShipmentStatus(): void
    {
        if (! in_array($this->status, ['APPROVED', 'SHIPPED', 'PARTIALLY_SHIPPED', 'COMPLETED'], true)) {
            return;
        }

        $shipmentStatuses = $this->shipmentItems()
            ->with('shipment:id,status')
            ->get()
            ->pluck('shipment.status')
            ->filter()
            ->unique();

        if ($shipmentStatuses->isEmpty()) {
            return;
        }

        $newStatus = match (true) {
            $shipmentStatuses->every(fn ($status) => $status === 'COMPLETE') => 'COMPLETED',
            $shipmentStatuses->every(fn ($status) => $status === 'PENDING') => 'SHIPPED',
            default => 'PARTIALLY_SHIPPED',
        };

        if ($newStatus !== $this->status) {
            $this->update(['status' => $newStatus]);
        }
    }
}
