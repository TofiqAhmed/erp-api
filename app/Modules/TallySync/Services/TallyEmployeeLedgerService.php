<?php

namespace App\Modules\TallySync\Services;

use App\Modules\Hr\Models\Employee;
use App\Modules\TallySync\Models\TallyEmployeeLedger;
use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallySyncState;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tally keeps no employee records for this company, only ledgers per person:
 * "Name (Loan A/c)", "End of Service - Mr. Name" and a salary payable ledger
 * under the groups in config('tally-sync.employee_ledger_groups'). This links
 * those ledgers to HR employees and works out what each one stands at.
 *
 * A balance is the ledger's opening balance plus every posting from the
 * vouchers synced so far, in Tally's sign: negative is a debit (the employee
 * owes the company, as with a loan), positive a credit (the company owes them).
 */
class TallyEmployeeLedgerService
{
    public function __construct(private readonly TallyEmployeeMatcher $matcher) {}

    /**
     * The company the agent reports for: the one heard from last.
     */
    public function company(): ?string
    {
        return TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name')
            ?? TallyMaster::query()->value('company_name');
    }

    /**
     * Link each employee ledger nobody has linked or unlinked yet to the
     * employee it is surely for (see TallyEmployeeMatcher::sureMatch). The
     * rest are left for HR to settle on the Tally employees screen.
     *
     * @return array{linked: int, already: int, unmatched: list<string>, ambiguous: list<string>}
     */
    public function link(string $companyName, bool $commit): array
    {
        $decided = TallyEmployeeLedger::query()->pluck('tally_guid')->flip();
        $employees = Employee::query()->get(['id', 'name']);

        $result = ['linked' => 0, 'already' => 0, 'unmatched' => [], 'ambiguous' => []];

        foreach ($this->ledgers($companyName)->where('deleted_in_tally', false)->get() as $ledger) {
            if ($decided->has($ledger->guid)) {
                $result['already']++;

                continue;
            }

            $employee = $this->matcher->sureMatch($ledger->name, $employees);

            if ($employee === null) {
                $this->matcher->candidates($ledger->name, $employees) === []
                    ? $result['unmatched'][] = $ledger->name
                    : $result['ambiguous'][] = $ledger->name;

                continue;
            }

            $result['linked']++;

            if ($commit) {
                TallyEmployeeLedger::query()->create(['tally_guid' => $ledger->guid, 'employee_id' => $employee->id]);
            }
        }

        return $result;
    }

    /**
     * The employee's linked ledgers with their balances, and the voucher dates
     * those balances are built from.
     *
     * @return array{company_name: ?string, vouchers_from: ?string, vouchers_to: ?string, ledgers: list<array<string, mixed>>}
     */
    public function forEmployee(Employee $employee): array
    {
        $companyName = $this->company();
        $guids = TallyEmployeeLedger::query()->where('employee_id', $employee->id)->pluck('linked_by_hand', 'tally_guid');

        $ledgers = $companyName === null || $guids->isEmpty()
            ? collect()
            : $this->ledgers($companyName)->whereIn('guid', $guids->keys())->orderBy('name')->get();

        $movements = $this->movements($companyName, $ledgers->pluck('name'));
        $range = TallyVoucher::query()->where('company_name', $companyName ?? '')->where('deleted_in_tally', false)
            ->selectRaw('MIN(voucher_date) as first_date, MAX(voucher_date) as last_date')->first();

        return [
            'company_name' => $companyName,
            'vouchers_from' => $range?->first_date,
            'vouchers_to' => $range?->last_date,
            'ledgers' => $ledgers->map(function (TallyMaster $ledger) use ($movements, $guids): array {
                $opening = $this->units((string) ($ledger->opening_balance ?? '0'));
                $movement = $this->units($movements[mb_strtoupper($ledger->name)] ?? '0');

                return [
                    'tally_guid' => $ledger->guid,
                    'name' => $ledger->name,
                    'group' => $ledger->parent,
                    'kind' => $this->kindOf($ledger->parent),
                    'opening_balance' => $this->money($opening),
                    'movement' => $this->money($movement),
                    'balance' => $this->money($opening + $movement),
                    'deleted_in_tally' => $ledger->deleted_in_tally,
                    'linked_by_hand' => (bool) $guids[$ledger->guid],
                ];
            })->values()->all(),
        ];
    }

