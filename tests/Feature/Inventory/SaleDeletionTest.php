<?php

namespace Tests\Feature\Inventory;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Inventory\Models\SaleImport;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SaleDeletionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global', 'scope_id' => null]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_only_someone_with_the_permission_can_delete_a_days_sales(): void
    {
        $region = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $country = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $region->id]);
        $company = Company::create(['region_id' => $region->id, 'country_id' => $country->id, 'name' => 'KSA Co']);
        $branch = Branch::create(['company_id' => $company->id, 'country_id' => $country->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $import = SaleImport::create(['branch_id' => $branch->id, 'sale_date' => '2026-06-01', 'imported_by' => User::factory()->create()->id]);

        $this->actingAsRole('CEO');
        $this->deleteJson("/api/v1/sales/{$import->id}")->assertForbidden();
        $this->assertModelExists($import);

        $admin = $this->actingAsRole('Super Admin');
        $this->deleteJson("/api/v1/sales/{$import->id}")->assertNoContent();

        $this->assertModelMissing($import);
        $this->assertDatabaseHas('activity_log', ['description' => 'deleted sales', 'causer_id' => $admin->id]);
    }
}
