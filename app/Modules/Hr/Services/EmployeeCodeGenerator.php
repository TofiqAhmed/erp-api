<?php

namespace App\Modules\Hr\Services;

use App\Modules\Hr\Models\Employee;

/**
 * Employee codes run RFT-EMP-001, RFT-EMP-002 … one sequence for the whole
 * company. Codes typed in another format are left alone.
 */
class EmployeeCodeGenerator
{
    private const PREFIX = 'RFT-EMP-';

    /**
     * The code after the highest one in use. Every branch is counted, not just
     * the ones the signed-in user can see, so two branches never collide.
     */
    public function next(): string
    {
        $highest = Employee::withoutGlobalScopes()
            ->where('employee_code', 'like', self::PREFIX.'%')
            ->pluck('employee_code')
            ->map(fn (string $code) => preg_match('/^'.preg_quote(self::PREFIX, '/').'(\d+)$/', $code, $match) ? (int) $match[1] : 0)
            ->max() ?? 0;

        return self::PREFIX.str_pad((string) ($highest + 1), 3, '0', STR_PAD_LEFT);
    }
}
