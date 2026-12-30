<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment to a supplier meant for a certain day, whatever the day agreed.
 */
class PurchaseOrderPaymentPlan extends Model
{
    /** Days are counted where the company works, not by the server's UTC. */
    private const TIMEZONE = 'Asia/Riyadh';

    protected $fillable = ['purchase_order_id', 'amount', 'planned_date', 'notes', 'created_by', 'purchase_order_payment_id', 'reminded_day_before_at', 'reminded_on_day_at'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'planned_date' => 'date',
            'reminded_day_before_at' => 'datetime',
            'reminded_on_day_at' => 'datetime',
        ];
    }

    public static function today(): string
    {
        return now(self::TIMEZONE)->toDateString();
    }

    public static function tomorrow(): string
    {
        return now(self::TIMEZONE)->addDay()->toDateString();
    }

    /**
     * Not yet carried out by a payment.
     *
     * @param  Builder<PurchaseOrderPaymentPlan>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('purchase_order_payment_id');
    }

    /**
     * PAID by its own payment, CLOSED when the order was paid in full some
     * other way, else by its day. Uses the order's loaded payments.
     */
    public function status(): string
    {
        $day = $this->planned_date->toDateString();

        return match (true) {
            $this->purchase_order_payment_id !== null => 'PAID',
            $this->purchaseOrder->paymentStatus() === 'PAID' => 'CLOSED',
            $day < self::today() => 'OVERDUE',
            $day === self::today() => 'TODAY',
            $day === self::tomorrow() => 'TOMORROW',
            default => 'UPCOMING',
        };
    }

    /**
     * @return BelongsTo<PurchaseOrder, $this>
     */
    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    /**
     * @return BelongsTo<PurchaseOrderPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderPayment::class, 'purchase_order_payment_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
