<?php

namespace Tests\Feature\Access;

use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\Supplier;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DataResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['app.data_reset_key' => 'test-key']);

        $uom = UnitOfMeasure::create(['code' => 'BAG', 'name' => 'Bag']);
        $category = ProductCategory::create(['code' => 'LENTILS', 'name' => 'Lentils']);
        Product::create(['category_id' => $category->id, 'sku' => 'LENT-TEST', 'name' => 'Test Dal', 'default_uom_id' => $uom->id]);
        Supplier::create(['code' => 'SUP-TEST', 'name' => 'Test Supplier']);
    }

    public function test_url_with_the_key_resets_data_and_keeps_set_up_data(): void
    {
        $this->get('/api/v1/system/reset-data?key=test-key')->assertOk();

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('suppliers', 1);
        $this->assertDatabaseCount('product_categories', 1);
    }

    public function test_url_without_the_right_key_is_not_found(): void
    {
        $this->get('/api/v1/system/reset-data')->assertNotFound();
        $this->get('/api/v1/system/reset-data?key=wrong')->assertNotFound();

        $this->assertDatabaseCount('products', 1);
    }

    public function test_url_is_disabled_when_no_key_is_configured(): void
    {
        config(['app.data_reset_key' => null]);

        $this->get('/api/v1/system/reset-data?key=')->assertNotFound();

        $this->assertDatabaseCount('products', 1);
    }
}
