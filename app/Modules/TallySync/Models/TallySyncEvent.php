<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of the agent's own log, relayed on its heartbeat so the ERP can
 * show what the agent is doing without anyone opening the Tally PC; or, with
 * a tally_user, what that user did in Tally, written as a batch brought it.
 */
class TallySyncEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['company_name', 'level', 'message', 'tally_user', 'entity', 'guids', 'occurred_at'];

    protected function casts(): array
    {
        return ['guids' => 'array', 'occurred_at' => 'datetime'];
    }
}
