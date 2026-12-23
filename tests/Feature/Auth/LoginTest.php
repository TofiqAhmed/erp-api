<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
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

    public function test_user_can_change_their_own_password_but_not_name_or_email(): void
    {
        $user = User::factory()->create(['name' => 'Old Name', 'email' => 'old@example.test']);
        Sanctum::actingAs($user);

        $this->putJson('/api/v1/profile', [
            'name' => 'New Name',
            'email' => 'new@example.test',
            'password' => 'NewSecret#123',
            'password_confirmation' => 'NewSecret#123',
        ])->assertOk()
            ->assertJsonPath('user.name', 'Old Name')
            ->assertJsonPath('user.email', 'old@example.test');

        $user->refresh();
        $this->assertSame('Old Name', $user->name);
        $this->assertSame('old@example.test', $user->email);
        $this->assertTrue(Hash::check('NewSecret#123', $user->password));
    }

    public function test_changing_password_requires_a_strong_confirmed_password(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach (['', 'Ab#1', 'newsecret#123', 'NEWSECRET#123', 'NewSecret#abc', 'NewSecret123'] as $password) {
            $this->putJson('/api/v1/profile', ['password' => $password, 'password_confirmation' => $password])
                ->assertUnprocessable()->assertJsonValidationErrors('password');
        }

        $this->putJson('/api/v1/profile', ['password' => 'NewSecret#123', 'password_confirmation' => 'Other#123'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }
}
