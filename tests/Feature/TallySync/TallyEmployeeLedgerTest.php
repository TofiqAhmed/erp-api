<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Hr\Models\Employee;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\TallySync\Models\TallyEmployeeLedger;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Models\TallyVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TallyEmployeeLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    private Branch $jeddah;

    private Branch $riyadh;

    protected function setUp(): void
    {
        parent::setUp();

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $this->jeddah = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->riyadh = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'branch']);
    }

    private function employee(string $name, ?Branch $branch = null): Employee
    {
        return Employee::create([
            'branch_id' => ($branch ?? $this->jeddah)->id, 'employee_code' => 'E-'.Str::random(5), 'name' => $name,
            'is_saudi' => false, 'joining_date' => '2020-01-01', 'status' => 'active',
        ]);
    }

    private function ledger(string $guid, string $name, string $group, ?string $opening = null, bool $deleted = false): TallyMaster
    {
        return TallyMaster::query()->create([
            'company_name' => self::COMPANY, 'entity' => 'ledger', 'guid' => $guid, 'alter_id' => 1, 'name' => $name,
            'parent' => $group, 'opening_balance_raw' => $opening, 'opening_balance' => $opening, 'payload' => [],
            'deleted_in_tally' => $deleted, 'synced_at' => now(),
        ]);
    }

    private function token(): string
    {
        $this->artisan('tally-sync:issue-token')->assertSuccessful();

        return User::query()->where('email', 'tally-sync@system.local')->firstOrFail()->createToken('t', ['tally:sync'])->plainTextToken;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     */
    private function sendVouchers(string $token, array $records): void
    {
        $this->postJson('/api/v1/tally-sync/vouchers', [
            'batch_uuid' => (string) Str::uuid(),
            'company_name' => self::COMPANY,
            'records' => $records,
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $this->app['auth']->forgetGuards();
    }

    /**
     * @param  list<array{0: string, 1: string}>  $lines
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function voucher(string $guid, int $alterId, array $lines, array $extra = []): array
    {
        return [
            'guid' => $guid, 'alter_id' => $alterId, 'voucher_type' => 'Journal', 'voucher_date' => '2026-03-01',
            'payload' => [
                'ledger_entries' => array_map(fn (array $line) => ['ledger_name' => $line[0], 'amount_raw' => $line[1]], $lines),
                'inventory_entries' => [],
                ...($extra['payload'] ?? []),
            ],
            ...collect($extra)->except('payload')->all(),
        ];
    }

    private function actingAsHr(?Branch $branch = null): void
    {
        $user = User::factory()->create();
        $user->assignRole('Human Resource');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => $branch ? 'branch' : 'global', 'scope_id' => $branch?->id]);
        Sanctum::actingAs($user);
    }

    public function test_vouchers_write_their_ledger_postings_and_a_resent_voucher_replaces_them(): void
    {
        $token = $this->token();

        $this->sendVouchers($token, [
            $this->voucher('v-1', 1, [['Ali Khan (Loan A/c)', '-500.00'], ['Cash', '500.00']]),
            [
                ...$this->voucher('v-2', 2, [['Customer', '-115.00'], ['VAT', '15.00']]),
                'payload' => [
                    'ledger_entries' => [['ledger_name' => 'Customer', 'amount_raw' => '-115.00'], ['ledger_name' => 'VAT', 'amount_raw' => '15.00']],
                    'inventory_entries' => [['stock_item' => 'Rice', 'accounting_allocations' => [['ledger_name' => 'Sales', 'amount_raw' => '100.00']]]],
                ],
            ],
            $this->voucher('v-3', 3, [['Ali Khan (Loan A/c)', '-999.00'], ['Cash', '999.00']], ['payload' => ['is_optional' => true]]),
        ]);

        $this->assertDatabaseCount('tally_ledger_postings', 5);
        $this->assertDatabaseHas('tally_ledger_postings', ['ledger_name' => 'Sales', 'amount_raw' => '100.00']);

        $this->sendVouchers($token, [$this->voucher('v-1', 4, [['Ali Khan (Loan A/c)', '-300.00'], ['Cash', '300.00']])]);

        $this->assertDatabaseCount('tally_ledger_postings', 5);
        $this->assertDatabaseHas('tally_ledger_postings', ['ledger_name' => 'Ali Khan (Loan A/c)', 'amount_raw' => '-300.00']);
        $this->assertDatabaseMissing('tally_ledger_postings', ['amount_raw' => '-500.00']);
    }

    public function test_the_rebuild_command_fills_postings_for_vouchers_already_held(): void
    {
        TallyVoucher::query()->create([
            'company_name' => self::COMPANY, 'guid' => 'v-old', 'alter_id' => 1, 'voucher_type' => 'Journal', 'voucher_date' => '2026-02-01',
            'payload' => ['ledger_entries' => [['ledger_name' => 'A', 'amount_raw' => '-10'], ['ledger_name' => 'B', 'amount_raw' => '10']]],
            'synced_at' => now(),
        ]);

        $this->artisan('tally-sync:rebuild-postings')->assertSuccessful();
        $this->artisan('tally-sync:rebuild-postings')->assertSuccessful();

        $this->assertDatabaseCount('tally_ledger_postings', 2);
    }

    public function test_dry_run_links_nothing_and_commit_links_by_name_without_titles_or_suffixes(): void
    {
        $ali = $this->employee('Ali  Khan');
        $sara = $this->employee('Sara Ahmed');
        $this->employee('Twin');
        $this->employee('twin');
        $this->ledger('l-1', 'Ali Khan (Loan A/c)', 'Employees');
        $this->ledger('l-2', 'End of Service - Mr. Ali Khan', 'Employees EOSB');
        $this->ledger('l-3', 'End of Service - Mrs.Sara Ahmed', 'Employees EOSB');
        $this->ledger('l-4', 'Twin', 'Employees Payables');
        $this->ledger('l-5', 'Somebody Else', 'Employees Payables');
        $this->ledger('l-6', 'Ali Khan', 'Office Customers');

        $this->artisan('tally-sync:link-employees')->assertSuccessful();
        $this->assertDatabaseCount('tally_employee_ledgers', 0);

        $this->artisan('tally-sync:link-employees', ['--commit' => true])->assertSuccessful();

        $this->assertSame(['l-1', 'l-2'], TallyEmployeeLedger::query()->where('employee_id', $ali->id)->orderBy('tally_guid')->pluck('tally_guid')->all());
        $this->assertSame(['l-3'], TallyEmployeeLedger::query()->where('employee_id', $sara->id)->pluck('tally_guid')->all());
        $this->assertDatabaseCount('tally_employee_ledgers', 3); // the twin, the stranger and the customer stay out
    }

    public function test_a_ledger_unlinked_by_hand_is_not_linked_again_by_name(): void
    {
        $this->actingAsHr();
        $ali = $this->employee('Ali Khan');
        $this->ledger('l-1', 'Ali Khan (Loan A/c)', 'Employees');
        $this->artisan('tally-sync:link-employees', ['--commit' => true])->assertSuccessful();

        $this->deleteJson("/api/v1/hr/employees/{$ali->id}/tally-ledgers/l-1")->assertOk()->assertJsonCount(0, 'data.ledgers');
        $this->artisan('tally-sync:link-employees', ['--commit' => true])->assertSuccessful();

        $this->assertNull(TallyEmployeeLedger::query()->where('tally_guid', 'l-1')->value('employee_id'));
    }

    public function test_balances_add_postings_of_live_vouchers_to_the_opening_balance(): void
    {
        $ali = $this->employee('Ali Khan');
        $this->ledger('l-1', 'Ali Khan (Loan A/c)', 'Employees', '-1000.00');
        $this->ledger('l-2', 'End of Service - Mr. Ali Khan', 'Employees EOSB', '2500.50');
        TallyEmployeeLedger::query()->create(['tally_guid' => 'l-1', 'employee_id' => $ali->id]);
        TallyEmployeeLedger::query()->create(['tally_guid' => 'l-2', 'employee_id' => $ali->id]);

        $token = $this->token();
        $this->sendVouchers($token, [
            $this->voucher('v-1', 1, [['Ali Khan (Loan A/c)', '-500.00'], ['Cash', '500.00']]),
            $this->voucher('v-2', 2, [['Ali Khan (Loan A/c)', '250.25'], ['Cash', '-250.25']]),
            $this->voucher('v-3', 3, [['End of Service - Mr. Ali Khan', '100.00'], ['Staff ESB', '-100.00']]),
            $this->voucher('v-4', 4, [['Ali Khan (Loan A/c)', '-7000.00'], ['Cash', '7000.00']], ['is_cancelled' => true]),
            $this->voucher('v-5', 5, [['Ali Khan (Loan A/c)', '-9000.00'], ['Cash', '9000.00']]),
        ]);
        TallyVoucher::query()->where('guid', 'v-5')->update(['deleted_in_tally' => true]);

        $this->actingAsHr();
        $response = $this->getJson("/api/v1/hr/employees/{$ali->id}/tally-ledgers")->assertOk();

        $ledgers = collect($response->json('data.ledgers'))->keyBy('kind');
        $this->assertSame('-1000.00', $ledgers['loan']['opening_balance']);
        $this->assertSame('-249.75', $ledgers['loan']['movement']);
        $this->assertSame('-1249.75', $ledgers['loan']['balance']);
        $this->assertSame('2600.50', $ledgers['end_of_service']['balance']);
        $response->assertJsonPath('data.company_name', self::COMPANY);
    }

    public function test_linking_by_hand_needs_edit_rights_an_employee_ledger_and_a_free_one(): void
    {
        $ali = $this->employee('Ali Khan');
        $sara = $this->employee('Sara Ahmed');
        $this->ledger('l-1', 'Odd Spelling (Loan A/c)', 'Employees');
        $this->ledger('l-2', 'A Customer', 'Office Customers');

        $this->actingAsHr();
        $this->getJson("/api/v1/hr/employees/{$ali->id}/tally-ledgers/unlinked")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'loan');

        $this->postJson("/api/v1/hr/employees/{$ali->id}/tally-ledgers", ['tally_guid' => 'l-2'])->assertUnprocessable();
        $this->postJson("/api/v1/hr/employees/{$ali->id}/tally-ledgers", ['tally_guid' => 'l-1'])->assertCreated()
            ->assertJsonPath('data.ledgers.0.linked_by_hand', true);
        $this->postJson("/api/v1/hr/employees/{$sara->id}/tally-ledgers", ['tally_guid' => 'l-1'])->assertUnprocessable();

        $noHrRights = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $noHrRights->id, 'scope_type' => 'global']);
        Sanctum::actingAs($noHrRights);
        $this->getJson("/api/v1/hr/employees/{$ali->id}/tally-ledgers")->assertForbidden();
        $this->postJson("/api/v1/hr/employees/{$ali->id}/tally-ledgers", ['tally_guid' => 'l-1'])->assertForbidden();
    }

    public function test_an_employee_outside_the_users_branches_is_not_found(): void
    {
        $other = $this->employee('Riyadh Person', $this->riyadh);

        $this->actingAsHr($this->jeddah);
        $this->getJson("/api/v1/hr/employees/{$other->id}/tally-ledgers")->assertNotFound();
    }

    public function test_short_and_differently_spelt_tally_names_link_to_the_full_hr_name(): void
    {
        $hassan = $this->employee('HASSAN RASHID RASHID AHMED');
        $saif = $this->employee('SAIF ULLAH ABDUL AZIZ');
        $wahid = $this->employee('WAHID BAKHSH KHAIR MUHAMMAD');
        $this->employee('MUHAMMAD KHAN ABDUL AZIZ');
        $this->employee('MUHAMMAD RESALAT KHAN MUNAWAR KHAN');
        $this->ledger('l-1', 'End of Service - Mr. Hassan Rashid', 'Employees EOSB');
        $this->ledger('l-2', 'Saifullah Abdul Aziz ( Loan A/c )', 'Employees');
        $this->ledger('l-3', 'Wahid Baksh Khair Muhammed ( Loan A/c )', 'Employees');
        // Opens one name and runs through another, so it is not sure.
        $this->ledger('l-4', 'Muhammed Khan (Loan A/c)', 'Employees');
        // Only a common first name.
        $this->ledger('l-5', 'Mohammad Abbas', 'Employees Payables');

        $this->artisan('tally-sync:link-employees', ['--commit' => true])->assertSuccessful();

        $this->assertSame(['l-1' => $hassan->id, 'l-2' => $saif->id, 'l-3' => $wahid->id],
            TallyEmployeeLedger::query()->orderBy('tally_guid')->pluck('employee_id', 'tally_guid')->all());
    }

    public function test_the_review_lists_every_ledger_with_its_status_and_suggestions(): void
    {
        $bilal = $this->employee('BILAL AHMED MEMON');
        $this->employee('NEW STARTER');
        $this->ledger('l-1', 'Bilal Ahmed Memon', 'Employees Payables', '250.00');
        $this->ledger('l-2', 'Bilal Memon (Loan A/C)', 'Employees', '-100.00');
        $this->ledger('l-3', 'Salary Payables', 'Employees Payables');
        $this->artisan('tally-sync:link-employees', ['--commit' => true])->assertSuccessful();
        $this->actingAsHr();

        $rows = collect($this->getJson('/api/v1/hr/tally-ledgers')->assertOk()->json('data.ledgers'))->keyBy('tally_guid');

        $this->assertSame(['linked', 'open', 'open'], $rows->pluck('status')->values()->all());
        $this->assertSame($bilal->id, $rows['l-1']['employee']['id']);
        $this->assertSame('250.00', $rows['l-1']['balance']);
        $this->assertSame([['employee' => ['id' => $bilal->id, 'name' => 'BILAL AHMED MEMON', 'employee_code' => $bilal->employee_code], 'strength' => 'likely']], $rows['l-2']['suggestions']);
        $this->assertSame([], $rows['l-3']['suggestions']);
        $this->assertSame(['NEW STARTER'], collect($this->getJson('/api/v1/hr/tally-ledgers')->json('data.employees_without_ledgers'))->pluck('name')->all());
    }

    public function test_hr_links_marks_and_reopens_ledgers_in_one_place(): void
    {
        $bilal = $this->employee('BILAL AHMED MEMON');
        $this->ledger('l-2', 'Bilal Memon (Loan A/C)', 'Employees');
        $this->ledger('l-3', 'Salary Payables', 'Employees Payables');
        $this->ledger('l-x', 'A Customer', 'Sundry Debtors');
        $this->actingAsHr();

        $this->putJson('/api/v1/hr/tally-ledgers', ['links' => [['tally_guid' => 'l-x', 'employee_id' => $bilal->id]]])->assertUnprocessable();
        $this->assertDatabaseCount('tally_employee_ledgers', 0);

        $this->putJson('/api/v1/hr/tally-ledgers', ['links' => [
            ['tally_guid' => 'l-2', 'employee_id' => $bilal->id],
            ['tally_guid' => 'l-3', 'employee_id' => null],
        ]])->assertOk()->assertJsonPath('data.ledgers.0.status', 'linked')->assertJsonPath('data.ledgers.1.status', 'not_employee');

        // A "not an employee" ledger is left alone by the name matching.
        $this->artisan('tally-sync:link-employees', ['--commit' => true])->assertSuccessful();
        $this->assertNull(TallyEmployeeLedger::query()->where('tally_guid', 'l-3')->value('employee_id'));
        $this->getJson("/api/v1/hr/employees/{$bilal->id}/tally-ledgers")->assertJsonCount(1, 'data.ledgers');

        $this->deleteJson('/api/v1/hr/tally-ledgers/l-2')->assertOk()->assertJsonPath('data.ledgers.0.status', 'open');
    }

    public function test_a_branch_user_links_only_their_own_employees_and_needs_edit_rights(): void
    {
        $riyadhOne = $this->employee('RIYADH PERSON', $this->riyadh);
        $jeddahOne = $this->employee('JEDDAH PERSON');
        $this->ledger('l-1', 'Riyadh Person', 'Employees');
        $this->ledger('l-2', 'Jeddah Person', 'Employees');
        TallyEmployeeLedger::query()->create(['tally_guid' => 'l-1', 'employee_id' => $riyadhOne->id]);
        $this->actingAsHr($this->jeddah);

        $rows = collect($this->getJson('/api/v1/hr/tally-ledgers')->assertOk()->json('data.ledgers'))->keyBy('tally_guid');
        $this->assertSame('linked', $rows['l-1']['status']);
        $this->assertNull($rows['l-1']['employee'], 'an employee of another branch is not named');

        $this->putJson('/api/v1/hr/tally-ledgers', ['links' => [['tally_guid' => 'l-2', 'employee_id' => $riyadhOne->id]]])->assertUnprocessable();
        $this->putJson('/api/v1/hr/tally-ledgers', ['links' => [['tally_guid' => 'l-1', 'employee_id' => $jeddahOne->id]]])->assertUnprocessable();
        $this->deleteJson('/api/v1/hr/tally-ledgers/l-1')->assertUnprocessable();

        $viewer = User::factory()->create();
        $viewer->givePermissionTo('employees.view');
        OrgScopeAssignment::create(['user_id' => $viewer->id, 'scope_type' => 'global', 'scope_id' => null]);
        Sanctum::actingAs($viewer);
        $this->getJson('/api/v1/hr/tally-ledgers')->assertOk();
        $this->putJson('/api/v1/hr/tally-ledgers', ['links' => [['tally_guid' => 'l-2', 'employee_id' => $jeddahOne->id]]])->assertForbidden();
    }
}
