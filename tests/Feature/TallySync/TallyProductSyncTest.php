<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TallyProductSyncTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    private function category(string $name): ProductCategory
    {
        return ProductCategory::query()->create(['code' => strtoupper(Str::random(6)), 'name' => $name, 'sort_order' => 1]);
    }

    private function product(string $name, ProductCategory $category, string $partNo, array $extra = []): Product
    {
        return Product::query()->create(array_merge([
            'category_id' => $category->id, 'sku' => $partNo, 'part_no' => $partNo, 'name' => $name, 'unit' => 'Pcs', 'is_active' => true,
        ], $extra));
    }

    private function item(string $guid, string $name, string $group, string $unit = 'Ctn', bool $deleted = false): TallyMaster
    {
        return TallyMaster::query()->create([
            'company_name' => self::COMPANY, 'entity' => 'stock_item', 'guid' => $guid, 'alter_id' => 1, 'name' => $name,
            'parent' => $group, 'payload' => ['baseunits' => $unit], 'deleted_in_tally' => $deleted, 'synced_at' => now(),
        ]);
    }

    public function test_dry_run_changes_nothing_and_commit_matches_by_name_ignoring_the_part_number(): void
    {
        $general = $this->category('General Items');
        $rice = $this->category('Rice');
        $product = $this->product('Mattar Dal 15 KG', $general, '12345');
        $this->item('g-1', 'MATTAR DAL 15 KG', 'Rice', 'Bag');
        $this->item('g-2', 'Brand new item', 'Rice');

        $this->artisan('tally-sync:sync-products')->assertSuccessful();
        $this->assertNull($product->fresh()->tally_guid);

        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();

        $product->refresh();
        $this->assertSame('g-1', $product->tally_guid);
        $this->assertSame('MATTAR DAL 15 KG', $product->name);
        $this->assertSame('Bag', $product->unit);
        $this->assertSame($rice->id, $product->category_id);
        $this->assertSame('12345', $product->part_no, 'the ERP part number is never touched');
        $this->assertDatabaseCount('products', 1); // nothing is created
    }

    public function test_a_linked_product_follows_a_rename_and_removal_in_tally(): void
    {
        $category = $this->category('General Items');
        $product = $this->product('Old name', $category, '1');
        $item = $this->item('g-1', 'Old name', 'General Items');
        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();

        $item->update(['name' => 'Renamed in Tally']);
        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();
        $this->assertSame('Renamed in Tally', $product->fresh()->name);

        $item->update(['deleted_in_tally' => true]);
        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();
        $this->assertFalse($product->fresh()->is_active);
        $this->assertDatabaseCount('products', 1);

        $item->update(['deleted_in_tally' => false]);
        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();
        $this->assertTrue($product->fresh()->is_active);
    }

    public function test_a_name_shared_by_two_products_is_skipped_and_an_unknown_group_keeps_the_category(): void
    {
        $category = $this->category('General Items');
        $a = $this->product('Twin', $category, '1');
        $b = $this->product('Twin', $category, '2');
        $this->item('g-1', 'Twin', 'General Items');

        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();
        $this->assertNull($a->fresh()->tally_guid);
        $this->assertNull($b->fresh()->tally_guid);

        $c = $this->product('Solo', $category, '3');
        $this->item('g-2', 'Solo', 'A group the ERP does not have', 'Not Applicable');
        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();
        $c->refresh();
        $this->assertSame('g-2', $c->tally_guid);
        $this->assertSame($category->id, $c->category_id);
        $this->assertSame('Pcs', $c->unit, 'a Tally unit of "Not Applicable" does not replace the ERP unit');
    }

    public function test_incoming_stock_items_update_products_only_when_the_switch_is_on(): void
    {
        $category = $this->category('General Items');
        $product = $this->product('Dal', $category, '1');
        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $token = User::query()->where('email', 'tally-sync@system.local')->firstOrFail()->createToken('t', ['tally:sync'])->plainTextToken;

        $send = fn () => $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(),
            'company_name' => self::COMPANY,
            'entity' => 'stock_item',
            'records' => [['guid' => 'g-1', 'alter_id' => 1, 'name' => 'Dal', 'parent' => 'General Items', 'payload' => ['baseunits' => 'Bag']]],
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $send();
        $this->assertNull($product->fresh()->tally_guid);

        config(['tally-sync.sync_products' => true]);
        TallyMaster::query()->delete();
        $send();
        $this->assertSame('Bag', $product->fresh()->unit);
        $this->assertSame('g-1', $product->fresh()->tally_guid);
    }
}
