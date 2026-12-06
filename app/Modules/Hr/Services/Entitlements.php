<?php

namespace App\Modules\Hr\Services;

use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\HrSetting;

/**
 * Who is eligible for annual leave and air tickets, and how much is left.
 * Leave is allotted on each completed year of service and unused days carry
 * over. Air tickets are for non-Saudi employees only.
 */
class Entitlements
{
    /**
     * @return array{service_years: int, leave: array<string, mixed>, ticket: array<string, mixed>}
     */
    public function for(Employee $employee): array
    {
        $rules = HrSetting::current();
        $hasLeft = $employee->end_date !== null && $employee->end_date->isPast();
        $until = $hasLeft ? $employee->end_date : today();
        $years = max(0, (int) $employee->joining_date->diffInYears($until));

        $allotted = 0;
        for ($year = 1; $year <= $years; $year++) {
            $allotted += $year > $rules->senior_after_years ? $rules->senior_leave_days : $rules->leave_days;
        }
        $taken = $employee->leave_taken_before + (int) $employee->leaves()->sum('days');

        $ticketsEarned = $employee->is_saudi ? 0 : intdiv($years, $rules->ticket_every_years);
        $ticketsUsed = $employee->tickets_used_before + $employee->airTickets()->count();
        $ticketsAvailable = max(0, $ticketsEarned - $ticketsUsed);

        $leaveReason = match (true) {
            $hasLeft => 'Employment has ended.',
            $years < 1 => 'Eligible after one year of service, on '.$employee->joining_date->copy()->addYear()->format('Y-m-d').'.',
            default => null,
        };
        $ticketReason = match (true) {
            $hasLeft => 'Employment has ended.',
            $employee->is_saudi => 'Air tickets are for non-Saudi employees only.',
            $ticketsEarned === 0 => 'Eligible after '.$rules->ticket_every_years.' year(s) of service.',
            $ticketsAvailable === 0 => 'All earned tickets have been issued.',
            default => null,
        };

        return [
            'service_years' => $years,
            'leave' => [
                'eligible' => $leaveReason === null,
                'reason' => $leaveReason,
                'allotted' => $allotted,
                'taken' => $taken,
                'balance' => $allotted - $taken,
            ],
            'ticket' => [
                'eligible' => $ticketReason === null,
                'reason' => $ticketReason,
                'earned' => $ticketsEarned,
                'used' => $ticketsUsed,
                'available' => $ticketsAvailable,
            ],
        ];
    }
}
