<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Paid leave days a year for one employee, designation or role, in place of
 * the general rule.
 */
class LeavePolicy extends Model
{
    use LogsActivity;

    /**
     * Listed from the one that wins to the one that gives way.
     *
     * @var list<string>
     */
    public const SCOPES = ['employee', 'job_title', 'role'];

    protected $table = 'hr_leave_policies';

    protected $fillable = ['scope', 'value', 'paid_days'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['paid_days' => 'integer'];
    }
}
