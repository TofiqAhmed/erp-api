<?php

namespace Tests\Feature\Reporting;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Hr\Models\Employee;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\TallySync\Models\TallyEmployeeLedger;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class OwnSalesDashboardTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/dashboard/sales?from=2026-11-01&to=2026-11-30';

    private const DETAILS = '/api/v1/dashboard/sales/details?from=2026-11-01&to=2026-11-30';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();

        foreach (['Sundry Debtors' => 'Current Assets', 'Khadim Customers' => 'Sundry Debtors', 'Noman Customers' => 'Sundry Debtors', 'Cash Recovery' => 'Cash-in-Hand'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }
        foreach (['Khadim Recovery' => 'Cash Recovery', 'Noman Recovery' => 'Cash Recovery', 'Office Recovery' => 'Cash Recovery', 'Bakala' => 'Khadim Customers', 'Corner Shop' => 'Noman Customers'] as $ledger => $group) {
            $this->master('ledger', $ledger, $group);
        }

        $this->send([
            $this->bill('n-1', 'E CREDIT INVOICE', '2026-11-02', 'Corner Shop', '1000.00', self::RICE),
            $this->bill('n-2', 'E CASH SALES RETURN', '2026-11-03', 'Corner Shop', '200.00', self::RICE),
            $this->bill('n-3', 'E CREDIT INVOICE', '2026-12-01', 'Corner Shop', '70.00', self::RICE),
            $this->bill('k-1', 'E CASH INVOICE', '2026-11-02', 'Bakala', '5000.00', self::SAGO),
        ]);
    }

    public function test_a_salesman_sees_only_their_own_sales_and_returns(): void
    {
        $this->actingAsEmployee('Noman Recovery');

        $response = $this->getJson(self::URL.'&salesman[]=Khadim')->assertOk()
            ->assertJsonPath('salesmen', ['Noman'])
            ->assertJsonPath('voucher_types', ['E CASH SALES RETURN', 'E CREDIT INVOICE'])
            ->assertJsonMissingPath('options');

        $this->assertEquals([1000, 200, 800, 1], [
            $response->json('summary.sales'), $response->json('summary.returns'),
            $response->json('summary.net_sales'), $response->json('summary.invoices'),
        ]);
        $this->assertEquals([
            ['date' => '2026-11-02', 'sales' => 1000, 'returns' => 0, 'net' => 1000, 'invoices' => 1],
            ['date' => '2026-11-03', 'sales' => 0, 'returns' => 200, 'net' => -200, 'invoices' => 0],
        ], $response->json('daily'));

        $this->getJson('/api/v1/reports/sales')->assertForbidden();
    }

    public function test_the_details_never_leave_the_salesmans_own_bills(): void
    {
        $this->actingAsEmployee('Noman Recovery');

        $bills = $this->getJson(self::DETAILS.'&view=bills&salesman[]=Khadim')->assertOk();
        $this->assertEqualsCanonicalizing(['N-1', 'N-2'], $bills->json('rows.*.number'));
        $this->getJson(self::DETAILS.'&view=customers')->assertOk()->assertJsonPath('rows.*.party', ['Corner Shop']);
        $this->getJson(self::DETAILS.'&view=products')->assertOk()->assertJsonPath('rows.*.stock_item', [self::RICE]);
        $this->getJson(self::DETAILS.'&view=bills&customer[]=Bakala')->assertOk()->assertJsonCount(0, 'rows');

        $other = $this->getJson(self::DETAILS.'&view=products&product='.urlencode(self::SAGO))->assertOk();
        $other->assertJsonCount(0, 'rows');
        $this->assertEquals(0, $other->json('totals.sales'));
    }

    public function test_a_login_without_a_linked_salesman_sees_nothing(): void
    {
        // The same name alone is not enough, nor is the office's ledger.
        foreach ([null, 'Office Recovery', 'Corner Shop'] as $ledger) {
            $this->actingAsEmployee($ledger);
            $this->getJson(self::URL)->assertOk()->assertJsonPath('salesmen', [])->assertJsonCount(0, 'daily');
            $this->getJson(self::DETAILS.'&view=bills')->assertForbidden();
        }

        $this->actingAsUserOf($this->ksa, 'products.view');
        $this->getJson(self::URL)->assertOk()->assertJsonPath('salesmen', []);
    }

    public function test_an_employee_of_another_company_sees_no_figures(): void
    {
        $this->actingAsEmployee('Noman Recovery', $this->uae);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('period', null)->assertJsonCount(0, 'daily');
        $this->getJson(self::DETAILS.'&view=bills')->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_a_salesman_sees_the_balances_of_their_own_customers(): void
    {
        $this->travelTo('2026-12-31');
        $this->actingAsEmployee('Noman Recovery');

        $response = $this->getJson('/api/v1/dashboard/sales/balances')->assertOk()
            ->assertJsonPath('customers.*.customer', ['Corner Shop'])
            ->assertJsonPath('over', 60);
        $this->assertEquals([870, 0], [$response->json('due'), $response->json('overdue')]);

        // The return comes off the oldest bill, which is 60 days old by now.
        $this->travelTo('2027-01-01');
        $response = $this->getJson('/api/v1/dashboard/sales/balances')->assertOk();
        $this->assertEquals([870, 800, 60], [$response->json('due'), $response->json('overdue'), $response->json('customers.0.days')]);
    }

    public function test_a_salesman_sees_their_months_with_the_commission_they_are_paid(): void
    {
        $this->travelTo('2026-12-31');
        $this->master('voucher_type', 'Cash Receipt', 'Receipt');
        $this->send([
            $this->receipt('r-1', '2026-11-20', 'Corner Shop', '1150.00', 'Noman Recovery'),
            // From another's customer, and another's receipt from his own.
            $this->receipt('r-2', '2026-12-05', 'Bakala', '2300.00', 'Noman Recovery'),
            $this->receipt('r-3', '2026-12-06', 'Corner Shop', '9.00', 'Khadim Recovery'),
        ]);
        $this->actingAsEmployee('Noman Recovery');

        $response = $this->getJson('/api/v1/dashboard/sales/months')->assertOk()
            ->assertJsonPath('percent', 1)
            ->assertJsonPath('years', [2026])
            ->assertJsonPath('receipts.*.voucher_number', ['R-2', 'R-1'])
            ->assertJsonPath('receipts.*.lines.*.customer', ['Bakala', 'Corner Shop']);
        $this->assertEquals([
            ['month' => '2026-11', 'sales' => 800, 'recovery' => 1150, 'without_vat' => 1000, 'commission' => 10],
            ['month' => '2026-12', 'sales' => 70, 'recovery' => 2300, 'without_vat' => 2000, 'commission' => 20],
        ], $response->json('months'));

        $this->getJson('/api/v1/dashboard/sales/months?year=2025')->assertOk()->assertJsonCount(0, 'months');
        $this->getJson('/api/v1/reports/recovery/commission?month=2026-11')->assertForbidden();
    }

    public function test_nobody_else_sees_an_account(): void
    {
        $seesNothing = function (): void {
            $this->getJson('/api/v1/dashboard/sales/balances')->assertOk()->assertJsonCount(0, 'customers')->assertJsonPath('due', 0);
            $this->getJson('/api/v1/dashboard/sales/months')->assertOk()->assertJsonCount(0, 'months')->assertJsonCount(0, 'receipts');
        };

        foreach ([null, 'Office Recovery', 'Corner Shop'] as $ledger) {
            $this->actingAsEmployee($ledger);
            $seesNothing();
        }

        $this->actingAsEmployee('Noman Recovery', $this->uae);
        $seesNothing();
    }

    public function test_hr_can_link_a_recovery_ledger_and_it_is_only_suggested_by_name(): void
    {
        $employee = $this->employee(null, $this->ksa);
        $this->artisan('tally-sync:link-employees', ['--commit' => true])->assertSuccessful();
        $this->assertDatabaseCount('tally_employee_ledgers', 0);

        $this->actingAsUserOf(null, 'employees.view', 'employees.edit');
        $ledger = collect($this->getJson('/api/v1/hr/tally-ledgers')->assertOk()->json('data.ledgers'))->firstWhere('name', 'Noman Recovery');
        $this->assertSame(['salesman', 'NOMAN', 'possible'], [$ledger['kind'], $ledger['person'], $ledger['suggestions'][0]['strength']]);

        $this->postJson("/api/v1/hr/employees/{$employee->id}/tally-ledgers", ['tally_guid' => $ledger['tally_guid']])->assertCreated();
    }

    private function actingAsEmployee(?string $ledger, ?Company $company = null): void
    {
        $company ??= $this->ksa;
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $company->id]);
        $employee = $this->employee($user, $company);

        if ($ledger !== null) {
            TallyEmployeeLedger::query()->updateOrCreate(
                ['tally_guid' => TallyMaster::query()->where('entity', 'ledger')->where('name', $ledger)->value('guid')],
                ['employee_id' => $employee->id, 'linked_by_hand' => true],
            );
        }

        Sanctum::actingAs($user);
    }

    private function employee(?User $user, Company $company): Employee
    {
        $branch = Branch::query()->firstOrCreate(
            ['code' => "B{$company->id}"],
            ['company_id' => $company->id, 'country_id' => $company->country_id, 'name' => $company->name, 'type' => 'branch'],
        );

        return Employee::query()->create([
            'branch_id' => $branch->id, 'user_id' => $user?->id, 'employee_code' => fake()->unique()->numerify('E-#####'),
            'name' => 'NOMAN ALI MUHAMMAD', 'is_saudi' => false, 'joining_date' => '2020-01-01', 'status' => 'active',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(string $guid, string $date, string $customer, string $amount, string $ledger): array
    {
        return [
            ...$this->voucher($guid, 'Cash Receipt', $date, $amount, [], ['ledger_entries' => [
                ['ledger_name' => $customer, 'amount_raw' => $amount],
                ['ledger_name' => $ledger, 'amount_raw' => "-$amount"],
            ]]),
            'party_ledger' => $customer,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bill(string $guid, string $type, string $date, string $customer, string $amount, string $item): array
    {
        $isReturn = $type === 'E CASH SALES RETURN';

        return [
            ...$this->voucher($guid, $type, $date, $amount, [[$item, '1.00 Bag', $isReturn, $amount]], [
                'details' => ['partyname' => $customer],
                'ledger_entries' => [['ledger_name' => $customer, 'amount_raw' => $isReturn ? $amount : "-$amount"]],
            ]),
            'party_ledger' => $customer,
        ];
    }
}
