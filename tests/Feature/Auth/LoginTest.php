<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:5173';

    public function test_user_can_login_with_valid_credentials_and_receives_roles_and_permissions(): void
    {
        $role = Role::findOrCreate('Branch Manager', 'web');
        $role->givePermissionTo(Permission::findOrCreate('purchase-orders.approve', 'web'));

        $user = User::factory()->create(['email' => 'manager@example.test']);
        $user->assignRole($role);

        $this->withHeader('Origin', self::ORIGIN)
            ->getJson('/sanctum/csrf-cookie')
            ->assertNoContent();

        $response = $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/v1/login', [
                'email' => 'manager@example.test',
                'password' => 'password',
            ]);

        $response->assertOk()
            ->assertJsonPath('user.email', 'manager@example.test')
            ->assertJsonPath('roles.0', 'Branch Manager')
            ->assertJsonPath('permissions.0', 'purchase-orders.approve');
    }

    public function test_user_cannot_login_with_invalid_password(): void
    {
        User::factory()->create(['email' => 'manager@example.test']);

        $response = $this->withHeader('Origin', self::ORIGIN)
            ->postJson('/api/v1/login', [
                'email' => 'manager@example.test',
                'password' => 'wrong-password',
            ]);

        $response->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_me_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }
}
