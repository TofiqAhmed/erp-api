<?php

namespace App\Modules\Inventory\Models;

use App\Models\User;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchClosedDay extends Model
{
    protected $fillable = ['branch_id', 'closed_date', 'reason', 'created_by'];

    protected function casts(): array
    {
        return [
            'closed_date' => 'date:Y-m-d',
        ];
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
