<?php

namespace Tests\Feature\Reporting;

use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class SalesItemQuantityTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const URL = '/api/v1/reports/sales/item-quantities?from=2026-11-01&to=2026-11-30';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        config(['sales_sheet.items' => ['SAGO 15KG' => 'ship  brand sago seed 15 KG', 'SAAG' => 'SAAG 400gm', 'GONE' => 'NOT IN TALLY']]);

        $this->master('stock_item', 'SAAG 400gm', 'Rice');
        foreach (['Sundry Debtors' => 'Current Assets', 'Zakir Customers' => 'Sundry Debtors', 'Noman Customers' => 'Sundry Debtors', 'Cash Recovery' => 'Cash-in-Hand'] as $group => $parent) {
            $this->master('ledger_group', $group, $parent);
        }
        foreach (['Zakir Recovery' => 'Cash Recovery', 'Noman Recovery' => 'Cash Recovery', 'Shop Z' => 'Zakir Customers', 'Shop N' => 'Noman Customers'] as $ledger => $group) {
            $this->master('ledger', $ledger, $group);
        }

        $this->send([
            $this->bill('z-1', 'E CREDIT INVOICE', '2026-11-05', 'Shop Z', [[self::SAGO, '30.00 Bag', false], [self::RICE, '2.00 Bag', false]]),
            $this->bill('z-2', 'E CASH SALES RETURN', '2026-11-30', 'Shop Z', [[self::SAGO, '4.00 Bag', true]]),
            $this->bill('z-3', 'E CREDIT INVOICE', '2026-12-01', 'Shop Z', [[self::SAGO, '99.00 Bag', false]]),
            $this->bill('n-1', 'E CREDIT INVOICE', '2026-11-06', 'Shop N', [[self::SAGO, '5.00 Bag', false]]),
            $this->bill('c-1', 'E CASH INVOICE', '2026-11-07', '!Cash', [[self::SAGO, '1.00 Bag', false]]),
        ]);
    }

    public function test_it_lists_the_sheet_in_its_order_with_what_each_salesman_sold_net_of_returns(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.sales');

        $response = $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('salesmen.*.name', ['Noman', 'Zakir', 'Cash bills'])
            ->assertJsonPath('items.*.label', ['SAGO 15KG', 'SAAG', null])
            ->assertJsonPath('items.*.stock_item', [self::SAGO, 'SAAG 400gm', self::RICE])
            ->assertJsonPath('not_in_tally', ['GONE']);

        $this->assertEquals(['Zakir' => 26, 'Noman' => 5, 'Cash bills' => 1], $response->json('items.0.qty'));
        $this->assertEquals([32, 0, 2], $response->json('items.*.total'));
    }

    public function test_every_item_of_tally_is_there_sold_or_not_but_for_those_deleted_unsold(): void
    {
        foreach (['ALMOND', 'OLD ITEM'] as $name) {
            $this->master('stock_item', $name, 'Rice');
        }
        TallyMaster::query()->whereIn('name', ['OLD ITEM', self::RICE])->update(['deleted_in_tally' => true]);
        $this->actingAsUserOf($this->ksa, 'reports.sales');

        $items = collect($this->getJson(self::URL)->assertOk()->json('items'))->pluck('total', 'stock_item');
        $this->assertEqualsCanonicalizing([self::SAGO, 'SAAG 400gm', 'ALMOND', self::RICE], $items->keys()->all());
        $this->assertEquals([0, 2], [$items['ALMOND'], $items[self::RICE]]);
    }

    public function test_one_salesman_keeps_every_item_even_with_nothing_sold(): void
    {
        $this->actingAsUserOf($this->ksa, 'reports.sales');

        $response = $this->getJson(self::URL.'&salesman[]=Zakir')->assertOk()->assertJsonPath('salesmen.*.name', ['Zakir']);
        $this->assertEquals([26, 0, 2], $response->json('items.*.total'));

        $this->getJson('/api/v1/reports/sales/item-quantities?from=2026-01-01&to=2026-01-31&salesman[]=Zakir')->assertOk()
            ->assertJsonPath('salesmen.*.name', ['Zakir'])
            ->assertJsonCount(3, 'items');
    }

    public function test_an_item_renamed_in_tally_stays_on_the_sheet(): void
    {
        DB::table('tally_stock_item_names')->insert(['company_name' => self::COMPANY, 'name' => 'SAAG 400gm', 'guid' => 'stock_item-SAAG 400gm']);
        TallyMaster::query()->where('name', 'SAAG 400gm')->update(['name' => 'SAAG REHAM 400gm']);
        $this->actingAsUserOf($this->ksa, 'reports.sales');

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('items.1.stock_item', 'SAAG REHAM 400gm')
            ->assertJsonPath('not_in_tally', ['GONE']);
    }

    public function test_it_is_kept_from_other_companies_and_needs_the_permission(): void
    {
        $this->actingAsUserOf($this->uae, 'reports.sales');
        $this->getJson(self::URL)->assertOk()->assertJsonCount(0, 'items');

        $this->actingAsUserOf(null, 'reports.recovery');
        $this->getJson(self::URL)->assertForbidden();
    }

    /**
     * @param  list<array{0: string, 1: string, 2: bool}>  $lines
     * @return array<string, mixed>
     */
    private function bill(string $guid, string $type, string $date, string $ledger, array $lines): array
    {
        return [...$this->voucher($guid, $type, $date, '115.00', $lines, ['ledger_entries' => [['ledger_name' => $ledger]]]), 'party_ledger' => $ledger];
    }
}
