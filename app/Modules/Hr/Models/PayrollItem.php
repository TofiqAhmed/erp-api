<?php

namespace App\Modules\Hr\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayrollItem extends Model
{
    public const EARNINGS = ['basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance', 'bonus', 'incentive'];

    protected $table = 'hr_payroll_items';

    protected $fillable = ['employee_id', ...self::EARNINGS, 'deduction', 'deduction_note'];

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function gross(): float
    {
        return round(array_sum(array_map(fn (string $column) => $this->{$column}, self::EARNINGS)), 2);
    }

    public function net(): float
    {
        return round($this->gross() - $this->deduction, 2);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return array_fill_keys([...self::EARNINGS, 'deduction'], 'float');
    }
}
