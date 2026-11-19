<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductCategoryOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_categories_list_in_sort_order_not_alphabetically(): void
    {
        // Deliberately created out of alphabetical order, with sort_order
        // reflecting Reham Food's real Tally Stock Group sequence.
        ProductCategory::create(['code' => 'RICE', 'name' => 'Rice', 'sort_order' => 2]);
        ProductCategory::create(['code' => 'COFFEE_TEA', 'name' => 'Coffee & Tea', 'sort_order' => 1]);
        ProductCategory::create(['code' => 'GHEE', 'name' => 'Ghee', 'sort_order' => 3]);

        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/product-categories')->assertOk();

        $this->assertSame(
            ['Coffee & Tea', 'Rice', 'Ghee'],
            collect($response->json('data'))->pluck('name')->all()
        );
    }
}
