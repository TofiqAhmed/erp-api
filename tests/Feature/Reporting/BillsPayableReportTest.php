<?php

namespace Tests\Feature\Reporting;

use App\Modules\Procurement\Models\Supplier;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyPayables;
use App\Modules\TallySync\Services\TallySupplierSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class BillsPayableReportTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/bills-payable?as_of=2026-11-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->travelTo('2026-12-23 09:00:00');

        $this->master('ledger_group', 'Local Suppliers', 'Sundry Creditors');
        $this->master('ledger_group', 'Overseas Suppliers', 'Sundry Creditors');
        $this->ledger('JKG Overseas', 'Overseas Suppliers', '183621.96', [
            'name' => ['JKG/OLD'], 'billdate' => ['20251007'], 'billcreditperiod' => ['60 Days'], 'openingbalance' => ['100000.00'],
        ]);
        $this->ledger('Spring Valley', 'Overseas Suppliers', '0');
        $this->ledger('Fazco Trading', 'Local Suppliers', '0', credit: '30 Days');
        app(TallySupplierSyncService::class)->sync(self::COMPANY, true);

        $this->send([
            // Sent before the bill it pays, as an edited voucher can be, and at another
            // rate than the bill's: the dollars in the narration count.
            $this->entry('pay', 'Bank Payment', '2026-10-22', 'JKG Overseas', '-217953.13', [['JKG/2626', 'Agst Ref', '-217953.13', '90 Days']], [], 'USD 57812.50 PAYMENT - JKG'),
            $this->entry('jkg', 'Import', '2026-04-18', 'JKG Overseas', '433593.75', [['JKG/2626', 'New Ref', '433593.75', '90 Days']], [
                'effectivedate' => '20260326', 'udf:vchfcamount' => "\$115625.000 @ \u{20C1} 1/\$ = \u{20C1} 115625.00",
            ]),
            // A bill Tally's opening list left out: 83,621.96 of the opening balance, now partly paid.
            $this->entry('old', 'Bank Payment', '2026-02-01', 'JKG Overseas', '-80000.00', [['JKG/2537', 'Agst Ref', '-80000.00', '90 Days']]),
            $this->entry('spring', 'Import', '2026-10-10', 'Spring Valley', '67080.21', [['6120A', 'New Ref', '67080.21', '31-Dec-26']], [
                'effectivedate' => '20261010', 'udf:vchfcamount' => "\u{20C3}65705.0000 @ \u{20C1} 1.021/\u{20C3} = \u{20C1} 67084.80",
            ]),
            $this->entry('ahead', 'Bank Payment', '2026-10-11', 'Spring Valley', '-5000.00', [['PI-9', 'New Ref', '-5000.00', null]]),
            $this->entry('fazco', 'Credit Purchase', '2026-10-05', 'Fazco Trading', '900.00', [['F-1', 'New Ref', '600.00', null], ['F-2', 'New Ref', '300.00', null]]),
            $this->entry('settled', 'Bank Payment', '2026-10-20', 'Fazco Trading', '-300.00', [['f-2', 'Agst Ref', '-300.00', null]]),
            $this->entry('order', 'Purchase Order', '2026-10-06', 'Fazco Trading', '7000.00', [['PO-1', 'New Ref', '7000.00', null]]),
            $this->entry('later', 'Bank Payment', '2026-11-08', 'JKG Overseas', '-215640.62', [['JKG/2626', 'Agst Ref', '-215640.62', '90 Days']], [], 'USD 57812.50 PAYMENT'),
            [...$this->entry('void', 'Credit Purchase', '2026-10-05', 'Fazco Trading', '999.00', [['F-3', 'New Ref', '999.00', null]]), 'is_cancelled' => true],
        ]);
    }

    public function test_it_lists_each_open_bill_with_its_due_date_and_what_is_left(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.bills-payable');
        $bills = collect($this->getJson(self::URL)->assertOk()->json('bills'));

        $this->assertSame(['JKG/OLD', 'JKG/2626', 'F-1', '6120A', null], $bills->pluck('reference')->all(), 'the soonest due first, what has no date last');
        $this->assertSame(['2025-12-06', '2026-06-24', '2026-11-04', '2026-12-31', null], $bills->pluck('due_date')->all());

        $jkg = $bills->firstWhere('reference', 'JKG/2626');
        $this->assertSame('2026-03-26', $jkg['date'], 'the effective date, not the day it was entered');
        $this->assertEquals([433593.75, 217953.13, 215640.62], [$jkg['amount'], $jkg['paid'], $jkg['pending']]);
        $this->assertEquals(['USD', 115625, 57812.5], [$jkg['currency'], $jkg['foreign_amount'], $jkg['foreign_pending']]);
        $this->assertSame(130, $jkg['days_overdue']);
        $this->assertSame(['Import', 'Bank Payment'], array_column($jkg['lines'], 'type'), 'in the order they happened');

        $spring = $bills->firstWhere('reference', '6120A');
        $this->assertEquals(['AED', 65705, -60], [$spring['currency'], $spring['foreign_pending'], $spring['days_overdue']]);
        $this->assertEquals(3621.96, $bills->last()['pending'], 'the opening balance no bill explains, less what was paid of it');
    }

    public function test_the_summary_adds_up_to_the_ledger_balances(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.bills-payable');
        $response = $this->getJson('/api/v1/reports/bills-payable')->assertOk()
            ->assertJsonPath('as_of', '2026-12-23')
            ->assertJsonPath('summary.advances', 5000)
            ->assertJsonPath('advances.0.reference', 'PI-9');

        $balances = app(TallyPayables::class)->balances(self::COMPANY, Supplier::query()->pluck('tally_guid')->all());
        $this->assertEqualsWithDelta(array_sum($balances), $response->json('summary.balance'), 0.001);
        $this->assertEqualsWithDelta($response->json('summary.pending') - 5000, $response->json('summary.balance'), 0.001);

        $this->getJson(self::URL)
            ->assertJsonPath('summary.due.overdue', ['bills' => 2, 'pending' => 315640.62])
            ->assertJsonPath('summary.due.week', ['bills' => 1, 'pending' => 600])
            ->assertJsonPath('summary.due.later.bills', 1);
    }

    public function test_the_filters_narrow_the_bills(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.bills-payable');

        foreach ([
            '&supplier[]=Spring Valley&supplier[]=Fazco Trading' => ['F-1', '6120A'],
            '&group=local' => ['F-1'],
            '&currency=AED' => ['6120A'],
            '&currency=SAR' => ['JKG/OLD', 'F-1', null],
            '&search=2626' => ['JKG/2626'],
            '&search=spring' => ['6120A'],
            '&due=overdue' => ['JKG/OLD', 'JKG/2626'],
            '&due=week' => ['F-1'],
            '&due_from=2026-06-01&due_to=2026-11-04' => ['JKG/2626', 'F-1'],
        ] as $filter => $expected) {
            $response = $this->getJson(self::URL.$filter)->assertOk();
            $this->assertSame($expected, array_column($response->json('bills'), 'reference'), $filter);
            $this->assertCount(3, $response->json('supplier_options'));
        }

        $this->getJson(self::URL.'&due=overdue')->assertJsonPath('summary.bills', 5);
        $this->getJson(self::URL.'&due=never')->assertUnprocessable();
    }

    public function test_users_of_another_company_see_an_empty_report(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.bills-payable');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(0, 'bills')
            ->assertJsonCount(0, 'supplier_options')
            ->assertJsonPath('summary.pending', 0);
    }

    /**
     * @param  array<string, list<string>>|null  $bills
     */
    private function ledger(string $name, string $group, string $opening, ?array $bills = null, ?string $credit = null): void
    {
        $this->master('ledger', $name, $group, array_filter(['billallocations' => $bills, 'billcreditperiod' => $credit]));
        TallyMaster::query()->where('entity', 'ledger')->where('name', $name)->update(['opening_balance' => $opening]);
    }

    /**
     * A voucher against one supplier. One bill arrives as an object and
     * several as a list, as the agent sends them.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: string|null}>  $bills  Reference, type, amount, credit period
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function entry(string $guid, string $type, string $date, string $supplier, string $amount, array $bills, array $details = [], ?string $narration = null): array
    {
        $allocations = array_map(fn (array $bill): array => array_filter([
            'name' => $bill[0], 'billtype' => $bill[1], 'amount' => $bill[2], 'billcreditperiod' => $bill[3],
        ]), $bills);

        return [
            'guid' => $guid, 'alter_id' => crc32($guid) % 100000, 'voucher_type' => $type, 'voucher_number' => strtoupper($guid),
            'voucher_date' => $date, 'party_ledger' => $supplier, 'amount_raw' => $amount,
            'payload' => [
                'is_optional' => false,
                'details' => $details,
                'ledger_entries' => [
                    ['ledger_name' => $supplier, 'amount_raw' => $amount, 'extra' => [
                        'narration' => $narration, 'billallocations' => count($allocations) === 1 ? $allocations[0] : $allocations,
                    ]],
                    ['ledger_name' => 'Other side', 'amount_raw' => str_starts_with($amount, '-') ? substr($amount, 1) : "-$amount"],
                ],
                'inventory_entries' => [],
            ],
        ];
    }
}
