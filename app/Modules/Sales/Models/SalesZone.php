<?php

namespace App\Modules\Sales\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesZone extends Model
{
    protected $fillable = ['company_name', 'name'];

    /**
     * @return HasMany<SalesArea, $this>
     */
    public function areas(): HasMany
    {
        return $this->hasMany(SalesArea::class);
    }
}
