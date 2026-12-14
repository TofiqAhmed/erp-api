<?php

namespace App\Modules\Hr\Services;

use App\Modules\Access\Concerns\OrgScope;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\Leave;
use App\Modules\Notifications\Notifications\AppNotification;
use App\Modules\Notifications\Services\Notifier;

/**
 * Who hears about what happens to a leave, and in which words. Approvers hear
 * what the employee does; the employee hears what is done to their leave.
 */
class LeaveNotifications
{
    public function __construct(private readonly Notifier $notifier) {}

    public function requested(Leave $leave): void
    {
        $this->tellApprovers($leave, 'leave.requested', 'sent a leave request');
    }

    public function changed(Leave $leave): void
    {
        $this->tellApprovers($leave, 'leave.changed', 'changed a leave request');
    }

    public function withdrawn(Leave $leave): void
    {
        $this->tellApprovers($leave, 'leave.withdrawn', 'cancelled a leave request');
    }

    public function recorded(Leave $leave): void
    {
        $this->tellEmployee($leave, 'leave.recorded', 'Leave recorded for you');
    }

    public function approved(Leave $leave): void
    {
        $extras = array_filter([
            $leave->ticket_type !== null ? ucfirst($leave->ticket_type).' air ticket.' : null,
            $leave->visa_attachment_path !== null ? 'Visa attached.' : null,
        ]);

        $this->tellEmployee($leave, 'leave.approved', 'Your leave was approved', implode(' ', $extras));
    }

    public function rejected(Leave $leave): void
    {
        $this->tellEmployee($leave, 'leave.rejected', 'Your leave was rejected', (string) $leave->decision_note);
    }

    public function cancelled(Leave $leave): void
    {
        $this->tellEmployee($leave, 'leave.cancelled', 'Your leave was cancelled', (string) $leave->decision_note);
    }

    public function shortened(Leave $leave): void
    {
        $this->tellEmployee($leave, 'leave.shortened', 'Your return date was updated');
    }

    public function removed(Leave $leave): void
    {
        $this->tellEmployee($leave, 'leave.removed', 'A leave entry was removed', linked: false);
    }

    public function balanceChanged(Employee $employee): void
    {
        $this->notifier->send($employee->user, new AppNotification('leave.balance', 'Your leave balance was updated', null, '/hr/my-leave'));
    }

    private function tellApprovers(Leave $leave, string $type, string $did): void
    {
        // The employee may be outside the branches the one acting can see: it is their own.
        $employee = Employee::query()->withoutGlobalScope(OrgScope::class)->findOrFail($leave->employee_id);
        $approvers = $this->notifier->usersAllowedTo('hr.approve-leave', $employee->branch_id)
            // Nobody decides on their own leave.
            ->where('id', '!=', $employee->user_id);

        $this->notifier->send($approvers, new AppNotification(
            $type,
            "{$employee->name} {$did}",
            $this->summary($leave),
            "/hr/leaves?leave={$leave->id}",
        ));
    }

    private function tellEmployee(Leave $leave, string $type, string $title, string $extra = '', bool $linked = true): void
    {
        $employee = Employee::query()->withoutGlobalScope(OrgScope::class)->find($leave->employee_id);

        $this->notifier->send($employee?->user, new AppNotification(
            $type,
            $title,
            trim($this->summary($leave).'. '.$extra),
            $linked ? "/hr/my-leave?leave={$leave->id}" : '/hr/my-leave',
        ));
    }

    private function summary(Leave $leave): string
    {
        $type = ucfirst($leave->type).' leave';
        $from = $leave->start_date->format('d/m/Y');
        $dates = $leave->days === 1 ? $from : "{$from} to {$leave->end_date->format('d/m/Y')}";

        return "{$type}, {$dates} ({$leave->days} ".($leave->days === 1 ? 'day' : 'days').')';
    }
}
