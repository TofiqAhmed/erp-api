<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Currency;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\TallySync\Models\TallyLedgerPosting;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyVoucher;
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

    public function test_suppliers_cannot_be_created_edited_or_deleted_in_the_erp(): void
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

        $this->putJson("/api/v1/suppliers/{$supplier->id}", ['payment_terms' => 'Credit 45 days'])->assertMethodNotAllowed();
        $this->assertNull($supplier->refresh()->payment_terms);
    }

    public function test_the_list_shows_what_is_owed_to_each_supplier_without_orders_or_vouchers_off_the_books(): void
    {
        $this->tallyGroups();
        $this->master('voucher_type', 'vt-1', 'Import Order', 'Purchase Order');
        $this->master('ledger', 'l-1', 'Baba Enterprises', 'Local Suppliers')->update(['opening_balance' => 1000]);
        $this->master('ledger', 'l-2', 'Paid Ahead', 'Local Suppliers');
        $this->master('ledger', 'l-3', 'Quiet Mills', 'Local Suppliers');
        $this->sync();

        $this->posting('Baba Enterprises', 'Credit Purchase', 500.25);
        $this->posting('Baba Enterprises', 'Bank Payment', -300);
        $this->posting('Paid Ahead', 'Cash Payment', -75);
        $this->posting('Baba Enterprises', 'Purchase Order', 9000);
        $this->posting('Baba Enterprises', 'Import Order', 9000);
        $this->posting('Baba Enterprises', 'Credit Purchase', 9000, ['is_cancelled' => true]);
        $this->posting('Baba Enterprises', 'Credit Purchase', 9000, ['deleted_in_tally' => true]);
        $this->posting('Baba Enterprises', 'Credit Purchase', 9000, ['voucher_date' => now()->addDays(3)->toDateString()]);

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('suppliers.view', 'web'));
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        Sanctum::actingAs($user);

        $balances = collect($this->getJson('/api/v1/suppliers')->assertOk()->json('data'))->pluck('balance', 'name')->all();

        $this->assertEquals(['Baba Enterprises' => 1200.25, 'Paid Ahead' => -75, 'Quiet Mills' => 0], $balances);

        // A supplier without a ledger has no balance, and comes last either way.
        Supplier::create(['code' => 'X-1', 'name' => 'No Ledger']);
        $byBalance = fn (string $sort): array => collect($this->getJson("/api/v1/suppliers?sort={$sort}")->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['Paid Ahead', 'Quiet Mills', 'Baba Enterprises', 'No Ledger'], $byBalance('balance'));
        $this->assertSame(['Baba Enterprises', 'Quiet Mills', 'Paid Ahead', 'No Ledger'], $byBalance('-balance'));

        $baba = Supplier::query()->where('tally_guid', 'l-1')->value('id');
        $this->getJson("/api/v1/suppliers/{$baba}")->assertOk()->assertJsonPath('data.balance', 1200.25);
    }

    /**
     * @param  array<string, mixed>  $voucher
     */
    private function posting(string $ledger, string $type, float $amount, array $voucher = []): void
    {
        $guid = (string) Str::uuid();
        $voucherId = TallyVoucher::query()->create([
            'company_name' => self::COMPANY, 'guid' => $guid, 'alter_id' => 1, 'voucher_type' => $type, 'voucher_number' => '1',
            'voucher_date' => now()->toDateString(), 'is_cancelled' => false, 'deleted_in_tally' => false, 'payload' => [],
            'synced_at' => now(), ...$voucher,
        ])->id;
        TallyLedgerPosting::query()->insert([
            'tally_voucher_id' => $voucherId, 'company_name' => self::COMPANY, 'ledger_name' => $ledger,
            'amount_raw' => (string) $amount, 'amount' => $amount,
        ]);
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
