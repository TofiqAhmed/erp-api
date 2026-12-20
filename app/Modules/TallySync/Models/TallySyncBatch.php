<?php

namespace App\Modules\TallySync\Models;

use Illuminate\Database\Eloquent\Model;

class TallySyncBatch extends Model
{
    protected $fillable = ['batch_uuid', 'company_name', 'entity', 'record_count', 'received_at'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
