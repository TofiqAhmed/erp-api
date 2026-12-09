<?php

namespace App\Modules\Procurement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierQuoteItem extends Model
{
    /**
     * What the price is for. Same units as purchase order lines, so quotes and
     * orders line up; only quotes in the same basis can be compared.
     *
     * @var list<string>
     */
    public const PRICE_BASES = ['PER_MT', 'PER_BAG', 'PER_CTN'];

    protected $fillable = ['supplier_quote_id', 'product_id', 'price', 'price_basis', 'cost_sar', 'notes'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:4',
            'cost_sar' => 'decimal:4',
        ];
    }

    /**
     * @return BelongsTo<SupplierQuote, $this>
     */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(SupplierQuote::class, 'supplier_quote_id');
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
