<?php

namespace App\Modules\Organization\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Currency extends Model
{
    protected $fillable = ['code', 'name', 'symbol', 'decimal_places', 'exchange_rate_to_sar', 'is_default'];

    protected function casts(): array
    {
        return [
            'exchange_rate_to_sar' => 'decimal:6',
            'is_default' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Country, $this>
     */
    public function countries(): HasMany
    {
        return $this->hasMany(Country::class, 'default_currency_id');
    }
}
