<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;

class HrSetting extends Model
{
    protected $table = 'hr_settings';

    protected $fillable = ['leave_days', 'senior_leave_days', 'senior_after_years', 'ticket_every_years'];

    /**
     * The one row of rules, with the Saudi labour law figures until changed.
     */
    public static function current(): self
    {
        return self::query()->first() ?? new self([
            'leave_days' => 21, 'senior_leave_days' => 30, 'senior_after_years' => 5, 'ticket_every_years' => 1,
        ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'leave_days' => 'integer', 'senior_leave_days' => 'integer',
            'senior_after_years' => 'integer', 'ticket_every_years' => 'integer',
        ];
    }
}
