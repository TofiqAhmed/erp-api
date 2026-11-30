<?php

namespace Tests\Feature\Procurement;

use App\Models\User;
use App\Modules\Procurement\Models\Product;
use App\Modules\Procurement\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductStockItemImportTest extends TestCase
{
    use RefreshDatabase;

    private ProductCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = ProductCategory::create(['code' => 'RICE', 'name' => 'Rice']);

        $role = Role::findOrCreate('Procurement Officer', 'web');
        $role->givePermissionTo(Permission::findOrCreate('products.manage', 'web'));
        $user = User::factory()->create();
        $user->assignRole($role);

        Sanctum::actingAs($user);
    }

    private function buildFile(array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray(['Name of Item', 'Under', 'Units', 'per'], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'import').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return new UploadedFile($path, 'stock-items.xlsx', null, null, true);
    }

    public function test_preview_separates_valid_and_invalid_rows_without_persisting(): void
    {
        $file = $this->buildFile([
            ['10 KG RICE BASMATI (100001)', 'Rice', 'Bag', 'Bag'],
            ['NO PART NUMBER HERE', 'Rice', 'Bag', 'Bag'],
            ['BAD CATEGORY ITEM (100002)', 'Unknown Category', 'Bag', 'Bag'],
            ['DUPLICATE IN FILE (100003)', 'Rice', 'Bag', 'Bag'],
            ['DUPLICATE IN FILE AGAIN (100003)', 'Rice', 'Bag', 'Bag'],
        ]);

        $response = $this->postJson('/api/v1/products/import', ['file' => $file]);

        $response->assertOk();
        $response->assertJsonPath('summary.total_rows', 5);
        $response->assertJsonPath('summary.valid', 2);
        $response->assertJsonPath('summary.invalid', 3);
        $response->assertJsonPath('summary.committed', false);
        $response->assertJsonPath('summary.imported', 0);

        $rows = $response->json('rows');
        $this->assertSame('10 KG RICE BASMATI', $rows[0]['name']);
        $this->assertSame('100001', $rows[0]['part_no']);
        $this->assertTrue($rows[0]['valid']);

        $this->assertFalse($rows[1]['valid']);
        $this->assertNotNull($rows[1]['reason']);

        $this->assertFalse($rows[2]['valid']);
        $this->assertStringContainsString('Unknown Category', $rows[2]['reason']);

        $this->assertTrue($rows[3]['valid']);
        $this->assertFalse($rows[4]['valid']);
        $this->assertStringContainsString('duplicated', $rows[4]['reason']);

        $this->assertDatabaseCount('products', 0);
    }

    public function test_part_numbers_with_imp_or_loc_prefix_are_valid(): void
    {
        $file = $this->buildFile([
            ['IMPORTED RICE (IMP-1232)', 'Rice', 'Bag', 'Bag'],
            ['LOCAL RICE (loc-12312)', 'Rice', 'Bag', 'Bag'],
            ['OTHER PREFIX (ABC-12)', 'Rice', 'Bag', 'Bag'],
            ['PREFIX ONLY (IMP-)', 'Rice', 'Bag', 'Bag'],
        ]);

        $response = $this->postJson('/api/v1/products/import', ['file' => $file]);

        $response->assertOk();
        $response->assertJsonPath('summary.valid', 2);
        $response->assertJsonPath('rows.0.part_no', 'IMP-1232');
        $response->assertJsonPath('rows.1.part_no', 'LOC-12312');
        $response->assertJsonPath('rows.2.valid', false);
        $response->assertJsonPath('rows.3.valid', false);
    }

    public function test_commit_imports_only_valid_rows(): void
    {
        $file = $this->buildFile([
            ['10 KG RICE BASMATI (100001)', 'Rice', 'Bag', 'Bag'],
            ['NO PART NUMBER HERE', 'Rice', 'Bag', 'Bag'],
        ]);

        $response = $this->postJson('/api/v1/products/import', ['file' => $file, 'commit' => true]);

        $response->assertOk();
        $response->assertJsonPath('summary.imported', 1);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseHas('products', [
            'part_no' => '100001',
            'sku' => '100001',
            'name' => '10 KG RICE BASMATI',
            'category_id' => $this->category->id,
            'unit' => 'Bag',
            'per_unit' => 'Bag',
        ]);
    }

    public function test_commit_skips_part_number_that_already_exists(): void
    {
        Product::create([
            'category_id' => $this->category->id,
            'sku' => '100001',
            'part_no' => '100001',
            'name' => 'Existing Rice',
            'is_active' => true,
        ]);

        $file = $this->buildFile([
            ['10 KG RICE BASMATI (100001)', 'Rice', 'Bag', 'Bag'],
        ]);

        $response = $this->postJson('/api/v1/products/import', ['file' => $file, 'commit' => true]);

        $response->assertJsonPath('summary.valid', 0);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_user_without_products_manage_permission_cannot_import(): void
    {
        $role = Role::findOrCreate('Viewer Only', 'web');
        $role->givePermissionTo(Permission::findOrCreate('products.view', 'web'));
        $user = User::factory()->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        $file = $this->buildFile([['10 KG RICE BASMATI (100001)', 'Rice', 'Bag', 'Bag']]);

        $this->postJson('/api/v1/products/import', ['file' => $file])->assertForbidden();
    }

    public function test_sample_file_can_be_downloaded(): void
    {
        $response = $this->get('/api/v1/products/import/sample');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }
}
