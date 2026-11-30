<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class StockBatchSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_matches_product_name_part_number_or_batch_number(): void
    {
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $user = User::factory()->create(['branch_id' => $branch->id]);
        $user->givePermissionTo(Permission::findOrCreate('inventory.view', 'web'), Permission::findOrCreate('inventory.receive', 'web'));
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $branch->id]);
        Sanctum::actingAs($user);

        $this->stockFromSampleFile($branch);

        foreach (['chick peas', 'IMP-1232', 'TALLY'] as $term) {
            $response = $this->getJson('/api/v1/stock-batches?filter[search]='.urlencode($term))->assertOk();

            $this->assertNotEmpty($response->json('data'), "Nothing found for {$term}");
        }

        $this->getJson('/api/v1/stock-batches?filter[search]=chick')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/stock-batches?filter[search]=nothing-like-this')->assertJsonCount(0, 'data');
    }

    /**
     * Creates the two products named in the downloadable sample and syncs
     * their stock from it.
     */
    private function stockFromSampleFile(Branch $branch): void
    {
        $category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);

        foreach (['10 Kg CHICK PEAS ROASTED (CART)' => 'IMP-1232', '10 KG MATTA SHORT RICE VIJAY 10 KG' => 'LOC-55'] as $name => $partNo) {
            Product::create(['category_id' => $category->id, 'sku' => $partNo, 'part_no' => $partNo, 'name' => $name]);
        }

        $path = tempnam(sys_get_temp_dir(), 'stock').'.xlsx';
        file_put_contents($path, $this->get('/api/v1/stock-summary-imports/sample')->streamedContent());

        $this->postJson('/api/v1/stock-summary-imports', [
            'file' => new UploadedFile($path, 'stock.xlsx', null, null, true),
            'branch_id' => $branch->id,
            'commit' => true,
        ])->assertOk();
    }
}
