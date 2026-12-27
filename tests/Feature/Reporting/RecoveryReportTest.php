<?php

namespace Tests\Feature\Reporting;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class RecoveryReportTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/recovery?from=2026-03-10&to=2026-03-11';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();

        foreach (['Cash Receipt' => 'Receipt', 'Bank Receipt' => 'Receipt', 'Journal' => 'Journal'] as $type => $parent) {
            $this->master('voucher_type', $type, $parent);
        }

        foreach ([
            'Sundry Debtors' => 'Current Assets', 'Noman Customers' => 'Sundry Debtors', 'Sabeer Customers' => 'Sundry Debtors',
            'RODINA' => 'Sabeer Customers', 'Cash Customers' => 'Sundry Debtors', 'Cash-in-Hand' => 'Current Assets',
            'Cash Recovery' => 'Cash-in-Hand', 'Bank Accounts' => 'Current Assets', 'Indirect Expenses' => 'Primary',
        ] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }

        foreach ([
            'Noman Recovery' => 'Cash Recovery', 'Sabeer Recovery' => 'Cash Recovery', 'Office Recovery' => 'Cash Recovery',
            'Counter Cash' => 'Cash-in-Hand', 'AL RAJHI BANK' => 'Bank Accounts', 'Discount' => 'Indirect Expenses',
            'Bagala One' => 'Noman Customers', 'Bagala Two' => 'Noman Customers', 'Rodina Rabigh' => 'RODINA',
            'Walk-in' => 'Cash Customers',
        ] as $ledger => $group) {
            $this->master('ledger', $ledger, $group);
        }

        $this->send([
            $this->receipt('old', 'Cash Receipt', '2026-03-09', [['Bagala One', '200.00'], ['Noman Recovery', '-200.00']]),
            $this->receipt('cash', 'Cash Receipt', '2026-03-10', [
                ['Bagala One', '100.00', '92560'], ['Bagala Two', '300.00', '92561'], ['Discount', '-10.00'], ['Noman Recovery', '-390.00'],
            ]),
            // Noman's customer, but the narration says Sabeer collected it.
            $this->receipt('bank', 'Bank Receipt', '2026-03-11', [['Bagala One', '50.00', '92609 - SABEER RECOVERY'], ['AL RAJHI BANK', '-50.00']], 'SABEER RECOVERY'),
            // No name anywhere: falls back to the customer's group, two levels up.
            $this->receipt('group', 'Bank Receipt', '2026-03-11', [['Rodina Rabigh', '70.00'], ['AL RAJHI BANK', '-70.00']]),
            $this->receipt('counter', 'Cash Receipt', '2026-03-11', [['Walk-in', '500.00'], ['Counter Cash', '-500.00']]),
            $this->receipt('unknown', 'Bank Receipt', '2026-03-11', [['Walk-in', '5.00'], ['AL RAJHI BANK', '-5.00']]),
            // None of these is recovery.
            $this->receipt('deposit', 'Bank Receipt', '2026-03-11', [['Noman Recovery', '390.00'], ['AL RAJHI BANK', '-390.00']]),
            $this->receipt('journal', 'Journal', '2026-03-11', [['Bagala One', '999.00'], ['Discount', '-999.00']]),
            [...$this->receipt('void', 'Cash Receipt', '2026-03-11', [['Bagala One', '888.00'], ['Noman Recovery', '-888.00']]), 'is_cancelled' => true],
        ]);
    }

    public function test_it_gives_each_receipt_to_the_salesman_who_collected_it(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('salesmen.*.salesman', ['Noman', 'Sabeer', 'Counter Cash', 'Not assigned'])
            ->assertJsonPath('salesmen.0.cash', 390)
            ->assertJsonPath('salesmen.0.bank', 0)
            ->assertJsonPath('salesmen.0.recovered', 390)
            ->assertJsonPath('salesmen.0.discount', 10)
            ->assertJsonPath('salesmen.0.customers', 2)
            ->assertJsonPath('salesmen.0.previous_recovered', 200)
            ->assertJsonPath('salesmen.0.change_pct', 95)
            ->assertJsonPath('salesmen.1.bank', 120)
            ->assertJsonPath('salesmen.2.is_salesman', false);
    }

    public function test_totals_count_money_received_once_and_keep_discounts_apart(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('summary.recovered', 1015)
            ->assertJsonPath('summary.cash', 890)
            ->assertJsonPath('summary.bank', 125)
            ->assertJsonPath('summary.discount', 10)
            ->assertJsonPath('summary.by_salesmen', 510)
            ->assertJsonPath('summary.by_others', 505)
            ->assertJsonPath('summary.previous_recovered', 200)
            ->assertJsonCount(2, 'daily')
            ->assertJsonPath('receipts_total', 6);
    }

    public function test_a_debit_discount_is_taken_off_and_a_credit_one_added(): void
    {
        $this->master('ledger', 'Round Off', 'Indirect Expenses');
        $this->send([
            $this->receipt('bank-1', 'Bank Receipt', '2026-04-12', [['Bagala One', '80.00'], ['Discount', '-7.00'], ['AL RAJHI BANK', '-73.00']], 'NOMAN RECOVERY'),
            $this->receipt('bank-2', 'Bank Receipt', '2026-04-12', [['Bagala One', '50.00'], ['Discount', '1.00'], ['AL RAJHI BANK', '-51.00']], 'NOMAN RECOVERY'),
            $this->receipt('bank-3', 'Bank Receipt', '2026-04-12', [['Bagala One', '20.00'], ['Round Off', '0.25'], ['AL RAJHI BANK', '-20.25']], 'NOMAN RECOVERY'),
            $this->receipt('bank-4', 'Bank Receipt', '2026-04-12', [['Bagala One', '30.50'], ['Round Off', '-0.50'], ['AL RAJHI BANK', '-30.00']], 'NOMAN RECOVERY'),
        ]);
        $this->actingAsUserOf(null, 'reports.recovery');

        // What reached the bank: 73 + 51 + 20.25 + 30.
        $this->getJson('/api/v1/reports/recovery?from=2026-04-12&to=2026-04-12')->assertOk()
            ->assertJsonPath('summary.bank', 174.25)
            ->assertJsonPath('summary.discount', 6.25)
            ->assertJsonPath('salesmen.0.recovered', 174.25)
            ->assertJsonCount(4, 'discounts');
        $this->getJson('/api/v1/reports/recovery/sales?month=2026-04')->assertOk()->assertJsonPath('salesmen.0.collected', ['cash' => 0, 'bank' => 174.25]);
        // The commission takes bank receipts as credited to the customers.
        $this->getJson('/api/v1/reports/recovery/commission?month=2026-04')->assertOk()->assertJsonPath('salesmen.0.recovery', 180.5);
    }

    public function test_choosing_a_salesman_narrows_the_whole_report_but_not_the_choices(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL.'&salesman[]=Noman')->assertOk()
            ->assertJsonPath('salesmen.*.salesman', ['Noman'])
            ->assertJsonPath('salesman_options', ['Noman', 'Sabeer', 'Counter Cash', 'Not assigned'])
            ->assertJsonPath('summary.recovered', 390)
            ->assertJsonPath('summary.previous_recovered', 200)
            ->assertJsonCount(1, 'daily')
            ->assertJsonPath('customers.*.customer', ['Bagala Two', 'Bagala One'])
            ->assertJsonPath('receipts.*.receipt_no', ['92560', '92561']);
    }

    public function test_several_salesmen_can_be_chosen_together(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL.'&salesman[]=Noman&salesman[]=Sabeer')->assertOk()
            ->assertJsonPath('salesmen.*.salesman', ['Noman', 'Sabeer'])
            ->assertJsonPath('summary.recovered', 510)
            ->assertJsonPath('receipts_total', 4);
    }

    public function test_it_filters_by_payment_mode(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL.'&mode=bank')->assertOk()
            ->assertJsonPath('summary.recovered', 125)
            ->assertJsonPath('summary.cash', 0)
            ->assertJsonPath('receipts.*.mode', ['bank', 'bank', 'bank']);

        $this->getJson(self::URL.'&mode=cheque')->assertUnprocessable();
    }

    public function test_it_searches_by_customer_or_receipt_number(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        // 100 of the 400 on the cash receipt, so a quarter of its discount of 10.
        $this->getJson(self::URL.'&search=bagala one')->assertOk()
            ->assertJsonPath('salesmen.*.salesman', ['Noman', 'Sabeer'])
            ->assertJsonPath('summary.discount', 2.5)
            ->assertJsonPath('summary.recovered', 147.5)
            ->assertJsonCount(2, 'receipts');

        $this->getJson(self::URL.'&search=92561')->assertOk()
            ->assertJsonPath('receipts.*.customer', ['Bagala Two']);
    }

    public function test_customers_show_the_account_number_kept_as_a_tally_alias(): void
    {
        foreach (['Bagala One' => ['Bagala One', 'بقالة', '1105381'], 'Bagala Two' => ['Bagala Two', '0504732268'], 'Walk-in' => ['Walk-in'], 'Rodina Rabigh' => ['Rodina Rabigh', '1105533 - RODINA']] as $name => $names) {
            TallyMaster::query()->where('entity', 'ledger')->where('name', $name)->sole()->update(['payload' => ['language_names' => $names]]);
        }
        $this->actingAsUserOf(null, 'reports.recovery');

        $accounts = collect($this->getJson(self::URL)->assertOk()->json('customers'))->pluck('account_no', 'customer');
        $this->assertSame('1105381', $accounts['Bagala One']);
        $this->assertNull($accounts['Bagala Two'], 'a mobile number is no account number');
        $this->assertNull($accounts['Walk-in']);
        $this->assertSame('1105533', $accounts['Rodina Rabigh']);

        $this->getJson(self::URL.'&receipt_sort=account&direction=desc')->assertOk()
            ->assertJsonPath('receipts.*.account_no', ['1105533', '1105381', '1105381', null, null, null]);
        $this->getJson(self::URL.'&search=1105381')->assertOk()->assertJsonCount(2, 'receipts')->assertJsonPath('receipts.0.customer', 'Bagala One');
        $this->getJson(str_replace('recovery?', 'recovery/outstanding?', self::URL).'&search=1105381')->assertOk()
            ->assertJsonCount(1, 'customers')->assertJsonPath('customers.0.account_no', '1105381');
    }

    public function test_receipts_are_sorted_by_any_column_with_empty_ones_last(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery');

        $amounts = $this->getJson(self::URL.'&receipt_sort=amount&direction=asc')->assertOk()->json('receipts.*.amount');
        $this->assertEquals([5, 50, 70, 100, 300, 500], $amounts);
        $this->getJson(self::URL.'&receipt_sort=receipt&direction=asc')->assertJsonPath('receipts.*.receipt_no', ['92560', '92561', '92609', null, null, null]);
        $this->getJson(self::URL.'&receipt_sort=receipt&direction=desc')->assertJsonPath('receipts.*.receipt_no', ['92609', '92561', '92560', null, null, null]);
        $this->getJson(self::URL.'&receipt_sort=payload')->assertUnprocessable();
    }

    public function test_one_customer_is_matched_by_exact_name(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL.'&customer=Bagala One&salesman[]=Noman')->assertOk()
            ->assertJsonPath('receipts.*.receipt_no', ['92560'])
            ->assertJsonPath('summary.recovered', 97.5);
        $this->getJson(self::URL.'&customer=Bagala')->assertOk()->assertJsonCount(0, 'receipts');
    }

    public function test_it_lists_the_vouchers_that_gave_a_discount(): void
    {
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(1, 'discounts')
            ->assertJsonPath('discounts.0.customers', ['Bagala One', 'Bagala Two'])
            ->assertJsonPath('discounts.0.ledgers', ['Discount'])
            ->assertJsonPath('discounts.0.credited', 400)
            ->assertJsonPath('discounts.0.discount', 10)
            ->assertJsonPath('discounts.0.received', 390);
    }

    public function test_outstanding_is_opening_plus_added_less_cleared_by_the_customers_salesman(): void
    {
        TallyMaster::query()->where('entity', 'ledger')->where('name', 'Bagala One')->update(['opening_balance' => '-1500.00']);
        TallyMaster::query()->where('entity', 'ledger')->where('name', 'Walk-in')->update(['opening_balance' => '-600.00']);
        $this->send([
            $this->receipt('bill', 'Journal', '2026-03-10', [['Bagala Two', '-1000.00'], ['Discount', '1000.00']]),
            $this->receipt('later', 'Cash Receipt', '2026-03-12', [['Bagala Two', '600.00'], ['Noman Recovery', '-600.00']]),
        ]);
        $this->actingAsUserOf(null, 'reports.recovery', 'sales.view');

        // Bagala One: 1500 less 200 before the period, then 100, 50 (collected by Sabeer) and a 999 journal.
        $response = $this->getJson(str_replace('recovery?', 'recovery/outstanding?', self::URL))->assertOk()
            ->assertJsonPath('customers.0', [
                'customer' => 'Bagala Two', 'salesman' => 'Noman', 'is_salesman' => true, 'opening' => 0, 'added' => 1000,
                'cleared' => 300, 'outstanding' => 700, 'last_receipt' => '2026-03-10',
                'account_no' => null,
            ])
            ->assertJsonPath('customers.1.customer', 'Bagala One')
            ->assertJsonPath('customers.1.opening', 1300)
            ->assertJsonPath('customers.1.cleared', 1149)
            ->assertJsonPath('customers.1.outstanding', 151)
            ->assertJsonPath('customers.1.last_receipt', '2026-03-11')
            ->assertJsonPath('salesmen.0.salesman', 'Noman')
            ->assertJsonPath('salesmen.0.customers', 2)
            ->assertJsonPath('salesmen.0.outstanding', 851)
            ->assertJsonPath('salesmen.0.cleared_pct', 63);
        $this->assertContains('Counter Cash', $response->json('salesman_options'));

        $this->getJson(str_replace('recovery?', 'recovery/outstanding?', self::URL).'&salesman[]=Counter Cash')->assertOk()
            ->assertJsonPath('summary.outstanding', 95)
            ->assertJsonPath('salesmen.0.is_salesman', false);
    }

    public function test_outstanding_is_kept_from_other_companies_and_needs_the_permission(): void
    {
        $url = str_replace('recovery?', 'recovery/outstanding?', self::URL);

        $this->actingAsUserOf($this->uae, 'reports.recovery', 'sales.view');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'customers')->assertJsonPath('summary.outstanding', 0);

        $this->actingAsUserOf(null, 'reports.sales', 'sales.view');
        $this->getJson($url)->assertForbidden();
    }

    public function test_users_of_another_company_see_an_empty_report(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.recovery', 'sales.view');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('period', null)
            ->assertJsonPath('summary.recovered', 0)
            ->assertJsonCount(0, 'salesmen');
    }

    public function test_it_needs_the_report_permission(): void
    {
        $this->actingAsUserOf(null, 'reports.sales', 'sales.view');

        $this->getJson(self::URL)->assertForbidden();
    }

    /**
     * @param  list<array{0: string, 1: string, 2?: string}>  $entries  Ledger, Tally's amount (a debit is negative), line narration
     * @return array<string, mixed>
     */
    private function receipt(string $guid, string $type, string $date, array $entries, ?string $narration = null): array
    {
        return [
            'guid' => $guid, 'alter_id' => crc32($guid) % 100000, 'voucher_type' => $type, 'voucher_number' => strtoupper($guid),
            'voucher_date' => $date, 'party_ledger' => $entries[0][0], 'amount_raw' => $entries[0][1],
            'payload' => [
                'is_optional' => false,
                'narration' => $narration,
                'ledger_entries' => array_map(fn (array $entry): array => [
                    'ledger_name' => $entry[0], 'amount_raw' => $entry[1], 'extra' => ['narration' => $entry[2] ?? null],
                ], $entries),
                'inventory_entries' => [],
            ],
        ];
    }
}
