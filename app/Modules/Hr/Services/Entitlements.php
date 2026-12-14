<?php

namespace App\Modules\Hr\Services;

use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\HrSetting;
use App\Modules\Hr\Models\Leave;
use App\Modules\Hr\Models\LeavePolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Who is eligible for annual leave, and how much is left.
 *
 * Every year of service brings a number of leave days, part of them paid and
 * the rest unpaid. Unused paid days carry over (up to a limit, if one is set).
 * Air tickets are asked for with each leave request.
 */
class Entitlements
{
    /**
     * @return array{service_years: int, working_days: int, leave: array<string, mixed>}
     */
    public function for(Employee $employee): array
    {
        $rules = HrSetting::current();
        $hasLeft = $this->hasLeft($employee);
        $years = max(0, (int) $employee->joining_date->diffInYears($hasLeft ? $employee->end_date : today()));

        return [
            'service_years' => $years,
            'working_days' => $this->workingDays($employee),
            'leave' => $this->leave($employee, $rules),
        ];
    }

    public function hasLeft(Employee $employee): bool
    {
        return $employee->status === 'resigned'
            || ($employee->end_date !== null && $employee->end_date->isPast());
    }

    /**
     * Unpaid days that can still be taken in the service year a date is in.
     */
    public function unpaidAvailable(Employee $employee, Carbon $date, ?int $exceptLeaveId = null): int
    {
        $rules = HrSetting::current();
        $yearNumber = $date->lessThan($employee->joining_date) ? 1 : (int) $employee->joining_date->diffInYears($date) + 1;
        $from = $employee->joining_date->copy()->addYearsNoOverflow($yearNumber - 1);
        $to = $employee->joining_date->copy()->addYearsNoOverflow($yearNumber)->subDay();

        $used = $this->leaves($employee)
            ->filter(fn (Leave $leave) => $leave->id !== $exceptLeaveId
                && in_array($leave->status, Leave::OPEN_STATUSES, true)
                && in_array($leave->type, [...Leave::FROM_BALANCE, 'unpaid'], true)
                && $leave->start_date->betweenIncluded($from, $to))
            ->sum('unpaid_days');

        $allowance = $rules->total_leave_days - $this->paidDaysFor($employee, $yearNumber, $rules, $this->override($employee));

        return max(0, $allowance - $used);
    }

    /**
     * @return array<string, mixed>
     */
    private function leave(Employee $employee, HrSetting $rules): array
    {
        $hasLeft = $this->hasLeft($employee);
        $until = $hasLeft ? ($employee->end_date ?? today()) : today();
        $override = $this->override($employee);
        $openingDate = $employee->leave_opening_balance === null ? null : $employee->leave_opening_date;
        $atStart = $rules->leave_allotment === 'at_start';

        $asEarned = $rules->leave_allotment === 'as_earned';
        $events = [];
        $allotted = $openingDate === null ? 0 : $employee->leave_opening_balance;
        for ($year = 1; ! $asEarned; $year++) {
            $date = $employee->joining_date->copy()->addYearsNoOverflow($atStart ? $year - 1 : $year);
            if ($date->greaterThan($until)) {
                break;
            }
            // What came before the opening balance is already part of it.
            if ($openingDate !== null && $date->lessThanOrEqualTo($openingDate)) {
                continue;
            }
            $days = $this->paidDaysFor($employee, $year, $rules, $override);
            $allotted += $days;
            $events[] = [$date->format('Y-m-d').' 0', true, $days];
        }

        $counted = $this->leaves($employee)->filter(fn (Leave $leave) => in_array($leave->type, Leave::FROM_BALANCE, true)
            && ($openingDate === null || $leave->start_date->greaterThanOrEqualTo($openingDate)));
        $approved = $counted->where('status', 'approved');
        foreach ($approved as $leave) {
            $events[] = [$leave->start_date->format('Y-m-d').' 1', false, $leave->paid_days];
        }
        sort($events);

        $before = $openingDate === null ? $employee->leave_taken_before : 0;
        $balance = $openingDate === null ? -$before : $employee->leave_opening_balance;
        foreach ($events as [, $isAllotment, $days]) {
            if (! $isAllotment) {
                $balance -= $days;

                continue;
            }
            if ($rules->max_carry_forward !== null) {
                $balance = min($balance, $rules->max_carry_forward);
            }
            $balance += $days;
        }

        if ($asEarned) {
            $since = $openingDate ?? $employee->joining_date;
            $allotted = (int) floor($this->earnedBetween($employee, $rules, $override, $since, $until)) + ($openingDate === null ? 0 : $employee->leave_opening_balance);
            $balance = $allotted - $before - (int) $approved->sum('paid_days');
        }

        $taken = $before + (int) $approved->sum('paid_days');
        $pending = (int) $counted->where('status', 'pending')->sum('paid_days');
        $currentYear = max(1, (int) $employee->joining_date->diffInYears($until) + 1);
        $paidPerYear = $this->paidDaysFor($employee, $currentYear, $rules, $override);
        $firstAllotment = $employee->joining_date->copy()->addYearNoOverflow();

        $reason = match (true) {
            $hasLeft => 'Employment has ended.',
            ! $atStart && ! $asEarned && $openingDate === null && $firstAllotment->isFuture() => 'Paid leave is available after one year of service, on '.$firstAllotment->format('Y-m-d').'. Until then leave is unpaid.',
            default => null,
        };

        return [
            'eligible' => ! $hasLeft,
            'reason' => $reason,
            'allotted' => $allotted,
            'earned_so_far' => round($this->earnedBetween($employee, $rules, $override, $employee->joining_date, $until), 1),
            'taken' => $taken,
            'lapsed' => max(0, $allotted - $taken - $balance),
            'balance' => $balance,
            'pending' => $pending,
            'available' => $balance - $pending,
            'total_per_year' => $rules->total_leave_days,
            'paid_per_year' => $paidPerYear,
            'unpaid_per_year' => $rules->total_leave_days - $paidPerYear,
            'unpaid_available' => $hasLeft ? 0 : $this->unpaidAvailable($employee, today()),
            'opening_balance' => $employee->leave_opening_balance,
            'opening_date' => $openingDate?->format('Y-m-d'),
        ];
    }

