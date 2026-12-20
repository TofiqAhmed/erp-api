<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;

class TallySyncState extends Model
{
    public const STREAM_MASTERS = 'masters';

    public const STREAM_VOUCHERS = 'vouchers';

    protected $fillable = ['company_name', 'stream', 'last_alter_id', 'last_synced_at', 'last_error', 'details'];

    protected function casts(): array
    {
        return [
            'last_alter_id' => 'integer',
            'last_synced_at' => 'datetime',
            'details' => 'array',
        ];
    }
}
