<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

class BranchRolePermission extends Model
{
    protected $fillable = ['branch_id', 'role_id', 'permissions', 'updated_by'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
        ];
    }
}
