<?php

namespace Tests\Feature\Inventory;

use App\Modules\TallySync\Models\TallySale;
use App\Modules\TallySync\Models\TallyStockLine;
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

        // Counted 120 after the purchase of 4 March, then 3 journalled out on the 5th.
        $this->assertEquals(117, $rice['closing']);
        $this->assertEquals(-7, $rice['count_adjustment']);
        $this->assertSame('2026-03-04', $rice['counted_on']);
    }

    public function test_what_moves_after_a_count_on_the_same_day_still_counts(): void
    {
        $this->sampleBook();
        $this->send([$this->voucher('count-1', 'Physical Stock', '2026-03-06', '0', [[self::RICE, '120.00 Bag', true]])]);
        $this->send([$this->voucher('inv-late', 'E CASH INVOICE', '2026-03-06', '115.00', [[self::RICE, '4.00 Bag', false]])]);

        $this->actingAsUserOf(null, 'inventory.view');
        $rice = collect($this->getJson('/api/v1/stock')->json('data'))->firstWhere('product.part_no', '101003');

        $this->assertEquals(116, $rice['closing']);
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

    public function test_stock_sorts_by_each_column(): void
    {
        $this->sampleBook();
        $this->actingAsUserOf(null, 'inventory.view');
        $listed = fn (string $sort) => collect($this->getJson("/api/v1/stock?sort={$sort}")->assertOk()->json('data'));

        foreach (['opening', 'inward', 'outward', 'count_adjustment', 'closing', 'last_moved_on'] as $column) {
            $values = $listed($column)->pluck($column);
            $this->assertGreaterThan(1, $values->count());
            $this->assertEquals($values->sort()->values()->all(), $values->all(), $column);
            $this->assertEquals($values->sortDesc()->values()->all(), $listed("-{$column}")->pluck($column)->all(), "-{$column}");
        }

        // SAGO closes on 34 and RICE on 124.
        $this->assertSame('101004', $listed('closing')->first()['product']['part_no']);
        $this->assertSame('101003', $listed('-closing')->first()['product']['part_no']);

        $names = $listed('product')->pluck('product.name');
        $this->assertSame($names->reverse()->values()->all(), $listed('-product')->pluck('product.name')->all());
        $listed('category');
        $listed('-status');

        $this->getJson('/api/v1/stock?sort=unknown')->assertUnprocessable();
    }

    public function test_invoices_and_returns_become_sales_with_their_totals(): void
    {
        $this->sampleBook();

        $this->assertSame(3, TallySale::query()->count(), 'two sales and a return; the optional sale, purchase, order and journal are not sales');
        $this->assertEquals(345, TallySale::query()->where('kind', TallySale::KIND_SALE)->sum('amount'));

        $return = TallySale::query()->where('kind', TallySale::KIND_RETURN)->sole();
        $this->assertSame('RET-1', $return->voucher_number);
        $this->assertSame('Nabeel Traders', $return->party);
        $this->assertEquals(23, $return->amount);

        $credit = TallySale::query()->where('voucher_type', 'E CREDIT INVOICE')->sole();
        $this->assertEquals(15, $credit->vat);
        $this->assertEquals(2, $credit->items);
    }

    public function test_tally_stock_belongs_to_the_erp_company_and_nothing_can_be_entered(): void
    {
        $this->sampleBook();

        $this->actingAsUserOf($this->uae, 'inventory.view');
        $this->getJson('/api/v1/stock')->assertForbidden();

        $this->actingAsUserOf($this->ksa, 'reports.sales');
        $this->getJson('/api/v1/stock')->assertForbidden();

        $this->actingAsUserOf(null, 'inventory.view', 'inventory.receive');
        $this->getJson('/api/v1/sales')->assertNotFound();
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

        $this->actingAsUserOf(null, 'inventory.view');
        $this->assertSame(0, TallySale::query()->where('kind', TallySale::KIND_SALE)->count());
        $rice = collect($this->getJson('/api/v1/stock')->json('data'))->firstWhere('product.part_no', '101003');
        $this->assertEquals(139, $rice['closing'], '100 + 2 returned + 40 bought − 3 journalled out');

        // Found again the next night, inv-1 counts once more.
        app(TallySyncPresenceService::class)->markVouchers(self::COMPANY, '2026-03-01', ['inv-1']);
        $this->assertSame(1, TallySale::query()->where('kind', TallySale::KIND_SALE)->count());
    }
}
