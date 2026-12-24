<?php

namespace Tests\Feature\Access;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RenameSalesRolesTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_role_keeps_its_users_and_permissions_under_its_new_name(): void
    {
        $migration = require database_path('migrations/2026_12_24_140000_rename_sales_roles.php');
        $migration->down();

        foreach (['Sales Executive' => 'reports.sales', 'Salesman' => 'products.view'] as $name => $permission) {
            Role::findOrCreate($name, 'web')->syncPermissions([Permission::findOrCreate($permission, 'web')]);
        }
        $manager = User::factory()->create()->assignRole('Sales Executive');
        $executive = User::factory()->create()->assignRole('Salesman');

        $migration->up();

        $this->assertSame(['Sales & Marketing Manager'], $manager->fresh()->getRoleNames()->all());
        $this->assertSame(['reports.sales'], $manager->fresh()->getAllPermissions()->pluck('name')->all());
        $this->assertSame(['Sales Executive'], $executive->fresh()->getRoleNames()->all());
        $this->assertSame(['products.view'], $executive->fresh()->getAllPermissions()->pluck('name')->all());
        $this->assertFalse(Role::query()->where('name', 'Salesman')->exists());
    }
}
