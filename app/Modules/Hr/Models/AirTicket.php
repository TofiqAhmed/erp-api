<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class AirTicket extends Model
{
    use LogsActivity;

    protected $table = 'hr_air_tickets';

    protected $fillable = ['employee_id', 'issued_date', 'destination', 'amount', 'note', 'created_by'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['issued_date' => 'date:Y-m-d', 'amount' => 'float'];
    }
}
