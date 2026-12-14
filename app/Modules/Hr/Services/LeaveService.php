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
 * Asking for leave, deciding on it, and changing it afterwards. Leave may be
 * for more days than the balance holds, which then goes into minus. Days are
 * calendar days, both ends included.
 */
class LeaveService
{
    /**
     * What is written down about an air ticket given with a leave.
     *
     * @var list<string>
     */
    public const TICKET_DETAILS = ['ticket_issued_date', 'ticket_destination', 'ticket_amount', 'ticket_note'];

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
            'type' => ['nullable', Rule::in(Leave::TYPES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'note' => ['nullable', 'string', 'max:500'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
            'ticket_type' => ['nullable', Rule::in(['none', ...Leave::TICKET_TYPES])],
            'ticket_issued_date' => ['nullable', 'date'],
            'ticket_destination' => ['nullable', 'string', 'max:255'],
            'ticket_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'ticket_note' => ['nullable', 'string', 'max:500'],
            'ticket_attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx', 'max:10240'],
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

            $this->requireDatesFree($locked, $start, $end);
            $this->failIf($paidDays !== null && $paidDays > $days, 'paid_days', 'Paid days cannot be more than the days of leave.');

            $paid = $this->split($locked, $type, $start, $days, $paidDays, $status === 'pending');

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

            $attributes['ticket_type'] = $this->ticketType($data['ticket_type'] ?? null);
            $attributes += $this->ticketDetails($attributes['ticket_type'], $data);

            if ($attributes['ticket_type'] !== null && ($data['ticket_attachment'] ?? null) instanceof UploadedFile) {
                $saved = $this->optimizer->store($data['ticket_attachment'], "hr-leaves/{$locked->id}", 'local');
                $attributes['ticket_attachment_path'] = $saved['path'];
                $attributes['ticket_attachment_name'] = $saved['original_name'];
            }

            return $locked->leaves()->create($attributes);
        });
    }

    /**
     * The employee changing their own request while nobody has decided on it.
     *
     * @param  array<string, mixed>  $data  Validated by rules().
     */
    public function update(Leave $leave, array $data): void
    {
        $type = $data['type'] ?? $leave->type;
        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        $days = (int) $start->diffInDays($end) + 1;

        DB::transaction(function () use ($leave, $data, $type, $start, $end, $days): void {
            $employee = Employee::query()->withoutGlobalScope(OrgScope::class)->lockForUpdate()->findOrFail($leave->employee_id);
            $leave->refresh();
            $this->requireStatus($leave, ['pending']);
            $this->requireDatesFree($employee, $start, $end, $leave->id);

            $paid = $this->split($employee, $type, $start, $days, null, true);
            $attributes = [
                'type' => $type,
                'start_date' => $start,
                'end_date' => $end,
                'days' => $days,
                'paid_days' => $paid,
                'unpaid_days' => $days - $paid,
                'note' => $data['note'] ?? null,
            ];

            // The file already there stays unless another one is chosen.
            if (($data['attachment'] ?? null) instanceof UploadedFile) {
                $saved = $this->optimizer->store($data['attachment'], "hr-leaves/{$employee->id}", 'local');
                $attributes['attachment_path'] = $saved['path'];
                $attributes['attachment_name'] = $saved['original_name'];
            }

            $leave->update($attributes);
        });
    }

    /**
     * @param  array<string, mixed>  $details  The TICKET_DETAILS, if a ticket is given.
     */
    public function approve(Leave $leave, User $actor, ?int $paidDays, ?string $note, ?string $ticket = null, ?UploadedFile $ticketFile = null, ?UploadedFile $visaFile = null, array $details = []): void
    {
        DB::transaction(function () use ($leave, $actor, $paidDays, $note, $ticket, $ticketFile, $visaFile, $details): void {
            $employee = Employee::query()->lockForUpdate()->findOrFail($leave->employee_id);
            $leave->refresh();
            $this->requireStatus($leave, ['pending']);

            $paid = $paidDays ?? $leave->paid_days;
            $this->failIf($paid > $leave->days, 'paid_days', 'Paid days cannot be more than the days of leave.');

            // Left as it was unless HR chose otherwise.
            $ticketType = $ticket === null ? $leave->ticket_type : $this->ticketType($ticket);
            $attachment = [];

            if ($ticketType !== null && $ticketFile !== null) {
                $saved = $this->optimizer->store($ticketFile, "hr-leaves/{$employee->id}", 'local');
                $attachment = ['ticket_attachment_path' => $saved['path'], 'ticket_attachment_name' => $saved['original_name']];
            }

            if ($visaFile !== null) {
                $saved = $this->optimizer->store($visaFile, "hr-leaves/{$employee->id}", 'local');
                $attachment += ['visa_attachment_path' => $saved['path'], 'visa_attachment_name' => $saved['original_name']];
            }

            $leave->update([
                ...$attachment,
                'status' => 'approved',
                'paid_days' => $paid,
                'unpaid_days' => $leave->days - $paid,
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'decision_note' => $note,
                'ticket_type' => $ticketType,
                ...$this->ticketDetails($ticketType, $details),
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
     * How many of the days are paid. Days beyond the balance are still paid and
     * leave the balance in minus, unless HR chooses otherwise.
     */
    private function split(Employee $employee, string $type, Carbon $start, int $days, ?int $paidDays, bool $isRequest = false): int
    {
        if ($type !== 'unpaid') {
            return $paidDays ?? $days;
        }

        // The yearly unpaid limit is not applied to a request (HR decides on it),
        // nor to a split chosen by HR.
        if ($paidDays === null && ! $isRequest) {
            $unpaid = $this->entitlements->unpaidAvailable($employee, $start);
            $this->failIf($days > $unpaid, 'end_date', "Only {$unpaid} unpaid day(s) are left this year.");
        }

        return 0;
    }

    /**
     * @param  list<string>  $statuses
     */
    private function requireStatus(Leave $leave, array $statuses): void
    {
        $this->failIf(! in_array($leave->status, $statuses, true), 'status', "This leave is already {$leave->status}.");
    }

    private function requireDatesFree(Employee $employee, Carbon $start, Carbon $end, ?int $exceptLeaveId = null): void
    {
        $this->failIf($this->entitlements->hasLeft($employee), 'start_date', 'Employment has ended.');
        $this->failIf($start->lessThan($employee->joining_date), 'start_date', 'Leave cannot start before the joining date.');
        $this->failIf($employee->leaves()
            ->whereIn('status', Leave::OPEN_STATUSES)
            ->when($exceptLeaveId, fn ($query) => $query->whereKeyNot($exceptLeaveId))
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->exists(), 'start_date', 'This overlaps leave already requested or recorded.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> All empty when no ticket is given.
     */
    private function ticketDetails(?string $ticketType, array $data): array
    {
        return collect(self::TICKET_DETAILS)
            ->mapWithKeys(fn (string $field) => [$field => $ticketType === null ? null : ($data[$field] ?? null)])
            ->all();
    }

    private function ticketType(?string $choice): ?string
    {
        return in_array($choice, Leave::TICKET_TYPES, true) ? $choice : null;
    }

    private function failIf(bool $condition, string $field, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
