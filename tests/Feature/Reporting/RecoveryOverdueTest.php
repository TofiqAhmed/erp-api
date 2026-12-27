<?php

namespace Tests\Feature\Reporting;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class RecoveryOverdueTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/recovery/overdue?to=2026-12-22';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->master('voucher_type', 'Cash Receipt', 'Receipt');

        foreach (['Sundry Debtors' => 'Current Assets', 'Khadim Customers' => 'Sundry Debtors', 'Noman Customers' => 'Sundry Debtors', 'Cash Recovery' => 'Cash-in-Hand'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }

        $this->master('ledger', 'Khadim Recovery', 'Cash Recovery');
        $this->master('ledger', 'Noman Recovery', 'Cash Recovery');
        $this->master('ledger', 'Bakala', 'Khadim Customers', ['language_names' => ['Bakala', '1104260']]);
        $this->master('ledger', 'Old Shop', 'Khadim Customers', ['startingfrom' => '20260101', 'billallocations' => ['name' => ['447'], 'billdate' => ['20250525'], 'openingbalance' => ['-1235.00']]]);
        $this->master('ledger', 'Fresh', 'Noman Customers');
        TallyMaster::query()->where('name', 'Old Shop')->update(['opening_balance' => '-5375.00']);
    }

    public function test_it_adds_up_the_bills_past_the_days_and_shows_the_oldest(): void
    {
        $this->send([
            $this->entry('b-1', '2026-09-03', '-1000.00', [['70533', 'New Ref', '-1000.00']]),
            $this->entry('b-2', '2026-10-05', '-6843.00', [['72148', 'New Ref', '-6843.00']]),
            // 60 days old on the day counts, 59 does not.
            $this->entry('b-3', '2026-10-23', '-500.00', [['73000', 'New Ref', '-500.00']]),
            $this->entry('b-5', '2026-10-24', '-40.00', [['73001', 'New Ref', '-40.00']]),
            $this->entry('r-1', '2026-11-01', '170.00', [['70533', 'Agst Ref', '170.00']]),
            $this->entry('r-2', '2026-12-23', '830.00', [['70533', 'Agst Ref', '830.00']]),
            $this->entry('b-4', '2026-12-01', '-90.00', [['80000', 'New Ref', '-90.00']], 'Fresh'),
        ]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $response = $this->getJson(self::URL.'&search=1104260')->assertOk()
            ->assertJsonCount(1, 'customers')
            ->assertJsonPath('customers.0.customer', 'Bakala')
            ->assertJsonPath('customers.0.salesman', 'Khadim')
            ->assertJsonPath('customers.0.amount', 8173)
            ->assertJsonPath('customers.0.days', 110)
            ->assertJsonPath('customers.0.or_more', false)
            ->assertJsonPath('customers.0.outstanding', 8213)
            ->assertJsonPath('customers.0.bills.*.reference', ['70533', '72148', '73000', '73001']);
        $this->assertSame(['Khadim', 'Noman'], $response->json('salesman_options'));

        $this->getJson(self::URL.'&salesman[]=Noman')->assertOk()->assertJsonCount(0, 'customers');
        $this->getJson(self::URL.'&over=10&salesman[]=Noman')->assertOk()->assertJsonPath('customers.*.days', [21]);
    }

    public function test_opening_balance_without_a_bill_date_is_at_least_as_old_as_the_books(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('customers.0.amount', 5375)
            ->assertJsonPath('customers.0.days', 576)
            ->assertJsonPath('customers.0.or_more', true)
            ->assertJsonPath('customers.0.bills.1.undated', true)
            ->assertJsonPath('customers.0.bills.1.pending', 4140)
            ->assertJsonPath('customers.0.bills.1.days', 356);
    }

    public function test_money_paid_without_a_bill_settles_what_has_no_bill_first_and_then_the_oldest(): void
    {
        $this->send([
            $this->entry('b-1', '2026-06-01', '-100.00', [['1', 'New Ref', '-100.00']]),
            $this->entry('b-2', '2026-07-01', '-200.00', [['2', 'New Ref', '-200.00']]),
            $this->entry('b-3', '2026-08-01', '-50.00', []),
            $this->entry('r-1', '2026-12-01', '170.00', []),
        ]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        // 50 for the bill with no reference, 100 for the first and 20 of the second.
        $this->getJson(self::URL.'&search=bakala')->assertOk()
            ->assertJsonPath('customers.0.bills.*.reference', ['2'])
            ->assertJsonPath('customers.0.amount', 180)
            ->assertJsonPath('customers.0.outstanding', 180);
    }

    public function test_it_is_kept_from_other_companies_and_needs_the_permission(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.recovery');
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'customers')->assertJsonCount(0, 'salesman_options');

        $this->actingAsUserOf(null, 'reports.sales');
        $this->getJson(self::URL)->assertForbidden();
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $bills  Reference, type, amount
     * @return array<string, mixed>
     */
    private function entry(string $guid, string $date, string $amount, array $bills, string $customer = 'Bakala'): array
    {
        return [
            'guid' => $guid, 'alter_id' => crc32($guid) % 100000, 'voucher_type' => str_starts_with($guid, 'r') ? 'Cash Receipt' : 'E CREDIT INVOICE',
            'voucher_number' => strtoupper($guid), 'voucher_date' => $date, 'party_ledger' => $customer, 'amount_raw' => $amount,
            'payload' => [
                'is_optional' => false,
                'ledger_entries' => [['ledger_name' => $customer, 'amount_raw' => $amount, 'extra' => [
                    'billallocations' => array_map(fn (array $bill): array => ['name' => $bill[0], 'billtype' => $bill[1], 'amount' => $bill[2]], $bills),
                ]]],
                'inventory_entries' => [],
            ],
        ];
    }
}
