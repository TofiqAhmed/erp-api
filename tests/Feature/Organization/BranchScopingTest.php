<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Branch;
use App\Modules\Organization\Models\Company;
use App\Modules\Organization\Models\Country;
use App\Modules\Organization\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BranchScopingTest extends TestCase
{
    use RefreshDatabase;

    private Branch $riyadh;

    private Branch $jeddah;

    private Branch $dubai;

    private Branch $london;

    protected function setUp(): void
    {
        parent::setUp();

        $middleEast = Region::create(['code' => 'MEA', 'name' => 'Middle East']);
        $europe = Region::create(['code' => 'EUR', 'name' => 'Europe']);

        $saudiArabia = Country::create(['iso2' => 'SA', 'iso3' => 'SAU', 'name' => 'Saudi Arabia', 'region_id' => $middleEast->id]);
        $uk = Country::create(['iso2' => 'GB', 'iso3' => 'GBR', 'name' => 'United Kingdom', 'region_id' => $europe->id]);

        $ksaCompany = Company::create(['region_id' => $middleEast->id, 'country_id' => $saudiArabia->id, 'name' => 'KSA Co']);
        $ukCompany = Company::create(['region_id' => $europe->id, 'country_id' => $uk->id, 'name' => 'UK Co']);

        $this->riyadh = Branch::create(['company_id' => $ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Riyadh', 'code' => 'RUH', 'type' => 'hq']);
        $this->jeddah = Branch::create(['company_id' => $ksaCompany->id, 'country_id' => $saudiArabia->id, 'name' => 'Jeddah', 'code' => 'JED', 'type' => 'branch']);
        $this->dubai = Branch::create(['company_id' => $ukCompany->id, 'country_id' => $uk->id, 'name' => 'Dubai-ish', 'code' => 'DXB', 'type' => 'branch']);
        $this->london = Branch::create(['company_id' => $ukCompany->id, 'country_id' => $uk->id, 'name' => 'London', 'code' => 'LON', 'type' => 'branch']);
    }

    public function test_branch_manager_only_sees_their_own_branch(): void
    {
        $user = User::factory()->create(['branch_id' => $this->jeddah->id]);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'branch', 'scope_id' => $this->jeddah->id]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/branches')->assertOk();
        $ids = collect($response->json('data'))->pluck('id');

        $this->assertEqualsCanonicalizing([$this->jeddah->id], $ids->all());
    }

    public function test_country_scope_rolls_up_to_every_branch_in_that_country(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'country', 'scope_id' => $this->riyadh->country_id]);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/branches')->assertOk();
        $ids = collect($response->json('data'))->pluck('id');

        $this->assertEqualsCanonicalizing([$this->riyadh->id, $this->jeddah->id], $ids->all());
    }

    public function test_global_scope_sees_every_branch(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/branches')->assertOk();

        $this->assertCount(4, $response->json('data'));
    }

    public function test_user_with_no_scope_assignment_sees_nothing(): void
    {
        $user = User::factory()->create();

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/branches')->assertOk();

        $this->assertCount(0, $response->json('data'));
    }
}
