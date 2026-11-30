<?php

namespace App\Modules\Procurement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'category_id', 'sku', 'part_no', 'name', 'description', 'unit', 'per_unit', 'default_uom_id', 'weight', 'weight_uom_id', 'shelf_life_days', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'weight' => 'decimal:3',
        ];
    }

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class);
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function defaultUom(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'default_uom_id');
    }

    /**
     * @return BelongsTo<UnitOfMeasure, $this>
     */
    public function weightUom(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'weight_uom_id');
    }

    /**
     * @return HasMany<SupplierItem, $this>
     */
    public function supplierItems(): HasMany
    {
        return $this->hasMany(SupplierItem::class);
    }
}
