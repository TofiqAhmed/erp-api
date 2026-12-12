<?php

namespace App\Modules\Hr\Models;

use App\Models\User;
use App\Modules\Access\Concerns\HasOrgScope;
use App\Modules\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Employee extends Model
{
    use HasOrgScope, LogsActivity, SoftDeletes;

    /**
     * Whether the employee works now, is inactive, is away on leave, or has
     * resigned. Only an active employee's login can sign in.
     *
     * @var list<string>
     */
    public const STATUSES = ['active', 'inactive', 'on_leave', 'resigned'];

    /** @var list<string> */
    public const GENDERS = ['male', 'female'];

    /**
     * A fixed-term contract has an end date; an unlimited one does not.
     *
     * @var list<string>
     */
    public const CONTRACT_TYPES = ['fixed', 'unlimited'];

    /** @var list<string> */
    public const BLOOD_GROUPS = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];

    protected $table = 'hr_employees';

    protected $fillable = [
        'branch_id', 'user_id', 'employee_code', 'name', 'email', 'phone', 'country', 'city', 'address', 'job_title', 'photo_path', 'is_saudi', 'iqama_number', 'iqama_expiry_date', 'passport_number', 'passport_expiry_date', 'joining_date', 'end_date', 'status',
        'basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance',
        'leave_taken_before', 'tickets_used_before',
        'department', 'gender', 'date_of_birth', 'nationality', 'contract_type', 'contract_end_date', 'probation_end_date',
        'health_card_number', 'health_card_expiry_date', 'bank_name', 'bank_account_title', 'bank_account_number', 'iban', 'bank_branch_code',
        'emergency_contact_name', 'emergency_contact_relation', 'emergency_contact_phone',
        'national_id_number', 'national_id_expiry_date', 'blood_group', 'driver_id_number', 'driver_id_expiry_date', 'driving_license_number', 'driving_license_expiry_date',
    ];

    public function canSignIn(): bool
    {
        return $this->status === 'active';
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<EmployeeDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /**
     * @return HasMany<SalaryAdjustment, $this>
     */
    public function salaryAdjustments(): HasMany
    {
        return $this->hasMany(SalaryAdjustment::class);
    }

    /**
     * @return HasMany<Leave, $this>
     */
    public function leaves(): HasMany
    {
        return $this->hasMany(Leave::class);
    }

    /**
     * @return HasMany<AirTicket, $this>
     */
    public function airTickets(): HasMany
    {
        return $this->hasMany(AirTicket::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_saudi' => 'boolean',
            'date_of_birth' => 'date:Y-m-d',
            'contract_end_date' => 'date:Y-m-d',
            'probation_end_date' => 'date:Y-m-d',
            'health_card_expiry_date' => 'date:Y-m-d',
            'national_id_expiry_date' => 'date:Y-m-d',
            'driver_id_expiry_date' => 'date:Y-m-d',
            'driving_license_expiry_date' => 'date:Y-m-d',
            'iqama_expiry_date' => 'date:Y-m-d',
            'joining_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'passport_expiry_date' => 'date:Y-m-d',
            'basic_salary' => 'float',
            'housing_allowance' => 'float',
            'transport_allowance' => 'float',
            'other_allowance' => 'float',
            'leave_taken_before' => 'integer',
            'leave_opening_balance' => 'integer',
            'leave_opening_date' => 'date:Y-m-d',
            'tickets_used_before' => 'integer',
        ];
    }
}
