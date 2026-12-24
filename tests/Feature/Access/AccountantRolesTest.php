<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AccountantRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_viewers_become_accountants_and_the_role_is_gone(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Role::findOrCreate('Finance Viewer', 'web')->givePermissionTo('reports.view');
        $sara = User::factory()->create();
        $sara->assignRole('Finance Viewer');

        (require database_path('migrations/2026_12_22_144532_replace_finance_viewer_with_accountant_roles.php'))->up();

        $this->assertNull(Role::query()->where('name', 'Finance Viewer')->first());
        $this->assertSame(['Accountant'], $sara->fresh()->getRoleNames()->all());
        $this->assertTrue($sara->fresh()->can('reports.payments'));
        $this->assertFalse($sara->fresh()->can('purchase-orders.approve'));
    }

    public function test_an_executive_accountant_also_approves_orders_and_runs_stock_counts(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('Executive Accountant');

        $this->assertTrue($user->can('purchase-orders.approve'));
        $this->assertTrue($user->can('stock-counts.manage'));
        $this->assertTrue($user->can('reports.sales'));
        $this->assertFalse($user->can('stock-counts.delete'));
        $this->assertFalse($user->can('organization.manage-users'));
    }
}
