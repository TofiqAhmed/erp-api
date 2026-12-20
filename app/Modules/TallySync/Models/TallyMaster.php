<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;

class TallyMaster extends Model
{
    protected $fillable = [
        'company_name', 'entity', 'guid', 'alter_id', 'name', 'parent',
        'opening_balance_raw', 'opening_balance', 'payload', 'deleted_in_tally', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'alter_id' => 'integer',
            'payload' => 'array',
            'deleted_in_tally' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }
}
