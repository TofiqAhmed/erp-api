<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Procurement\Models\Product;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockBatch extends Model
{
    protected $fillable = [
        'stock_receipt_id', 'product_id', 'warehouse_id', 'batch_number', 'qty_received',
        'qty_remaining', 'manufacture_date', 'expiry_date', 'unit_cost_sar', 'status',
        'tally_qty', 'tally_rate', 'tally_value',
    ];

    protected function casts(): array
    {
        return [
            'qty_received' => 'decimal:3',
            'qty_remaining' => 'decimal:3',
            'unit_cost_sar' => 'decimal:4',
            'manufacture_date' => 'date',
            'expiry_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<StockReceipt, $this>
     */
    public function stockReceipt(): BelongsTo
    {
        return $this->belongsTo(StockReceipt::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return HasMany<StockLedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(StockLedgerEntry::class);
    }

    /**
     * Within 30 days of expiry (or already past it) — matches the "Stock Alerts"
     * near-expiry flag from the reference dashboard mockup.
     */
    protected function isNearExpiry(): Attribute
    {
        return Attribute::get(fn () => $this->expiry_date !== null && $this->daysUntilExpiry <= 30);
    }

    protected function daysUntilExpiry(): Attribute
    {
        return Attribute::get(fn () => $this->expiry_date ? (int) now()->startOfDay()->diffInDays($this->expiry_date, false) : null);
    }
}
