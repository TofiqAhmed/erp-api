<?php

namespace Tests\Feature\Access;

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

class ActiveCompanySwitchTest extends TestCase
{
    use RefreshDatabase;

    private Company $ksaCompany;

    private Company $ukCompany;

    private Branch $jeddahBranch;

    private Branch $dammamBranch;

    private Branch $londonBranch;

    private Supplier $ksaOnlySupplier;

    private Supplier $ukOnlySupplier;

    protected function setUp(): void
    {
        parent::setUp();

        $middleEast = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $europe = Region::create(['code' => 'EUR', 'name' => 'Europe']);

        $saudiArabia = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $middleEast->id]);
        $uk = Country::create(['iso2' => 'GB', 'iso3' => 'GBR', 'name' => 'United Kingdom', 'region_id' => $europe->id]);

        $this->ksaCompany = Company::create(['region_id' => $middleEast->id, 'country_id' => $saudiArabia->id, 'name' => 'KSA Co']);
        $this->ukCompany = Company::create(['region_id' => $europe->id, 'country_id' => $uk->id, 'name' => 'UK Co']);

        $this->jeddahBranch = Branch::create(['company_id' => $this->ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->dammamBranch = Branch::create(['company_id' => $this->ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Dammam', 'code' => 'DMM', 'type' => 'branch']);
        $this->londonBranch = Branch::create(['company_id' => $this->ukCompany->id, 'country_id' => $uk->id, 'name' => 'London', 'code' => 'LON', 'type' => 'branch']);

        $this->ksaOnlySupplier = Supplier::create(['code' => 'SUP-KSA', 'name' => 'KSA-only Supplier', 'company_id' => $this->ksaCompany->id]);
        $this->ukOnlySupplier = Supplier::create(['code' => 'SUP-UK', 'name' => 'UK-only Supplier', 'company_id' => $this->ukCompany->id]);

        $role = Role::findOrCreate('Super Admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('suppliers.view', 'web'));
    }

    public function test_global_user_can_switch_active_company_to_narrow_results(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->withHeaders(['X-Active-Company-Id' => (string) $this->ukCompany->id])
            ->getJson('/api/v1/suppliers')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->ukOnlySupplier->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_global_user_without_the_header_sees_everything_as_before(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/suppliers')->assertOk();

        $this->assertCount(2, $response->json('data'));
    }

    public function test_non_super_admin_cannot_use_the_header_even_with_global_scope(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('Regional Director', 'web')->givePermissionTo(
            Permission::findOrCreate('suppliers.view', 'web')
        ));
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->withHeaders(['X-Active-Company-Id' => (string) $this->ukCompany->id])
            ->getJson('/api/v1/suppliers')
            ->assertOk();

        // Only Super Admin may switch companies, so a Regional Director's
        // header is ignored outright even though their own scope is global
        // and would otherwise permit viewing UK Co.
        $this->assertCount(2, $response->json('data'));
    }

    public function test_scoped_user_cannot_use_the_header_to_see_a_company_outside_their_scope(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $this->ksaCompany->id]);

        Sanctum::actingAs($user);

        $response = $this->withHeaders(['X-Active-Company-Id' => (string) $this->ukCompany->id])
            ->getJson('/api/v1/suppliers')
            ->assertOk();

        // The header asked for UK Co, which is outside this user's own scope,
        // so it must be ignored and the user's normal scope (KSA Co) applies.
        $this->assertEqualsCanonicalizing(
            [$this->ksaOnlySupplier->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_my_companies_lookup_returns_every_company_for_a_global_user(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/lookups/my-companies')->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->ksaCompany->id, $this->ukCompany->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_global_user_can_switch_to_a_single_branch_within_a_company(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->withHeaders(['X-Active-Branch-Id' => (string) $this->dammamBranch->id])
            ->getJson('/api/v1/branches')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->dammamBranch->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_branch_header_wins_over_company_header_when_both_sent(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->withHeaders([
            'X-Active-Company-Id' => (string) $this->ksaCompany->id,
            'X-Active-Branch-Id' => (string) $this->jeddahBranch->id,
        ])
            ->getJson('/api/v1/branches')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->jeddahBranch->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_scoped_user_cannot_switch_to_a_branch_outside_their_scope(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $this->ksaCompany->id]);

        Sanctum::actingAs($user);

        $response = $this->withHeaders(['X-Active-Branch-Id' => (string) $this->londonBranch->id])
            ->getJson('/api/v1/branches')
            ->assertOk();

        // London is outside this user's own (KSA Co) scope, so the header is
        // ignored and both KSA branches remain visible.
        $this->assertEqualsCanonicalizing(
            [$this->jeddahBranch->id, $this->dammamBranch->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_my_companies_lookup_is_narrowed_for_a_company_scoped_user(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'company', 'scope_id' => $this->ksaCompany->id]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/lookups/my-companies')->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->ksaCompany->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_my_companies_lookup_stays_full_while_a_company_override_is_active(): void
    {
        // Regression: after switching to UK Co, the switcher's own
        // candidate list must still offer both companies, not collapse to
        // just the one currently active.
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->withHeaders(['X-Active-Company-Id' => (string) $this->ukCompany->id])
            ->getJson('/api/v1/lookups/my-companies')
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->ksaCompany->id, $this->ukCompany->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }

    public function test_my_branches_lookup_stays_full_while_a_branch_override_is_active(): void
    {
        // Regression: after switching to Jeddah, the switcher's own branch
        // list for KSA Co must still offer both Jeddah and Dammam.
        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->withHeaders(['X-Active-Branch-Id' => (string) $this->jeddahBranch->id])
            ->getJson('/api/v1/lookups/my-branches?company_id='.$this->ksaCompany->id)
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->jeddahBranch->id, $this->dammamBranch->id],
            collect($response->json('data'))->pluck('id')->all()
        );
    }
}
