<?php

namespace Tests\Feature\Organization;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Organization\Models\Currency;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CurrencyManagementTest extends TestCase
{
    use RefreshDatabase;

    private Currency $usd;

    private Currency $aed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usd = Currency::create(['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'exchange_rate_to_sar' => 3.76, 'is_default' => true]);
        $this->aed = Currency::create(['code' => 'AED', 'name' => 'UAE Dirham', 'symbol' => 'AED']);
    }

    public function test_user_with_permission_can_update_rate_and_switch_the_default_currency(): void
    {
        $role = Role::findOrCreate('Finance Admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('organization.manage-currencies', 'web'));

        $user = User::factory()->create();
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        // 1.02 here is AED's rate against the *old* base (USD) — the rate
        // sheet is being rebased onto AED, not told AED is worth 1.02 AED.
        $response = $this->putJson("/api/v1/currencies/{$this->aed->id}", [
            'exchange_rate_to_sar' => 1.02,
            'is_default' => true,
        ]);

        // The new base's own rate is always 1 — 1.02 was only the pivot used
        // to rebase everyone else, not AED's final stored rate.
        $response->assertOk()
            ->assertJsonPath('data.exchange_rate_to_sar', '1.000000')
            ->assertJsonPath('data.is_default', true);

        $this->assertFalse($this->usd->fresh()->is_default);
        // USD was 3.76 per old base; rebased onto AED it's 3.76 / 1.02.
        $this->assertEquals(3.686275, round((float) $this->usd->fresh()->exchange_rate_to_sar, 6));
    }

    public function test_switching_base_leaves_currencies_without_a_rate_untouched(): void
    {
        $role = Role::findOrCreate('Finance Admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('organization.manage-currencies', 'web'));

        $gbp = Currency::create(['code' => 'GBP', 'name' => 'British Pound', 'symbol' => '£']);

        $user = User::factory()->create();
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $this->putJson("/api/v1/currencies/{$this->aed->id}", [
            'exchange_rate_to_sar' => 1.02,
            'is_default' => true,
        ])->assertOk();

        $this->assertNull($gbp->fresh()->exchange_rate_to_sar);
    }

    public function test_cannot_make_a_currency_the_base_without_a_rate(): void
    {
        $role = Role::findOrCreate('Finance Admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('organization.manage-currencies', 'web'));

        $user = User::factory()->create();
        $user->assignRole($role);
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $this->putJson("/api/v1/currencies/{$this->aed->id}", [
            'is_default' => true,
        ])->assertStatus(422);

        $this->assertFalse($this->aed->fresh()->is_default);
        $this->assertTrue($this->usd->fresh()->is_default);
    }

    public function test_user_without_permission_cannot_update_a_currency(): void
    {
        $user = User::factory()->create();
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);

        Sanctum::actingAs($user);

        $this->putJson("/api/v1/currencies/{$this->aed->id}", [
            'exchange_rate_to_sar' => 1.02,
        ])->assertForbidden();
    }
}
