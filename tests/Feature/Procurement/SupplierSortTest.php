<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Access\Models\OrgScopeAssignment;
use App\Modules\Procurement\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** The balance column is covered in TallySupplierSyncTest, with its vouchers. */
class SupplierSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('suppliers.view', 'web'));
        OrgScopeAssignment::create(['user_id' => $user->id, 'scope_type' => 'global']);
        Sanctum::actingAs($user);

        $rows = [
            // group, country, contact, phone, credit days, active
            'A' => ['overseas', 'Pakistan', 'Zaid', null, 60, false],
            'B' => ['local', 'India', '', '0500', 120, true],
            'C' => [null, null, null, null, null, true],
        ];

        foreach ($rows as $name => [$group, $country, $contact, $phone, $days, $active]) {
            Supplier::create([
                'code' => $name, 'name' => $name, 'tally_group' => $group, 'country_name' => $country,
                'contact_name' => $contact, 'phone' => $phone, 'payment_days' => $days, 'is_active' => $active,
            ]);
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function columns(): array
    {
        return [
            'name' => ['name', 'ABC', 'CBA'],
            'group, blank last' => ['tally_group', 'BAC', 'ABC'],
            'country, blank last' => ['country_name', 'BAC', 'ABC'],
            'contact, by the first shown' => ['contact', 'BAC', 'ABC'],
            'credit days, blank last' => ['payment_days', 'ABC', 'BAC'],
            'status, active first' => ['is_active', 'BCA', 'ABC'],
            'balance, where nobody has one' => ['balance', 'ABC', 'ABC'],
        ];
    }

    #[DataProvider('columns')]
    public function test_the_list_sorts_by_each_column(string $column, string $ascending, string $descending): void
    {
        $listed = fn (string $sort): string => collect($this->getJson("/api/v1/suppliers?sort={$sort}")->assertOk()->json('data'))->pluck('name')->implode('');

        $this->assertSame($ascending, $listed($column));
        $this->assertSame($descending, $listed("-{$column}"));
    }
}
