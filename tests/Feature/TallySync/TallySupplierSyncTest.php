<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallySupplierSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class TallySupplierSyncTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    /**
     * @param  array<string, mixed>  $payload
     */
    private function master(string $entity, string $guid, string $name, string $parent, array $payload = [], bool $deleted = false): TallyMaster
    {
        return TallyMaster::query()->create([
            'company_name' => self::COMPANY, 'entity' => $entity, 'guid' => $guid, 'alter_id' => 1, 'name' => $name,
            'parent' => $parent, 'payload' => $payload, 'deleted_in_tally' => $deleted, 'synced_at' => now(),
        ]);
    }

    /**
     * The supplier groups, a sub-group under one of them, and a customer group.
     */
    private function tallyGroups(): void
    {
        $this->master('ledger_group', 'lg-1', 'Local Suppliers', 'Sundry Creditors');
        $this->master('ledger_group', 'lg-2', 'Overseas Suppliers', 'Sundry Creditors');
        $this->master('ledger_group', 'lg-3', 'Rice Mills', 'Overseas Suppliers');
        $this->master('ledger_group', 'lg-4', 'Office Customers', 'Sundry Debtors');
    }

    private function sync(): array
    {
        return app(TallySupplierSyncService::class)->sync(self::COMPANY, true);
    }

    public function test_a_dry_run_writes_nothing_and_a_commit_builds_suppliers_from_the_supplier_groups_only(): void
    {
        $region = Region::query()->create(['name' => 'Middle East', 'code' => 'ME']);
        $saudi = Country::query()->create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $this->tallyGroups();
        $this->master('ledger', 'l-1', 'RAQI  AL JAZEERAH TRADING CO.', 'Local Suppliers', [
            'countryofresidence' => 'Saudi Arabia', 'ledgerphone' => '0126000000', 'ledgermobile' => '0550000000',
            'email' => 'sales@raqi.example', 'ledgercontact' => 'Ahmed', 'billcreditperiod' => '60 Days',
            'ledmailingdetails' => ['city' => [null], 'state' => ['Makkah'], 'country' => ['Saudi Arabia']],
        ]);
        $this->master('ledger', 'l-2', 'Tooba Rice Mills', 'Rice Mills', ['countryofresidence' => 'Pakistan', 'billcreditperiod' => '1 Month']);
        $this->master('ledger', 'l-3', 'A Customer', 'Office Customers');

        $this->artisan('tally-sync:sync-suppliers')->assertSuccessful();
        $this->assertDatabaseCount('suppliers', 0);

        $this->artisan('tally-sync:sync-suppliers', ['--commit' => true])->assertSuccessful();
        $this->assertDatabaseCount('suppliers', 2);

        $raqi = Supplier::query()->where('tally_guid', 'l-1')->firstOrFail();
        $this->assertSame('RAQI AL JAZEERAH TRADING CO.', $raqi->name);
        $this->assertSame('SUP-RAQIALJAZEERAHTRADIN', $raqi->code);
        $this->assertSame(Supplier::GROUP_LOCAL, $raqi->tally_group);
        $this->assertSame('Saudi Arabia', $raqi->country_name);
        $this->assertSame($saudi->id, $raqi->country_id);
        $this->assertSame('0126000000 / 0550000000', $raqi->phone);
        $this->assertSame('sales@raqi.example', $raqi->email);
        $this->assertSame('Ahmed', $raqi->contact_name);
        $this->assertSame('Makkah', $raqi->address);
        $this->assertSame(60, $raqi->payment_days);

        $tooba = Supplier::query()->where('tally_guid', 'l-2')->firstOrFail();
        $this->assertSame(Supplier::GROUP_OVERSEAS, $tooba->tally_group, 'a sub-group takes the kind of the group above it');
        $this->assertSame('Pakistan', $tooba->country_name);
        $this->assertNull($tooba->country_id, 'a country the ERP has no row for is kept by name only');
        $this->assertSame(30, $tooba->payment_days);
    }

    public function test_the_erps_own_fields_survive_a_resync_and_a_second_run_changes_nothing(): void
    {
        $this->tallyGroups();
        $ledger = $this->master('ledger', 'l-1', 'Tooba Rice Mills', 'Overseas Suppliers', ['countryofresidence' => 'Pakistan']);
        $this->sync();

        $usd = Currency::query()->create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2, 'exchange_rate_to_sar' => 3.75]);
        Supplier::query()->where('tally_guid', 'l-1')->update(['currency_id' => $usd->id, 'payment_terms' => 'Cash against documents']);

        $this->assertSame(0, $this->sync()['updated']);

        $ledger->update(['name' => 'Tooba Rice Mills (Pvt) Ltd']);
        $this->assertSame(1, $this->sync()['updated']);

        $supplier = Supplier::query()->where('tally_guid', 'l-1')->firstOrFail();
        $this->assertSame('Tooba Rice Mills (Pvt) Ltd', $supplier->name);
        $this->assertSame($usd->id, $supplier->currency_id);
        $this->assertSame('Cash against documents', $supplier->payment_terms);
    }

    public function test_a_ledger_deleted_or_moved_out_of_the_supplier_groups_makes_its_supplier_inactive(): void
    {
        $this->tallyGroups();
        $ledger = $this->master('ledger', 'l-1', 'Baba Enterprises', 'Local Suppliers');
        $this->sync();

        $ledger->update(['parent' => 'Office Customers']);
        $this->assertSame(1, $this->sync()['deactivated']);
        $this->assertFalse(Supplier::query()->where('tally_guid', 'l-1')->value('is_active'));

        $ledger->update(['parent' => 'Local Suppliers']);
        $this->assertSame(1, $this->sync()['reactivated']);

        $ledger->update(['deleted_in_tally' => true]);
        $this->assertSame(1, $this->sync()['deactivated']);
        $this->assertDatabaseCount('suppliers', 1);
    }

    public function test_when_tally_hands_out_new_guids_suppliers_are_relinked_by_name(): void
    {
        $this->tallyGroups();
        $this->master('ledger', 'l-1', 'Baba Enterprises', 'Local Suppliers');
        $this->sync();
        Supplier::query()->update(['payment_terms' => 'Credit 45 days']);

        TallyMaster::query()->where('guid', 'l-1')->update(['guid' => 'new-l-1']);
        $result = $this->sync();

        $this->assertSame(0, $result['created']);
        $this->assertDatabaseCount('suppliers', 1);
        $supplier = Supplier::query()->firstOrFail();
        $this->assertSame('new-l-1', $supplier->tally_guid);
        $this->assertSame('Credit 45 days', $supplier->payment_terms);
    }

    public function test_suppliers_belong_to_the_configured_erp_company_and_only_its_users_see_them(): void
    {
        $region = Region::query()->create(['code' => 'MEA', 'name' => 'Middle East']);
        $saudi = Country::query()->create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $ksa = Company::query()->create(['region_id' => $region->id, 'country_id' => $saudi->id, 'name' => 'Reham Food KSA']);
        $uae = Company::query()->create(['region_id' => $region->id, 'country_id' => $saudi->id, 'name' => 'Reham Food UAE']);
        $this->tallyGroups();
        $this->master('ledger', 'l-1', 'Baba Enterprises', 'Local Suppliers');
        $this->sync();

        $this->assertSame($ksa->id, Supplier::query()->value('company_id'));

        $seenBy = function (Company $company): int {
            $user = User::factory()->create();
            $user->givePermissionTo(Permission::findOrCreate('suppliers.view', 'web'));
            OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $company->id]);
            Sanctum::actingAs($user);

            return count($this->getJson('/api/v1/suppliers')->assertOk()->json('data'));
        };

        $this->assertSame(1, $seenBy($ksa));
        $this->assertSame(0, $seenBy($uae));
    }

    public function test_suppliers_cannot_be_created_or_deleted_and_only_the_erps_own_fields_can_be_edited(): void
    {
        $this->tallyGroups();
        $this->master('ledger', 'l-1', 'Baba Enterprises', 'Local Suppliers', ['billcreditperiod' => '45 Days']);
        $this->sync();
        $supplier = Supplier::query()->firstOrFail();

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('suppliers.view', 'web'), Permission::findOrCreate('suppliers.manage', 'web'));
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/suppliers', ['code' => 'X', 'name' => 'X'])->assertMethodNotAllowed();
        $this->deleteJson("/api/v1/suppliers/{$supplier->id}")->assertMethodNotAllowed();

        $this->putJson("/api/v1/suppliers/{$supplier->id}", ['name' => 'Renamed', 'payment_days' => 90, 'payment_terms' => 'Credit 45 days'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Baba Enterprises')
            ->assertJsonPath('data.payment_days', 45)
            ->assertJsonPath('data.payment_terms', 'Credit 45 days')
            ->assertJsonPath('data.tally_group', Supplier::GROUP_LOCAL);
    }

    public function test_an_incoming_ledger_batch_updates_the_suppliers_at_once(): void
    {
        $this->tallyGroups();
        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $token = User::query()->where('email', 'tally-sync@system.local')->firstOrFail()->createToken('t', ['tally:sync'])->plainTextToken;

        $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(),
            'company_name' => self::COMPANY,
            'entity' => 'ledger',
            'records' => [
                ['guid' => 'l-1', 'alter_id' => 5, 'name' => 'Narpa Narin', 'parent' => 'Overseas Suppliers', 'payload' => ['countryofresidence' => 'India']],
                ['guid' => 'l-2', 'alter_id' => 6, 'name' => 'A Customer', 'parent' => 'Office Customers', 'payload' => []],
            ],
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseHas('suppliers', ['tally_guid' => 'l-1', 'name' => 'Narpa Narin', 'country_name' => 'India', 'tally_group' => Supplier::GROUP_OVERSEAS]);
    }
}