    /**
     * Every employee ledger in Tally with its balance and who it belongs to,
     * for HR to settle: linked to an employee, marked as no employee's (a
     * general ledger such as "Salary Payables"), or still open, with the
     * employees it may be for. Only the given employees are named; a ledger
     * linked to anyone else shows as linked with no employee.
     *
     * @param  Collection<int, Employee>  $employees  the employees the user can see
     * @return array{company_name: ?string, ledgers: list<array<string, mixed>>, employees_without_ledgers: list<array<string, mixed>>}
     */
    public function review(Collection $employees): array
    {
        $companyName = $this->company();

        if ($companyName === null) {
            return ['company_name' => null, 'ledgers' => [], 'employees_without_ledgers' => []];
        }

        $ledgers = $this->ledgers($companyName)->where('deleted_in_tally', false)->orderBy('name')->get();
        $links = TallyEmployeeLedger::query()->whereIn('tally_guid', $ledgers->pluck('guid'))->get()->keyBy('tally_guid');
        $movements = $this->movements($companyName, $ledgers->pluck('name'));
        $byId = $employees->keyBy('id');
        $person = fn (Employee $employee): array => ['id' => $employee->id, 'name' => $employee->name, 'employee_code' => $employee->employee_code];

        $rows = $ledgers->map(function (TallyMaster $ledger) use ($links, $movements, $byId, $employees, $person): array {
            $link = $links->get($ledger->guid);
            $status = match (true) {
                $link === null => 'open',
                $link->employee_id === null => 'not_employee',
                default => 'linked',
            };

            return [
                'tally_guid' => $ledger->guid,
                'name' => $ledger->name,
                'person' => $this->matcher->personKey($ledger->name),
                'group' => $ledger->parent,
                'kind' => $this->kindOf($ledger->parent),
                'balance' => $this->money($this->units((string) ($ledger->opening_balance ?? '0')) + $this->units($movements[mb_strtoupper($ledger->name)] ?? '0')),
                'status' => $status,
                'linked_by_hand' => (bool) $link?->linked_by_hand,
                'employee' => $status === 'linked' && $byId->has($link->employee_id) ? $person($byId[$link->employee_id]) : null,
                'suggestions' => $status === 'open'
                    ? array_map(fn (array $candidate): array => ['employee' => $person($candidate['employee']), 'strength' => $candidate['strength']],
                        array_slice($this->matcher->candidates($ledger->name, $employees), 0, 3))
                    : [],
            ];
        });

        $held = $links->pluck('employee_id')->filter()->flip();

        return [
            'company_name' => $companyName,
            'ledgers' => $rows->values()->all(),
            'employees_without_ledgers' => $employees->reject(fn (Employee $employee): bool => $held->has($employee->id))
                ->sortBy('name')->map($person)->values()->all(),
        ];
    }

    /**
     * Settles employee ledgers: each to an employee, or to no employee
     * (null) so the name matching leaves it be. Every one is checked first;
     * nothing is written if any guid is not an employee ledger.
     *
     * @param  array<string, ?int>  $employeeIdsByGuid
     */
    public function settle(array $employeeIdsByGuid): void
    {
        $companyName = $this->company();
        $known = $companyName === null ? collect() : $this->ledgers($companyName)->whereIn('guid', array_keys($employeeIdsByGuid))->pluck('guid')->flip();

        foreach (array_keys($employeeIdsByGuid) as $guid) {
            if (! $known->has($guid)) {
                throw ValidationException::withMessages(['links' => "\"$guid\" is not one of the Tally employee ledgers."]);
            }
        }

        DB::transaction(function () use ($employeeIdsByGuid): void {
            foreach ($employeeIdsByGuid as $guid => $employeeId) {
                TallyEmployeeLedger::query()->updateOrCreate(['tally_guid' => $guid], ['employee_id' => $employeeId, 'linked_by_hand' => true]);
            }
        });
    }

