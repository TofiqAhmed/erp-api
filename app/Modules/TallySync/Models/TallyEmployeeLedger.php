<?php

namespace App\Modules\TallySync\Models;

use App\Modules\Hr\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Tally ledger that belongs to one HR employee. With no employee, the
 * ledger was unlinked on purpose and is left alone by the name matching.
 */
class TallyEmployeeLedger extends Model
{
    protected $fillable = ['tally_guid', 'employee_id', 'linked_by_hand'];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'linked_by_hand' => 'boolean',
        ];
    }
}
