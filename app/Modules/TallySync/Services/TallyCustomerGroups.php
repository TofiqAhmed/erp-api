<?php

namespace App\Modules\TallySync\Services;

use App\Modules\TallySync\Models\TallyMaster;

/**
 * Tally's customers (the ledgers under Sundry Debtors) and the salesman each
 * belongs to. Tally keeps no salesman on a customer; the names come from the
 * "<name> Recovery" cash ledgers and the "<name> Customers" groups.
 */
class TallyCustomerGroups
{
    public const COUNTER = 'Counter Cash';

    public const OFFICE = 'Office';

    private const DEBTORS_GROUP = 'Sundry Debtors';

    public const RECOVERY_GROUP = 'Cash Recovery';

    private const COUNTER_GROUP = 'Cash Customers';

    /** @var array<string, string|null> parent group by ledger name */
    private array $ledgerGroups = [];

    /** @var array<string, string|null> parent group by group name */
    private array $groupParents = [];

    /** @var array<string, string> salesman's name by its lower-case form */
    private array $salesmen = [];

    public function load(string $company): void
    {
        $parents = fn (string $entity): array => TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', $entity)
            ->pluck('parent', 'name')
            ->all();

        $this->ledgerGroups = $parents('ledger');
        $this->groupParents = $parents('ledger_group');
        $this->salesmen = [];

        foreach ($this->ledgerGroups as $ledger => $group) {
            if ($group === self::RECOVERY_GROUP) {
                $name = self::recoveryName((string) $ledger);
                $this->salesmen[mb_strtolower($name)] = $name;
            }
        }
    }

    /**
     * Whose recovery ledger it is: "Noman Recovery" is Noman's.
     */
    public static function recoveryName(string $ledger): string
    {
        return trim((string) preg_replace('/\s+recovery$/i', '', $ledger));
    }

    /**
     * The salesman as Tally spells the name, or null for anyone else.
     */
    public function salesmanNamed(string $name): ?string
    {
        return $this->salesmen[mb_strtolower(trim($name))] ?? null;
    }

    /**
     * @return list<string>
     */
    public function salesmen(): array
    {
        return collect($this->salesmen)->filter($this->isSalesman(...))->sort()->values()->all();
    }

    /**
     * Whether the name is a salesman's: the office collects too, but is none.
     */
    public function isSalesman(string $name): bool
    {
        return $name !== self::OFFICE && $this->salesmanNamed($name) !== null;
    }

    /**
     * The salesman whose "<name> Customers" group the customer is in, at
     * whatever depth.
     */
    public function salesmanOf(string $customer): ?string
    {
        foreach ($this->groupsOf($customer) as $group) {
            $salesman = $this->salesmanNamed((string) preg_replace('/\s+customers\b.*$/i', '', $group));

            if ($salesman !== null) {
                return $salesman;
            }
        }

        return null;
    }

    /**
     * Who answers for what the customer owes: the salesman, the counter, or
     * the customer's own group where it is no salesman's ("Market Customers").
     */
    public function holderOf(string $customer): string
    {
        $group = $this->ledgerGroups[$customer] ?? null;

        return $this->salesmanOf($customer) ?? ($group === self::COUNTER_GROUP ? self::COUNTER : (string) $group);
    }

    public function isCustomer(string $ledger): bool
    {
        return in_array(self::DEBTORS_GROUP, $this->groupsOf($ledger), true);
    }

    /**
     * @return list<string>
     */
    public function customers(): array
    {
        return array_values(array_filter(array_map('strval', array_keys($this->ledgerGroups)), $this->isCustomer(...)));
    }

    /**
     * Account numbers by ledger name. Tally has no field for one: the
     * accountant types it as an alias of the ledger ("1105381"). Other ledgers
     * have a mobile number or another name there, so only seven digits not
     * starting with 0 count; a name may follow ("1105533 - RUMI").
     *
     * @return array<string, string>
     */
    public function accountNumbers(string $company): array
    {
        return TallyMaster::query()
            ->where('company_name', $company)
            ->where('entity', 'ledger')
            ->toBase()
            ->get(['name', 'payload->language_names as names'])
            ->mapWithKeys(fn (object $ledger): array => [$ledger->name => collect((array) json_decode((string) $ledger->names, true))
                ->reject(fn (mixed $alias): bool => ! is_string($alias) || $alias === $ledger->name)
                ->map(fn (string $alias): ?string => preg_match('/^\s*([1-9]\d{6})(?!\d)/', $alias, $match) === 1 ? $match[1] : null)
                ->first(fn (?string $number): bool => $number !== null)])
            ->filter()
            ->all();
    }

    /**
     * The ledger's group and every group above it, nearest first.
     *
     * @return list<string>
     */
    public function groupsOf(string $ledger): array
    {
        $groups = [];
        $group = $this->ledgerGroups[$ledger] ?? null;

        while ($group !== null && ! in_array($group, $groups, true)) {
            $groups[] = $group;
            $group = $this->groupParents[$group] ?? null;
        }

        return $groups;
    }
}
