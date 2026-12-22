<?php

namespace App\Modules\Procurement\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    public const ORIGIN_IMPORT = 'IMPORT';

    public const ORIGIN_LOCAL = 'LOCAL';

    /** Part numbers starting with this are import products; everything else is local. */
    public const IMPORT_PREFIX = 'IMP-';

    public static function originOf(?string $partNo): string
    {
        return str_starts_with(strtoupper(trim((string) $partNo)), self::IMPORT_PREFIX)
            ? self::ORIGIN_IMPORT
            : self::ORIGIN_LOCAL;
    }

    /**
     * Narrow a product query to one origin (IMPORT or LOCAL).
     *
     * @param  Builder<Product>  $query
     */
    public function scopeOrigin(Builder $query, string $origin): void
    {
        $isImport = "UPPER(TRIM(COALESCE(products.part_no, ''))) LIKE ?";

        $origin === self::ORIGIN_IMPORT
            ? $query->whereRaw($isImport, [self::IMPORT_PREFIX.'%'])
            : $query->whereRaw("NOT ($isImport)", [self::IMPORT_PREFIX.'%']);
    }

    protected $fillable = [
        'tally_guid', 'category_id', 'sku', 'part_no', 'name', 'description', 'unit', 'per_unit', 'default_uom_id', 'weight', 'weight_uom_id', 'shelf_life_days', 'is_active',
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