    /**
     * Forgets what was decided for a ledger, so it is open again.
     */
    public function reopen(string $guid): void
    {
        TallyEmployeeLedger::query()->where('tally_guid', $guid)->delete();
    }

    /**
     * Employee ledgers no employee holds, to link one by hand.
     *
     * @return list<array{tally_guid: string, name: string, group: ?string, kind: ?string}>
     */
    public function unlinked(): array
    {
        $companyName = $this->company();

        if ($companyName === null) {
            return [];
        }

        $held = TallyEmployeeLedger::query()->whereNotNull('employee_id')->pluck('tally_guid');

        return $this->ledgers($companyName)
            ->where('deleted_in_tally', false)
            ->whereNotIn('guid', $held)
            ->orderBy('parent')
            ->orderBy('name')
            ->get(['guid', 'name', 'parent'])
            ->map(fn (TallyMaster $ledger): array => [
                'tally_guid' => $ledger->guid,
                'name' => $ledger->name,
                'group' => $ledger->parent,
                'kind' => $this->kindOf($ledger->parent),
            ])->all();
    }

    public function isEmployeeLedger(string $guid): bool
    {
        $companyName = $this->company();

        return $companyName !== null && $this->ledgers($companyName)->where('guid', $guid)->exists();
    }

    /**
     * @return Builder<TallyMaster>
     */
    private function ledgers(string $companyName): Builder
    {
        return TallyMaster::query()
            ->where('company_name', $companyName)
            ->where('entity', 'ledger')
            ->whereIn('parent', array_keys($this->groups()));
    }

    /**
     * Each ledger's postings summed, from vouchers neither cancelled nor
     * deleted in Tally, keyed by the upper-cased ledger name.
     *
     * @param  Collection<int, string>  $ledgerNames
     * @return Collection<string, string>
     */
    private function movements(?string $companyName, Collection $ledgerNames): Collection
    {
        if ($companyName === null || $ledgerNames->isEmpty()) {
            return collect();
        }

        return TallyLedgerPosting::query()
            ->join('tally_vouchers', 'tally_vouchers.id', '=', 'tally_ledger_postings.tally_voucher_id')
            ->where('tally_ledger_postings.company_name', $companyName)
            ->whereIn('tally_ledger_postings.ledger_name', $ledgerNames->all())
            ->where('tally_vouchers.deleted_in_tally', false)
            ->where('tally_vouchers.is_cancelled', false)
            ->groupBy('tally_ledger_postings.ledger_name')
            ->selectRaw('tally_ledger_postings.ledger_name as ledger_name, SUM(tally_ledger_postings.amount) as total')
            ->get()
            ->mapWithKeys(fn ($row): array => [mb_strtoupper($row->ledger_name) => (string) $row->total]);
    }

    /**
     * @return array<string, string>
     */
    private function groups(): array
    {
        return config('tally-sync.employee_ledger_groups', []);
    }

    private function kindOf(?string $group): ?string
    {
        return $this->groups()[$group] ?? null;
    }

    /**
     * A decimal as a whole number of ten-thousandths, so amounts add up
     * exactly (DECIMAL(20,4) columns hold no more places than that).
     */
    private function units(string $decimal): int
    {
        $decimal = trim($decimal);
        $negative = str_starts_with($decimal, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($decimal, '-+'), 2), 2, '');
        $units = (int) $whole * 10000 + (int) str_pad(substr($fraction, 0, 4), 4, '0');

        return $negative ? -$units : $units;
    }

    /**
     * Ten-thousandths back to a decimal with two places, rounded half away from zero.
     */
    private function money(int $units): string
    {
        $cents = intdiv(abs($units) + 50, 100);

        return ($units < 0 && $cents > 0 ? '-' : '').intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
