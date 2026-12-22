<?php

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyCatalogSyncService;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

/**
 * A small Tally book for feature tests: masters written directly, vouchers
 * sent through the agent's API so they pass the same ingest as real ones.
 */
trait BuildsTallyBook
{
    protected const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    protected const RICE = 'RICE CLASSIC GOLDEN 1121 INDIA 40 KG';

    protected const SAGO = 'SHIP BRAND SAGO SEED 15 KG';

    protected string $token;

    protected Company $ksa;

    protected Company $uae;

    /**
     * Two ERP companies, the Tally voucher types, two stock items built into
     * products, and an agent token to send vouchers with.
     */
    protected function setUpTallyBook(): void
    {
        $region = Region::query()->create(['code' => 'MEA', 'name' => 'Middle East']);
        $saudi = Country::query()->create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $this->ksa = Company::query()->create(['region_id' => $region->id, 'country_id' => $saudi->id, 'name' => 'Reham Food KSA']);
        $this->uae = Company::query()->create(['region_id' => $region->id, 'country_id' => $saudi->id, 'name' => 'Reham Food UAE']);

        foreach (['E CASH INVOICE' => 'Sales', 'E CREDIT INVOICE' => 'Sales', 'E CASH SALES RETURN' => 'Credit Note', 'Credit Purchase' => 'Purchase', 'Purchase Order' => 'Purchase Order', 'Physical Stock' => 'Physical Stock', 'Stock Journal' => 'Stock Journal'] as $type => $parent) {
            $this->master('voucher_type', $type, $parent);
        }

        $this->master('stock_group', 'Rice', 'Primary');
        $this->master('unit', 'Bag', null, ['issimpleunit' => 'Yes']);
        $this->master('stock_item', self::RICE, 'Rice', ['baseunits' => 'Bag', 'mailingname' => ['101003'], 'openingbalance' => '100.00 Bag']);
        $this->master('stock_item', self::SAGO, 'Rice', ['baseunits' => 'Bag', 'mailingname' => ['101004'], 'openingbalance' => '50.00 Bag =  750.000 Kg']);
        app(TallyCatalogSyncService::class)->sync(self::COMPANY, true);

        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $this->token = User::query()->where('email', 'tally-sync@system.local')->firstOrFail()->createToken('t', ['tally:sync'])->plainTextToken;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function master(string $entity, string $name, ?string $parent, array $payload = []): void
    {
        TallyMaster::query()->create([
            'company_name' => self::COMPANY, 'entity' => $entity, 'guid' => "$entity-$name", 'alter_id' => 1, 'name' => $name,
            'parent' => $parent, 'payload' => $payload, 'deleted_in_tally' => false, 'synced_at' => now(),
        ]);
    }

    /**
     * A voucher as the agent sends it, with one stock line per [item, qty, inward, amount].
     *
     * @param  list<array{0: string, 1: string, 2: bool, 3?: string}>  $lines
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function voucher(string $guid, string $type, string $date, string $amount, array $lines, array $extra = []): array
    {
        return [
            'guid' => $guid, 'alter_id' => crc32($guid) % 100000, 'voucher_type' => $type, 'voucher_number' => strtoupper($guid),
            'voucher_date' => $date, 'party_ledger' => '!Cash', 'amount_raw' => $amount,
            'payload' => array_replace_recursive([
                'is_optional' => false,
                'details' => ['partyname' => 'Nabeel Traders'],
                'ledger_entries' => [
                    ['ledger_name' => '!Cash', 'amount_raw' => "-$amount"],
                    ['ledger_name' => 'VAT', 'amount_raw' => '15.00'],
                ],
                'inventory_entries' => array_map(fn (array $line): array => [
                    'stock_item' => $line[0], 'actual_qty_raw' => $line[1], 'billed_qty_raw' => $line[1],
                    'rate_raw' => '10.00/Bag', 'amount_raw' => $line[3] ?? '100.00', 'is_deemed_positive' => $line[2],
                    'batches' => [['godown' => 'Main Location']],
                ], $lines),
            ], $extra),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    protected function send(array $records): void
    {
        $this->postJson('/api/v1/tally-sync/vouchers', [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY, 'records' => $records,
        ], ['Authorization' => 'Bearer '.$this->token])->assertOk();
    }

    protected function actingAsUserOf(?Company $company, string ...$permissions): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo(...array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
        OrgScopeAssignment::create($company === null
            ? ['user_id' => $user->id, 'scope_type' => 'global']
            : ['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $company->id]);
        Sanctum::actingAs($user);
    }
}
