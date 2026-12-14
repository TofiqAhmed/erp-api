<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Leave extends Model
{
    use LogsActivity;

    /**
     * The types that can be chosen for new leave. Older records may hold other
     * types; they stay as they are.
     *
     * @var list<string>
     */
    public const TYPES = ['annual', 'casual', 'sick', 'emergency', 'unpaid'];

    /**
     * Types whose paid days come out of the employee's yearly leave. The rest
     * are given on top of it.
     *
     * @var list<string>
     */
    public const FROM_BALANCE = ['annual', 'casual', 'emergency'];

    /**
     * A pending or approved leave holds its dates.
     *
     * @var list<string>
     */
    public const OPEN_STATUSES = ['pending', 'approved'];

    /** @var list<string> */
    public const TICKET_TYPES = ['full', 'partial'];

    protected $table = 'hr_leaves';

    protected $fillable = [
        'employee_id', 'type', 'status', 'start_date', 'end_date', 'days', 'paid_days', 'unpaid_days',
        'note', 'created_by', 'decided_by', 'decided_at', 'decision_note', 'attachment_path', 'attachment_name',
        'ticket_type', 'ticket_attachment_path', 'ticket_attachment_name',
        'ticket_issued_date', 'ticket_destination', 'ticket_amount', 'ticket_note',
        'visa_attachment_path', 'visa_attachment_name',
    ];

    protected $hidden = ['attachment_path', 'ticket_attachment_path', 'visa_attachment_path'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * How many of the unpaid days fall between two dates. The paid days are
     * used first, so the unpaid ones are at the end of the leave.
     */
    public function unpaidDaysBetween(Carbon $from, Carbon $to): int
    {
        if ($this->unpaid_days < 1) {
            return 0;
        }

        $first = $this->end_date->copy()->subDays($this->unpaid_days - 1)->max($from);
        $last = $this->end_date->copy()->min($to);

        return $first->greaterThan($last)
            ? 0
            : (int) $first->copy()->startOfDay()->diffInDays($last->copy()->startOfDay()) + 1;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d', 'days' => 'integer',
            'paid_days' => 'integer', 'unpaid_days' => 'integer', 'decided_at' => 'datetime',
            'ticket_issued_date' => 'date:Y-m-d', 'ticket_amount' => 'float',
        ];
    }
}
