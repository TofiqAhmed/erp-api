<?php

namespace App\Modules\TallySync\Services;

use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds the ERP suppliers from the Tally ledgers under the supplier groups
 * in config('tally-sync.supplier_ledger_groups') and their sub-groups, all
 * belonging to the ERP company named in config('tally-sync.erp_company'). Tally
 * is the source of a supplier's name, group, country, contact details and
 * credit period; only the currency and payment terms are the ERP's own and
 * are never touched here.
 *
 * A ledger is matched by its GUID once linked; otherwise by name among the
 * suppliers not linked yet or linked to a GUID Tally no longer has (as when
 * the company is rebuilt), so they are relinked rather than doubled. Nothing
 * is deleted: a ledger deleted in Tally, or moved out of the supplier groups,
 * makes its supplier inactive.
 *
 * Without $commit the work is rolled back, so a dry run reports exactly what
 * a real run would write.
 */
class TallySupplierSyncService
{
    private const MAX_CHANGES_LISTED = 20;

    /**
     * Tally's short names for countries the ERP spells out.
     *
     * @var array<string, string>
     */
    private const COUNTRY_ALIASES = [
        'UAE' => 'UNITED ARAB EMIRATES',
        'U.A.E' => 'UNITED ARAB EMIRATES',
        'UK' => 'UNITED KINGDOM',
        'KSA' => 'SAUDI ARABIA',
    ];

    /**
     * @param  list<string>|null  $ledgerGuids  Only these ledgers (null = all).
     * @return array{created: int, updated: int, deactivated: int, reactivated: int, changes: list<string>}
     */
    public function sync(string $companyName, bool $commit, ?array $ledgerGuids = null): array
    {
        $result = ['created' => 0, 'updated' => 0, 'deactivated' => 0, 'reactivated' => 0, 'changes' => []];

        DB::beginTransaction();

        try {
            $this->syncSuppliers($companyName, $ledgerGuids, $result);
        } catch (Throwable $exception) {
            DB::rollBack();

            throw $exception;
        }

        $commit ? DB::commit() : DB::rollBack();

        return $result;
    }

    /**
     * The supplier groups and every group under them, each with the kind of
     * the configured group it falls under.
     *
     * @return array<string, string> local|overseas by upper-cased group name
     */
    public function supplierGroups(string $companyName): array
    {
        $groups = collect(config('tally-sync.supplier_ledger_groups', []))
            ->mapWithKeys(fn (string $kind, string $name): array => [$this->key($name) => $kind])
            ->all();

        $parents = TallyMaster::query()
            ->where('company_name', $companyName)
            ->where('entity', 'ledger_group')
            ->where('deleted_in_tally', false)
            ->pluck('parent', 'name')
            ->mapWithKeys(fn (?string $parent, string $name): array => [$this->key($name) => $this->key($parent)]);

        // Walk down the tree a level at a time; a level that adds nothing ends it.
        do {
            $added = 0;

            foreach ($parents as $name => $parent) {
                if (! isset($groups[$name]) && isset($groups[$parent])) {
                    $groups[$name] = $groups[$parent];
                    $added++;
                }
            }
        } while ($added > 0);

        return $groups;
    }

    /**
     * @param  list<string>|null  $ledgerGuids
     * @param  array<string, mixed>  $result
     */
    private function syncSuppliers(string $companyName, ?array $ledgerGuids, array &$result): void
    {
        $groups = $this->supplierGroups($companyName);

        // Every ledger without its payload, to tell suppliers from the rest.
        [$supplierLedgers, $otherLedgers] = $this->ledgers($companyName)
            ->get(['guid', 'parent'])
            ->partition(fn (TallyMaster $ledger): bool => isset($groups[$this->key($ledger->parent)]));

        $otherLedgerGuids = $otherLedgers->pluck('guid')->flip();
        $knownGuids = $supplierLedgers->pluck('guid')->flip();

        $suppliers = Supplier::query()->get();
        [$linked, $relinkable] = $suppliers->partition(fn (Supplier $supplier): bool => $supplier->tally_guid !== null && $knownGuids->has($supplier->tally_guid));
        $byGuid = $linked->keyBy('tally_guid');
        $relinkableByName = $relinkable
            ->reject(fn (Supplier $supplier): bool => $supplier->tally_guid !== null && $otherLedgerGuids->has($supplier->tally_guid))
            ->keyBy(fn (Supplier $supplier): string => $this->key($supplier->name));
        $codes = $suppliers->pluck('code')->map(fn (string $code): string => $this->key($code))->flip()->all();
        $countries = $this->countryIds();
        $companyId = Company::query()->where('name', config('tally-sync.erp_company'))->value('id');

        $guidsToSync = $supplierLedgers->pluck('guid')
            ->when($ledgerGuids !== null, fn (Collection $guids): Collection => $guids->intersect($ledgerGuids))
            ->values();

        $toSync = $guidsToSync->chunk(500)->flatMap(
            fn (Collection $chunk): Collection => $this->ledgers($companyName)->whereIn('guid', $chunk->all())->orderBy('id')->get(),
        );

        foreach ($toSync as $ledger) {
            $supplier = $byGuid->get($ledger->guid) ?? $relinkableByName->pull($this->key($ledger->name));

            if ($supplier === null && $ledger->deleted_in_tally) {
                continue;
            }

            $supplier ??= new Supplier;
            $wasActive = $supplier->exists ? $supplier->is_active : null;

            if (! $supplier->exists) {
                $supplier->code = $this->code($ledger->name, $codes);
                $codes[$this->key($supplier->code)] = true;
            }

            $this->fill($supplier, $ledger, $groups[$this->key($ledger->parent)], $countries, $companyId);
            $this->countActivity($wasActive, $supplier->is_active, $result);
            $this->save($supplier, $result);
        }

        // A ledger moved out of the supplier groups is no longer a supplier.
        $movedOut = $suppliers
            ->filter(fn (Supplier $supplier): bool => $supplier->is_active && $supplier->tally_guid !== null && $otherLedgerGuids->has($supplier->tally_guid))
            ->when($ledgerGuids !== null, fn (Collection $moved): Collection => $moved->whereIn('tally_guid', $ledgerGuids));

        foreach ($movedOut as $supplier) {
            $supplier->is_active = false;
            $result['deactivated']++;
            $this->save($supplier, $result);
        }
    }

