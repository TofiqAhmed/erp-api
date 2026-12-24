<?php

namespace App\Modules\TallySync\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A date range an admin asked the agent to read from Tally.
 *
 * pending -> running -> done | failed, or cancelled by the admin at any point before it finishes.
 */
class TallySyncRequest extends Model
{
    /** Read the vouchers of these days and send what changed. */
    public const FETCH = 'fetch';

    /** Only compare: a light list of Tally's vouchers set against the ERP's. */
    public const COMPARE = 'compare';

    public const RUN_NOW = 'now';

    public const RUN_AT_NIGHT = 'night';

    public const PENDING = 'pending';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /** The most days one request may cover: ten years. The agent reads day by day and carries on after a stop. */
    public const MAX_DAYS = 3660;

    protected $fillable = [
        'company_name', 'tally_company', 'kind', 'from_date', 'to_date', 'days', 'resend', 'fixes_request_id', 'run_at', 'status', 'days_total', 'days_done',
        'vouchers_read', 'message', 'requested_by', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'from_date' => 'date:Y-m-d',
            'to_date' => 'date:Y-m-d',
            'days' => 'array',
            'resend' => 'boolean',
            'days_total' => 'integer',
            'days_done' => 'integer',
            'vouchers_read' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, [self::PENDING, self::RUNNING], true);
    }
}
