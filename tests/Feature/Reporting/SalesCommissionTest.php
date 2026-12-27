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
        $this->assertEquals(['salesman' => 'Khadim', 'sales' => 5000, 'sold' => [['customers_of' => 'Khadim', 'from' => '2026-11-01', 'to' => '2026-11-30', 'sales' => 5000]], 'recovery' => 1150, 'vat' => 150, 'without_vat' => 1000, 'commission' => 30, 'payable' => 30], $rows['Khadim']);
        // 1,155 less the discount of 5; the half riyal rounded off is left in.
        $this->assertEquals(['salesman' => 'Noman', 'sales' => 0, 'sold' => [], 'recovery' => 1150, 'vat' => 150, 'without_vat' => 1000, 'commission' => 30, 'payable' => 30], $rows['Noman']);

        $this->getJson(self::URL.'&salesman[]=Noman')->assertOk()->assertJsonPath('salesmen.*.salesman', ['Noman']);
    }

    public function test_the_sales_of_covered_days_go_to_the_one_who_covered(): void
    {
        $this->send([
            $this->entry('s-2', 'E CREDIT INVOICE', '2026-11-17', 'Bakala', '-300.00'),
            $this->entry('s-3', 'E CREDIT INVOICE', '2026-11-18', 'Bakala', '-20.00'),
        ]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');
        $cover = ['salesman' => 'Khadim', 'covered_by' => 'Noman', 'from_date' => '2026-10-20', 'to_date' => '2026-11-17'];
        $id = $this->postJson('/api/v1/reports/recovery/covers', $cover)->assertCreated()->json('id');

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('covers', [['id' => $id, ...$cover]])
            ->assertJsonPath('salesman_options', ['Khadim', 'Noman']);
        $rows = collect($response->json('salesmen'))->keyBy('salesman');
        $this->assertEquals([['customers_of' => 'Khadim', 'from' => '2026-11-18', 'to' => '2026-11-30', 'sales' => 20]], $rows['Khadim']['sold']);
        $this->assertEquals([['customers_of' => 'Khadim', 'from' => '2026-11-01', 'to' => '2026-11-17', 'sales' => 5300]], $rows['Noman']['sold']);
        // The commission stays with whoever collected.
        $this->assertEquals([20, 30, 5300, 30], [$rows['Khadim']['sales'], $rows['Khadim']['commission'], $rows['Noman']['sales'], $rows['Noman']['commission']]);

        $customers = '/api/v1/reports/recovery/sales/customers?month=2026-11&salesman=Khadim&from=2026-11-01&to=2026-11-17';
        $this->assertEquals(5300, $this->getJson($customers)->assertOk()->json('customers.0.net_sales'));

        $this->deleteJson("/api/v1/reports/recovery/covers/$id")->assertNoContent();
        $this->assertEquals(5320, collect($this->getJson(self::URL)->json('salesmen'))->firstWhere('salesman', 'Khadim')['sales']);
    }

    public function test_a_cover_needs_two_salesmen_and_days_nobody_else_covers(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.recovery');
        $url = '/api/v1/reports/recovery/covers';
        $cover = ['salesman' => 'Khadim', 'covered_by' => 'Noman', 'from_date' => '2026-11-01', 'to_date' => '2026-11-17'];

        $this->postJson($url, [...$cover, 'covered_by' => 'Khadim'])->assertJsonValidationErrors('covered_by');
        $this->postJson($url, [...$cover, 'covered_by' => 'Office'])->assertJsonValidationErrors('covered_by');
        $this->postJson($url, [...$cover, 'to_date' => '2026-10-31'])->assertJsonValidationErrors('to_date');
        $id = $this->postJson($url, $cover)->assertCreated()->json('id');
        $this->postJson($url, [...$cover, 'from_date' => '2026-11-17', 'to_date' => '2026-11-20'])->assertJsonValidationErrors('from_date');
        $this->postJson($url, [...$cover, 'from_date' => '2026-11-18', 'to_date' => '2026-11-20'])->assertCreated();

        $this->actingAsUserOf($this->uae, 'reports.recovery');
        $this->postJson($url, $cover)->assertForbidden();
        $this->deleteJson("$url/$id")->assertForbidden();
        $this->actingAsUserOf(null, 'reports.sales');
        $this->deleteJson("$url/$id")->assertForbidden();
    }

    public function test_the_amount_to_pay_is_rounded_to_whole_riyals(): void
    {
        $this->send([$this->entry('r-5', 'Cash Receipt', '2026-11-22', 'Bakala', '1000.00', 'Khadim Recovery')]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $row = collect($this->getJson(self::URL)->assertOk()->json('salesmen'))->firstWhere('salesman', 'Khadim');
        $this->assertEquals([2150, 1869.57, 56.09, 56], [$row['recovery'], $row['without_vat'], $row['commission'], $row['payable']]);
    }

    public function test_months_up_to_june_2026_are_paid_two_percent(): void
    {
        $this->send([
            $this->entry('r-6', 'Cash Receipt', '2026-06-30', 'Bakala', '1150.00', 'Khadim Recovery'),
            $this->entry('r-7', 'Cash Receipt', '2026-07-01', 'Bakala', '1150.00', 'Khadim Recovery'),
        ]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        foreach (['2026-06' => [2, 20], '2026-07' => [3, 30]] as $month => [$percent, $commission]) {
            $this->getJson("/api/v1/reports/recovery/commission?month=$month")->assertOk()
                ->assertJsonPath('percent', $percent)
                ->assertJsonPath('salesmen.0.without_vat', 1000)
                ->assertJsonPath('salesmen.0.payable', $commission);
        }

        $this->getJson('/api/v1/reports/recovery/commission?month=2025-12')->assertOk()->assertJsonPath('percent', 2);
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
