<?php

namespace Tests\Feature\Reporting;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class SalesCommissionTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/recovery/commission?month=2026-11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->master('voucher_type', 'Cash Receipt', 'Receipt');

        foreach (['Sundry Debtors' => 'Current Assets', 'Khadim Customers' => 'Sundry Debtors', 'Noman Customers' => 'Sundry Debtors', 'Cash Recovery' => 'Cash-in-Hand'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }
        foreach (['Khadim Recovery' => 'Cash Recovery', 'Noman Recovery' => 'Cash Recovery', 'Office Recovery' => 'Cash Recovery', 'Bakala' => 'Khadim Customers'] as $ledger => $group) {
            $this->master('ledger', $ledger, $group);
        }

        $discounted = $this->entry('r-2', 'Cash Receipt', '2026-11-30', 'Bakala', '1155.00', 'Noman Recovery');
        $discounted['payload']['ledger_entries'] = [
            ['ledger_name' => 'Bakala', 'amount_raw' => '1155.00'],
            ['ledger_name' => 'Noman Recovery', 'amount_raw' => '-1149.50'],
            ['ledger_name' => 'Discount', 'amount_raw' => '-5.00'],
            ['ledger_name' => 'Round Off', 'amount_raw' => '-0.50'],
        ];

        $this->send([
            $this->entry('s-1', 'E CREDIT INVOICE', '2026-11-01', 'Bakala', '-5000.00'),
            $this->entry('r-1', 'Cash Receipt', '2026-11-20', 'Bakala', '1150.00', 'Khadim Recovery'),
            $discounted,
            $this->entry('r-3', 'Cash Receipt', '2026-11-21', 'Bakala', '700.00', 'Office Recovery'),
            $this->entry('r-4', 'Cash Receipt', '2026-12-01', 'Bakala', '900.00', 'Khadim Recovery'),
        ]);
    }

    public function test_the_commission_is_on_the_money_collected_without_vat_and_discount(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $response = $this->getJson(self::URL)->assertOk()->assertJsonPath('percent', 3)->assertJsonPath('vat_percent', 15);
        $rows = collect($response->json('salesmen'))->keyBy('salesman');

        $this->assertEqualsCanonicalizing(['Khadim', 'Noman'], $rows->keys()->all());
        $this->assertEquals(['salesman' => 'Khadim', 'sales' => 5000, 'recovery' => 1150, 'vat' => 150, 'unbilled' => 1150, 'without_vat' => 1000, 'commission' => 30, 'payable' => 30], $rows['Khadim']);
        // 1,155 less the discount of 5; the half riyal rounded off is left in.
        $this->assertEquals(['salesman' => 'Noman', 'sales' => 0, 'recovery' => 1150, 'vat' => 150, 'unbilled' => 1155, 'without_vat' => 1000, 'commission' => 30, 'payable' => 30], $rows['Noman']);

        $this->getJson(self::URL.'&salesman[]=Noman')->assertOk()->assertJsonPath('salesmen.*.salesman', ['Noman']);
    }

    public function test_the_vat_is_that_of_the_bills_paid_in_tally(): void
    {
        $withVat = function (string $guid, string $amount, string $vat): array {
            $bill = $this->entry($guid, 'E CREDIT INVOICE', '2026-10-01', 'Bakala', '-'.$amount);
            $bill['payload']['ledger_entries'][] = ['ledger_name' => 'VAT', 'amount_raw' => $vat];

            return $bill;
        };
        $receipt = $this->entry('r-9', 'Cash Receipt', '2026-11-23', 'Bakala', '1100.00', 'Noman Recovery');
        $receipt['payload']['ledger_entries'][0]['extra'] = ['billallocations' => [
            ['name' => 'B-1', 'billtype' => 'Agst Ref', 'amount' => '500.00'],
            ['name' => 'B-2', 'billtype' => 'Agst Ref', 'amount' => '485.00'],
            ['billtype' => 'On Account', 'amount' => '115.00'],
        ]];
        // A tenth of the first bill is VAT, and the second has none.
        $this->send([$withVat('b-1', '1000.00', '100.00'), $withVat('b-2', '485.00', '0.00'), $receipt]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $row = collect($this->getJson(self::URL)->assertOk()->json('salesmen'))->firstWhere('salesman', 'Noman');
        // 150 is of the receipt that names no bill, and 50 + 0 + 15 of this one.
        $this->assertEquals([2250, 215, 1270, 2035], [$row['recovery'], $row['vat'], $row['unbilled'], $row['without_vat']]);
    }

    public function test_the_amount_to_pay_keeps_its_halalas(): void
    {
        $this->send([$this->entry('r-5', 'Cash Receipt', '2026-11-22', 'Bakala', '1000.00', 'Khadim Recovery')]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $row = collect($this->getJson(self::URL)->assertOk()->json('salesmen'))->firstWhere('salesman', 'Khadim');
        $this->assertEquals([2150, 1869.57, 56.09, 56.09], [$row['recovery'], $row['without_vat'], $row['commission'], $row['payable']]);
    }

    public function test_it_is_kept_from_other_companies_and_needs_the_permission(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.recovery');
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'salesmen');

        $this->actingAsUserOf(null, 'reports.sales');
        $this->getJson(self::URL)->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $guid, string $type, string $date, string $customer, string $amount, string $other = 'Sales'): array
    {
        return [
            'guid' => $guid, 'alter_id' => crc32($guid) % 100000, 'voucher_type' => $type,
            'voucher_number' => strtoupper($guid), 'voucher_date' => $date, 'party_ledger' => $customer, 'amount_raw' => $amount,
            'payload' => [
                'is_optional' => false,
                'ledger_entries' => [
                    ['ledger_name' => $customer, 'amount_raw' => $amount],
                    ['ledger_name' => $other, 'amount_raw' => (string) -(float) $amount],
                ],
                'inventory_entries' => [],
            ],
        ];
    }
}
