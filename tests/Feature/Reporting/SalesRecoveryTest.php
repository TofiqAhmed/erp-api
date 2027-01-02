<?php

namespace Tests\Feature\Reporting;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class SalesRecoveryTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/recovery/sales';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->master('voucher_type', 'Cash Receipt', 'Receipt');

        foreach (['Sundry Debtors' => 'Current Assets', 'Khadim Customers' => 'Sundry Debtors', 'Noman Customers' => 'Sundry Debtors', 'Market Customers' => 'Sundry Debtors', 'Cash Recovery' => 'Cash-in-Hand'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }
        foreach (['Khadim Recovery' => 'Cash Recovery', 'Noman Recovery' => 'Cash Recovery', 'Shop N' => 'Noman Customers', 'Stall' => 'Market Customers'] as $ledger => $group) {
            $this->master('ledger', $ledger, $group);
        }
        $this->master('ledger', 'Bakala', 'Khadim Customers', ['language_names' => ['Bakala', '1104260']]);

        $this->send([
            $this->entry('jan', 'E CREDIT INVOICE', '2026-01-05', 'Bakala', '-10.00'),
            $this->entry('oct', 'E CREDIT INVOICE', '2026-10-31', 'Bakala', '-300.00'),
            $this->entry('s-1', 'E CREDIT INVOICE', '2026-11-01', 'Bakala', '-1000.00'),
            $this->entry('s-2', 'E CASH SALES RETURN', '2026-11-30', 'Bakala', '100.00'),
            // Paid by Khadim's customer, yet the recovery of Noman, who collected it.
            $this->entry('r-1', 'Cash Receipt', '2026-11-20', 'Bakala', '400.00', 'Noman Recovery'),
            // Neither a bill nor a receipt.
            $this->entry('j-1', 'Journal', '2026-11-21', 'Bakala', '-55.00'),
            $this->entry('s-3', 'E CREDIT INVOICE', '2026-11-02', 'Shop N', '-2000.00'),
            $this->entry('s-4', 'E CREDIT INVOICE', '2026-11-02', 'Stall', '-7000.00'),
        ]);
    }

    public function test_it_sets_a_month_beside_last_year_and_the_three_months_before(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $response = $this->getJson(self::URL.'?month=2026-11')->assertOk()
            ->assertJsonPath('books_from', '2026-01-05')
            ->assertJsonPath('months.*.month', ['2025-11', '2026-11', '2026-10', '2026-09', '2026-08'])
            ->assertJsonPath('months.*.source', [null, 'tally', 'tally', 'tally', 'tally'])
            ->assertJsonPath('salesmen.*.salesman', ['Noman', 'Khadim'])
            ->assertJsonPath('salesman_options', ['Khadim', 'Noman']);

        $this->assertEquals([
            '2025-11' => null,
            '2026-11' => ['sales' => 900, 'returns' => 100, 'recovery' => 0],
            '2026-10' => ['sales' => 300, 'returns' => 0, 'recovery' => 0],
            '2026-09' => null,
            '2026-08' => null,
        ], $response->json('salesmen.1.months'));
        $this->assertEquals(['sales' => 2000, 'returns' => 0, 'recovery' => 400], $response->json('salesmen.0.months.2026-11'));

        $this->getJson(self::URL.'?month=2026-11&salesman[]=Khadim')->assertOk()->assertJsonPath('salesmen.*.salesman', ['Khadim']);
    }

    public function test_it_tells_the_cash_and_bank_money_each_salesman_collected(): void
    {
        $this->master('ledger_group', 'Bank Accounts', 'Current Assets');
        $this->master('ledger', 'Rajhi Bank', 'Bank Accounts');
        $this->send([
            // To the bank, for the salesman whose customer paid.
            $this->entry('r-2', 'Cash Receipt', '2026-11-22', 'Bakala', '60.00', 'Rajhi Bank'),
            $this->entry('r-3', 'Cash Receipt', '2026-12-01', 'Bakala', '999.00', 'Khadim Recovery'),
        ]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $rows = collect($this->getJson(self::URL.'?month=2026-11')->assertOk()->json('salesmen'))->keyBy('salesman');
        $this->assertEquals(['cash' => 0, 'bank' => 60], $rows['Khadim']['collected']);
        $this->assertEquals(['cash' => 400, 'bank' => 0], $rows['Noman']['collected']);
        // The months' recovery is the same money.
        $this->assertEquals(60, $rows['Khadim']['months']['2026-11']['recovery']);
        $this->assertEquals(400, $rows['Noman']['months']['2026-11']['recovery']);
    }

    public function test_the_months_before_a_long_month_are_not_skipped(): void
    {
        $this->travelTo('2026-12-31');
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $this->getJson(self::URL.'?month=2026-05')->assertOk()
            ->assertJsonPath('months.*.month', ['2025-05', '2026-05', '2026-04', '2026-03', '2026-02']);
    }

    public function test_it_lists_the_customers_behind_a_salesmans_month_and_who_collected(): void
    {
        $this->send([
            $this->entry('r-4', 'Cash Receipt', '2026-11-25', 'Bakala', '50.00', 'Khadim Recovery'),
            $this->entry('r-5', 'Cash Receipt', '2026-12-02', 'Bakala', '70.00', 'Khadim Recovery'),
        ]);
        $this->actingAsUserOf($this->ksa, 'reports.recovery');

        $rows = $this->getJson(self::URL.'/customers?month=2026-11&salesman=Khadim')->assertOk()->json('customers');
        $this->assertEquals([['customer' => 'Bakala', 'salesman' => 'Khadim', 'sales' => 1000, 'returns' => 100, 'net_sales' => 900, 'recovery' => 450, 'account_no' => '1104260', 'collectors' => [['name' => 'Noman', 'amount' => 400], ['name' => 'Khadim', 'amount' => 50]]]], $rows);
    }

    public function test_it_is_kept_from_other_companies_and_needs_the_permission(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.recovery');
        $this->getJson(self::URL.'?month=2026-11')->assertOk()->assertJsonCount(0, 'salesmen')->assertJsonCount(0, 'months');
        $this->getJson(self::URL.'/customers?month=2026-11&salesman=Khadim')->assertOk()->assertJsonCount(0, 'customers');

        $this->actingAsUserOf(null, 'reports.sales');
        $this->getJson(self::URL.'?month=2026-11')->assertForbidden();
        $this->getJson(self::URL.'/customers?month=2026-11&salesman=Khadim')->assertForbidden();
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
