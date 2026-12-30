<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use App\Modules\Procurement\Models\UnitOfMeasure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProductSortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('products.view', 'web'));
        Sanctum::actingAs($user);

        $pcs = UnitOfMeasure::create(['code' => 'Pcs', 'name' => 'Pieces']);
        $bag = UnitOfMeasure::create(['code' => 'Bag', 'name' => 'Bag']);
        // Tally's own pack size: a carton of 48.
        $carton = UnitOfMeasure::create(['code' => 'Ctn', 'name' => 'Carton', 'base_unit_id' => $pcs->id, 'conversion_factor' => 48]);

        // Read by full path: Oils, Rice, Rice › Basmati.
        $rice = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);
        $basmati = ProductCategory::create(['code' => 'BAS', 'name' => 'Basmati', 'parent_id' => $rice->id]);
        $oils = ProductCategory::create(['code' => 'OIL', 'name' => 'Oils']);

        $rows = [
            // category, part no., unit, per unit, confirmed pack, weight, active
            'A' => [$basmati, 'IMP-2', $bag, 'Bag', 100, 5, true],
            'B' => [$oils, '900', $carton, 'Ctn', null, 25, false],
            'C' => [$rice, 'IMP-1', $bag, 'Dzn', 9, 10, false],
            'D' => [$rice, null, $pcs, null, null, null, true],
        ];

        foreach ($rows as $name => [$category, $partNo, $unit, $perUnit, $pack, $weight, $active]) {
            Product::create([
                'category_id' => $category->id, 'sku' => "S-{$name}", 'part_no' => $partNo, 'name' => $name,
                'unit' => $unit->code, 'per_unit' => $perUnit, 'default_uom_id' => $unit->id,
                'pcs_per_unit' => $pack, 'weight' => $weight, 'is_active' => $active,
            ]);
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function columns(): array
    {
        return [
            'name' => ['name', 'ABCD', 'DCBA'],
            'part number, blank last' => ['part_no', 'BCAD', 'ACBD'],
            'category, by full path' => ['category', 'BCDA', 'ACDB'],
            'unit' => ['unit', 'ACBD', 'DBAC'],
            'per unit, blank last' => ['per_unit', 'ABCD', 'CBAD'],
            'pack size, Tally\'s or confirmed, unknown last' => ['pcs_per_unit', 'CBAD', 'ABCD'],
            'weight, blank last' => ['weight', 'ACBD', 'BCAD'],
            'type, import first' => ['origin', 'ACBD', 'BDAC'],
            'status, active first' => ['is_active', 'ADBC', 'BCAD'],
        ];
    }

    #[DataProvider('columns')]
    public function test_the_list_sorts_by_each_column(string $column, string $ascending, string $descending): void
    {
        $this->assertSame($ascending, $this->listed("sort={$column}"));
        $this->assertSame($descending, $this->listed("sort=-{$column}"));
    }

    public function test_the_list_reads_by_name_unless_asked_otherwise(): void
    {
        $this->assertSame('ABCD', $this->listed(''));
    }

    public function test_pack_size_sorts_where_none_is_known(): void
    {
        Product::query()->update(['pcs_per_unit' => null, 'unit' => 'Pcs']);

        $this->assertSame('ABCD', $this->listed('sort=pcs_per_unit'));
    }

    private function listed(string $query): string
    {
        return collect($this->getJson("/api/v1/products?{$query}")->assertOk()->json('data'))->pluck('name')->implode('');
    }
}
