<?php

namespace Tests\Feature\Inventory;

use App\Modules\TallySync\Models\TallyStockLine;
use App\Modules\TallySync\Models\TallyVoucher;
use App\Modules\TallySync\Services\TallySyncPresenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class TallySalesAndStockTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
    }

    private function sampleBook(): void
    {
        $this->send([
            $this->voucher('inv-1', 'E CASH INVOICE', '2026-03-01', '115.00', [[self::RICE, '10.00 Bag', false]]),
            $this->voucher('inv-2', 'E CREDIT INVOICE', '2026-03-02', '230.00', [[self::RICE, '5.00 Bag', false], [self::SAGO, '20.00 Bag =  300.000 Kg', false]]),
            $this->voucher('ret-1', 'E CASH SALES RETURN', '2026-03-03', '23.00', [[self::RICE, '2.00 Bag', true]]),
            $this->voucher('pur-1', 'Credit Purchase', '2026-03-04', '500.00', [[self::RICE, '40.00 Bag', true]]),
            // An order moves nothing, and nor does an optional voucher.
            $this->voucher('po-1', 'Purchase Order', '2026-03-04', '900.00', [[self::RICE, '90.00 Bag', true]]),
            $this->voucher('opt-1', 'E CASH INVOICE', '2026-03-04', '50.00', [[self::RICE, '5.00 Bag', false]], ['is_optional' => true]),
            // A stock journal carries its two sides in the details.
            $this->voucher('sj-1', 'Stock Journal', '2026-03-05', '0', [], ['details' => [
                'inventoryentriesout' => ['stockitemname' => self::RICE, 'actualqty' => '3.00 Bag', 'isdeemedpositive' => 'No', 'amount' => '30.00'],
                'inventoryentriesin' => [['stockitemname' => self::SAGO, 'actualqty' => '4.00 Bag', 'isdeemedpositive' => 'Yes', 'amount' => '-30.00']],
            ]]),
        ]);
    }

    public function test_incoming_vouchers_become_stock_lines_and_stock_in_hand_follows_them(): void
    {
        $this->sampleBook();

        $this->assertSame(0, TallyStockLine::query()->whereIn('voucher_type', ['Purchase Order'])->count());
        $this->assertSame(7, TallyStockLine::query()->count());

        $this->actingAsUserOf($this->ksa, 'inventory.view');
        $rows = collect($this->getJson('/api/v1/stock?per_page=50')->assertOk()->json('data'))->keyBy('product.part_no');

        // 100 opening − 10 − 5 sold + 2 returned + 40 bought − 3 journalled out.
        $this->assertEquals(['opening' => 100, 'inward' => 42, 'outward' => 18, 'closing' => 124, 'unit' => 'Bag', 'status' => 'in_stock'],
            collect($rows['101003'])->only(['opening', 'inward', 'outward', 'closing', 'unit', 'status'])->all());
        $this->assertEquals(34, $rows['101004']['closing'], '50 − 20 sold + 4 journalled in');

        $asOf = collect($this->getJson('/api/v1/stock?filter[as_of]=2026-03-01')->json('data'))->keyBy('product.part_no');
        $this->assertEquals(90, $asOf['101003']['closing']);
    }

    public function test_a_physical_count_resets_the_item_to_the_quantity_counted(): void
    {
        $this->sampleBook();
        $this->send([
            $this->voucher('count-1', 'Physical Stock', '2026-03-04', '0', [[self::RICE, '120.00 Bag', true]]),
        ]);

        $this->actingAsUserOf(null, 'inventory.view');
        $rice = collect($this->getJson('/api/v1/stock')->json('data'))->firstWhere('product.part_no', '101003');

        // Counted 120 at the end of 4 March, then 3 journalled out on the 5th.
        $this->assertEquals(117, $rice['closing']);
        $this->assertEquals(-7, $rice['count_adjustment']);
        $this->assertSame('2026-03-04', $rice['counted_on']);
    }

    public function test_stock_filters_by_search_and_status(): void
    {
        $this->sampleBook();
        $this->send([$this->voucher('inv-3', 'E CASH INVOICE', '2026-03-06', '400.00', [[self::SAGO, '40.00 Bag', false]])]);
        $this->actingAsUserOf(null, 'inventory.view');

        $this->getJson('/api/v1/stock?filter[status][]=negative')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product.part_no', '101004')
            ->assertJsonPath('meta.counts.negative', 1)
            ->assertJsonPath('meta.counts.in_stock', 1);

        $this->getJson('/api/v1/stock?filter[search]=classic')->assertJsonCount(1, 'data')->assertJsonPath('data.0.product.part_no', '101003');
    }

    public function test_sales_lists_invoices_and_returns_with_totals_and_filters(): void
    {
        $this->sampleBook();
        $this->actingAsUserOf($this->ksa, 'sales.view');

        $this->getJson('/api/v1/sales')->assertOk()
            ->assertJsonCount(3, 'data', 'two sales and a return; the optional sale, purchase, order and journal are not sales')
            ->assertJsonPath('data.0.voucher_number', 'RET-1')
            ->assertJsonPath('data.0.kind', 'return')
            ->assertJsonPath('data.0.party', 'Nabeel Traders')
            ->assertJsonPath('meta.totals.sales', 345)
            ->assertJsonPath('meta.totals.returns', 23)
            ->assertJsonPath('meta.totals.net', 322)
            ->assertJsonPath('meta.totals.invoices', 2);

        $this->getJson('/api/v1/sales?filter[from]=2026-03-02&filter[to]=2026-03-02')->assertJsonCount(1, 'data')->assertJsonPath('meta.totals.sales', 230);
        $this->getJson('/api/v1/sales?filter[kind][]=return')->assertJsonCount(1, 'data')->assertJsonPath('meta.totals.sales', 0);
        $this->getJson('/api/v1/sales?filter[voucher_type][]=E CREDIT INVOICE')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/sales?filter[search]=inv-2')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/sales?filter[search]=nabeel')->assertJsonCount(3, 'data');
    }

    public function test_a_sale_shows_its_lines_with_the_erp_product(): void
    {
        $this->sampleBook();
        $this->actingAsUserOf($this->ksa, 'sales.view');
        $id = TallyVoucher::query()->where('guid', 'inv-2')->value('id');

        $this->getJson("/api/v1/sales/{$id}")->assertOk()
            ->assertJsonPath('voucher_type', 'E CREDIT INVOICE')
            ->assertJsonPath('vat', 15)
            ->assertJsonCount(2, 'lines')
            ->assertJsonPath('lines.1.product.part_no', '101004')
            ->assertJsonPath('lines.1.qty', 20)
            ->assertJsonPath('lines.1.godown', 'Main Location');

        $purchase = TallyVoucher::query()->where('guid', 'pur-1')->value('id');
        $this->getJson("/api/v1/sales/{$purchase}")->assertNotFound();
    }

    public function test_tally_sales_and_stock_belong_to_the_erp_company_and_nothing_can_be_entered(): void
    {
        $this->sampleBook();

        $this->actingAsUserOf($this->uae, 'sales.view', 'inventory.view');
        $this->getJson('/api/v1/sales')->assertForbidden();
        $this->getJson('/api/v1/stock')->assertForbidden();

        $this->actingAsUserOf($this->ksa, 'sales.view');
        $this->getJson('/api/v1/stock')->assertForbidden();

        $this->actingAsUserOf(null, 'sales.view', 'inventory.view', 'inventory.receive', 'sales.import');
        $this->postJson('/api/v1/sales/import')->assertNotFound();
        $this->postJson('/api/v1/sales/closed-days')->assertNotFound();
        $this->postJson('/api/v1/stock-summary-imports')->assertNotFound();
        $this->getJson('/api/v1/stock-batches')->assertNotFound();
    }

    public function test_a_voucher_cancelled_or_deleted_in_tally_leaves_sales_and_stock(): void
    {
        $this->sampleBook();
        // The nightly check no longer finds inv-1 on its day, and inv-2 comes back cancelled.
        $this->postJson('/api/v1/tally-sync/vouchers/presence', ['company_name' => self::COMPANY, 'date' => '2026-03-01', 'guids' => ['someone-else']],
            ['Authorization' => 'Bearer '.$this->token])->assertOk();
        $cancelled = $this->voucher('inv-2', 'E CREDIT INVOICE', '2026-03-02', '230.00', [[self::RICE, '5.00 Bag', false]]);
        $this->send([[...$cancelled, 'alter_id' => 999999, 'is_cancelled' => true]]);

        $this->actingAsUserOf(null, 'sales.view', 'inventory.view');
        $this->getJson('/api/v1/sales')->assertJsonPath('meta.totals.invoices', 0);
        $rice = collect($this->getJson('/api/v1/stock')->json('data'))->firstWhere('product.part_no', '101003');
        $this->assertEquals(139, $rice['closing'], '100 + 2 returned + 40 bought − 3 journalled out');

        // Found again the next night, inv-1 counts once more.
        app(TallySyncPresenceService::class)->markVouchers(self::COMPANY, '2026-03-01', ['inv-1']);
        $this->getJson('/api/v1/sales')->assertJsonPath('meta.totals.invoices', 1);
    }
}
