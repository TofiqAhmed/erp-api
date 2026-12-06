<?php

namespace Tests\Feature\Access;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class UserDeactivationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_deactivated_user_cannot_sign_in_or_keep_using_the_app(): void
    {
        $user = User::factory()->create(['is_active' => false, 'password' => 'Secret123']);

        $this->postJson('/api/v1/login', ['email' => $user->email, 'password' => 'Secret123'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'Your account has been deactivated.']);
        $this->assertGuest('web');

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_a_manager_can_toggle_others_but_not_deactivate_themselves(): void
    {
        $manager = User::factory()->create();
        $manager->givePermissionTo(Permission::findOrCreate('organization.manage-users', 'web'));
        OrgScopeAssignment::create(['user_id' => $manager->id, 'scope_type' => 'global']);
        $other = User::factory()->create();
        Sanctum::actingAs($manager);

        $this->putJson("/api/v1/users/{$other->id}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->putJson("/api/v1/users/{$other->id}", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.is_active', true);
        $this->putJson("/api/v1/users/{$manager->id}", ['is_active' => false])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    }
}
