<?php

namespace App\Modules\Hr\Services;

use App\Models\User;
use App\Modules\Access\Concerns\OrgScope;
use App\Modules\Hr\Models\Employee;
use App\Modules\Hr\Models\Leave;
use App\Modules\Procurement\Services\DocumentUploadOptimizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Asking for leave, deciding on it, and changing it afterwards. Days are
 * calendar days, both ends included.
 */
class LeaveService
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly DocumentUploadOptimizer $optimizer,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'type' => ['nullable', Rule::in(array_keys(Leave::TYPES))],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'note' => ['nullable', 'string', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  Validated by rules().
     * @param  int|null  $paidDays  Set by HR to choose the split by hand.
     */
    public function create(Employee $employee, array $data, string $status, User $actor, ?int $paidDays = null): Leave
    {
        $type = $data['type'] ?? 'annual';
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        $days = (int) $start->diffInDays($end) + 1;

        return DB::transaction(function () use ($employee, $data, $status, $actor, $paidDays, $type, $start, $end, $days): Leave {
            // The employee may be outside the branches the person asking can see: it is their own.
            $locked = Employee::query()->withoutGlobalScope(OrgScope::class)->lockForUpdate()->findOrFail($employee->id);

            $this->failIf($this->entitlements->hasLeft($locked), 'start_date', 'Employment has ended.');
            $this->failIf($start->lessThan($locked->joining_date), 'start_date', 'Leave cannot start before the joining date.');
            $this->failIf($locked->leaves()
                ->whereIn('status', Leave::OPEN_STATUSES)
                ->whereDate('start_date', '<=', $end)
                ->whereDate('end_date', '>=', $start)
                ->exists(), 'start_date', 'This overlaps leave already requested or recorded.');
            $this->failIf($type === 'maternity' && $locked->gender === 'male', 'type', 'Maternity leave is for female employees.');
            $this->failIf($type === 'paternity' && $locked->gender === 'female', 'type', 'Paternity leave is for male employees.');
            $most = Leave::TYPES[$type];
            $this->failIf($most !== null && $days > $most, 'end_date', "This type of leave is at most {$most} day(s).");
            $this->failIf($paidDays !== null && $paidDays > $days, 'paid_days', 'Paid days cannot be more than the days of leave.');

            $paid = $this->split($locked, $type, $start, $days, $paidDays);

            $attributes = [
                'type' => $type,
                'status' => $status,
                'start_date' => $start,
                'end_date' => $end,
                'days' => $days,
                'paid_days' => $paid,
                'unpaid_days' => $days - $paid,
                'note' => $data['note'] ?? null,
                'created_by' => $actor->id,
                'decided_by' => $status === 'approved' ? $actor->id : null,
                'decided_at' => $status === 'approved' ? now() : null,
            ];

            if (($data['attachment'] ?? null) instanceof UploadedFile) {
                $saved = $this->optimizer->store($data['attachment'], "hr-leaves/{$locked->id}", 'local');
                $attributes['attachment_path'] = $saved['path'];
                $attributes['attachment_name'] = $saved['original_name'];
            }

            return $locked->leaves()->create($attributes);
        });
    }

    public function approve(Leave $leave, User $actor, ?int $paidDays, ?string $note): void
    {
        DB::transaction(function () use ($leave, $actor, $paidDays, $note): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($leave->employee_id);
            $leave->refresh();
            $this->requireStatus($leave, ['pending']);

            $paid = $paidDays ?? $leave->paid_days;
            $this->failIf($paid > $leave->days, 'paid_days', 'Paid days cannot be more than the days of leave.');

            if (in_array($leave->type, Leave::FROM_BALANCE, true)) {
                $balance = max(0, $this->entitlements->for($employee)['leave']['balance']);
                $this->failIf($paid > $balance, 'paid_days', "Only {$balance} paid day(s) are left.");
            }

            $leave->update([
                'status' => 'approved',
                'paid_days' => $paid,
                'unpaid_days' => $leave->days - $paid,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
            ]);
        });
    }

    public function reject(Leave $leave, User $actor, string $note): void
    {
        $this->requireStatus($leave, ['pending']);

        $leave->update(['status' => 'rejected', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
    }

    /**
     * The days go back to the balance; the entry stays in the history.
     */
    public function cancel(Leave $leave, User $actor, ?string $note): void
    {
        $this->requireStatus($leave, Leave::OPEN_STATUSES);

        $leave->update(['status' => 'cancelled', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $note]);
    }

    /**
     * Back at work early: the leave now ends sooner. Unpaid days are given
     * back first.
     */
    public function shorten(Leave $leave, Carbon $lastDay): void
    {
        $this->requireStatus($leave, ['approved']);
        $this->failIf(
            $lastDay->lessThan($leave->start_date) || ! $lastDay->lessThan($leave->end_date),
            'end_date',
            'Choose a day from the start of the leave up to the day before it ends.'
        );

        $days = (int) $leave->start_date->diffInDays($lastDay) + 1;
        $paid = min($leave->paid_days, $days);

        $leave->update(['end_date' => $lastDay, 'days' => $days, 'paid_days' => $paid, 'unpaid_days' => $days - $paid]);
    }

    /**
     * How many of the days are paid.
     */
    private function split(Employee $employee, string $type, Carbon $start, int $days, ?int $paidDays): int
    {
        if ($type === 'unpaid') {
            $paid = 0;
        } elseif (! in_array($type, Leave::FROM_BALANCE, true)) {
            return $paidDays ?? $days;
        } else {
            $available = $this->entitlements->for($employee)['leave']['available'];
            $this->failIf($paidDays !== null && $paidDays > $available, 'paid_days', "Only {$available} paid day(s) are left.");
            $paid = $paidDays ?? min($days, $available);
        }

        // A split chosen by HR is their decision, so the unpaid limit is not applied to it.
        if ($paidDays === null) {
            $unpaid = $this->entitlements->unpaidAvailable($employee, $start);
            $this->failIf(
                $days - $paid > $unpaid,
                'end_date',
                $type === 'unpaid'
                    ? "Only {$unpaid} unpaid day(s) are left this year."
                    : "Only {$paid} paid and {$unpaid} unpaid day(s) are left."
            );
        }

        return $paid;
    }

    /**
     * @param  list<string>  $statuses
     */
    private function requireStatus(Leave $leave, array $statuses): void
    {
        $this->failIf(! in_array($leave->status, $statuses, true), 'status', "This leave is already {$leave->status}.");
    }

    private function failIf(bool $condition, string $field, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