    /**
     * @return Builder<TallyMaster>
     */
    private function ledgers(string $companyName): Builder
    {
        return TallyMaster::query()->where('company_name', $companyName)->where('entity', 'ledger');
    }

    /**
     * @param  array<string, int>  $countries
     */
    private function fill(Supplier $supplier, TallyMaster $ledger, string $kind, array $countries, ?int $companyId): void
    {
        $payload = $ledger->payload ?? [];
        $mailing = is_array($payload['ledmailingdetails'] ?? null) ? $payload['ledmailingdetails'] : [];
        $country = $this->text($payload['countryofresidence'] ?? null) ?? $this->text($mailing['country'] ?? null);
        $countryKey = $country !== null ? $this->key($country) : null;
        $phones = array_values(array_unique(array_filter([$this->text($payload['ledgerphone'] ?? null), $this->text($payload['ledgermobile'] ?? null)])));
        $address = implode(', ', array_filter([
            $this->text($payload['address'] ?? null),
            $this->text($mailing['city'] ?? null),
            $this->text($mailing['state'] ?? null),
            $this->text($mailing['pincode'] ?? null),
        ]));

        $supplier->fill([
            'tally_guid' => $ledger->guid,
            'company_id' => $companyId,
            'name' => $this->clean($ledger->name),
            'tally_group' => $kind,
            'country_name' => $country,
            'country_id' => $countryKey !== null ? ($countries[self::COUNTRY_ALIASES[$countryKey] ?? $countryKey] ?? null) : null,
            'contact_name' => $this->text($payload['ledgercontact'] ?? null),
            'phone' => $phones === [] ? null : Str::limit(implode(' / ', $phones), 255, ''),
            'email' => $this->text($payload['email'] ?? null),
            'address' => $address === '' ? null : $address,
            'payment_days' => $this->creditDays($payload['billcreditperiod'] ?? null),
            'is_active' => ! $ledger->deleted_in_tally,
        ]);
    }

    /**
     * Tally writes a credit period as "60 Days", "2 Weeks" or "1 Month".
     */
    private function creditDays(mixed $period): ?int
    {
        if (! preg_match('/(\d+)\s*(day|week|month)?/i', (string) $this->text($period), $matches)) {
            return null;
        }

        $days = (int) $matches[1] * match (strtolower($matches[2] ?? 'day')) {
            'week' => 7,
            'month' => 30,
            default => 1,
        };

        return $days > 0 ? $days : null;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function countActivity(?bool $wasActive, bool $isActive, array &$result): void
    {
        if ($wasActive === true && ! $isActive) {
            $result['deactivated']++;
        } elseif ($wasActive === false && $isActive) {
            $result['reactivated']++;
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function save(Supplier $supplier, array &$result): void
    {
        if (! $supplier->exists) {
            $supplier->save();
            $result['created']++;

            return;
        }

        if (! $supplier->isDirty()) {
            return;
        }

        if (count($result['changes']) < self::MAX_CHANGES_LISTED) {
            $result['changes'][] = $supplier->getOriginal('name').' → '.collect($supplier->getDirty())->map(fn (mixed $value, string $field): string => "$field=$value")->implode(', ');
        }

        $supplier->save();
        $result['updated']++;
    }

    /**
     * "SUP-" and the name's letters and digits, made unique with a number.
     *
     * @param  array<string, true>  $taken
     */
    private function code(string $name, array $taken): string
    {
        $base = 'SUP-'.(Str::limit(Str::upper((string) preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($name))), 20, '') ?: 'SUPPLIER');
        $code = $base;

        for ($suffix = 2; isset($taken[$this->key($code)]); $suffix++) {
            $code = "{$base}-{$suffix}";
        }

        return $code;
    }

    /**
     * @return array<string, int> country id by upper-cased name
     */
    private function countryIds(): array
    {
        return Country::query()->pluck('id', 'name')->mapWithKeys(fn (int $id, string $name): array => [$this->key($name) => $id])->all();
    }

    /**
     * A Tally value as text: lists give their first entry, blanks become null.
     */
    private function text(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        $text = $this->clean((string) $value);

        return $text === '' ? null : $text;
    }

    private function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5)));
    }

    private function key(?string $value): string
    {
        return mb_strtoupper($this->clean((string) $value));
    }
}
