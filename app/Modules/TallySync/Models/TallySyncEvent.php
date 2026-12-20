<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of the agent's own log, relayed on its heartbeat so the ERP can
 * show what the agent is doing without anyone opening the Tally PC.
 */
class TallySyncEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['company_name', 'level', 'message', 'occurred_at'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
