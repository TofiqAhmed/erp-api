<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The login left open on the Tally PC: the Tally Sync page and nothing else. */
class TallyAgentRoleTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): User
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('Tally Agent');
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_the_migration_alone_creates_the_role(): void
    {
        $this->assertSame(['tally-sync.access'], Role::findByName('Tally Agent', 'web')->permissions->pluck('name')->all());
    }

    public function test_it_opens_the_tally_sync_page(): void
    {
        $user = $this->signIn();

        $this->assertSame(['tally-sync.access'], $user->getAllPermissions()->pluck('name')->all());

        foreach (['overview', 'events', 'batches', 'masters?entity=ledger', 'vouchers', 'requests'] as $path) {
            $this->getJson("/api/v1/tally-sync-admin/{$path}")->assertOk();
        }
    }

    public function test_it_can_add_nothing_and_sees_no_other_list(): void
    {
        $this->signIn();

        // Its own page, password and notifications, and what needs no sign-in or its own secret.
        $open = ['tally-sync-admin/', 'profile', 'notifications/', 'login', 'logout', 'invitations/accept', 'invitations/check', 'password/'];
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $path = substr($route->uri(), strlen('api/v1/'));

            if (! str_starts_with($route->uri(), 'api/v1/') || str_contains($path, '{') || in_array('GET', $route->methods(), true)
                || array_filter($open, fn (string $start): bool => str_starts_with($path, $start)) !== []) {
                continue;
            }

            $this->assertSame(403, $this->json($route->methods()[0], "/api/v1/{$path}")->getStatusCode(), $path);
            $checked++;
        }

        $this->assertGreaterThan(5, $checked);

        foreach (['users', 'roles', 'products', 'suppliers', 'purchase-orders', 'shipments', 'hr/employees', 'stock-counts', 'reports/sales', 'reports/recovery'] as $list) {
            $this->getJson("/api/v1/{$list}")->assertForbidden();
        }
    }
}
