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
            ->assertJsonPath('summary.purchases_last_30_days', 1)
            ->assertJsonPath('summary.sales_last_30_days.value', 200)
            // Worst first: the oversold item leads.
            ->assertJsonPath('products.0.product.part_no', '101004')
            ->assertJsonPath('products.0.status', 'NEGATIVE')
            ->assertJsonPath('products.0.on_hand', -10);

        $rice = $response->json('products.1');
        $this->assertEquals(['status' => 'OK', 'on_hand' => 100, 'unit_cost_sar' => 10, 'stock_value_sar' => 1000, 'sold_recently' => 30, 'days_left' => 100],
            collect($rice)->only(['status', 'on_hand', 'unit_cost_sar', 'stock_value_sar', 'sold_recently', 'days_left'])->all());
    }

    public function test_filters_and_the_low_stock_level(): void
    {
        $this->actingAsUserOf(null, 'reports.inventory', 'inventory.view');

        $this->getJson(self::URL.'?status=NEGATIVE')->assertJsonCount(1, 'products')->assertJsonPath('products.0.product.part_no', '101004');
        $this->getJson(self::URL.'?origin=IMPORT')->assertJsonCount(0, 'products');
        $this->getJson(self::URL.'?threshold=200')->assertJsonPath('summary.products.low', 1);
        $this->getJson(self::URL.'?summary_only=1')->assertJsonCount(0, 'products')->assertJsonPath('summary.products.total', 2);
    }

    public function test_users_of_another_company_see_an_empty_report(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.inventory', 'inventory.view');

        $this->getJson(self::URL)->assertOk()->assertJsonPath('summary.products.total', 0)->assertJsonCount(0, 'products');
    }
}
