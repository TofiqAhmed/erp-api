<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductCrudTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;

    private UnitOfMeasure $uom;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $this->uom = UnitOfMeasure::create(['code' => 'KG', 'name' => 'Kilogram']);
    }

    private function actingWith(string ...$permissions): void
    {
        $role = Role::findOrCreate('Tester', 'web');
        $role->givePermissionTo(array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), $permissions));
        $user = User::factory()->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);
    }

    private function product(): Product
    {
        return Product::create([
            'tally_guid' => 'g-1', 'category_id' => $this->category->id, 'sku' => '901503', 'part_no' => '901503',
            'name' => 'Basmati 40 KG', 'unit' => 'Bag', 'default_uom_id' => $this->uom->id,
        ]);
    }

    public function test_products_come_from_tally_and_cannot_be_created_or_deleted_here(): void
    {
        $this->actingWith('products.manage', 'products.view');
        $product = $this->product();

        $this->postJson('/api/v1/products', ['category_id' => $this->category->id, 'sku' => 'X', 'name' => 'X'])->assertMethodNotAllowed();
        $this->deleteJson("/api/v1/products/{$product->id}")->assertMethodNotAllowed();
        $this->postJson('/api/v1/products/import')->assertMethodNotAllowed();

        $this->assertDatabaseCount('products', 1);
    }

    public function test_only_fields_tally_does_not_hold_can_be_edited(): void
    {
        $this->actingWith('products.manage', 'products.view');
        $product = $this->product();
        $other = ProductCategory::create(['code' => 'OIL', 'name' => 'Oils']);

        $this->putJson("/api/v1/products/{$product->id}", [
            'name' => 'Renamed', 'sku' => 'NEW', 'category_id' => $other->id, 'is_active' => false,
            'shelf_life_days' => 365, 'weight' => 40, 'weight_uom_id' => $this->uom->id, 'description' => 'Long grain',
        ])->assertOk()->assertJsonPath('data.shelf_life_days', 365);

        $product->refresh();
        $this->assertSame('Basmati 40 KG', $product->name);
        $this->assertSame('901503', $product->sku);
        $this->assertSame($this->category->id, $product->category_id);
        $this->assertTrue($product->is_active);
        $this->assertSame('Long grain', $product->description);
    }

    public function test_editing_needs_the_manage_permission(): void
    {
        $this->actingWith('products.view');
        $product = $this->product();

        $this->putJson("/api/v1/products/{$product->id}", ['shelf_life_days' => 10])->assertForbidden();
        $this->getJson('/api/v1/products')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_products_are_split_into_import_and_local_by_part_number_prefix(): void
    {
        $this->actingWith('products.view');

        foreach (['IMP-100', 'imp-200', 'LOC-300', 'PLAIN-1', null] as $i => $partNo) {
            Product::create([
                'category_id' => $this->category->id,
                'sku' => 'SKU-'.$i,
                'part_no' => $partNo,
                'name' => 'Product '.$i,
                'default_uom_id' => $this->uom->id,
            ]);
        }

        $this->getJson('/api/v1/products?filter[origin]=IMPORT')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.origin', 'IMPORT');

        $this->getJson('/api/v1/products?filter[origin]=LOCAL')
            ->assertOk()
            ->assertJsonCount(3, 'data');

        $this->getJson('/api/v1/products?filter[origin]=IMPORT,LOCAL')
            ->assertOk()
            ->assertJsonCount(5, 'data');
    }
}
