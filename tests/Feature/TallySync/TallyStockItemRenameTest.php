<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class TallyStockItemRenameTest extends TestCase
{
    use BuildsTallyBook, RefreshDatabase;

    private const NEW_NAME = 'RICE CLASSIC GOLDEN 1121 INDIA 40 KG NEW';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();
        $this->send([
            $this->voucher('inv-1', 'E CASH INVOICE', '2026-03-01', '115.00', [[self::RICE, '10.00 Bag', false]]),
            $this->voucher('inv-2', 'E CASH INVOICE', '2026-03-01', '115.00', [[self::SAGO, '3.00 Bag', false]]),
        ]);
    }

    public function test_stock_and_counts_follow_an_item_renamed_in_tally(): void
    {
        $count = $this->stockCount([self::RICE]);

        $this->rename([self::RICE => self::NEW_NAME]);
        // A voucher sent again, or late, may still have the old name.
        $this->send([$this->voucher('inv-3', 'E CASH INVOICE', '2026-03-02', '115.00', [[self::RICE, '5.00 Bag', false]])]);

        $this->assertDatabaseMissing('tally_stock_lines', ['stock_item' => self::RICE]);
        $this->assertDatabaseHas('stock_count_entries', ['stock_count_id' => $count, 'stock_item' => self::NEW_NAME]);
        $this->assertDatabaseHas('stock_count_items', ['stock_count_id' => $count, 'stock_item' => self::NEW_NAME]);
        $this->actingAsUserOf(null, 'inventory.view');
        $rice = collect($this->getJson('/api/v1/stock')->json('data'))->firstWhere('product.part_no', '101003');
        $this->assertEquals(85, $rice['closing']);
    }

    public function test_a_count_that_holds_both_names_does_not_stop_the_sync(): void
    {
        $count = $this->stockCount([self::RICE, self::NEW_NAME]);

        $this->rename([self::RICE => self::NEW_NAME]);

        $this->assertSame(2, DB::table('stock_count_items')->where('stock_count_id', $count)->count());
        $this->assertDatabaseMissing('tally_stock_lines', ['stock_item' => self::RICE]);
    }

    public function test_two_items_that_swap_names_keep_their_own_stock(): void
    {
        $this->rename([self::RICE => self::SAGO, self::SAGO => self::RICE]);

        $this->assertEquals(-10, DB::table('tally_stock_lines')->where('stock_item', self::SAGO)->sum('qty'));
        $this->assertEquals(-3, DB::table('tally_stock_lines')->where('stock_item', self::RICE)->sum('qty'));
    }

    /**
     * @param  list<string>  $items
     */
    private function stockCount(array $items): int
    {
        $user = User::factory()->create();
        $count = DB::table('stock_counts')->insertGetId([
            'reference' => 'SC-1', 'title' => 'March', 'company_name' => self::COMPANY, 'count_date' => '2026-03-31', 'created_by' => $user->id,
        ]);

        foreach ($items as $item) {
            DB::table('stock_count_entries')->insert(['stock_count_id' => $count, 'round' => 1, 'stock_item' => $item, 'qty' => 5, 'counted_by' => $user->id]);
            DB::table('stock_count_items')->insert(['stock_count_id' => $count, 'stock_item' => $item]);
        }

        return $count;
    }

    /**
     * @param  array<string, string>  $names  The new name by the old one
     */
    private function rename(array $names): void
    {
        $records = [];

        foreach ($names as $old => $new) {
            $partNo = $old === self::RICE ? '101003' : '101004';
            $opening = $old === self::RICE ? '100.00 Bag' : '50.00 Bag';
            $records[] = ['guid' => "stock_item-$old", 'alter_id' => 9, 'name' => $new, 'parent' => 'Rice', 'payload' => ['baseunits' => 'Bag', 'mailingname' => [$partNo], 'openingbalance' => $opening]];
        }

        $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(), 'company_name' => self::COMPANY, 'entity' => 'stock_item', 'records' => $records,
        ], ['Authorization' => 'Bearer '.$this->token])->assertOk();
    }
}
