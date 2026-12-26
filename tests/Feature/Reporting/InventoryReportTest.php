<?php

namespace Tests\Feature\Reporting;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class InventoryReportTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/inventory';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();

        // 100 bags opened at 900, so with 40 bought for 500 each bag cost 10.
        $rice = TallyMaster::query()->where('name', self::RICE)->firstOrFail();
        $rice->update(['payload' => [...$rice->payload, 'openingvalue' => '-900.00']]);

        $day = fn (int $daysAgo): string => today()->subDays($daysAgo)->toDateString();

        $this->send([
            $this->voucher('inv-old', 'E CASH INVOICE', $day(40), '115.00', [[self::RICE, '10.00 Bag', false]]),
            $this->voucher('inv-1', 'E CASH INVOICE', $day(5), '345.00', [[self::RICE, '30.00 Bag', false]]),
            $this->voucher('pur-1', 'Credit Purchase', $day(3), '500.00', [[self::RICE, '40.00 Bag', true, '500.00']]),
            $this->voucher('inv-2', 'E CREDIT INVOICE', $day(2), '690.00', [[self::SAGO, '60.00 Bag', false]]),
        ]);
    }

    public function test_it_reports_stock_health_sales_speed_and_value_at_average_cost(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.inventory', 'inventory.view');

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('summary.products.total', 2)
            ->assertJsonPath('summary.products.ok', 1)
            ->assertJsonPath('summary.products.negative', 1)
            ->assertJsonPath('summary.stock_value_sar', 1000)
            ->assertJsonPath('summary.purchases', ['vouchers' => 1, 'previous' => 0])
            ->assertJsonPath('summary.sales', ['value' => 200, 'previous' => 100, 'change_pct' => 100])
            // Worst first: the oversold item leads.
            ->assertJsonPath('products.0.product.part_no', '101004')
            ->assertJsonPath('products.0.status', 'NEGATIVE')
            ->assertJsonPath('products.0.on_hand', -10);

        $rice = $response->json('products.1');
        $this->assertEquals(['status' => 'OK', 'on_hand' => 100, 'unit_cost_sar' => 10, 'stock_value_sar' => 1000, 'sold_recently' => 30, 'days_left' => 100],
            collect($rice)->only(['status', 'on_hand', 'unit_cost_sar', 'stock_value_sar', 'sold_recently', 'days_left'])->all());
    }

    public function test_a_fifo_item_is_valued_at_its_last_purchases_with_their_landed_cost(): void
    {
        $rice = TallyMaster::query()->where('name', self::RICE)->firstOrFail();
        $rice->update(['payload' => [...$rice->payload, 'costingmethod' => 'FIFO Perpetual']]);

        // 20 rice bags for 300 and 10 of sago for 100, with 80 of customs shared 60 / 20 by value.
        $this->send([$this->voucher('pur-2', 'Credit Purchase', today()->subDay()->toDateString(), '400.00', [
            [self::RICE, '20.00 Bag', true, '-300.00'],
            [self::SAGO, '10.00 Bag', true, '-100.00'],
        ], ['ledger_entries' => [2 => ['ledger_name' => 'Customs', 'amount_raw' => '-80.00', 'extra' => ['addlalloctype' => 'Appropriate by Value']]]])]);
        $this->actingAsUserOf($this->ksa, 'reports.inventory');

        $row = collect($this->getJson(self::URL)->assertOk()->json('products'))->firstWhere('product.part_no', '101003');

        // 120 left: the last 20 at 360, 40 at 500, and 60 of the opening 100 at 9 each.
        $this->assertEquals([120, 1400, 11.6667], [$row['on_hand'], $row['stock_value_sar'], $row['unit_cost_sar']]);
    }

    public function test_a_period_moves_the_sales_and_shows_the_stock_as_it_stood_at_its_end(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.inventory');
        $day = fn (int $daysAgo): string => today()->subDays($daysAgo)->toDateString();
        $rice = fn (string $query): array => collect($this->getJson(self::URL.$query)->assertOk()->json('products'))->firstWhere('product.part_no', '101003');

        // Up to four days ago: 40 of the 100 sold, the purchase not in yet.
        $this->getJson(self::URL."?from={$day(41)}&to={$day(4)}")->assertOk()
            ->assertJsonPath('period', ['from' => $day(41), 'to' => $day(4), 'days' => 38, 'previous_from' => $day(79), 'previous_to' => $day(42)])
            ->assertJsonPath('summary.purchases.vouchers', 0);
        $row = $rice("?from={$day(41)}&to={$day(4)}");
        $this->assertEquals([60, 40, 540], [$row['on_hand'], $row['sold_recently'], $row['stock_value_sar']]);

        // A day without sales still knows the speed of the last 30 days.
        $row = $rice('?days=1');
        $this->assertEquals([100, 0, 100], [$row['on_hand'], $row['sold_recently'], $row['days_left']]);

        $this->getJson(self::URL."?from={$day(1)}&to={$day(4)}")->assertUnprocessable();
    }

    public function test_filters_and_the_low_stock_level(): void
    {
        $this->actingAsUserOf(null, 'reports.inventory', 'inventory.view');

        $this->getJson(self::URL.'?status=NEGATIVE')->assertJsonCount(1, 'products')->assertJsonPath('products.0.product.part_no', '101004');
        $this->getJson(self::URL.'?origin=IMPORT')->assertJsonCount(0, 'products');
        $this->getJson(self::URL.'?threshold=200')->assertJsonPath('summary.products.low', 1);
        $this->getJson(self::URL.'?summary_only=1')->assertJsonCount(0, 'products')->assertJsonPath('summary.products.total', 2);
    }

    public function test_details_list_the_lines_behind_a_product(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.inventory');
        $rice = collect($this->getJson(self::URL)->json('products'))->firstWhere('product.part_no', '!=', '101004')['product']['id'];
        $url = self::URL.'/details?from='.today()->subDays(29)->toDateString().'&to='.today()->toDateString();

        $response = $this->getJson("$url&product_id=$rice")->assertOk()
            ->assertJsonPath('totals', ['in' => 40, 'out' => 30, 'vouchers' => 2])
            ->assertJsonPath('rows_total', 2)
            ->assertJsonPath('rows.0.in', 40)
            ->assertJsonPath('rows.0.amount', 500)
            // Prices sold at and customers belong to the sales report.
            ->assertJsonPath('rows.1.out', 30)
            ->assertJsonPath('rows.1.amount', null)
            ->assertJsonPath('rows.1.party', null);
        $this->assertSame($rice, $response->json('rows.0.product_id'));

        $this->getJson("$url&product_id=$rice&sort=out&direction=desc")->assertJsonPath('rows.0.out', 30);
        $this->getJson("$url&kind=sales")->assertJsonCount(2, 'rows')->assertJsonPath('totals.out', 90);
        $this->getJson("$url&kind=purchases")->assertJsonCount(1, 'rows');
        $this->getJson("$url&kind=other")->assertJsonCount(0, 'rows');
        $this->getJson("$url&product_id=999999")->assertOk()->assertJsonCount(0, 'rows');

        $this->actingAsUserOf($this->ksa, 'reports.inventory', 'reports.sales');
        $this->assertEquals(100, $this->getJson("$url&product_id=$rice&kind=sales")->json('rows.0.amount'));

        $this->actingAsUserOf($this->uae, 'reports.inventory');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_users_of_another_company_see_an_empty_report(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.inventory', 'inventory.view');

        $this->getJson(self::URL)->assertOk()->assertJsonPath('summary.products.total', 0)->assertJsonCount(0, 'products');
    }
}
