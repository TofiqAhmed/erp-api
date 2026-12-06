<?php

namespace App\Modules\Hr\Models;

use App\Modules\Access\Concerns\HasOrgScope;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Employee extends Model
{
    use HasOrgScope, LogsActivity;

    protected $table = 'hr_employees';

    protected $fillable = [
        'branch_id', 'user_id', 'employee_code', 'name', 'email', 'job_title', 'is_saudi', 'joining_date', 'end_date',
        'basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance',
        'leave_taken_before', 'tickets_used_before',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return HasMany<SalaryAdjustment, $this>
     */
    public function salaryAdjustments(): HasMany
    {
        return $this->hasMany(SalaryAdjustment::class);
    }

    /**
     * @return HasMany<Leave, $this>
     */
    public function leaves(): HasMany
    {
        return $this->hasMany(Leave::class);
    }

    /**
     * @return HasMany<AirTicket, $this>
     */
    public function airTickets(): HasMany
    {
        return $this->hasMany(AirTicket::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_saudi' => 'boolean',
            'joining_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'basic_salary' => 'float',
            'housing_allowance' => 'float',
            'transport_allowance' => 'float',
            'other_allowance' => 'float',
            'leave_taken_before' => 'integer',
            'tickets_used_before' => 'integer',
        ];
    }
}
