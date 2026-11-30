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

    private function addCategory(string $name, ?int $parentId): int
    {
        return $this->postJson('/api/v1/product-categories', ['name' => $name, 'parent_id' => $parentId])
            ->assertCreated()
            ->json('data.id');
    }

    private function addProduct(string $name, int $categoryId): Product
    {
        return Product::create(['category_id' => $categoryId, 'sku' => $name, 'part_no' => $name, 'name' => $name]);
    }

    public function test_sub_categories_can_be_added_and_a_parent_filter_includes_them(): void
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

    public function test_many_products_found_by_search_can_be_moved_at_once(): void
    {
        $basmati = $this->addCategory('Basmati', $this->rice->id);
        $this->addProduct('INDIAN BASMATI 40 KG', $this->rice->id);
        $this->addProduct('BASMATI INDIAN 10 KG', $this->rice->id);
        $other = $this->addProduct('SELLA 10 KG', $this->rice->id);

        $ids = $this->getJson('/api/v1/products/ids?filter[search]=indian%20basmati')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->json('data');

        $this->postJson('/api/v1/products/assign-category', ['category_id' => $basmati, 'product_ids' => $ids])
            ->assertOk()
            ->assertJsonPath('updated', 2);

        $this->assertSame(2, Product::where('category_id', $basmati)->count());
        $this->assertSame($this->rice->id, $other->fresh()->category_id);
    }

    public function test_a_main_category_from_tally_cannot_be_renamed_moved_or_deleted(): void
    {
        $other = ProductCategory::create(['code' => 'OILS', 'name' => 'Cooking Oils']);
        $url = "/api/v1/product-categories/{$this->rice->id}";

        $this->deleteJson($url)->assertStatus(422);
        $this->putJson($url, ['name' => 'Chawal'])->assertStatus(422);
        $this->putJson($url, ['name' => 'Rice', 'parent_id' => $other->id])->assertStatus(422);

        $this->assertDatabaseHas('product_categories', ['id' => $this->rice->id, 'name' => 'Rice', 'parent_id' => null]);
    }

    public function test_a_category_cannot_be_moved_under_itself_or_deleted_while_in_use(): void
    {
        $basmati = $this->addCategory('Basmati', $this->rice->id);
        $sella = $this->addCategory('Sella', $basmati);

        $this->putJson("/api/v1/product-categories/{$basmati}", ['name' => 'Basmati', 'parent_id' => $sella])
            ->assertJsonValidationErrors('parent_id');
        $this->postJson('/api/v1/product-categories', ['name' => 'Basmati', 'parent_id' => $this->rice->id])
            ->assertJsonValidationErrors('name');
        $this->deleteJson("/api/v1/product-categories/{$basmati}")->assertStatus(422);

        $this->addProduct('Sella 10kg', $sella);
        $this->deleteJson("/api/v1/product-categories/{$sella}")->assertStatus(422);

        Product::query()->update(['category_id' => $this->rice->id]);
        $this->deleteJson("/api/v1/product-categories/{$sella}")->assertNoContent();
    }
}
