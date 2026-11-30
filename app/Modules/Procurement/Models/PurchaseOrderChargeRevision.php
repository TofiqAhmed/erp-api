<?php

namespace App\Modules\Procurement\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in the history of freight and charge changes made after approval.
 * Entries are only ever added, never edited.
 */
class PurchaseOrderChargeRevision extends Model
{
    protected $fillable = ['purchase_order_id', 'revised_by', 'reason', 'changes'];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function revisedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revised_by');
    }
}
