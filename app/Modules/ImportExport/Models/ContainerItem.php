<?php

namespace App\Modules\ImportExport\Models;

use App\Modules\Procurement\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContainerItem extends Model
{
    protected $fillable = ['container_id', 'purchase_order_item_id', 'product_id', 'qty', 'qty_offloaded'];

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'qty_offloaded' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<Container, $this>
     */
    public function container(): BelongsTo
    {
        return $this->belongsTo(Container::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
