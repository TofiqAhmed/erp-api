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
    /**
     * The company the agent reports for: the one heard from last.
     */
    public function company(): ?string
    {
        return TallySyncState::query()->orderByDesc('last_synced_at')->value('company_name')
            ?? TallyMaster::query()->value('company_name');
    }

    /**
     * Link each employee ledger nobody has linked or unlinked yet to the one
     * employee whose name it carries. A name two employees share is skipped.
     *
     * @return array{linked: int, already: int, unmatched: list<string>, ambiguous: list<string>}
     */
    public function link(string $companyName, bool $commit): array
    {
        $decided = TallyEmployeeLedger::query()->pluck('tally_guid')->flip();

        $employeesByName = Employee::query()->get(['id', 'name'])
            ->groupBy(fn (Employee $employee): string => $this->personKey($employee->name));

        $result = ['linked' => 0, 'already' => 0, 'unmatched' => [], 'ambiguous' => []];

        foreach ($this->ledgers($companyName)->where('deleted_in_tally', false)->get() as $ledger) {
            if ($decided->has($ledger->guid)) {
                $result['already']++;

                continue;
            }

            $matches = $employeesByName->get($this->personKey($ledger->name)) ?? collect();

            if ($matches->count() > 1) {
                $result['ambiguous'][] = $ledger->name;

                continue;
            }

            if ($matches->isEmpty()) {
                $result['unmatched'][] = $ledger->name;

                continue;
            }

            $result['linked']++;

            if ($commit) {
                TallyEmployeeLedger::query()->create(['tally_guid' => $ledger->guid, 'employee_id' => $matches->first()->id]);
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
     * The name of the person a ledger or employee is, as compared: no
     * "End of Service -" in front, no "(Loan A/c)" behind, no Mr./Mrs.,
     * single spaces, upper case.
     */
    public function personKey(string $name): string
    {
        $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5);
        $name = (string) preg_replace('/^\s*end\s+of\s+service\s*-\s*/i', '', $name);
        $name = (string) preg_replace('/\s*\([^)]*\)\s*$/', '', $name);
        $name = (string) preg_replace('/^\s*(?:mrs|mr|ms|miss|dr|eng)(?:\.\s*|\s+)/i', '', $name);

        return mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', $name)));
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
