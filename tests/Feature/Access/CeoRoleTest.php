<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Supplier;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CeoRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_ceo_has_operational_permissions_but_not_role_or_company_management(): void
    {
        $role = Role::findByName('CEO', 'web');
        $permissions = $role->permissions->pluck('name')->all();

        foreach ([
            'organization.manage-branches',
            'organization.manage-departments',
            'organization.manage-users',
            'suppliers.manage',
            'products.manage',
            'purchase-orders.create',
            'purchase-orders.approve',
            'shipments.manage',
            'inventory.receive',
            'reports.view',
            'reports.orders',
            'reports.employee-documents',
        ] as $expected) {
            $this->assertContains($expected, $permissions, "CEO should have {$expected}.");
        }

        foreach (['organization.manage-companies', 'organization.manage-roles'] as $forbidden) {
            $this->assertNotContains($forbidden, $permissions, "CEO should NOT have {$forbidden}.");
        }
    }

    public function test_ceo_only_sees_their_own_company_data(): void
    {
        $middleEast = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $europe = Region::create(['code' => 'EUR', 'name' => 'Europe']);

        $saudiArabia = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $middleEast->id]);
        $uk = Country::create(['iso2' => 'GB', 'iso3' => 'GBR', 'name' => 'United Kingdom', 'region_id' => $europe->id]);

        $ksaCompany = Company::create(['region_id' => $middleEast->id, 'country_id' => $saudiArabia->id, 'name' => 'KSA Co']);
        $ukCompany = Company::create(['region_id' => $europe->id, 'country_id' => $uk->id, 'name' => 'UK Co']);

        Branch::create(['company_id' => $ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        Branch::create(['company_id' => $ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Dammam', 'code' => 'DMM', 'type' => 'branch']);
        Branch::create(['company_id' => $ukCompany->id, 'country_id' => $uk->id, 'name' => 'London', 'code' => 'LON', 'type' => 'branch']);

        $ksaSupplier = Supplier::create(['code' => 'SUP-KSA', 'name' => 'KSA-only Supplier', 'company_id' => $ksaCompany->id]);
        Supplier::create(['code' => 'SUP-UK', 'name' => 'UK-only Supplier', 'company_id' => $ukCompany->id]);

        $user = User::factory()->create(['company_id' => $ksaCompany->id]);
        $user->assignRole('CEO');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $ksaCompany->id]);

        Sanctum::actingAs($user);

        $suppliers = $this->getJson('/api/v1/suppliers')->assertOk();
        $this->assertEqualsCanonicalizing([$ksaSupplier->id], collect($suppliers->json('data'))->pluck('id')->all());

        $branches = $this->getJson('/api/v1/branches')->assertOk();
        $this->assertCount(2, $branches->json('data'));
    }
}
