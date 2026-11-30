<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Organization\Models\Branch;
use App\Modules\Procurement\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sale extends Model
{
    protected $fillable = [
        'sale_import_id', 'branch_id', 'warehouse_id', 'product_id',
        'sale_date', 'unit', 'qty', 'rate', 'value', 'consumption', 'gross_profit',
        'gross_profit_percent',
    ];

    protected function casts(): array
    {
        return [
            'sale_date' => 'date:Y-m-d',
            'qty' => 'decimal:3',
            'rate' => 'decimal:4',
            'value' => 'decimal:2',
            'consumption' => 'decimal:3',
            'gross_profit' => 'decimal:2',
            'gross_profit_percent' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<SaleImport, $this>
     */
    public function saleImport(): BelongsTo
    {
        return $this->belongsTo(SaleImport::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
