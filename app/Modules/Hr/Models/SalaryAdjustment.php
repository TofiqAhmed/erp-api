<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class SalaryAdjustment extends Model
{
    use LogsActivity;

    protected $table = 'hr_salary_adjustments';

    protected $fillable = ['employee_id', 'type', 'amount', 'previous_basic_salary', 'effective_date', 'note', 'created_by'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'float', 'previous_basic_salary' => 'float', 'effective_date' => 'date:Y-m-d'];
    }
}
