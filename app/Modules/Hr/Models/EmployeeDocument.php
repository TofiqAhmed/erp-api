<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeDocument extends Model
{
    public const CATEGORIES = ['IQAMA', 'NATIONAL_ID', 'PASSPORT', 'BALADIYA_CARD', 'LICENSE', 'DRIVER_CARD', 'CONTRACT', 'VISA', 'MEDICAL', 'CERTIFICATE', 'OTHER'];

    protected $table = 'hr_employee_documents';

    protected $fillable = ['employee_id', 'category', 'original_name', 'path', 'mime_type', 'size', 'uploaded_by'];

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
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
