<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Inventory\Models\StockBatch;
use App\Modules\Inventory\Models\StockReceipt;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ClearCatalogDataCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        // Backups go to a throwaway folder, never the real storage/app/backups.
        $this->storage = sys_get_temp_dir().'/clear-catalog-test-'.uniqid();
        $this->app->useStoragePath($this->storage);

        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $warehouse = Warehouse::create(['company_id' => $company->id, 'branch_id' => $branch->id, 'name' => 'Jeddah WH']);
        $uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $user = User::factory()->create(['branch_id' => $branch->id]);

        $product = Product::create(['category_id' => $category->id, 'sku' => 'RICE', 'name' => 'Rice', 'default_uom_id' => $uom->id]);
        $receipt = StockReceipt::create([
            'warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'received_date' => today(),
            'received_by' => $user->id, 'gross_qty' => 10, 'uom_id' => $uom->id,
        ]);
        $receipt->batches()->create([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'batch_number' => 'B1',
            'qty_received' => 10, 'qty_remaining' => 10, 'status' => 'AVAILABLE',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    public function test_without_commit_it_only_reports(): void
    {
        $this->artisan('app:clear-catalog-data')
            ->expectsOutputToContain('Dry run only')
            ->assertSuccessful();

        $this->assertSame(1, Product::query()->count());
        $this->assertSame(1, StockBatch::query()->count());
    }

    public function test_a_wrong_confirmation_deletes_nothing(): void
    {
        $this->artisan('app:clear-catalog-data --commit')
            ->expectsQuestion('This deletes the rows above from '.config('database.connections.sqlite.database').'. Type CLEAR to continue', 'no')
            ->expectsOutputToContain('Cancelled')
            ->assertFailed();

        $this->assertSame(1, Product::query()->count());
    }

    public function test_it_clears_inventory_and_sales_but_keeps_products_and_a_backup(): void
    {
        $this->artisan('app:clear-catalog-data --commit --force')->assertSuccessful();

        $this->assertSame(1, Product::query()->count());
        $this->assertSame(0, StockBatch::query()->count());
        $this->assertSame(0, StockReceipt::query()->count());

        $backups = File::files(storage_path('app/backups'));
        $this->assertCount(1, $backups);
        $this->assertStringContainsString('"table":"stock_batches"', (string) file_get_contents($backups[0]->getPathname()));
    }
}
