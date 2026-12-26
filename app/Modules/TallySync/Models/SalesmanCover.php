<?php

namespace App\Modules\TallySync\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The days a salesman's customers were served by another one.
 */
class SalesmanCover extends Model
{
    protected $hidden = ['company_name', 'created_by', 'created_at', 'updated_at'];

    protected $fillable = ['company_name', 'salesman', 'covered_by', 'from_date', 'to_date', 'created_by'];

    protected function casts(): array
    {
        return ['from_date' => 'date:Y-m-d', 'to_date' => 'date:Y-m-d'];
    }

    /**
     * Those with a day in the period.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDuring(Builder $query, string $company, CarbonInterface $from, CarbonInterface $to): void
    {
        $query->where('company_name', $company)
            ->whereDate('from_date', '<=', $to->toDateString())
            ->whereDate('to_date', '>=', $from->toDateString());
    }
}
