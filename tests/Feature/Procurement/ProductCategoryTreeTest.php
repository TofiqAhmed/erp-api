<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductCategoryTreeTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $rice;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('products.manage', 'web'), Permission::findOrCreate('products.view', 'web'));
        Sanctum::actingAs($user);

        $this->rice = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
    }

    private function addCategory(string $name, int $parentId): int
    {
        return ProductCategory::create(['code' => strtoupper($name), 'name' => $name, 'parent_id' => $parentId])->id;
    }

    private function addProduct(string $name, int $categoryId): Product
    {
        return Product::create(['category_id' => $categoryId, 'sku' => $name, 'part_no' => $name, 'name' => $name]);
    }

    public function test_a_parent_filter_includes_products_of_its_sub_categories(): void
    {
        $basmati = $this->addCategory('Basmati', $this->rice->id);
        $sella = $this->addCategory('Sella', $basmati);
        $this->addProduct('Plain rice', $this->rice->id);
        $this->addProduct('Basmati 40kg', $basmati);
        $this->addProduct('Sella 10kg', $sella);

        $this->getJson("/api/v1/products?filter[category_id]={$this->rice->id}")->assertJsonCount(3, 'data');
        $this->getJson("/api/v1/products?filter[category_id]={$basmati}")->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/products?filter[in_category]={$this->rice->id}")->assertJsonCount(1, 'data');
    }

    public function test_categories_come_from_tally_and_cannot_be_changed_here(): void
    {
        $url = "/api/v1/product-categories/{$this->rice->id}";

        $this->postJson('/api/v1/product-categories', ['name' => 'New'])->assertMethodNotAllowed();
        $this->putJson($url, ['name' => 'Chawal'])->assertNotFound();
        $this->deleteJson($url)->assertNotFound();
        $this->postJson('/api/v1/products/assign-category', ['category_id' => $this->rice->id, 'product_ids' => [1]])->assertMethodNotAllowed();

        $this->assertDatabaseHas('product_categories', ['id' => $this->rice->id, 'name' => 'Rice']);
    }
}