    /**
     * Days from joining to today (or to the last day, once they have left).
     */
    private function workingDays(Employee $employee): int
    {
        $until = $this->hasLeft($employee) ? ($employee->end_date ?? today()) : today();

        return $until->lessThan($employee->joining_date) ? 0 : (int) $employee->joining_date->diffInDays($until);
    }

    /**
     * Paid leave earned day by day: a year's paid days spread over its length.
     */
    private function earnedBetween(Employee $employee, HrSetting $rules, ?int $override, Carbon $from, Carbon $until): float
    {
        $end = $until->copy()->startOfDay();
        $earned = 0.0;

        for ($year = 1; ; $year++) {
            $start = $employee->joining_date->copy()->addYearsNoOverflow($year - 1)->startOfDay();
            if ($start->greaterThanOrEqualTo($end)) {
                break;
            }
            $yearEnd = $employee->joining_date->copy()->addYearsNoOverflow($year)->startOfDay();
            $length = max(1, (int) $start->diffInDays($yearEnd));
            $segmentStart = $start->greaterThan($from) ? $start : $from->copy()->startOfDay();
            $segmentEnd = $yearEnd->lessThan($end) ? $yearEnd : $end;
            if ($segmentEnd->greaterThan($segmentStart)) {
                $earned += $this->paidDaysFor($employee, $year, $rules, $override) * (int) $segmentStart->diffInDays($segmentEnd) / $length;
            }
        }

        return $earned;
    }

    private function paidDaysFor(Employee $employee, int $year, HrSetting $rules, ?int $override): int
    {
        $days = $override ?? ($year > $rules->senior_after_years ? $rules->senior_leave_days : $rules->leave_days);

        return min($days, $rules->total_leave_days);
    }

    /**
     * The rule made for this employee, else for their designation, else for
     * the role of their login.
     */
    private function override(Employee $employee): ?int
    {
        $values = [
            'employee' => (string) $employee->id,
            'job_title' => $employee->job_title,
            'role' => $employee->user?->roles->first()?->name,
        ];
        $policies = LeavePolicy::query()->get();

        foreach (LeavePolicy::SCOPES as $scope) {
            $policy = $values[$scope] === null ? null : $policies->first(
                fn (LeavePolicy $policy) => $policy->scope === $scope
                    && mb_strtolower($policy->value) === mb_strtolower(trim($values[$scope]))
            );

            if ($policy !== null) {
                return $policy->paid_days;
            }
        }

        return null;
    }

    /**
     * @return Collection<int, Leave>
     */
    private function leaves(Employee $employee): Collection
    {
        return $employee->relationLoaded('leaves') ? $employee->leaves : $employee->leaves()->get();
    }
}
