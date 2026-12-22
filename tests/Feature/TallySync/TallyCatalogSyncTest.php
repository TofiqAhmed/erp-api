<?php

namespace Tests\Feature\TallySync;

use App\Models\User;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\UnitOfMeasure;
use App\Modules\TallySync\Models\TallyMaster;
use App\Modules\TallySync\Services\TallyCatalogSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TallyCatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = 'Reham Food Trading LLC - (from 1-Jan-26)';

    /**
     * @param  array<string, mixed>  $payload
     */
    private function master(string $entity, string $guid, string $name, ?string $parent = null, array $payload = [], bool $deleted = false): TallyMaster
    {
        return TallyMaster::query()->create([
            'company_name' => self::COMPANY, 'entity' => $entity, 'guid' => $guid, 'alter_id' => 1, 'name' => $name,
            'parent' => $parent, 'payload' => $payload, 'deleted_in_tally' => $deleted, 'synced_at' => now(),
        ]);
    }

    private function item(string $guid, string $name, string $group, string $partNo, string $unit = 'Bag', bool $deleted = false): TallyMaster
    {
        return $this->master('stock_item', $guid, $name, $group, ['baseunits' => $unit, 'mailingname' => [$partNo]], $deleted);
    }

    /**
     * Two simple units, one compound, a group with a sub-group and two items.
     */
    private function tallyCatalogue(): void
    {
        $this->master('unit', 'u-ctn', 'Ctn', null, ['issimpleunit' => 'Yes']);
        $this->master('unit', 'u-pack', 'Ctn of 48 Pcs', null, ['issimpleunit' => 'No', 'baseunits' => 'Ctn', 'additionalunits' => 'Pcs', 'conversion' => '48']);
        $this->master('unit', 'u-pcs', 'Pcs', null, ['issimpleunit' => 'Yes', 'originalname' => 'Piece']);
        $this->master('unit', 'u-bag', 'Bag', null, ['issimpleunit' => 'Yes']);
        $this->master('stock_group', 'g-reham', 'Reham Spices', 'Seeds & Spices');
        $this->master('stock_group', 'g-seeds', 'Seeds & Spices', 'Primary');
        $this->item('i-1', 'FLAX SEED   KATAN 15 KG', 'Seeds & Spices', 'IMP-901481');
        $this->item('i-2', 'CHILLI POWDER 1 KG', 'Reham Spices', '101003', 'Ctn');
    }

    public function test_a_dry_run_writes_nothing_and_a_commit_builds_units_categories_and_products(): void
    {
        $this->tallyCatalogue();

        $this->artisan('tally-sync:sync-products')->assertSuccessful();
        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_categories', 0);
        $this->assertDatabaseCount('units_of_measure', 0);

        $this->artisan('tally-sync:sync-products', ['--commit' => true])->assertSuccessful();

        $pcs = UnitOfMeasure::query()->where('tally_guid', 'u-pcs')->firstOrFail();
        $this->assertSame('Piece', $pcs->name);
        $pack = UnitOfMeasure::query()->where('tally_guid', 'u-pack')->firstOrFail();
        $this->assertSame('Ctn of 48 Pcs', $pack->code);
        $this->assertSame($pcs->id, $pack->base_unit_id);
        $this->assertEquals(48, $pack->conversion_factor);

        $seeds = ProductCategory::query()->where('tally_guid', 'g-seeds')->firstOrFail();
        $reham = ProductCategory::query()->where('tally_guid', 'g-reham')->firstOrFail();
        $this->assertNull($seeds->parent_id);
        $this->assertSame($seeds->id, $reham->parent_id);

        $flax = Product::query()->where('tally_guid', 'i-1')->firstOrFail();
        $this->assertSame('FLAX SEED KATAN 15 KG', $flax->name, 'runs of spaces become one');
        $this->assertSame('IMP-901481', $flax->part_no);
        $this->assertSame('IMP-901481', $flax->sku);
        $this->assertSame('Bag', $flax->unit);
        $this->assertSame($seeds->id, $flax->category_id);
        $this->assertSame(Product::ORIGIN_IMPORT, Product::originOf($flax->part_no));

        $chilli = Product::query()->where('tally_guid', 'i-2')->firstOrFail();
        $this->assertSame($reham->id, $chilli->category_id);
        $this->assertSame(UnitOfMeasure::query()->where('tally_guid', 'u-ctn')->value('id'), $chilli->default_uom_id);
    }

    public function test_a_second_run_changes_nothing_and_rows_the_erp_already_had_are_linked_not_doubled(): void
    {
        $bag = UnitOfMeasure::query()->create(['code' => 'BAG', 'name' => 'Bag']);
        $rice = ProductCategory::query()->create(['code' => 'SEEDS', 'name' => 'Seeds & Spices']);
        $old = Product::query()->create(['category_id' => $rice->id, 'sku' => 'IMP-901481', 'part_no' => 'IMP-901481', 'name' => 'Old flax', 'shelf_life_days' => 365]);
        $this->tallyCatalogue();

        $service = app(TallyCatalogSyncService::class);
        $service->sync(self::COMPANY, true);
        $again = $service->sync(self::COMPANY, true);

        $this->assertSame(0, $again['products']['created'] + $again['products']['updated']);
        $this->assertSame(0, $again['categories']['created'] + $again['categories']['updated']);
        $this->assertSame(0, $again['units']['created'] + $again['units']['updated']);

        $this->assertSame('u-bag', $bag->fresh()->tally_guid);
        $this->assertSame('g-seeds', $rice->fresh()->tally_guid);
        $old->refresh();
        $this->assertSame('i-1', $old->tally_guid);
        $this->assertSame('FLAX SEED KATAN 15 KG', $old->name);
        $this->assertSame(365, $old->shelf_life_days, 'fields Tally does not hold are kept');
        $this->assertDatabaseCount('products', 2);
    }

    public function test_a_product_follows_a_rename_regroup_and_removal_in_tally(): void
    {
        $this->tallyCatalogue();
        $service = app(TallyCatalogSyncService::class);
        $service->sync(self::COMPANY, true);

        $item = TallyMaster::query()->where('guid', 'i-1')->firstOrFail();
        $item->update(['name' => 'FLAX SEED 10 KG', 'parent' => 'Reham Spices']);
        $service->sync(self::COMPANY, true);

        $product = Product::query()->where('tally_guid', 'i-1')->firstOrFail();
        $this->assertSame('FLAX SEED 10 KG', $product->name);
        $this->assertSame(ProductCategory::query()->where('tally_guid', 'g-reham')->value('id'), $product->category_id);

        $item->update(['deleted_in_tally' => true]);
        $result = $service->sync(self::COMPANY, true);
        $this->assertSame(1, $result['products']['deactivated']);
        $this->assertFalse($product->fresh()->is_active);

        $item->update(['deleted_in_tally' => false]);
        $this->assertSame(1, $service->sync(self::COMPANY, true)['products']['reactivated']);
        $this->assertTrue($product->fresh()->is_active);
    }

    public function test_an_unknown_group_goes_to_uncategorised_and_a_taken_part_number_is_left_empty(): void
    {
        $this->master('unit', 'u-bag', 'Bag', null, ['issimpleunit' => 'Yes']);
        $this->item('i-1', 'First', 'A group Tally never sent', '555');
        $this->item('i-2', 'Second', 'A group Tally never sent', '555', 'Not Applicable');

        $result = app(TallyCatalogSyncService::class)->sync(self::COMPANY, true);

        $first = Product::query()->where('tally_guid', 'i-1')->firstOrFail();
        $second = Product::query()->where('tally_guid', 'i-2')->firstOrFail();
        $this->assertSame(TallyCatalogSyncService::UNCATEGORISED, $first->category->name);
        $this->assertSame($first->category_id, $second->category_id);
        $this->assertSame('555', $first->part_no);
        $this->assertNull($second->part_no);
        $this->assertStringStartsWith('TALLY-', $second->sku);
        $this->assertNull($second->unit, 'a unit of "Not Applicable" is no unit');
        $this->assertCount(1, $result['products']['part_no_conflicts']);
    }

    public function test_when_tally_hands_out_new_guids_the_rows_are_relinked_and_keep_what_the_erp_added(): void
    {
        $this->tallyCatalogue();
        $service = app(TallyCatalogSyncService::class);
        $service->sync(self::COMPANY, true);

        $flax = Product::query()->where('tally_guid', 'i-1')->firstOrFail();
        $flax->update(['weight' => 15, 'weight_uom_id' => UnitOfMeasure::query()->where('tally_guid', 'u-bag')->value('id'), 'shelf_life_days' => 365]);

        // As after splitting or rebuilding the company: the same masters, new GUIDs.
        TallyMaster::query()->get()->each(fn (TallyMaster $master) => $master->update(['guid' => 'new-'.$master->guid]));

        $result = $service->sync(self::COMPANY, true);

        $this->assertSame(0, $result['products']['created'] + $result['categories']['created'] + $result['units']['created']);
        $this->assertSame([], $result['units']['code_conflicts']);
        $this->assertSame([], $result['products']['part_no_conflicts']);
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('product_categories', 2);
        $this->assertDatabaseCount('units_of_measure', 4);

        $flax->refresh();
        $this->assertSame('new-i-1', $flax->tally_guid);
        $this->assertSame('IMP-901481', $flax->part_no);
        $this->assertEquals(15, $flax->weight);
        $this->assertSame(365, $flax->shelf_life_days);
        $this->assertSame('new-u-bag', $flax->weightUom->tally_guid);
        $this->assertSame('new-g-seeds', $flax->category->tally_guid);
    }

    public function test_a_unit_code_another_unit_holds_is_reported_and_does_not_stop_the_sync(): void
    {
        $this->master('unit', 'u-1', 'Bag', null, ['issimpleunit' => 'Yes']);
        $this->master('stock_group', 'g-1', 'Lentils', 'Primary');
        $this->item('i-1', 'Dal 15 KG', 'Lentils', '901503');
        $service = app(TallyCatalogSyncService::class);
        $service->sync(self::COMPANY, true);

        $this->master('unit', 'u-2', 'BAG', null, ['issimpleunit' => 'Yes']);
        $this->item('i-2', 'Dal 10 KG', 'Lentils', '901504');
        $result = $service->sync(self::COMPANY, true);

        $this->assertSame(['BAG'], $result['units']['code_conflicts']);
        $this->assertDatabaseCount('units_of_measure', 1);
        $this->assertSame('u-1', UnitOfMeasure::query()->value('tally_guid'));
        $this->assertDatabaseHas('products', ['tally_guid' => 'i-2', 'name' => 'Dal 10 KG']);
    }

    public function test_incoming_masters_update_the_catalogue_at_once(): void
    {
        $this->artisan('tally-sync:issue-token')->assertSuccessful();
        $token = User::query()->where('email', 'tally-sync@system.local')->firstOrFail()->createToken('t', ['tally:sync'])->plainTextToken;

        $send = fn (string $entity, array $records) => $this->postJson('/api/v1/tally-sync/masters', [
            'batch_uuid' => (string) Str::uuid(),
            'company_name' => self::COMPANY,
            'entity' => $entity,
            'records' => $records,
        ], ['Authorization' => 'Bearer '.$token])->assertOk();

        $send('stock_group', [['guid' => 'g-1', 'alter_id' => 1, 'name' => 'Lentils', 'parent' => 'Primary', 'payload' => []]]);
        $this->assertDatabaseHas('product_categories', ['tally_guid' => 'g-1', 'name' => 'Lentils']);

        $send('stock_item', [['guid' => 'i-1', 'alter_id' => 2, 'name' => 'Dal 15 KG', 'parent' => 'Lentils', 'payload' => ['baseunits' => 'Bag', 'mailingname' => ['901503']]]]);
        $this->assertDatabaseHas('products', ['tally_guid' => 'i-1', 'name' => 'Dal 15 KG', 'part_no' => '901503', 'unit' => 'Bag']);
    }
}
