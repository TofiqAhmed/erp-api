<?php

namespace App\Modules\Access\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentNumberCounter extends Model
{
    protected $fillable = ['branch_id', 'document_type', 'year', 'last_number'];
}
