<?php

namespace App\Modules\Migration\Models;

use Illuminate\Database\Eloquent\Model;

class StagingUnloadRegisterRow extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'processed' => 'boolean',
        ];
    }
}
