<?php

namespace App\Modules\Procurement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductCategory extends Model
{
    protected $fillable = ['tally_guid', 'parent_id', 'code', 'name', 'sort_order'];

    /**
     * The given categories together with everything under them.
     *
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    public static function subtreeIds(array $ids): array
    {
        $found = array_map('intval', $ids);
        $level = $found;

        while ($level !== []) {
            // Excluding what's already found also stops a looping parent chain.
            $level = self::query()->whereIn('parent_id', $level)->whereNotIn('id', $found)->pluck('id')->all();
            $found = [...$found, ...$level];
        }

        return $found;
    }

    /**
     * @return BelongsTo<ProductCategory, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<ProductCategory, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'category_id');
    }
}
