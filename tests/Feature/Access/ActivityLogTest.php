<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_super_admin_sees_the_logs_including_sign_ins(): void
    {
        $admin = User::factory()->create(['password' => 'Secret123']);
        $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));

        $this->withHeader('Origin', 'http://localhost:5173')
            ->postJson('/api/v1/login', ['email' => $admin->email, 'password' => 'Secret123'])->assertOk();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/activity-logs?user='.urlencode($admin->email))
            ->assertOk()
            ->assertJsonPath('data.0.action', 'logged in')
            ->assertJsonPath('data.0.user.email', $admin->email);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/activity-logs')->assertForbidden();
    }
}
