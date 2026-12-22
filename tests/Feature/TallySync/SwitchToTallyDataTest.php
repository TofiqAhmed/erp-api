<?php

namespace Tests\Feature\TallySync;

use App\Modules\Migration\Console\Commands\SwitchToTallyData;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\TallySync\Models\TallyMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Concerns\BuildsTallyBook;
use Tests\TestCase;

class SwitchToTallyDataTest extends TestCase
{
    use BuildsTallyBook;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTallyBook();

        // The old, hand-entered data a production database still holds, and
        // none of the products built from Tally yet.
        Product::query()->delete();
        $oldGroup = ProductCategory::query()->create(['code' => 'OLD', 'name' => 'Old Excel group']);
        Product::query()->create(['name' => 'OLD RICE ROW', 'sku' => 'OLD-SKU-2', 'part_no' => '101003', 'is_active' => true, 'category_id' => $oldGroup->id, 'weight' => 40, 'shelf_life_days' => 365]);
        Product::query()->create(['name' => 'OLD EXCEL PRODUCT', 'sku' => 'OLD-SKU-1', 'part_no' => '999001', 'is_active' => true, 'category_id' => $oldGroup->id]);
        Supplier::query()->create(['code' => 'OLD-1', 'name' => 'Old Excel Supplier', 'company_id' => $this->ksa->id]);

        $this->send([$this->voucher('S-1', 'E CASH INVOICE', '2026-03-01', '500', [[self::RICE, '5', 'Bag', '100']])]);
        // As on a server that has just been upgraded: the derived Tally tables are still empty.
        DB::table('tally_sales')->delete();
        DB::table('tally_stock_lines')->delete();
    }

    private function tallyCounts(): array
    {
        return collect(SwitchToTallyData::TALLY_TABLES)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $before = $this->tallyCounts();

        $this->artisan('app:switch-to-tally-data')->assertSuccessful();

        $this->assertTrue(Product::query()->where('name', 'OLD EXCEL PRODUCT')->exists());
        $this->assertSame($before, $this->tallyCounts());
    }

    public function test_old_data_goes_and_everything_is_rebuilt_from_tally_which_is_left_untouched(): void
    {
        $before = $this->tallyCounts();
        $masters = TallyMaster::query()->orderBy('id')->get(['id', 'guid', 'alter_id', 'payload'])->toArray();

        $this->artisan('app:switch-to-tally-data', ['--commit' => true, '--force' => true])->assertSuccessful();

        $this->assertFalse(Product::query()->where('name', 'OLD EXCEL PRODUCT')->exists());
        $this->assertFalse(Supplier::query()->where('name', 'Old Excel Supplier')->exists());
        $this->assertEqualsCanonicalizing([self::RICE, self::SAGO], Product::query()->pluck('name')->all());
        $rice = Product::query()->where('name', self::RICE)->sole();
        $this->assertSame('101003', $rice->part_no);
        $this->assertEquals(40, $rice->weight);
        $this->assertSame(365, $rice->shelf_life_days);
        $this->assertSame(1, DB::table('tally_sales')->count());
        $this->assertGreaterThan(0, DB::table('tally_stock_lines')->count());

        $this->assertSame($before, $this->tallyCounts());
        $this->assertSame($masters, TallyMaster::query()->orderBy('id')->get(['id', 'guid', 'alter_id', 'payload'])->toArray());

        $backup = collect(File::files(storage_path('app/backups')))->filter(fn ($file) => str_starts_with($file->getFilename(), 'switch-to-tally-'))->sortByDesc(fn ($file) => $file->getMTime())->first();
        $this->assertStringContainsString('OLD EXCEL PRODUCT', File::get($backup->getPathname()));
        File::delete($backup->getPathname());
    }

    public function test_it_stops_when_no_tally_stock_items_have_arrived(): void
    {
        TallyMaster::query()->where('entity', 'stock_item')->delete();

        $this->artisan('app:switch-to-tally-data', ['--commit' => true, '--force' => true])->assertFailed();

        $this->assertTrue(Product::query()->where('name', 'OLD EXCEL PRODUCT')->exists());
    }
}
