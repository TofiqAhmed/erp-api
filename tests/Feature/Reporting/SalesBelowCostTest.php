<?php

namespace Tests\Feature\Reporting;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class SalesBelowCostTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/sales/below-cost?from=2026-11-01&to=2026-11-30';

    private const BOTH = ['reports.sales', 'reports.below-cost'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        foreach (['Sundry Debtors' => 'Current Assets', 'Zakir Customers' => 'Sundry Debtors', 'Cash Recovery' => 'Cash-in-Hand'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }
        $this->master('ledger', 'Zakir Recovery', 'Cash Recovery');
        $this->master('ledger', 'Shop Z', 'Zakir Customers');
        // 10 bags at 50 to begin with.
        $this->item(self::RICE, 'FIFO Perpetual');
        $this->item(self::SAGO, 'Avg. Cost');
    }

    public function test_it_lists_what_was_sold_for_less_than_that_stock_had_cost(): void
    {
        $this->send([
            $this->voucher('p-1', 'Credit Purchase', '2026-10-01', '800.00', [[self::RICE, '10.00 Bag', true, '800.00']]),
            $this->bill('s-0', '2026-10-20', 'Shop Z', self::RICE, '8.00 Bag', '480.00'),
            // The last 2 at 50, then 2 at 80: 65 a bag.
            $this->bill('s-1', '2026-11-05', 'Shop Z', self::RICE, '4.00 Bag', '240.00'),
            $this->bill('s-2', '2026-11-06', '!Cash', self::RICE, '1.00 Bag', '80.00'),
            $this->bill('s-3', '2026-11-07', '!Cash', self::RICE, '2.00 Bag', '2.00'),
            // Bought afterwards: no cost of the sales before it.
            $this->voucher('p-2', 'Credit Purchase', '2026-11-20', '9000.00', [[self::RICE, '10.00 Bag', true, '9000.00']]),
            $this->bill('s-4', '2026-12-01', 'Shop Z', self::RICE, '1.00 Bag', '1.00'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::BOTH);

        $lines = $this->lines();
        $this->assertSame(['S-3', 'S-1'], $lines->pluck('number')->all());
        $this->assertEquals(
            ['price' => 60, 'cost' => 65, 'last_cost' => 80, 'qty' => 4, 'loss' => 20, 'salesman' => 'Zakir', 'written_by' => 'SADEK'],
            collect($lines[1])->only('price', 'cost', 'last_cost', 'qty', 'loss', 'salesman', 'written_by')->all(),
        );
        $this->assertEquals([1, 80, 158, null], [$lines[0]['price'], $lines[0]['cost'], $lines[0]['loss'], $lines[0]['salesman']]);

        $this->assertSame(['S-1'], $this->lines('&salesman[]=Zakir')->pluck('number')->all());
    }

    public function test_bags_given_free_with_the_paid_ones_are_a_discount_on_them(): void
    {
        // 55 and 75 a bag paid, one more at SAR 1: 46 and 50.33 a bag over all.
        $this->send([
            $this->bill('s-1', '2026-11-05', '!Cash', self::RICE, '5.00 Bag', '275.00', free: '1.00 Bag'),
            $this->bill('s-2', '2026-11-05', '!Cash', self::RICE, '2.00 Bag', '150.00', free: '1.00 Bag'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::BOTH);

        $lines = $this->lines();
        $this->assertSame(['S-1'], $lines->pluck('number')->all());
        $this->assertEquals([6, 46, 50, 24], [$lines[0]['qty'], $lines[0]['price'], $lines[0]['cost'], $lines[0]['loss']]);
    }

    public function test_an_item_at_average_cost_goes_at_its_average_up_to_the_day(): void
    {
        $this->send([
            $this->voucher('p-1', 'Credit Purchase', '2026-11-02', '700.00', [[self::SAGO, '10.00 Bag', true, '700.00']]),
            // (500 + 700) / 20 = 60.
            $this->bill('s-1', '2026-11-03', '!Cash', self::SAGO, '1.00 Bag', '59.00'),
            $this->bill('s-2', '2026-11-03', '!Cash', self::SAGO, '1.00 Bag', '60.00'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::BOTH);

        $lines = $this->lines();
        $this->assertSame(['S-1'], $lines->pluck('number')->all());
        $this->assertEquals([60, 70], [$lines[0]['cost'], $lines[0]['last_cost']]);
    }

    public function test_goods_sent_back_to_the_supplier_are_no_cost_of_a_sale(): void
    {
        $this->master('voucher_type', 'Purchase Return', 'Debit Note');
        $this->send([
            $this->voucher('p-1', 'Credit Purchase', '2026-11-02', '9000.00', [[self::RICE, '10.00 Bag', true, '9000.00']]),
            $this->voucher('d-1', 'Purchase Return', '2026-11-03', '9000.00', [[self::RICE, '10.00 Bag', false, '9000.00']]),
            $this->bill('s-1', '2026-11-04', '!Cash', self::RICE, '10.00 Bag', '490.00'),
        ]);
        $this->actingAsUserOf($this->ksa, ...self::BOTH);

        $this->assertEquals([50], $this->lines()->pluck('cost')->all());
    }

    public function test_sales_of_an_item_without_a_cost_are_counted_apart(): void
    {
        TallyMaster::query()->where('name', self::RICE)->update(['payload' => json_encode(['costingmethod' => 'FIFO Perpetual'])]);
        $this->send([$this->bill('s-1', '2026-11-04', '!Cash', self::RICE, '1.00 Bag', '1.00')]);
        $this->actingAsUserOf($this->ksa, ...self::BOTH);

        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'lines')->assertJsonPath('without_cost', 1);
    }

    public function test_it_needs_both_permissions_and_is_kept_from_other_companies(): void
    {
        $this->send([$this->bill('s-1', '2026-11-04', '!Cash', self::RICE, '1.00 Bag', '1.00')]);
        $this->actingAsUserOf($this->uae, ...self::BOTH);
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'lines');

        foreach (self::BOTH as $one) {
            $this->actingAsUserOf($this->ksa, $one);
            $this->getJson(self::URL)->assertForbidden();
        }
    }

    /** @return Collection<int, array<string, mixed>> */
    private function lines(string $filters = ''): Collection
    {
        return collect($this->getJson(self::URL.$filters)->assertOk()->json('lines'));
    }

    private function item(string $name, string $method): void
    {
        $item = TallyMaster::query()->where('name', $name)->firstOrFail();
        $item->update(['payload' => [...$item->payload, 'costingmethod' => $method, 'openingbalance' => '10.00 Bag', 'openingvalue' => '-500.00']]);
    }

    /** @return array<string, mixed> */
    private function bill(string $guid, string $date, string $ledger, string $item, string $qty, string $amount, ?string $free = null): array
    {
        $lines = [[$item, $qty, false, $amount], ...($free === null ? [] : [[$item, $free, false, '1.00']])];

        return [...$this->voucher($guid, 'E CREDIT INVOICE', $date, $amount, $lines, ['entered_by' => 'SADEK', 'ledger_entries' => [['ledger_name' => $ledger]]]), 'party_ledger' => $ledger];
    }
}
