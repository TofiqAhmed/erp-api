<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupplierScopingTest extends TestCase
{
    use RefreshDatabase;

    private Company $ksaCompany;

    private Company $ukCompany;

    private Supplier $ksaOnlySupplier;

    private Supplier $ukOnlySupplier;

    private Supplier $sharedSupplier;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();

        $middleEast = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $europe = Region::create(['code' => 'EUR', 'name' => 'Europe']);

        $saudiArabia = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $middleEast->id]);
        $uk = Country::create(['iso2' => 'GB', 'iso3' => 'GBR', 'name' => 'United Kingdom', 'region_id' => $europe->id]);

        $this->ksaCompany = Company::create(['region_id' => $middleEast->id, 'country_id' => $saudiArabia->id, 'name' => 'KSA Co']);
        $this->ukCompany = Company::create(['region_id' => $europe->id, 'country_id' => $uk->id, 'name' => 'UK Co']);

        Branch::create(['company_id' => $this->ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);

        $this->ksaOnlySupplier = Supplier::create(['code' => 'SUP-KSA', 'name' => 'KSA-only Supplier', 'company_id' => $this->ksaCompany->id]);
        $this->ukOnlySupplier = Supplier::create(['code' => 'SUP-UK', 'name' => 'UK-only Supplier', 'company_id' => $this->ukCompany->id]);
        $this->sharedSupplier = Supplier::create(['code' => 'SUP-SHARED', 'name' => 'Group-shared Supplier', 'company_id' => null]);

        $this->role = Role::findOrCreate('Branch Manager', 'web');
        $this->role->givePermissionTo(Permission::findOrCreate('suppliers.view', 'web'));
    }

    public function test_company_scoped_user_sees_their_company_supplier_plus_shared_ones(): void
    {
        $user = User::factory()->create();
        $user->assignRole($this->role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $this->ksaCompany->id]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/suppliers')->assertOk();
        $ids = collect($response->json('data'))->pluck('id');

        $this->assertEqualsCanonicalizing(
            [$this->ksaOnlySupplier->id, $this->sharedSupplier->id],
            $ids->all()
        );
    }

    public function test_global_scope_sees_every_supplier(): void
    {
        $user = User::factory()->create();
        $user->assignRole($this->role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/suppliers')->assertOk();

        $this->assertCount(3, $response->json('data'));
    }

    public function test_user_without_suppliers_view_permission_is_forbidden(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/suppliers')->assertForbidden();
    }
}
