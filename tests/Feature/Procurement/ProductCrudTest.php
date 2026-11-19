<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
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

    public function test_user_with_products_manage_permission_can_create_a_product(): void
    {
        $role = Role::findOrCreate('Procurement Officer', 'web');
        $role->givePermissionTo(Permission::findOrCreate('products.manage', 'web'));

        $user = User::factory()->create();
        $user->assignRole($role);

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/products', [
            'category_id' => $this->category->id,
            'sku' => 'RICE-TEST-40KG',
            'name' => 'Test Rice 40KG',
            'default_uom_id' => $this->uom->id,
        ]);

        $response->assertCreated()->assertJsonPath('data.sku', 'RICE-TEST-40KG');
        $this->assertDatabaseHas('products', ['sku' => 'RICE-TEST-40KG']);
    }

    public function test_user_without_products_manage_permission_cannot_create_a_product(): void
    {
        $role = Role::findOrCreate('Viewer Only', 'web');
        $role->givePermissionTo(Permission::findOrCreate('products.view', 'web'));

        $user = User::factory()->create();
        $user->assignRole($role);

        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/products', [
            'category_id' => $this->category->id,
            'sku' => 'RICE-TEST-40KG',
            'name' => 'Test Rice 40KG',
            'default_uom_id' => $this->uom->id,
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('products', ['sku' => 'RICE-TEST-40KG']);
    }

    public function test_user_with_products_view_permission_can_list_products(): void
    {
        $role = Role::findOrCreate('Viewer Only', 'web');
        $role->givePermissionTo(Permission::findOrCreate('products.view', 'web'));

        $user = User::factory()->create();
        $user->assignRole($role);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/products')->assertOk();
    }
}
